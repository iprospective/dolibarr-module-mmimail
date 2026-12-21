<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/test/cases/flags.test.php
 * \ingroup mmimail
 * \brief   État lu / non lu et suivi visibles dans les listes (RM4307).
 *
 * Les lignes se ressemblaient toutes : la liste ne recevait ni l'état lu ni le
 * drapeau « suivi ». On affiche l'état de la base ; la collecte le tient à jour
 * depuis l'IMAP.
 *
 * Ce qui est protégé :
 *   1. un message est non lu si l'un de ses emplacements lisibles l'est, suivi si l'un l'est ;
 *   2. une liste bornée à un dossier ne regarde que ce dossier ;
 *   3. l'étoile n'est cliquable que sur une boîte en écriture ;
 *   4. le rendu met la ligne non lue en gras et porte l'étoile ;
 *   5. le webmail et la liste générale s'en servent.
 */

global $db, $user;

$root = dirname(dirname(dirname(__FILE__)));
require_once $root.'/lib/mmimail_display.lib.php';
require_once $root.'/class/mmimailmessage.class.php';
require_once $root.'/class/mmimailaccount.class.php';
require_once $root.'/class/mmimailacl.class.php';
require_once $root.'/class/mmiexchanges.class.php';

$P = MAIN_DB_PREFIX;
$tag = 'TESTfl'.dol_print_date(dol_now(), '%Y%m%d%H%M%S').mt_rand(100, 999);

MmimailTestRun::group('Drapeaux : l\'état d\'une page');

$comptes = array();
foreach (array('ro' => 0, 'rw' => 1) as $k => $ecriture) {
	$a = new MmimailAccount($db);
	$a->label = $tag.'-'.$k;
	$a->email = 'boite-'.$k.'@'.$tag.'.example';
	$a->imap_host = 'imap.example.com';
	$a->imap_login = $a->email;
	$comptes[$k] = (int) $a->create($user);
	$db->query("UPDATE ".$P."mmimail_account SET allow_write = ".$ecriture." WHERE rowid = ".$comptes[$k]);
}
MmimailAcl::resetCache();

$msgTool = new MmimailMessage($db);
$uid = 9400;
$mk = function ($cle, array $emplacements) use ($msgTool, $tag, &$uid) {
	$h = array('message_id' => 'fl-'.$cle.'-'.mt_rand().'@example.com', 'date' => dol_now(), 'subject' => $tag.' '.$cle,
		'from' => 'x@'.$tag.'.example', 'from_name' => '', 'to' => array(), 'cc' => array(), 'bcc' => array(),
		'in_reply_to' => '', 'references' => array(), 'thread_key' => 'fl-'.$cle, 'is_bulk' => false);
	$id = 0;
	foreach ($emplacements as $e) {
		$uid++;
		$id = (int) $msgTool->store(array('headers' => $h, 'body' => array('text' => 'corps', 'truncated' => false),
			'attachments' => array(), 'direction' => 'in', 'size' => 10),
			array('fk_account' => $e[0], 'folder' => $e[1], 'uidvalidity' => 1, 'uid' => $uid, 'flags' => $e[2]));
	}
	return $id;
};
$ids = array(
	'lu'          => $mk('lu', array(array($comptes['ro'], 'INBOX', array('\\Seen')))),
	'nonlu'       => $mk('nonlu', array(array($comptes['ro'], 'INBOX', array()))),
	'suivi'       => $mk('suivi', array(array($comptes['rw'], 'INBOX', array('\\Seen', '\\Flagged')))),
	// Lu dans INBOX, pas encore dans Archives : non lu dans l'ensemble, lu dans INBOX.
	'mixte'       => $mk('mixte', array(array($comptes['rw'], 'INBOX', array('\\Seen')), array($comptes['rw'], 'Archives', array()))),
);
MmimailTestRun::ok(min($ids) > 0, 'quatre messages de test');

