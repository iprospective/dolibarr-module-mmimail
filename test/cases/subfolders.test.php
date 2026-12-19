<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/test/cases/subfolders.test.php
 * \ingroup mmimail
 * \brief   Ouvrir un dossier avec ses sous-dossiers dans le webmail (RM4256).
 *
 * Une boîte qui range tout en sous-dossiers annuels (`Sent/2024`…) laissait `Sent`
 * grisé et fermé, alors que son compteur additionnait déjà ses enfants.
 *
 * Ce qui est protégé :
 *   1. `Sent` avec ses sous-dossiers ramène `Sent`, `Sent/2024`, `Sent/2024/Q1` ;
 *   2. jamais `Sent Messages` ni `Sentinelle`, qui commencent pareil ;
 *   3. le dossier seul quand l'option est décochée ;
 *   4. plusieurs séparateurs (`/` et `.`) sur « toutes les boîtes » ;
 *   5. un `_` ou un `%` dans un nom de dossier n'est pas un joker ;
 *   6. le webmail rend toute branche cliquable et porte la case, cochée par défaut.
 */

global $db, $user;

$root = dirname(dirname(dirname(__FILE__)));
require_once $root.'/lib/mmimail_display.lib.php';
require_once $root.'/class/mmimailmessage.class.php';
require_once $root.'/class/mmimailaccount.class.php';
require_once $root.'/class/mmimailfolders.class.php';
require_once $root.'/class/mmimailacl.class.php';

$P = MAIN_DB_PREFIX;
$tag = 'TESTsf'.dol_print_date(dol_now(), '%Y%m%d%H%M%S').mt_rand(100, 999);

MmimailTestRun::group('Sous-dossiers : la condition');

MmimailTestRun::same("(lf.folder = 'Sent')", mmimailFolderCondition($db, 'lf.folder', 'Sent', array()), 'sans séparateur : le dossier seul');
MmimailTestRun::same("(lf.folder = 'Sent' OR lf.folder LIKE 'Sent/%')", mmimailFolderCondition($db, 'lf.folder', 'Sent', array('/')),
	'avec ses descendants : le séparateur fait partie du préfixe');
MmimailTestRun::same("(lf.folder = 'Sent' OR lf.folder LIKE 'Sent/%' OR lf.folder LIKE 'Sent.%')",
	mmimailFolderCondition($db, 'lf.folder', 'Sent', array('/', '.', '/', '')), 'deux séparateurs, doublons et vide ignorés');
// Dans le littéral SQL, l'antislash d'échappement du LIKE est lui-même doublé.
MmimailTestRun::ok(strpos(mmimailFolderCondition($db, 'lf.folder', 'a_b', array('/')), "'a\\\\_b/%'") !== false,
	'un « _ » du nom est échappé : pas un joker');

MmimailTestRun::group('Sous-dossiers : la liste du webmail');

$account = new MmimailAccount($db);
$account->label = $tag;
$account->email = 'boite@'.$tag.'.example';
$account->imap_host = 'imap.example.com';
$account->imap_login = $account->email;
$accountId = $account->create($user);
MmimailAcl::resetCache();

$msgTool = new MmimailMessage($db);
$ids = array();
$uid = 9300;
foreach (array('Sent', 'Sent/2024', 'Sent/2024/Q1', 'Sent Messages', 'Sentinelle', 'Sent.2023', 'INBOX') as $folder) {
	$uid++;
	$headers = array('message_id' => 'sf-'.$uid.'-'.mt_rand().'@example.com', 'date' => dol_now() - $uid, 'subject' => $tag.' '.$folder,
		'from' => $account->email, 'from_name' => '', 'to' => array(array('email' => 'x@'.$tag.'.example', 'name' => '')),
		'cc' => array(), 'bcc' => array(), 'in_reply_to' => '', 'references' => array(), 'thread_key' => 'sf-'.$uid, 'is_bulk' => false);
	$ids[$folder] = (int) $msgTool->store(array('headers' => $headers, 'body' => array('text' => 'corps', 'truncated' => false),
		'attachments' => array(), 'direction' => 'out', 'size' => 100),
		array('fk_account' => $accountId, 'folder' => $folder, 'uidvalidity' => 1, 'uid' => $uid, 'flags' => array()));
}
MmimailTestRun::ok(min($ids) > 0, 'sept messages de test, un par dossier');

