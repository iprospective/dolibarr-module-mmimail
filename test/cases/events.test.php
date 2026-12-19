<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/test/cases/events.test.php
 * \ingroup mmimail
 * \brief   Les rendez-vous déjà créés depuis un email se voient (RM4259).
 *
 * Un événement créé depuis un message le POINTE (RM3336), mais rien ne relisait
 * ce lien : la vue proposait toujours d'en créer un, sans dire qu'il existait.
 *
 * Ce qui est protégé :
 *   1. eventsOf() retrouve l'événement créé depuis le message, et lui seul ;
 *   2. countEventsFor() marque, en une requête, les messages d'une page qui en ont un ;
 *   3. un message sans événement n'est pas marqué ;
 *   4. la vue montre les événements AVANT le formulaire de création ; le webmail les
 *      montre dans la lecture et marque la liste d'un 📅.
 */

global $db, $user;

$root = dirname(dirname(dirname(__FILE__)));
require_once $root.'/lib/mmimail_display.lib.php';
require_once $root.'/class/mmimailmessage.class.php';
require_once $root.'/class/mmimailaccount.class.php';
require_once $root.'/class/mmimailcalendar.class.php';
require_once $root.'/class/mmimailacl.class.php';
require_once DOL_DOCUMENT_ROOT.'/comm/action/class/actioncomm.class.php';

$P = MAIN_DB_PREFIX;
$tag = 'TESTev'.dol_print_date(dol_now(), '%Y%m%d%H%M%S').mt_rand(100, 999);

MmimailTestRun::group('Rendez-vous depuis un email : relecture');

$account = new MmimailAccount($db);
$account->label = $tag;
$account->email = 'boite@'.$tag.'.example';
$account->imap_host = 'imap.example.com';
$account->imap_login = $account->email;
$accountId = $account->create($user);
MmimailAcl::resetCache();

$msgTool = new MmimailMessage($db);
$ids = array();
foreach (array(9501, 9502) as $uid) {
	$headers = array('message_id' => 'ev-'.$uid.'-'.mt_rand().'@example.com', 'date' => dol_now() - $uid, 'subject' => $tag.' rdv '.$uid,
		'from' => 'client@'.$tag.'.example', 'from_name' => '', 'to' => array(array('email' => $account->email, 'name' => '')),
		'cc' => array(), 'bcc' => array(), 'in_reply_to' => '', 'references' => array(), 'thread_key' => 'ev-'.$uid, 'is_bulk' => false);
	$ids[$uid] = (int) $msgTool->store(array('headers' => $headers, 'body' => array('text' => 'corps', 'truncated' => false),
		'attachments' => array(), 'direction' => 'in', 'size' => 100),
		array('fk_account' => $accountId, 'folder' => 'INBOX', 'uidvalidity' => 1, 'uid' => $uid, 'flags' => array()));
}
MmimailTestRun::ok(min($ids) > 0, 'deux messages de test');

$cal = new MmimailCalendar($db);
MmimailTestRun::same(array(), $cal->eventsOf($ids[9501]), 'avant : aucun événement');
$quand = dol_now() + 86400;
$evId = $cal->createEvent($user, $ids[9501], $quand, 30);
MmimailTestRun::ok($evId > 0, 'un rendez-vous créé depuis le premier message'.($evId > 0 ? '' : ' : '.$cal->error));

$evs = $cal->eventsOf($ids[9501]);
MmimailTestRun::same(1, count($evs), 'le message montre UN événement');
MmimailTestRun::same($evId, $evs ? (int) $evs[0]->id : 0, 'c\'est bien celui créé');
MmimailTestRun::same(array(), $cal->eventsOf($ids[9502]), 'l\'autre message n\'en a pas');
MmimailTestRun::same(array($ids[9501] => 1), $cal->countEventsFor(array($ids[9501], $ids[9502], 0)),
	'la liste marque le seul message concerné');
MmimailTestRun::same(array(), $cal->countEventsFor(array()), 'aucun message : aucune requête, aucun repère');
$html = mmimailEventsHtml($db, $evs);
MmimailTestRun::ok(strpos($html, '/comm/action/card.php?id='.$evId) !== false, 'l\'affichage mène à l\'événement');
MmimailTestRun::same('', mmimailEventsHtml($db, array()), 'rien à afficher sans événement');

MmimailTestRun::group('Rendez-vous depuis un email : les pages');

$view = file_get_contents($root.'/mmimail_view.php');
$i = strpos($view, '$rm3336Cal->eventsOf(');
$j = strpos($view, "name=\"action\" value=\"createevent\"");
MmimailTestRun::ok($i !== false && $j !== false && $i < $j, 'vue complète : les événements existants passent AVANT le formulaire de création');
$wm = file_get_contents($root.'/mmimail_webmail.php');
MmimailTestRun::ok(strpos($wm, '$calendrier->eventsOf((int) $openId)') !== false, 'webmail : la lecture montre les événements');
MmimailTestRun::ok(strpos($wm, '$calendrier->countEventsFor(') !== false && strpos($wm, '📅') !== false, 'webmail : la liste porte un repère, en une requête');

// ── Nettoyage ───────────────────────────────────────────────────────────────

if ($evId > 0) {
	$ev = new ActionComm($db);
	if ($ev->fetch($evId) > 0) {
		$ev->delete();
	}
}
$in = implode(',', array_map('intval', $ids));
foreach (array('mmimail_message_link', 'mmimail_location', 'mmimail_recipient', 'mmimail_attachment', 'mmimail_body') as $t) {
	$db->query("DELETE FROM ".$P.$t." WHERE fk_message IN (".$in.")");
}
$db->query("DELETE FROM ".$P."mmimail_message WHERE rowid IN (".$in.")");
$db->query("DELETE FROM ".$P."mmimail_address WHERE email LIKE '%".$db->escape($tag)."%'");
$db->query("DELETE FROM ".$P."mmimail_account WHERE rowid = ".(int) $accountId);
