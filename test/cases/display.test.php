<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/test/cases/display.test.php
 * \ingroup mmimail
 * \brief   Affichage : requête de liste, filtres, droits appliqués en SQL (RM3332).
 */

global $db, $user;

$root = dirname(dirname(dirname(__FILE__)));
require_once $root.'/lib/mmimail_display.lib.php';
require_once $root.'/class/mmimailacl.class.php';
require_once $root.'/class/mmimailmessage.class.php';

$suffix = dol_print_date(dol_now(), '%Y%m%d%H%M%S');

MmimailTestRun::group('Requête de liste');

$account = new MmimailAccount($db);
$account->label = 'DISPLAY-'.$suffix;
$account->email = 'display@example.com';
$account->imap_host = 'imap.example.com';
$account->imap_login = 'display@example.com';
$accountId = $account->create($user);

$msgTool = new MmimailMessage($db);
$headers = array('message_id' => 'display-'.$suffix.'@example.com', 'date' => dol_now(),
	'subject' => 'Sujet trouvable '.$suffix, 'from' => 'expediteur-display@example.com', 'from_name' => 'Expéditeur',
	'to' => array(), 'cc' => array(), 'bcc' => array(), 'in_reply_to' => '', 'references' => array(),
	'thread_key' => 'display-thread', 'is_bulk' => false);
$data = array('headers' => $headers, 'body' => array('text' => 'texte cherchable unique '.$suffix, 'truncated' => false),
	'attachments' => array(), 'direction' => 'in', 'size' => 2048);
$msgId = $msgTool->store($data, array('fk_account' => $accountId, 'folder' => 'INBOX',
	'uidvalidity' => 1, 'uid' => 1, 'flags' => array()));
MmimailTestRun::ok($msgId > 0, 'message de test enregistré');

MmimailAcl::resetCache();

/**
 * Compte les messages renvoyés par la requête de liste.
 *
 * @param  DoliDB $db      Base
 * @param  User   $user    Utilisateur
 * @param  array  $filters Filtres
 * @return int             Nombre de messages
 */
function mmimailCountList($db, $user, $filters)
{
	$sql = "SELECT COUNT(DISTINCT m.rowid) as nb".mmimailListSql($db, $user, $filters);
	$resql = $db->query($sql);

	return ($resql && ($obj = $db->fetch_object($resql))) ? (int) $obj->nb : -1;
}

MmimailTestRun::ok(mmimailCountList($db, $user, array('search' => $suffix)) >= 1, 'la recherche trouve le message par son sujet');
MmimailTestRun::ok(mmimailCountList($db, $user, array('search' => 'texte cherchable unique '.$suffix)) >= 1, 'la recherche trouve le message par son texte');
MmimailTestRun::ok(mmimailCountList($db, $user, array('search' => 'expediteur-display@example.com')) >= 1, 'la recherche trouve le message par son expéditeur');
MmimailTestRun::same(0, mmimailCountList($db, $user, array('search' => 'chaine-absente-'.$suffix)), 'une recherche sans résultat ne renvoie rien');
MmimailTestRun::ok(mmimailCountList($db, $user, array('fk_account' => $accountId)) >= 1, 'le filtre par boîte fonctionne');
MmimailTestRun::same(0, mmimailCountList($db, $user, array('fk_account' => $accountId, 'direction' => 'out')), 'le filtre par sens fonctionne');
MmimailTestRun::same(0, mmimailCountList($db, $user, array('element_type' => 'societe', 'fk_element' => 999999999)), 'le filtre par fiche ne renvoie que les messages rattachés');

MmimailTestRun::group('Les droits filtrent la liste');

$stranger = new User($db);
$stranger->lastname = 'TESTDISPLAY';
$stranger->login = 'testdisplay-'.$suffix;
$strangerId = $stranger->create($user);
$stranger->fetch($strangerId);
$stranger->getrights();

MmimailAcl::resetCache();
MmimailTestRun::same(0, mmimailCountList($db, $stranger, array('search' => $suffix)), 'un utilisateur sans boîte autorisée ne voit aucun message, même en cherchant');

