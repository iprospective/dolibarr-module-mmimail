<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/test/cases/linking.test.php
 * \ingroup mmimail
 * \brief   La collecte pose elle-même les rattachements message-objet (RM4199).
 *
 * Le défaut corrigé : la collecte enregistrait les messages sans jamais écrire
 * `mmimail_message_link`, la seule table que lit l'onglet « Échanges ». Les
 * emails étaient indexés, les adresses rattachées, les compteurs bons — et
 * l'onglet restait vide, sans erreur, tant qu'on ne rejouait pas
 * `mmimail_rematch.php` à la main. Constaté le 2026-12-16 : 0 lien pour 2 194
 * messages. Les lots de rattachement (RM3328/RM3329) avaient été testés
 * isolément, jamais branchés sur la collecte : c'est ce test qui manquait.
 *
 * Ce qui est protégé, dans l'ordre :
 *   1. un message collecté est visible dans l'onglet de son contact SANS rattrapage,
 *      et par la requête même de l'onglet (`mmimailListSql`), pas par un raccourci ;
 *   2. rejouer le rattachement ne duplique rien ;
 *   3. une collecte « à blanc » n'écrit aucun lien ;
 *   4. un message dont aucune adresse n'est rattachée est indexé sans lien, sans erreur ;
 *   5. les règles restreintes aux messages du lot ne touchent pas aux autres.
 *
 * Le contact est inséré directement, pas par `Contact::create()` : sur la base de
 * développement, la création d'un tiers de test échoue sans message (cf. échecs
 * préexistants de matcher.test.php), et ce test ne doit pas en dépendre.
 */

global $db, $user;

$root = dirname(dirname(dirname(__FILE__)));
require_once $root.'/class/mmimailsync.class.php';
require_once $root.'/class/mmimailmatcher.class.php';
require_once $root.'/class/mmimailmessage.class.php';
require_once $root.'/class/mmimailaddress.class.php';
require_once $root.'/class/mmimailaccount.class.php';
require_once $root.'/lib/mmimail_display.lib.php';

$P = MAIN_DB_PREFIX;
$suffix = dol_print_date(dol_now(), '%Y%m%d%H%M%S').mt_rand(100, 999);
$domain = 'test-linking-'.$suffix.'.example';
$contactEmail = 'client@'.$domain;
$strangerEmail = 'inconnu@'.$domain.'-x.example';

MmimailAddress::resetCache();
// Cache des droits : un test précédent a pu le remplir avant que ce compte n'existe.
require_once $root.'/class/mmimailacl.class.php';
MmimailAcl::resetCache();

// ── Préparation : un compte, un contact, et l'adresse du contact rattachée ──

$account = new MmimailAccount($db);
$account->label = 'TEST-linking-'.$suffix;
$account->email = 'boite@'.$domain;
$account->imap_host = 'imap.example.com';
$account->imap_login = 'boite@'.$domain;
$accountId = $account->create($user);
$account->fetch($accountId);
$account->collect_scope = 'linked';

// fk_user_creat est une clé étrangère vers llx_user : sans auteur valide,
// l'insertion est refusée.
$author = ((int) $user->id > 0) ? (int) $user->id : (int) $db->fetch_object($db->query(
	"SELECT MIN(rowid) r FROM ".$P."user WHERE statut = 1"))->r;
$db->query("INSERT INTO ".$P."socpeople (entity, lastname, firstname, email, datec, statut, fk_user_creat)"
	." VALUES (1, 'Linking', 'Test', '".$db->escape($contactEmail)."', '".$db->idate(dol_now())."', 1, ".$author.")");
$contactId = (int) $db->last_insert_id($P.'socpeople');

$addressTool = new MmimailAddress($db);
$contactAddressId = (int) $addressTool->getOrCreate($contactEmail, 'Test Linking');
$matcher = new MmimailMatcher($db);
$matcher->addAddressLink($contactAddressId, 'socpeople', $contactId, 'fiche');

MmimailTestRun::group('Préparation');
MmimailTestRun::ok($accountId > 0, 'compte de test créé');
MmimailTestRun::ok($contactId > 0, 'contact de test inséré');
MmimailTestRun::ok($contactAddressId > 0, 'adresse du contact connue du module');

/**
 * Champs IMAP d'un message, tels que la collecte les reçoit.
 * Sans BODYSTRUCTURE : la collecte n'a alors pas à relire de partie au serveur,
 * le protocole n'est jamais sollicité.
 */
