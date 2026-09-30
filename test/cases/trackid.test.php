<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/test/cases/trackid.test.php
 * \ingroup mmimail
 * \brief   Trackid Dolibarr et empreinte de dédoublonnage (RM3346).
 */

global $db, $user;

$root = dirname(dirname(dirname(__FILE__)));
require_once $root.'/class/mmimailtrackid.class.php';
require_once $root.'/class/mmimailmessage.class.php';

MmimailTestRun::group('Trackid Dolibarr');

$parsed = MmimailTrackid::parse('pro44283');
MmimailTestRun::same('propal', $parsed['element_type'], 'pro désigne un devis');
MmimailTestRun::same(44283, $parsed['fk_element'], 'et son identifiant est lu');
MmimailTestRun::same('commande', MmimailTrackid::parse('ord512')['element_type'], 'ord désigne une commande');
MmimailTestRun::same('facture', MmimailTrackid::parse('inv77')['element_type'], 'inv désigne une facture');
MmimailTestRun::same('order_supplier', MmimailTrackid::parse('sord9')['element_type'], 'sord désigne une commande fournisseur — et non « sor » suivi de d9');
MmimailTestRun::same('invoice_supplier', MmimailTrackid::parse('sinv9')['element_type'], 'sinv désigne une facture fournisseur');
MmimailTestRun::same(null, MmimailTrackid::parse('zzz123'), 'un préfixe inconnu ne désigne rien');
MmimailTestRun::same(null, MmimailTrackid::parse('pro'), 'un trackid sans identifiant est refusé');
MmimailTestRun::same(null, MmimailTrackid::parse(''), 'un trackid vide est refusé');

MmimailTestRun::group('Trackid lu dans le Message-ID');

// Formats réellement observés dans la base de production.
MmimailTestRun::same('pro44283', MmimailTrackid::fromMessageId('1768322878.phpmail-dolibarr-pro44283@d4e5d45789aba62202dd3c56eb32941406788148'), 'format phpmail');
MmimailTestRun::same('pro49337', MmimailTrackid::fromMessageId('1767627575.SMTPs-dolibarr-pro49337@3ea09f9cd0b1dc785'), 'format SMTPs');
MmimailTestRun::same('inv12', MmimailTrackid::fromMessageId('<1767627575.swiftmailer-dolibarr-inv12@hote>'), 'format swiftmailer, chevrons compris');
MmimailTestRun::same('', MmimailTrackid::fromMessageId('9ffaf4493a0e7f432993eebabdfa0ef8@exemple-interne.fr'), 'un message d\'un client de messagerie n\'a pas de trackid');
MmimailTestRun::same('', MmimailTrackid::fromMessageId(''), 'un identifiant vide ne produit rien');

$target = MmimailTrackid::objectFromMessageId('1768322878.phpmail-dolibarr-pro44283@hote');
MmimailTestRun::same('propal', $target['element_type'], 'le document est retrouvé depuis le seul Message-ID');
MmimailTestRun::same(44283, $target['fk_element'], 'avec le bon identifiant');
MmimailTestRun::same(null, MmimailTrackid::objectFromMessageId('quelconque@ailleurs.fr'), 'et rien quand il n\'y a rien à trouver');

MmimailTestRun::group('Empreinte de dédoublonnage');

$to = array(array('email' => 'client@example.com', 'name' => 'Client'));
$k1 = MmimailMessage::dedupKey('bruno@exemple-interne.fr', $to, 'Votre devis PR2408-025911', 1770000000);
$k2 = MmimailMessage::dedupKey('Bruno@Exemple-Interne.FR', $to, '  votre devis pr2408-025911 ', 1770000000);
MmimailTestRun::same($k1, $k2, 'la casse et les espaces ne changent pas l\'empreinte');

$k3 = MmimailMessage::dedupKey('bruno@exemple-interne.fr', $to, 'Re: Votre devis PR2408-025911', 1770000000);
MmimailTestRun::same($k1, $k3, 'un préfixe « Re: » non plus — c\'est le même échange');

$k4 = MmimailMessage::dedupKey('bruno@exemple-interne.fr', array(array('email' => 'client@example.com'), array('email' => 'autre@example.com')), 'Votre devis PR2408-025911', 1770000000);
MmimailTestRun::ok($k1 !== $k4, 'un destinataire de plus donne une autre empreinte');

$k5 = MmimailMessage::dedupKey('autre@exemple-interne.fr', $to, 'Votre devis PR2408-025911', 1770000000);
MmimailTestRun::ok($k1 !== $k5, 'un autre expéditeur donne une autre empreinte');

$k6 = MmimailMessage::dedupKey('bruno@exemple-interne.fr', array('client@example.com', 'second@example.com'), 'Sujet', 1770000000);
$k7 = MmimailMessage::dedupKey('bruno@exemple-interne.fr', array('second@example.com', 'client@example.com'), 'Sujet', 1770000000);
MmimailTestRun::same($k6, $k7, 'l\'ordre des destinataires n\'a pas d\'importance');

