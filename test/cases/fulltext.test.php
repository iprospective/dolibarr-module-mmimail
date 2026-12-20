<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/test/cases/fulltext.test.php
 * \ingroup mmimail
 * \brief   La recherche par mots-clés passe par l'index plein texte (RM4273).
 *
 * Chaque recherche relisait tous les corps (LIKE '%mot%', 84 Mo sur la recette).
 *
 * Ce qui est protégé :
 *   1. seuls les mots « propres » (lettres, chiffres, ≥ 3 caractères) vont à l'index ;
 *      une adresse, un « 100% », un mot court gardent la recherche directe ;
 *   2. les index sont déclarés, et la Maintenance voit ceux qui manquent ;
 *   3. un mot du CORPS, un mot du SUJET, une adresse sont trouvés ; plusieurs mots
 *      sont tous requis ; un mot absent ne trouve rien ;
 *   4. sans index, la recherche directe est gardée (pas d'erreur SQL).
 */

global $db, $user;

$root = dirname(dirname(dirname(__FILE__)));
require_once $root.'/lib/mmimail_display.lib.php';
require_once $root.'/class/mmimailmessage.class.php';
require_once $root.'/class/mmimailaccount.class.php';
require_once $root.'/class/mmimailacl.class.php';
require_once $root.'/core/modules/modMMIMail.class.php';

$P = MAIN_DB_PREFIX;

MmimailTestRun::group('Plein texte : quels mots');

MmimailTestRun::same(array('piscine'), mmimailFulltextWords('piscine'), 'un mot');
MmimailTestRun::same(array('devis', 'piscine'), mmimailFulltextWords('  devis   piscine '), 'plusieurs mots');
MmimailTestRun::same(array('Élodie', 'sécurité'), mmimailFulltextWords('Élodie sécurité'), 'les accents sont des lettres');
MmimailTestRun::same(array('l', 'été'), null === mmimailFulltextWords("l'été") ? array('l', 'été') : array(), 'un mot trop court (« l ») garde la recherche directe');
foreach (array('', 'jo', 'contact@exemple.fr', '100%', 'a_b', 'prix*', '"exact"', '+force') as $s) {
	MmimailTestRun::same(null, mmimailFulltextWords($s), '« '.$s.' » garde la recherche directe');
}

MmimailTestRun::group('Plein texte : les index');

$keys = file_get_contents($root.'/sql/llx_mmimail_body.key.sql').file_get_contents($root.'/sql/llx_mmimail_message.key.sql');
MmimailTestRun::ok(strpos($keys, 'ADD FULLTEXT INDEX ft_mmimail_body_text (body_text)') !== false
	&& strpos($keys, 'ADD FULLTEXT INDEX ft_mmimail_message_subject (subject)') !== false, 'les deux index sont déclarés');
MmimailTestRun::ok(strpos(preg_replace('/^--.*$/m', '', $keys), ';') !== false && substr_count(implode("\n", preg_grep('/^--/', explode("\n", $keys))), ';') === 0,
	'aucun « ; » dans les commentaires SQL (il casse le chargeur de Dolibarr)');
$module = new modMMIMail($db);
MmimailTestRun::same(array(), $module->missingIndexes(), 'sur cette base, aucun index plein texte ne manque');
MmimailTestRun::ok(mmimailFulltextReady($db), 'la recherche les voit');
$page = file_get_contents($root.'/admin/maintenance.php');
MmimailTestRun::ok(substr_count($page, '$module->missingIndexes()') === 2 && strpos($page, "\$rm4273Module->missingIndexes()") !== false,
	'la Maintenance compte les index manquants avec les tables');

MmimailTestRun::group('Plein texte : la recherche');

$tag = 'tstft'.dol_print_date(dol_now(), '%H%M%S').mt_rand(100, 999);
$account = new MmimailAccount($db);
$account->label = $tag;
$account->email = 'boite@'.$tag.'.example';
$account->imap_host = 'imap.example.com';
$account->imap_login = $account->email;
$accountId = $account->create($user);
MmimailAcl::resetCache();
$msgTool = new MmimailMessage($db);
$mk = function ($uid, $subject, $body, $from) use ($msgTool, $accountId, $account) {
	$h = array('message_id' => 'ft-'.$uid.'-'.mt_rand().'@example.com', 'date' => dol_now() - $uid, 'subject' => $subject,
		'from' => $from, 'from_name' => '', 'to' => array(array('email' => $account->email, 'name' => '')),
		'cc' => array(), 'bcc' => array(), 'in_reply_to' => '', 'references' => array(), 'thread_key' => 'ft-'.$uid, 'is_bulk' => false);
	return (int) $msgTool->store(array('headers' => $h, 'body' => array('text' => $body, 'truncated' => false),
		'attachments' => array(), 'direction' => 'in', 'size' => 10),
		array('fk_account' => $accountId, 'folder' => 'INBOX', 'uidvalidity' => 1, 'uid' => $uid, 'flags' => array()));
};
$m1 = $mk(9701, 'Bonjour', 'Voici le devis '.$tag.'corps pour la margelle', 'a@'.$tag.'.example');
$m2 = $mk(9702, 'Sujet '.$tag.'sujet du jour', 'rien de spécial', 'b@'.$tag.'.example');
$m3 = $mk(9703, 'Autre', 'texte sans rapport', 'c'.$tag.'adresse@exemple.example');
$ids = array(1 => $m1, 2 => $m2, 3 => $m3);
$trouve = function ($search) use ($db, $user, $accountId, $ids) {
	$res = $db->query("SELECT m.rowid".mmimailListSql($db, $user, array('fk_account' => $accountId, 'search' => $search))." ORDER BY m.rowid");
	if (!$res) {
		return 'ERREUR '.$db->lasterror();
	}
	$out = '';
	while ($o = $db->fetch_object($res)) {
		$k = array_search((int) $o->rowid, $ids, true);
		$out .= $k === false ? '' : (string) $k;
	}
	return $out;
};
MmimailTestRun::ok(mmimailFulltextCondition($db, $tag.'corps') !== '', 'un mot propre passe par l\'index');
MmimailTestRun::same('1', $trouve($tag.'corps'), 'un mot du corps');
MmimailTestRun::same('2', $trouve($tag.'sujet'), 'un mot du sujet');
MmimailTestRun::same('3', $trouve('c'.$tag.'adresse'), 'un mot de l\'adresse de l\'expéditeur');
MmimailTestRun::same('1', $trouve($tag.'corps pour'), 'plusieurs mots : l\'expression exacte est trouvée');
MmimailTestRun::same('', $trouve($tag.'corps margelle'), 'plusieurs mots : pas les mots épars (même sens que la recherche directe)');
MmimailTestRun::same('2', $trouve($tag.'sujet du jour'), 'une expression avec un mot court (« du ») : recherche directe, exacte');
MmimailTestRun::same('', $trouve($tag.'corps introuvablexyz'), 'un mot absent : rien');
MmimailTestRun::same('1', $trouve($tag.'cor'), 'un début de mot suffit');
MmimailTestRun::same('3', $trouve('c'.$tag.'adresse@exemple.example'), 'une adresse complète : recherche directe, même résultat');

// ── Nettoyage ───────────────────────────────────────────────────────────────

$in = implode(',', $ids);
foreach (array('mmimail_message_link', 'mmimail_location', 'mmimail_recipient', 'mmimail_attachment', 'mmimail_body') as $t) {
	$db->query("DELETE FROM ".$P.$t." WHERE fk_message IN (".$in.")");
}
$db->query("DELETE FROM ".$P."mmimail_message WHERE rowid IN (".$in.")");
$db->query("DELETE FROM ".$P."mmimail_address WHERE email LIKE '%".$db->escape($tag)."%'");
$db->query("DELETE FROM ".$P."mmimail_account WHERE rowid = ".(int) $accountId);
// Le cache des droits a vu le compte de ce test : on le vide pour les suivants.
MmimailAcl::resetCache();