$etat = mmimailFlagsOf($db, $user, array_values($ids));
MmimailTestRun::same(array(true, false), array($etat[$ids['lu']]['seen'], $etat[$ids['lu']]['flagged']), 'lu, non suivi');
MmimailTestRun::same(false, $etat[$ids['nonlu']]['seen'], 'non lu');
MmimailTestRun::same(true, $etat[$ids['suivi']]['flagged'], 'suivi');
MmimailTestRun::same(false, $etat[$ids['mixte']]['seen'], 'un seul emplacement non lu suffit : non lu');
$dansInbox = mmimailFlagsOf($db, $user, array($ids['mixte']), array('fk_account' => $comptes['rw'], 'folder' => 'INBOX'));
MmimailTestRun::same(true, $dansInbox[$ids['mixte']]['seen'], 'borné au dossier INBOX : lu, comme il l\'est là');
MmimailTestRun::same(0, $etat[$ids['lu']]['location'], 'boîte en lecture seule : aucune action possible');
MmimailTestRun::ok($etat[$ids['suivi']]['location'] > 0, 'boîte en écriture : un emplacement sur lequel agir');
MmimailTestRun::same(array(), mmimailFlagsOf($db, $user, array()), 'page vide : rien, sans requête');

MmimailTestRun::group('Drapeaux : le rendu');

$html = MmiExchanges::render(array(
	array('date' => dol_now(), 'direction' => 'in', 'subject' => 'A', 'unread' => true, 'flag' => mmimailFlagStar(true, '?x=1')),
	array('date' => dol_now(), 'direction' => 'in', 'subject' => 'B', 'unread' => false, 'flag' => mmimailFlagStar(false)),
), array('columns' => array('flag', 'subject')));
MmimailTestRun::same(1, substr_count($html, 'mmimail-unread" style="font-weight:bold'), 'seule la ligne non lue est en gras');
MmimailTestRun::ok(strpos($html, '★') !== false && strpos($html, 'href="?x=1"') !== false, 'l\'étoile pleine, cliquable quand une action est possible');
MmimailTestRun::ok(strpos(mmimailFlagStar(false), '<a ') === false, 'sans action : une étoile inerte');
$sans = MmiExchanges::render(array(array('date' => dol_now(), 'direction' => 'in', 'subject' => 'C')), array('columns' => array('date', 'subject')));
MmimailTestRun::ok(strpos($sans, 'font-weight:bold') === false, 'une ligne sans état reste comme avant');

MmimailTestRun::group('Drapeaux : les pages');

$webmail = file_get_contents($root.'/mmimail_webmail.php');
MmimailTestRun::ok(strpos($webmail, 'mmimailFlagsOf($db, $user,') !== false && strpos($webmail, "'columns' => array('flag', 'date'") !== false,
	'le webmail charge l\'état de la page et affiche la colonne');
MmimailTestRun::ok(strpos($webmail, "'flag' => 'flagged',") !== false && strpos($webmail, "\$etat['location'] > 0") !== false,
	'l\'étoile du webmail passe par l\'action existante, sur une boîte en écriture seulement');
$liste = file_get_contents($root.'/mmimail_list.php');
MmimailTestRun::ok(strpos($liste, 'mmimailFlagsOf($db, $user,') !== false && in_array('flag', MmiExchanges::COLUMNS_LIST, true),
	'la liste générale aussi');

// ── Nettoyage ───────────────────────────────────────────────────────────────

$in = implode(',', array_map('intval', $ids));
foreach (array('mmimail_message_link', 'mmimail_location', 'mmimail_recipient', 'mmimail_attachment', 'mmimail_body') as $t) {
	$db->query("DELETE FROM ".$P.$t." WHERE fk_message IN (".$in.")");
}
$db->query("DELETE FROM ".$P."mmimail_message WHERE rowid IN (".$in.")");
$db->query("DELETE FROM ".$P."mmimail_address WHERE email LIKE '%".$db->escape($tag)."%'");
$db->query("DELETE FROM ".$P."mmimail_account WHERE rowid IN (".implode(',', $comptes).")");
MmimailAcl::resetCache();
