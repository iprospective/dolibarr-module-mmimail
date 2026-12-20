<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/test/cases/correspondents.test.php
 * \ingroup mmimail
 * \brief   Le correspondant d'un email, avec son contact et son tiers (RM4271).
 *
 * « Créer un contact » s'affichait dès que le MESSAGE n'avait aucun lien vers un
 * contact, pour l'EXPÉDITEUR : sur un envoi, notre propre adresse (43 272 pages
 * sur la recette). Et un contact au même nom que son tiers disparaissait derrière lui.
 *
 * Ce qui est protégé :
 *   1. le correspondant d'un envoi est son destinataire, jamais nous (boîte collectée) ;
 *   2. le correspondant d'un email reçu est son expéditeur ;
 *   3. un correspondant déjà contact Dolibarr est trouvé (par l'email de la fiche), avec son tiers ;
 *   4. un correspondant inconnu n'a ni contact ni tiers ; un tiers seul est trouvé par l'email du tiers ;
 *   5. l'affichage montre le contact ET son tiers ; la vue ne propose la création qu'aux correspondants sans contact.
 */

global $db, $user;

$root = dirname(dirname(dirname(__FILE__)));
require_once $root.'/lib/mmimail_display.lib.php';
require_once $root.'/class/mmimailmessage.class.php';
require_once $root.'/class/mmimailaccount.class.php';
require_once $root.'/class/mmimailacl.class.php';

$P = MAIN_DB_PREFIX;
// En minuscules : les adresses sont normalisées, le préfixe doit l'être aussi.
$tag = 'testco'.dol_print_date(dol_now(), '%Y%m%d%H%M%S').mt_rand(100, 999);
$now = "'".$db->idate(dol_now())."'";
$auteur = (int) $db->fetch_object($db->query("SELECT MIN(rowid) r FROM ".$P."user WHERE statut = 1"))->r;

$account = new MmimailAccount($db);
$account->label = $tag;
$account->email = 'boite@'.$tag.'.example';
$account->imap_host = 'imap.example.com';
$account->imap_login = $account->email;
$accountId = $account->create($user);
MmimailAcl::resetCache();

// Un tiers, son contact ; un second tiers sans contact, connu par son email.
$db->query("INSERT INTO ".$P."societe (nom, entity, datec, status, client, email) VALUES ('Zorglub ".$tag."', 1, ".$now.", 1, 1, 'accueil@".$tag."-b.example')");
$socA = (int) $db->last_insert_id($P.'societe');
$db->query("INSERT INTO ".$P."societe (nom, entity, datec, status, client, email) VALUES ('Bidule ".$tag."', 1, ".$now.", 1, 1, 'accueil@".$tag."-b.example')");
$socB = (int) $db->last_insert_id($P.'societe');
$db->query("INSERT INTO ".$P."socpeople (entity, lastname, firstname, email, fk_soc, datec, statut, fk_user_creat)"
	." VALUES (1, 'Lambda', 'Valérie', 'valerie@".$tag.".example', ".$socA.", ".$now.", 1, ".$auteur.")");
$contact = (int) $db->last_insert_id($P.'socpeople');

$msgTool = new MmimailMessage($db);
$store = function ($uid, $direction, $from, $to, $cc = array()) use ($msgTool, $accountId, $tag) {
	$h = array('message_id' => 'co-'.$uid.'-'.mt_rand().'@example.com', 'date' => dol_now() - $uid, 'subject' => $tag.' '.$uid,
		'from' => $from, 'from_name' => '', 'to' => array_map(function ($e) {
			return array('email' => $e, 'name' => '');
		}, $to), 'cc' => array_map(function ($e) {
			return array('email' => $e, 'name' => '');
		}, $cc), 'bcc' => array(), 'in_reply_to' => '', 'references' => array(), 'thread_key' => 'co-'.$uid, 'is_bulk' => false);
	return (int) $msgTool->store(array('headers' => $h, 'body' => array('text' => 'corps', 'truncated' => false),
		'attachments' => array(), 'direction' => $direction, 'size' => 100),
		array('fk_account' => $accountId, 'folder' => $direction === 'out' ? 'Sent' : 'INBOX', 'uidvalidity' => 1, 'uid' => $uid, 'flags' => array()));
};
$boite = $account->email;
$envoi = $store(9601, 'out', $boite, array('valerie@'.$tag.'.example'), array($boite));
$recu = $store(9602, 'in', 'valerie@'.$tag.'.example', array($boite));
$inconnu = $store(9603, 'in', 'personne@'.$tag.'-z.example', array($boite));
$tiersSeul = $store(9604, 'out', $boite, array('accueil@'.$tag.'-b.example'));

mmimailOwnEmails($db, true);   // la boîte de ce test vient d'être créée
MmimailTestRun::group('Correspondant : qui');

$emails = function ($id) use ($db) {
	return array_map(function ($c) {
		return $c['email'];
	}, mmimailCorrespondents($db, $id));
};
MmimailTestRun::same(array('valerie@'.$tag.'.example'), $emails($envoi), 'envoi : le destinataire, jamais notre boîte (même en copie)');
MmimailTestRun::same(array('valerie@'.$tag.'.example'), $emails($recu), 'reçu : l\'expéditeur');
MmimailTestRun::ok(isset(mmimailOwnEmails($db)[$boite]), 'l\'adresse d\'une boîte collectée est reconnue comme la nôtre');

MmimailTestRun::group('Correspondant : contact et tiers');

$c = mmimailCorrespondents($db, $recu);
MmimailTestRun::same(array($contact), $c ? $c[0]['contacts'] : null, 'le contact Dolibarr est trouvé par l\'email de sa fiche');
MmimailTestRun::same(array($socA), $c ? $c[0]['societes'] : null, 'avec son tiers');
$c = mmimailCorrespondents($db, $inconnu);
MmimailTestRun::same(array(), $c ? $c[0]['contacts'] : null, 'un inconnu n\'a pas de contact');
MmimailTestRun::same(array(), $c ? $c[0]['societes'] : null, 'ni de tiers');
$c = mmimailCorrespondents($db, $tiersSeul);
MmimailTestRun::same(array(), $c ? $c[0]['contacts'] : null, 'l\'accueil d\'un tiers n\'est le contact de personne');
$soc = $c ? $c[0]['societes'] : array();
sort($soc);
MmimailTestRun::same(array($socA, $socB), $soc, 'mais ses tiers sont trouvés par leur email (deux tiers : choix laissé à l\'utilisateur)');

MmimailTestRun::group('Correspondant : affichage');

$html = mmimailCorrespondentHtml($db, mmimailCorrespondents($db, $recu)[0]);
MmimailTestRun::ok(strpos($html, 'Lambda') !== false && strpos($html, 'Zorglub') !== false, 'le contact ET son tiers sont affichés');
$html = mmimailCorrespondentHtml($db, mmimailCorrespondents($db, $inconnu)[0]);
MmimailTestRun::ok(strpos($html, 'personne@') !== false, 'un inconnu est affiché par son adresse');

$view = file_get_contents($root.'/mmimail_view.php');
MmimailTestRun::ok(strpos($view, "empty(\$rm3336Parties['fk_contact']) && \$rm3336Sender") === false, 'le bouton ne dépend plus des liens du message ni de l\'expéditeur');
$i = strpos($view, '$rm4271Corr = mmimailCorrespondents(');
$j = strpos($view, 'name="action" value="createcontact"', $i ?: 0);
MmimailTestRun::ok($i !== false && $j !== false && strpos(substr($view, $i, $j - $i), "if (empty(\$c['contacts'])) {") !== false,
	'la création n\'est offerte qu\'à un correspondant sans contact');
MmimailTestRun::ok(strpos(file_get_contents($root.'/mmimail_webmail.php'), 'mmimailCorrespondents($db, (int) $openId)') !== false, 'le webmail montre aussi le correspondant');

// ── Nettoyage ───────────────────────────────────────────────────────────────

$in = implode(',', array($envoi, $recu, $inconnu, $tiersSeul));
foreach (array('mmimail_message_link', 'mmimail_location', 'mmimail_recipient', 'mmimail_attachment', 'mmimail_body') as $t) {
	$db->query("DELETE FROM ".$P.$t." WHERE fk_message IN (".$in.")");
}
$db->query("DELETE FROM ".$P."mmimail_message WHERE rowid IN (".$in.")");
$db->query("DELETE FROM ".$P."mmimail_address_link WHERE fk_address IN (SELECT rowid FROM ".$P."mmimail_address WHERE email LIKE '%".$db->escape($tag)."%')");
$db->query("DELETE FROM ".$P."mmimail_address WHERE email LIKE '%".$db->escape($tag)."%'");
$db->query("DELETE FROM ".$P."socpeople WHERE rowid = ".(int) $contact);
$db->query("DELETE FROM ".$P."societe WHERE rowid IN (".(int) $socA.", ".(int) $socB.")");
$db->query("DELETE FROM ".$P."mmimail_account WHERE rowid = ".(int) $accountId);