function mmimailLinkingFields($from, $to, $uid, $subject, $mid)
{
	$header = "From: Expéditeur <".$from.">\r\n"
		."To: <".$to.">\r\n"
		."Subject: ".$subject."\r\n"
		."Message-ID: <".$mid.">\r\n"
		."Date: ".date('r')."\r\n\r\n";

	return array(
		'UID'               => $uid,
		'FLAGS'             => array(),
		'INTERNALDATE'      => date('d-M-Y H:i:s O'),
		'RFC822.SIZE'       => 1200,
		'BODY.PEEK[HEADER]' => $header,
	);
}

/**
 * Les messages que montrerait l'onglet « Échanges » d'une fiche — par la requête
 * même de l'onglet, pas par une lecture directe de la table de liens.
 */
function mmimailLinkingTab($db, $user, $elementType, $fkElement)
{
	$sql = "SELECT m.rowid".mmimailListSql($db, $user, array('element_type' => $elementType, 'fk_element' => $fkElement));
	$ids = array();
	$res = $db->query($sql);
	while ($res && ($o = $db->fetch_object($res))) {
		$ids[] = (int) $o->rowid;
	}

	return $ids;
}

$mid1 = 'linking-1-'.$suffix.'@example.com';
$mid2 = 'linking-2-'.$suffix.'@example.com';
$mid3 = 'linking-3-'.$suffix.'@example.com';

$reflection = new ReflectionClass('MmimailProtocol');
$protocol = $reflection->newInstanceWithoutConstructor();

$created = array();

// ── 1. La collecte rattache seule ───────────────────────────────────────────

MmimailTestRun::group('La collecte pose les rattachements (RM4199)');

$sync = new MmimailSync($db);
$res = $sync->storeOne($protocol, $account, 'INBOX', 1, 9001,
	mmimailLinkingFields($contactEmail, $account->email, 9001, 'Devis demande', $mid1));
MmimailTestRun::same(1, $res, 'le message du contact est enregistré');

$res = $db->query("SELECT rowid FROM ".$P."mmimail_message WHERE message_id = '".$db->escape($mid1)."'");
$obj = $res ? $db->fetch_object($res) : null;
$messageId = $obj ? (int) $obj->rowid : 0;
$created[] = $messageId;
MmimailTestRun::ok($messageId > 0, 'il est retrouvé en base');

$linksBefore = (int) $db->fetch_object($db->query("SELECT COUNT(*) c FROM ".$P."mmimail_message_link WHERE fk_message = ".$messageId))->c;
MmimailTestRun::same(0, $linksBefore, 'aucun lien tant que le lot n\'est pas clos (pose par lot, pas par message)');

$posed = $sync->linkPending();
MmimailTestRun::ok($posed >= 1, 'la clôture du lot pose au moins un rattachement (posé : '.$posed.')');
MmimailTestRun::same($posed, $sync->stats['linked'], 'le compte rendu de collecte l\'annonce');

$tab = mmimailLinkingTab($db, $user, 'socpeople', $contactId);
MmimailTestRun::ok(in_array($messageId, $tab, true),
	'L\'ONGLET « Échanges » DU CONTACT MONTRE LE MESSAGE, sans aucun rattrapage');

// ── 2. Idempotence ──────────────────────────────────────────────────────────

MmimailTestRun::group('Rejouer ne duplique rien');

$again = $matcher->linkMessages(array($messageId));
MmimailTestRun::same(0, $again, 'un second rattachement du même message ne pose rien');
$links = (int) $db->fetch_object($db->query("SELECT COUNT(*) c FROM ".$P."mmimail_message_link WHERE fk_message = ".$messageId
	." AND element_type = 'socpeople' AND fk_element = ".$contactId))->c;
MmimailTestRun::same(1, $links, 'un seul lien expéditeur vers ce contact');
$rematch = $matcher->rematchAll();
$links = (int) $db->fetch_object($db->query("SELECT COUNT(*) c FROM ".$P."mmimail_message_link WHERE fk_message = ".$messageId
	." AND element_type = 'socpeople' AND fk_element = ".$contactId))->c;
MmimailTestRun::same(1, $links, 'le rattrapage complet passé derrière ne duplique pas non plus');
MmimailTestRun::same(0, $sync->linkPending(), 'un lot vide ne pose rien et ne fait rien');

