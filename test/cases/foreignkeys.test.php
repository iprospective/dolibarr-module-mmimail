<?php
/* Copyright (C) 2026 MMI le demandeur Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/test/cases/foreignkeys.test.php
 * \ingroup mmimail
 * \brief   Clés étrangères, suppressions suivies, rattachements orphelins (RM4276).
 *
 * Décision de le demandeur : poser les clés étrangères dans mmimail, modèle repris par
 * mmiexchanges (RM4275).
 *
 * Ce qui est protégé :
 *   1. chaque contrainte est précédée de la purge de ses orphelins (sinon l'activation
 *      échouerait), et toutes sont en place ;
 *   2. supprimer un message emporte ses emplacements, corps, destinataires, pièces jointes,
 *      rattachements ; supprimer une adresse d'expéditeur laisse le message, sans expéditeur ;
 *   3. supprimer un document (devis…) retire ses rattachements d'emails ;
 *   4. la Maintenance compte puis retire les rattachements vers des fiches disparues.
 */

global $db, $user, $langs, $conf;

$root = dirname(dirname(dirname(__FILE__)));
require_once $root.'/core/modules/modMMIMail.class.php';
require_once $root.'/class/mmimailmaintenance.class.php';
require_once $root.'/class/mmimailmessage.class.php';
require_once $root.'/class/mmimailaccount.class.php';
require_once $root.'/core/triggers/interface_99_modMmimail_Mmimailaddresses.class.php';

$P = MAIN_DB_PREFIX;

MmimailTestRun::group('Clés étrangères : déclarées et posées');

$sql = file_get_contents($root.'/sql/update_mmimail_fk.sql');
preg_match_all('/ADD CONSTRAINT (\w+) FOREIGN KEY \((\w+)\) REFERENCES (\w+)/', $sql, $fks, PREG_SET_ORDER);
MmimailTestRun::same(18, count($fks), '18 contraintes déclarées');
$purgees = 0;
foreach ($fks as $fk) {
	preg_match('/ALTER TABLE (\w+) ADD CONSTRAINT '.$fk[1].'/', $sql, $t);
	if (preg_match('/(DELETE FROM|UPDATE) '.$t[1].' .*'.$fk[2].'.* FROM '.$fk[3].'\)/', $sql)) {
		$purgees++;
	}
}
MmimailTestRun::same(count($fks), $purgees, 'chacune a sa purge d\'orphelins, jouée AVANT les contraintes');
MmimailTestRun::ok(strpos($sql, 'DELETE FROM') < strpos($sql, 'ADD CONSTRAINT'), 'les purges passent avant toute contrainte');
MmimailTestRun::ok(!preg_match('/^--[^\n]*;/m', $sql), 'aucun « ; » dans les commentaires SQL');
MmimailTestRun::same(array(), (new modMMIMail($db))->missingIndexes(), 'sur cette base, toutes les contraintes sont en place');

MmimailTestRun::group('Clés étrangères : suppressions en cascade');

$tag = 'tstfk'.mt_rand(10000, 99999);
$account = new MmimailAccount($db);
$account->label = $tag;
$account->email = 'boite@'.$tag.'.example';
$account->imap_host = 'imap.example.com';
$account->imap_login = $account->email;
$accountId = $account->create($user);
$msgTool = new MmimailMessage($db);
$h = array('message_id' => 'fk-'.$tag.'@example.com', 'date' => dol_now(), 'subject' => $tag,
	'from' => 'exp@'.$tag.'.example', 'from_name' => '', 'to' => array(array('email' => $account->email, 'name' => '')),
	'cc' => array(), 'bcc' => array(), 'in_reply_to' => '', 'references' => array(), 'thread_key' => 'fk-'.$tag, 'is_bulk' => false);
$mid = (int) $msgTool->store(array('headers' => $h, 'body' => array('text' => 'corps', 'truncated' => false),
	'attachments' => array(array('filename' => 'a.pdf', 'mimetype' => 'application/pdf', 'filesize' => 1, 'part_id' => '2')), 'direction' => 'in', 'size' => 1),
	array('fk_account' => $accountId, 'folder' => 'INBOX', 'uidvalidity' => 1, 'uid' => 9901, 'flags' => array()));
$db->query("INSERT INTO ".$P."mmimail_message_link (fk_message, element_type, fk_element, matched_by, date_creation) VALUES (".$mid.", 'propal', 987654321, 'test', '".$db->idate(dol_now())."')");
$compte = function ($table, $col = 'fk_message') use ($db, $P, $mid) {
	return (int) $db->fetch_object($db->query("SELECT COUNT(*) n FROM ".$P.$table." WHERE ".$col." = ".$mid))->n;
};
MmimailTestRun::ok($compte('mmimail_location') && $compte('mmimail_body') && $compte('mmimail_recipient') && $compte('mmimail_attachment') && $compte('mmimail_message_link'),
	'un message de test avec ses emplacements, corps, destinataires, pièce jointe et rattachement');
$db->query("DELETE FROM ".$P."mmimail_message WHERE rowid = ".$mid);
MmimailTestRun::same(array(0, 0, 0, 0, 0), array($compte('mmimail_location'), $compte('mmimail_body'), $compte('mmimail_recipient'), $compte('mmimail_attachment'), $compte('mmimail_message_link')),
	'supprimer le message emporte tout ce qui en dépend');