$run = function ($folder, $seps) use ($db, $user, $accountId, $ids) {
	$sql = "SELECT m.rowid".mmimailListSql($db, $user, array('fk_account' => $accountId, 'folder' => $folder, 'subfolders' => $seps));
	$res = $db->query($sql);
	if (!$res) {
		return array('ERREUR SQL : '.$db->lasterror());
	}
	$out = array();
	while ($o = $db->fetch_object($res)) {
		$k = array_search((int) $o->rowid, $ids, true);
		if ($k !== false) {
			$out[] = $k;
		}
	}
	sort($out);

	return $out;
};

MmimailTestRun::same(array('Sent', 'Sent/2024', 'Sent/2024/Q1'), $run('Sent', array('/')),
	'Sent avec ses sous-dossiers, sans Sent Messages ni Sentinelle');
MmimailTestRun::same(array('Sent'), $run('Sent', array()), 'option décochée : Sent seul');
MmimailTestRun::same(array('Sent/2024', 'Sent/2024/Q1'), $run('Sent/2024', array('/')), 'un niveau plus bas');
MmimailTestRun::same(array('Sent', 'Sent.2023', 'Sent/2024', 'Sent/2024/Q1'), $run('Sent', array('/', '.')),
	'deux séparateurs : les deux familles de sous-dossiers');

$folders = new MmimailFolders($db);
MmimailTestRun::ok(in_array('/', $folders->separators($accountId), true), 'le séparateur du compte est lu (« / » par défaut)');
$tree = $folders->tree($user, $accountId);
$sent = null;
foreach ($tree as $node) {
	if ($node['path'] === 'Sent') {
		$sent = $node;
	}
}
MmimailTestRun::same(3, $sent ? (int) $sent['total_tree'] : -1, 'le compteur de Sent dans l\'arbre égale la liste ouverte');

MmimailTestRun::group('Sous-dossiers : la page');

$page = file_get_contents($root.'/mmimail_webmail.php');
MmimailTestRun::ok(strpos($page, "'<span class=\"opacitymedium\">'.dol_escape_htmltag(\$node['name'])") === false,
	'une branche n\'est plus un texte inerte');
MmimailTestRun::ok(strpos($page, "GETPOSTINT('onlyfolder')") !== false && strpos($page, "(\$onlyFolder ? '' : ' checked')") !== false,
	'la case est cochée sauf si l\'URL demande le dossier seul');
MmimailTestRun::ok(strpos($page, "'subfolders' => (\$onlyFolder ? array() : \$foldersTool->separators(") !== false,
	'la liste reçoit les séparateurs des boîtes affichées');
MmimailTestRun::ok(substr_count($page, "'onlyfolder' => \$onlyFolder") === 3, 'l\'option suit les liens, la pagination et le nombre par page (RM4267)');

// ── Nettoyage ───────────────────────────────────────────────────────────────

$in = implode(',', array_map('intval', $ids));
foreach (array('mmimail_message_link', 'mmimail_location', 'mmimail_recipient', 'mmimail_attachment', 'mmimail_body') as $t) {
	$db->query("DELETE FROM ".$P.$t." WHERE fk_message IN (".$in.")");
}
$db->query("DELETE FROM ".$P."mmimail_message WHERE rowid IN (".$in.")");
$db->query("DELETE FROM ".$P."mmimail_address WHERE email LIKE '%".$db->escape($tag)."%'");
$db->query("DELETE FROM ".$P."mmimail_account WHERE rowid = ".(int) $accountId);