MmimailTestRun::group('Deux exemplaires du même message');

$account = new MmimailAccount($db);
$account->label = 'DEDUP-'.dol_print_date(dol_now(), '%Y%m%d%H%M%S');
$account->email = 'dedup@example.com';
$account->imap_host = 'imap.example.com';
$account->imap_login = 'dedup@example.com';
$accountId = $account->create($user);

$msgTool = new MmimailMessage($db);
$date = dol_now();
$base = array('date' => $date, 'subject' => 'Votre devis PR2408-025911', 'from' => 'dedup@example.com',
	'from_name' => 'Bruno', 'to' => array(array('email' => 'client-dedup@example.com', 'name' => '')),
	'cc' => array(), 'bcc' => array(), 'in_reply_to' => '', 'references' => array(), 'is_bulk' => false);

// Exemplaire déposé par l'ERP : Message-ID de Dolibarr, avec trackid.
$h1 = $base + array('message_id' => '1770000000.phpmail-dolibarr-pro44283@hote', 'thread_key' => 'th-dedup');
$d1 = array('headers' => $h1, 'body' => array('text' => 'corps', 'truncated' => false),
	'attachments' => array(), 'direction' => 'out', 'size' => 100);
$id1 = $msgTool->store($d1, array('fk_account' => $accountId, 'folder' => 'Sent/2026', 'uidvalidity' => 1, 'uid' => 1, 'flags' => array()));

// Exemplaire gardé par le client de messagerie : autre identifiant, même contenu.
$h2 = $base + array('message_id' => 'AABBCCDD-1234@exemple-interne.fr', 'thread_key' => 'th-autre');
$d2 = array('headers' => $h2, 'body' => array('text' => 'corps', 'truncated' => false),
	'attachments' => array(), 'direction' => 'out', 'size' => 100);
$id2 = $msgTool->store($d2, array('fk_account' => $accountId, 'folder' => 'Sent', 'uidvalidity' => 1, 'uid' => 2, 'flags' => array()));

MmimailTestRun::ok($id1 > 0, 'le premier exemplaire est enregistré');
MmimailTestRun::same($id1, $id2, 'le second exemplaire NE CRÉE PAS de doublon : il rejoint le même message');

$resql = $db->query("SELECT COUNT(*) as nb FROM ".MAIN_DB_PREFIX."mmimail_location WHERE fk_message = ".(int) $id1);
MmimailTestRun::same(2, (int) $db->fetch_object($resql)->nb, 'mais il ajoute son emplacement');

$resql = $db->query("SELECT trackid FROM ".MAIN_DB_PREFIX."mmimail_message WHERE rowid = ".(int) $id1);
MmimailTestRun::same('pro44283', $db->fetch_object($resql)->trackid, 'le trackid est conservé à l\'enregistrement');

// Un message vraiment différent doit rester distinct.
$h3 = array_merge($base, array('message_id' => 'EEFF-9999@exemple-interne.fr', 'subject' => 'Tout autre sujet', 'thread_key' => 'th3'));
$d3 = array('headers' => $h3, 'body' => array('text' => 'corps', 'truncated' => false),
	'attachments' => array(), 'direction' => 'out', 'size' => 100);
$id3 = $msgTool->store($d3, array('fk_account' => $accountId, 'folder' => 'Sent', 'uidvalidity' => 1, 'uid' => 3, 'flags' => array()));
MmimailTestRun::ok($id3 !== $id1, 'un message au sujet différent reste un message distinct');

// Même empreinte mais bien plus tard : deux envois distincts, pas un doublon.
$h4 = array_merge($base, array('message_id' => 'GGHH-1111@exemple-interne.fr', 'thread_key' => 'th4', 'date' => $date + 4000));
$d4 = array('headers' => $h4, 'body' => array('text' => 'corps', 'truncated' => false),
	'attachments' => array(), 'direction' => 'out', 'size' => 100);
$id4 = $msgTool->store($d4, array('fk_account' => $accountId, 'folder' => 'Sent', 'uidvalidity' => 1, 'uid' => 4, 'flags' => array()));
MmimailTestRun::ok($id4 !== $id1, 'le même contenu envoyé plus d\'une heure après est un autre envoi');

// Ménage
$ids = implode(',', array_map('intval', array_unique(array($id1, $id3, $id4))));
$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_location WHERE fk_message IN ($ids)");
$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_recipient WHERE fk_message IN ($ids)");
$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_body WHERE fk_message IN ($ids)");
$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_message_link WHERE fk_message IN ($ids)");
$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_message WHERE rowid IN ($ids)");
$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_address WHERE email IN ('dedup@example.com','client-dedup@example.com')");
$account->fetch($accountId);
$account->delete($user);
MmimailAddress::resetCache();
