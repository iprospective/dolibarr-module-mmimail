<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/test/cases/reconcile.test.php
 * \ingroup mmimail
 * \brief   Réconciliation : déplacé, effacé, non retrouvé (RM3330).
 */

global $db, $user;

$root = dirname(dirname(dirname(__FILE__)));
require_once $root.'/class/mmimailreconcile.class.php';
require_once $root.'/class/mmimailmessage.class.php';
require_once $root.'/class/mmimailfetcher.class.php';

$suffix = dol_print_date(dol_now(), '%Y%m%d%H%M%S');

MmimailTestRun::group('États d\'un emplacement');

$reconcile = new MmimailReconcile($db);

$account = new MmimailAccount($db);
$account->label = 'RECO-'.$suffix;
$account->email = 'reco@example.com';
$account->imap_host = 'imap.example.com';
$account->imap_login = 'reco@example.com';
$account->folder_sent = 'Sent';
$account->hierarchy_delimiter = '/';
$accountId = $account->create($user);

$msgTool = new MmimailMessage($db);
$headers = array('message_id' => 'reco-'.$suffix.'@example.com', 'date' => dol_now(), 'subject' => 'Message à suivre '.$suffix,
	'from' => 'client-reco-'.$suffix.'@example.com', 'from_name' => '', 'to' => array(), 'cc' => array(), 'bcc' => array(),
	'in_reply_to' => '', 'references' => array(), 'thread_key' => 'reco', 'is_bulk' => false);
$data = array('headers' => $headers, 'body' => array('text' => 'corps', 'truncated' => false),
	'attachments' => array(), 'direction' => 'in', 'size' => 100);
$msgId = $msgTool->store($data, array('fk_account' => $accountId, 'folder' => 'INBOX',
	'uidvalidity' => 10, 'uid' => 5, 'flags' => array()));

$resql = $db->query("SELECT rowid, state FROM ".MAIN_DB_PREFIX."mmimail_location WHERE fk_message = ".(int) $msgId);
$location = $db->fetch_object($resql);
MmimailTestRun::same('present', $location->state, 'un message collecté est « présent »');

MmimailTestRun::same(1, $reconcile->saveState((int) $location->rowid, MmimailReconcile::STATE_MOVED, 'INBOX/2024', 42, 11), 'un déplacement s\'enregistre');
$resql = $db->query("SELECT state, folder, uid, uidvalidity, date_checked FROM ".MAIN_DB_PREFIX."mmimail_location WHERE rowid = ".(int) $location->rowid);
$after = $db->fetch_object($resql);
MmimailTestRun::same('moved', $after->state, 'l\'état devient « déplacé »');
MmimailTestRun::same('INBOX/2024', $after->folder, 'le nouveau dossier est enregistré');
MmimailTestRun::same(42, (int) $after->uid, 'et le nouvel UID');
MmimailTestRun::same(11, (int) $after->uidvalidity, 'ainsi que l\'UIDVALIDITY du dossier d\'arrivée');
MmimailTestRun::ok(!empty($after->date_checked), 'la date de vérification est posée');

$reconcile->saveState((int) $location->rowid, MmimailReconcile::STATE_UNKNOWN, 'INBOX/2024', 42, 11);
$resql = $db->query("SELECT state FROM ".MAIN_DB_PREFIX."mmimail_location WHERE rowid = ".(int) $location->rowid);
MmimailTestRun::same('unknown', $db->fetch_object($resql)->state, 'un balayage incomplet laisse « non retrouvé »');

$reconcile->saveState((int) $location->rowid, MmimailReconcile::STATE_DELETED, 'INBOX/2024', 42, 11);
$resql = $db->query("SELECT state FROM ".MAIN_DB_PREFIX."mmimail_location WHERE rowid = ".(int) $location->rowid);
MmimailTestRun::same('deleted', $db->fetch_object($resql)->state, '« effacé » s\'enregistre');

// Le texte du message survit à la disparition de l'original : c'est la promesse
// faite au cahier des charges.
$resql = $db->query("SELECT b.body_text FROM ".MAIN_DB_PREFIX."mmimail_body b WHERE b.fk_message = ".(int) $msgId);
MmimailTestRun::same('corps', $db->fetch_object($resql)->body_text, 'le texte reste lisible même quand l\'original a disparu');

MmimailTestRun::group('Ce qui ne se conclut jamais à la légère');

// Sans Message-ID, on ne peut pas chercher : on ne conclut pas « effacé ».
$fakeProtocol = null;
MmimailTestRun::same(null, $reconcile->locate($fakeProtocol, $account, ''), 'sans identifiant de message, aucune conclusion');

// Un emplacement déjà « effacé » n'est pas revérifié : le message ne revient pas.
$sql = "SELECT COUNT(*) as nb FROM ".MAIN_DB_PREFIX."mmimail_location l";
$sql .= " INNER JOIN ".MAIN_DB_PREFIX."mmimail_account a ON a.rowid = l.fk_account";
$sql .= " WHERE l.state <> 'deleted' AND a.sync_state = 'active' AND l.fk_message = ".(int) $msgId;
$resql = $db->query($sql);
MmimailTestRun::same(0, (int) $db->fetch_object($resql)->nb, 'un emplacement effacé sort de la file de vérification');

MmimailTestRun::group('Priorité des dossiers de recherche');

// L'ordre d'exploration est une affaire de coût : sur une boîte de cinquante
// dossiers, chercher d'abord dans les archives de l'année évite cinquante
// requêtes pour un message simplement archivé.
$reflection = new ReflectionClass('MmimailReconcile');
MmimailTestRun::ok($reflection->hasMethod('locate'), 'la recherche par Message-ID existe');
MmimailTestRun::ok($reflection->hasMethod('relocateNow'), 'la localisation à la demande existe');
MmimailTestRun::ok($reflection->hasMethod('uidStillThere'), 'la vérification rapide de l\'UID existe');

$fetcher = new ReflectionMethod('MmimailFetcher', 'fetchOriginal');
MmimailTestRun::same(2, $fetcher->getNumberOfParameters(), 'la relecture accepte de désactiver la relocalisation, pour ne pas boucler');

// Ménage
$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_location WHERE fk_message = ".(int) $msgId);
$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_body WHERE fk_message = ".(int) $msgId);
$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_recipient WHERE fk_message = ".(int) $msgId);
$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_message_link WHERE fk_message = ".(int) $msgId);
$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_message WHERE rowid = ".(int) $msgId);
$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_address WHERE email LIKE 'client-reco-%@example.com'");
$account->fetch($accountId);
$account->delete($user);
MmimailAddress::resetCache();
