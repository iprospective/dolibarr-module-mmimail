<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/test/cases/acl.test.php
 * \ingroup mmimail
 * \brief   Droits de lecture des boîtes : propriétaire, utilisateurs, groupes,
 *          droit global (RM3331).
 */

global $db, $user;

$root = dirname(dirname(dirname(__FILE__)));
require_once $root.'/class/mmimailacl.class.php';
require_once $root.'/class/mmimailmessage.class.php';
require_once DOL_DOCUMENT_ROOT.'/user/class/usergroup.class.php';

$suffix = dol_print_date(dol_now(), '%Y%m%d%H%M%S');

MmimailTestRun::group('Droits de lecture');

// Deux utilisateurs, un groupe, deux boîtes.
$u1 = new User($db);
$u1->lastname = 'TESTACL1';
$u1->login = 'testacl1-'.$suffix;
$u1Id = $u1->create($user);
$u2 = new User($db);
$u2->lastname = 'TESTACL2';
$u2->login = 'testacl2-'.$suffix;
$u2Id = $u2->create($user);
$group = new UserGroup($db);
$group->name = 'TESTACLGRP-'.$suffix;
$groupId = $group->create($user);
MmimailTestRun::ok($u1Id > 0 && $u2Id > 0 && $groupId > 0, 'utilisateurs et groupe de test créés');

$a1 = new MmimailAccount($db);
$a1->label = 'ACL-boite1-'.$suffix;
$a1->email = 'boite1@example.com';
$a1->imap_host = 'imap.example.com';
$a1->imap_login = 'boite1@example.com';
$a1->fk_user_owner = $u1Id;
$a1Id = $a1->create($user);

$a2 = new MmimailAccount($db);
$a2->label = 'ACL-boite2-'.$suffix;
$a2->email = 'boite2@example.com';
$a2->imap_host = 'imap.example.com';
$a2->imap_login = 'boite2@example.com';
$a2Id = $a2->create($user);
MmimailTestRun::ok($a1Id > 0 && $a2Id > 0, 'deux boîtes créées');

$acl = new MmimailAcl($db);
MmimailAcl::resetCache();

$u1->getrights();
$u2->getrights();

MmimailTestRun::ok(in_array($a1Id, $acl->allowedAccounts($u1), true), 'le propriétaire voit sa boîte');
MmimailTestRun::ok(!in_array($a2Id, $acl->allowedAccounts($u1), true), 'il ne voit pas la boîte des autres');
MmimailTestRun::same(0, count($acl->allowedAccounts($u2)), 'un utilisateur sans droit ne voit aucune boîte');

MmimailAcl::resetCache();
$acl->grant($a1Id, 'user', $u2Id, $user);
MmimailTestRun::ok(in_array($a1Id, $acl->allowedAccounts($u2), true), 'un droit nominatif ouvre la boîte');

MmimailAcl::resetCache();
$grants = $acl->listGrants($a1Id);
MmimailTestRun::same(1, count($grants), 'le droit est listé');
$acl->revoke($grants[0]['rowid']);
MmimailAcl::resetCache();
MmimailTestRun::ok(!in_array($a1Id, $acl->allowedAccounts($u2), true), 'le droit retiré ferme la boîte');

// Par groupe
$db->query("INSERT INTO ".MAIN_DB_PREFIX."usergroup_user (fk_user, fk_usergroup, entity) VALUES (".(int) $u2Id.", ".(int) $groupId.", 1)");
$acl->grant($a2Id, 'group', $groupId, $user);
MmimailAcl::resetCache();
MmimailTestRun::ok(in_array($a2Id, $acl->allowedAccounts($u2), true), 'l\'appartenance à un groupe ouvre la boîte');

$db->query("DELETE FROM ".MAIN_DB_PREFIX."usergroup_user WHERE fk_user = ".(int) $u2Id." AND fk_usergroup = ".(int) $groupId);
MmimailAcl::resetCache();
MmimailTestRun::ok(!in_array($a2Id, $acl->allowedAccounts($u2), true), 'sortir du groupe referme la boîte');

MmimailTestRun::group('Filtre SQL et accès aux messages');

MmimailAcl::resetCache();
$filter = $acl->sqlFilter($u2, 'l');
MmimailTestRun::same(' AND 1 = 0', $filter, 'sans aucune boîte autorisée, la requête ne renvoie rien (et non tout)');

MmimailAcl::resetCache();
$filter = $acl->sqlFilter($u1, 'l');
MmimailTestRun::ok(strpos($filter, 'l.fk_account IN ('.$a1Id) !== false, 'le filtre porte sur les boîtes autorisées');

// Un message présent dans les deux boîtes
$msgTool = new MmimailMessage($db);
$headers = array('message_id' => 'acl-'.$suffix.'@example.com', 'date' => dol_now(), 'subject' => 'Message partagé',
	'from' => 'client@example.com', 'from_name' => '', 'to' => array(), 'cc' => array(), 'bcc' => array(),
	'in_reply_to' => '', 'references' => array(), 'thread_key' => 'acl', 'is_bulk' => false);
$data = array('headers' => $headers, 'body' => array('text' => 'corps', 'truncated' => false),
	'attachments' => array(), 'direction' => 'in', 'size' => 10);
$msgId = $msgTool->store($data, array('fk_account' => $a1Id, 'folder' => 'INBOX', 'uidvalidity' => 1, 'uid' => 1, 'flags' => array()));
$msgTool->store($data, array('fk_account' => $a2Id, 'folder' => 'INBOX', 'uidvalidity' => 1, 'uid' => 2, 'flags' => array()));

MmimailAcl::resetCache();
MmimailTestRun::ok($acl->canReadMessage($u1, $msgId), 'un message présent dans une boîte autorisée est lisible');
MmimailTestRun::ok(!$acl->canReadMessage($u2, $msgId), 'le même message reste fermé à qui n\'a aucune boîte');

$loc = $acl->readableLocation($u1, $msgId);
MmimailTestRun::ok($loc !== null && (int) $loc->fk_account === $a1Id, 'l\'emplacement retenu est celui de la boîte autorisée');

// Ménage
$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_location WHERE fk_message = ".(int) $msgId);
$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_body WHERE fk_message = ".(int) $msgId);
$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_message WHERE rowid = ".(int) $msgId);
$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_address WHERE email = 'client@example.com'");
$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_acl WHERE fk_account IN (".(int) $a1Id.", ".(int) $a2Id.")");
$a1->fetch($a1Id);
$a1->delete($user);
$a2->fetch($a2Id);
$a2->delete($user);
$group->fetch($groupId);
$group->delete($user);
$u1->fetch($u1Id);
$u1->delete($user);
$u2->fetch($u2Id);
$u2->delete($user);
MmimailAcl::resetCache();
MmimailAddress::resetCache();