// ── 3. Collecte à blanc ─────────────────────────────────────────────────────

MmimailTestRun::group('Collecte à blanc');

$dry = new MmimailSync($db);
$dry->dry_run = 1;
$dry->storeOne($protocol, $account, 'INBOX', 1, 9002,
	mmimailLinkingFields($contactEmail, $account->email, 9002, 'Essai a blanc', $mid2));
MmimailTestRun::same(0, $dry->linkPending(), 'une collecte à blanc ne pose aucun lien');
$n = (int) $db->fetch_object($db->query("SELECT COUNT(*) c FROM ".$P."mmimail_message WHERE message_id = '".$db->escape($mid2)."'"))->c;
MmimailTestRun::same(0, $n, 'ni aucun message');

// ── 4. Message sans adresse rattachée ───────────────────────────────────────

MmimailTestRun::group('Message sans adresse rattachée');

$account->collect_scope = 'all';
$open = new MmimailSync($db);
$res = $open->storeOne($protocol, $account, 'INBOX', 1, 9003,
	mmimailLinkingFields($strangerEmail, $account->email, 9003, 'Message d un inconnu', $mid3));
MmimailTestRun::same(1, $res, 'en collecte complète, le message d\'un inconnu est indexé');
$res = $db->query("SELECT rowid FROM ".$P."mmimail_message WHERE message_id = '".$db->escape($mid3)."'");
$obj = $res ? $db->fetch_object($res) : null;
$strangerId = $obj ? (int) $obj->rowid : 0;
$created[] = $strangerId;
MmimailTestRun::same(0, $open->linkPending(), 'il ne reçoit aucun rattachement');
MmimailTestRun::same(0, $open->stats['link_errors'], 'et ce n\'est pas une erreur');

// ── 5. Restriction aux messages du lot ──────────────────────────────────────

MmimailTestRun::group('Les règles restent bornées au lot');

MmimailTestRun::same(array(7, 3), MmimailMatcher::cleanIds(array('7', 3, 0, -2, '3', 'x')),
	'les identifiants sont nettoyés : entiers positifs, sans doublon, dans l\'ordre d\'apparition');
MmimailTestRun::same(0, $matcher->linkMessages(array()), 'une liste vide ne lance aucune requête');
MmimailTestRun::same(0, $matcher->linkMessages(array(0, -1)), 'ni une liste d\'identifiants invalides');

// ── Nettoyage ───────────────────────────────────────────────────────────────

// Par motif, et pas seulement par les identifiants retrouvés : un passage qui
// échoue en cours de route n'a pas su les retrouver, et ses messages restaient
// en base — l'un d'eux, dont l'adresse d'expéditeur venait d'être purgée, a
// fait échouer le test de l'agenda au passage suivant.
$res = $db->query("SELECT rowid FROM ".$P."mmimail_message WHERE message_id LIKE 'linking-%-".$db->escape($suffix)."@example.com'");
while ($res && ($o = $db->fetch_object($res))) {
	$created[] = (int) $o->rowid;
}
$created = array_unique(array_filter(array_map('intval', $created)));
if ($created) {
	$in = implode(',', $created);
	$db->query("DELETE FROM ".$P."mmimail_message_link WHERE fk_message IN (".$in.")");
	$db->query("DELETE FROM ".$P."mmimail_location WHERE fk_message IN (".$in.")");
	$db->query("DELETE FROM ".$P."mmimail_recipient WHERE fk_message IN (".$in.")");
	$db->query("DELETE FROM ".$P."mmimail_attachment WHERE fk_message IN (".$in.")");
	$db->query("DELETE FROM ".$P."mmimail_body WHERE fk_message IN (".$in.")");
	$db->query("DELETE FROM ".$P."mmimail_message WHERE rowid IN (".$in.")");
}
$db->query("DELETE FROM ".$P."mmimail_address_link WHERE element_type = 'socpeople' AND fk_element = ".(int) $contactId);
$db->query("DELETE FROM ".$P."mmimail_address WHERE email LIKE '%".$db->escape($domain)."%'");
$db->query("DELETE FROM ".$P."socpeople WHERE rowid = ".(int) $contactId);
$db->query("DELETE FROM ".$P."mmimail_account WHERE rowid = ".(int) $accountId);