$acl = new MmimailAcl($db);
$acl->grant($accountId, 'user', $strangerId, $user);
MmimailAcl::resetCache();
MmimailTestRun::ok(mmimailCountList($db, $stranger, array('search' => $suffix)) >= 1, 'le droit accordé rend le message visible dans la liste');

MmimailTestRun::group('Affichage des rattachements');

$html = mmimailLinksToHtml($db, $msgId);
MmimailTestRun::same('', trim($html), 'un message sans rattachement n\'affiche rien');
MmimailTestRun::ok(strpos(mmimailDirectionBadge('out'), 'badge') !== false, 'la pastille de sens est rendue');
MmimailTestRun::ok(mmimailElementLink($db, 'inconnu', 1) === '', 'un type d\'élément inconnu ne casse pas l\'affichage');

MmimailTestRun::group('Ordre et filtrage des rattachements');

// Un message rattaché à un document, un tiers, un contact et un utilisateur.
$now = "'".$db->idate(dol_now())."'";
foreach (array(array('user', 42), array('socpeople', 43), array('societe', 44), array('propal', 45)) as $pair) {
	$db->query("INSERT INTO ".MAIN_DB_PREFIX."mmimail_message_link (fk_message, element_type, fk_element, matched_by, date_creation)"
		." VALUES (".(int) $msgId.", '".$pair[0]."', ".$pair[1].", 'ref', ".$now.")");
}

$links = mmimailLinksOf($db, $msgId);
$types = array();
foreach ($links as $one) {
	$types[] = $one['element_type'];
}
MmimailTestRun::ok(!in_array('user', $types, true), 'les liens vers un utilisateur interne ne sont pas affichés : ils sont sur presque tous les messages');
MmimailTestRun::same('propal', $types[0], 'le document passe en premier — c\'est lui qui apprend quelque chose');
MmimailTestRun::same('societe', $types[1], 'puis le tiers');
MmimailTestRun::same('socpeople', $types[2], 'puis le contact');

$docs = mmimailLinksOf($db, $msgId, 'documents');
MmimailTestRun::same(1, count($docs), 'le filtre « documents » ne rend que les documents');
$fiches = mmimailLinksOf($db, $msgId, 'fiches');
MmimailTestRun::same(2, count($fiches), 'le filtre « fiches » ne rend que tiers et contacts');
MmimailTestRun::ok(in_array('propal', mmimailDocumentTypes(), true), 'les devis comptent comme documents');
MmimailTestRun::ok(!in_array('societe', mmimailDocumentTypes(), true), 'un tiers n\'est pas un document');

$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_message_link WHERE fk_message = ".(int) $msgId);

MmimailTestRun::group('Tailles lisibles');

MmimailTestRun::same('512 o', mmimailHumanSize(512), 'les petites tailles restent en octets');
MmimailTestRun::same('2 Ko', mmimailHumanSize(2048), 'les kilo-octets sans décimale');
MmimailTestRun::ok(preg_match('/^1[.,]2 Mo$/', mmimailHumanSize(1251209)) === 1, '1 251 209 octets s\'affiche 1,2 Mo');
MmimailTestRun::ok(preg_match('/^1[.,]5 Go$/', mmimailHumanSize(1610612736)) === 1, 'les gigaoctets sont gérés');
MmimailTestRun::same('', mmimailHumanSize(0), 'une taille inconnue n\'affiche rien plutôt que « 0 o »');

// Ménage
$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_acl WHERE fk_account = ".(int) $accountId);
$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_location WHERE fk_message = ".(int) $msgId);
$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_body WHERE fk_message = ".(int) $msgId);
$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_message WHERE rowid = ".(int) $msgId);
$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_address WHERE email = 'expediteur-display@example.com'");
$stranger->fetch($strangerId);
$stranger->delete($user);
$account->fetch($accountId);
$account->delete($user);
MmimailAcl::resetCache();
MmimailAddress::resetCache();
