<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/test/cases/objects.test.php
 * \ingroup mmimail
 * \brief   Rattachement des emails aux documents : références citées et
 *          envois Dolibarr (RM3329).
 */

global $db, $user;

$root = dirname(dirname(dirname(__FILE__)));
require_once $root.'/class/mmimailmatcher.class.php';
require_once $root.'/class/mmimailmessage.class.php';
require_once DOL_DOCUMENT_ROOT.'/comm/propal/class/propal.class.php';

$suffix = dol_print_date(dol_now(), '%Y%m%d%H%M%S');

MmimailTestRun::group('Rattachement aux documents');

$matcher = new MmimailMatcher($db);
MmimailTestRun::ok(isset(MmimailMatcher::objectTypeMap()['propal']), 'les devis sont rattachables');
MmimailTestRun::ok(isset(MmimailMatcher::objectTypeMap()['invoice']), 'les factures de l\'agenda sont reconnues');
MmimailTestRun::ok(!isset(MmimailMatcher::objectTypeMap()['inconnu']), 'un type inconnu n\'est pas rattaché');

// Un devis réel de la base sert de cible : on ne peut pas inventer une
// référence, puisque c'est justement la base qui la résout.
$resql = $db->query("SELECT rowid, ref FROM ".MAIN_DB_PREFIX."propal WHERE ref NOT LIKE '(PROV%' ORDER BY rowid DESC".$db->plimit(1, 0));
$propal = ($resql ? $db->fetch_object($resql) : null);

if ($propal) {
	$account = new MmimailAccount($db);
	$account->label = 'OBJ-'.$suffix;
	$account->email = 'obj@example.com';
	$account->imap_host = 'imap.example.com';
	$account->imap_login = 'obj@example.com';
	$accountId = $account->create($user);

	$msgTool = new MmimailMessage($db);
	$mk = function ($subject, $uid) use ($msgTool, $accountId, $suffix) {
		$headers = array('message_id' => 'obj-'.$uid.'-'.$suffix.'@example.com', 'date' => dol_now(),
			'subject' => $subject, 'from' => 'client-obj@example.com', 'from_name' => '',
			'to' => array(), 'cc' => array(), 'bcc' => array(), 'in_reply_to' => '',
			'references' => array(), 'thread_key' => 'obj', 'is_bulk' => false);
		$data = array('headers' => $headers, 'body' => array('text' => '', 'truncated' => false),
			'attachments' => array(), 'direction' => 'in', 'size' => 10);

		return $msgTool->store($data, array('fk_account' => $accountId, 'folder' => 'INBOX',
			'uidvalidity' => 1, 'uid' => $uid, 'flags' => array()));
	};

	$withRef = $mk('Re: Votre devis '.$propal->ref.' - relance', 901);
	$withProv = $mk('Devis (PROV999999) en préparation', 902);
	$withUnknown = $mk('Re: Devis PR9999-999999 inexistant', 903);
	$without = $mk('Bonjour, une question', 904);

	$posed = $matcher->matchByReference(0);
	MmimailTestRun::ok($posed >= 1, 'au moins un rattachement posé depuis une référence citée');

	$countLinks = function ($fk_message) use ($db) {
		$sql = "SELECT COUNT(*) as nb FROM ".MAIN_DB_PREFIX."mmimail_message_link WHERE fk_message = ".(int) $fk_message;
		$resql = $db->query($sql);

		return $resql ? (int) $db->fetch_object($resql)->nb : -1;
	};

	MmimailTestRun::same(1, $countLinks($withRef), 'le message citant une référence connue est rattaché au devis');
	MmimailTestRun::same(0, $countLinks($withProv), 'une référence provisoire (PROV) ne rattache rien');
	MmimailTestRun::same(0, $countLinks($withUnknown), 'une référence inexistante en base ne rattache rien');
	MmimailTestRun::same(0, $countLinks($without), 'un message sans référence n\'est pas rattaché');

	$sql = "SELECT element_type, fk_element, matched_by FROM ".MAIN_DB_PREFIX."mmimail_message_link WHERE fk_message = ".(int) $withRef;
	$resql = $db->query($sql);
	$link = $db->fetch_object($resql);
	MmimailTestRun::same('propal', $link->element_type, 'le bon type de document est retenu');
	MmimailTestRun::same((int) $propal->rowid, (int) $link->fk_element, 'et le bon document');
	MmimailTestRun::same('ref', $link->matched_by, 'l\'origine du rattachement est tracée');

	$again = $matcher->matchByReference(0);
	MmimailTestRun::same(1, $countLinks($withRef), 'rejouer ne duplique pas les rattachements');

	// Ménage
	$ids = implode(',', array_map('intval', array($withRef, $withProv, $withUnknown, $without)));
	$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_message_link WHERE fk_message IN ($ids)");
	$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_location WHERE fk_message IN ($ids)");
	$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_body WHERE fk_message IN ($ids)");
	$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_message WHERE rowid IN ($ids)");
	$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_address WHERE email = 'client-obj@example.com'");
	$account->fetch($accountId);
	$account->delete($user);
	MmimailAddress::resetCache();
} else {
	MmimailTestRun::ok(false, 'aucun devis validé en base : test du rattachement par référence impossible');
}