// Expéditeur supprimé : le message reste, sans expéditeur.
$h['message_id'] = 'fk2-'.$tag.'@example.com';
$h['from'] = 'seul@'.$tag.'.example';
$h['to'] = array();
$mid2 = (int) $msgTool->store(array('headers' => $h, 'body' => array('text' => 'x', 'truncated' => false), 'attachments' => array(), 'direction' => 'in', 'size' => 1),
	array('fk_account' => $accountId, 'folder' => 'INBOX', 'uidvalidity' => 1, 'uid' => 9902, 'flags' => array()));
$adr = (int) $db->fetch_object($db->query("SELECT fk_sender_address a FROM ".$P."mmimail_message WHERE rowid = ".$mid2))->a;
$db->query("DELETE FROM ".$P."mmimail_address_link WHERE fk_address = ".$adr);
$ok = $db->query("DELETE FROM ".$P."mmimail_address WHERE rowid = ".$adr);
$apres = $db->fetch_object($db->query("SELECT rowid, fk_sender_address a FROM ".$P."mmimail_message WHERE rowid = ".$mid2));
MmimailTestRun::ok($ok && $apres && $apres->a === null, 'supprimer l\'adresse d\'un expéditeur garde le message, sans expéditeur');

// Supprimer la boîte emporte ses emplacements.
$db->query("DELETE FROM ".$P."mmimail_account WHERE rowid = ".(int) $accountId);
MmimailTestRun::same(0, (int) $db->fetch_object($db->query("SELECT COUNT(*) n FROM ".$P."mmimail_location WHERE fk_account = ".(int) $accountId))->n,
	'supprimer une boîte emporte ses emplacements');

MmimailTestRun::group('Suppressions suivies : documents');

$h['message_id'] = 'fk3-'.$tag.'@example.com';
$mid3 = (int) $msgTool->store(array('headers' => $h, 'body' => array('text' => 'x', 'truncated' => false), 'attachments' => array(), 'direction' => 'in', 'size' => 1));
$now = "'".$db->idate(dol_now())."'";
foreach (array('propal' => 987650001, 'commande' => 987650002, 'facture' => 987650003, 'projet' => 987650004) as $t => $id) {
	$db->query("INSERT INTO ".$P."mmimail_message_link (fk_message, element_type, fk_element, matched_by, date_creation) VALUES (".$mid3.", '".$t."', ".$id.", 'test', ".$now.")");
}
$trigger = new InterfaceMmimailaddresses($db);
foreach (array('PROPAL_DELETE' => 987650001, 'ORDER_DELETE' => 987650002, 'BILL_DELETE' => 987650003, 'PROJECT_DELETE' => 987650004) as $code => $id) {
	$obj = new stdClass();
	$obj->id = $id;
	$trigger->runTrigger($code, $obj, $user, $langs, $conf);
}
MmimailTestRun::same(0, (int) $db->fetch_object($db->query("SELECT COUNT(*) n FROM ".$P."mmimail_message_link WHERE fk_message = ".$mid3))->n,
	'devis, commande, facture, projet supprimés : leurs rattachements disparaissent');

MmimailTestRun::group('Rattachements orphelins : la Maintenance');

$db->query("INSERT INTO ".$P."mmimail_message_link (fk_message, element_type, fk_element, matched_by, date_creation) VALUES (".$mid3.", 'socpeople', 987659999, 'test', ".$now.")");
$maint = new MmimailMaintenance($db);
// Restreint aux messages de ce test : la base partagée garde ses propres orphelins,
// que seul un administrateur retire, depuis la Maintenance.
$avant = $maint->orphanLinks(false, array($mid3));
MmimailTestRun::ok(isset($avant['mmimail_message_link:socpeople']) && $avant['mmimail_message_link:socpeople'] >= 1, 'un rattachement vers un contact disparu est compté');
MmimailTestRun::same(1, (int) $db->fetch_object($db->query("SELECT COUNT(*) n FROM ".$P."mmimail_message_link WHERE fk_message = ".$mid3))->n, 'compter ne retire rien');
$maint->orphanLinks(true, array($mid3));
MmimailTestRun::same(0, (int) $db->fetch_object($db->query("SELECT COUNT(*) n FROM ".$P."mmimail_message_link WHERE fk_message = ".$mid3))->n, 'la purge le retire');
MmimailTestRun::same(array(), $maint->orphanLinks(false, array($mid3)), 'plus aucun orphelin ensuite pour ce message');
MmimailTestRun::ok(strpos(file_get_contents($root.'/admin/maintenance.php'), "'confirm_orphans'") !== false, 'la Maintenance propose le rattrapage, sur confirmation');

// ── Nettoyage ───────────────────────────────────────────────────────────────

$db->query("DELETE FROM ".$P."mmimail_message WHERE rowid IN (".(int) $mid2.", ".(int) $mid3.")");
$db->query("DELETE FROM ".$P."mmimail_address WHERE email LIKE '%".$db->escape($tag)."%'");
