<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/scripts/mmimail_sync.php
 * \ingroup mmimail
 * \brief   Collecte en ligne de commande (RM3326).
 *
 * La tâche planifiée appelle la même mécanique ; ce script sert aux reprises
 * manuelles et à la reprise d'historique, où l'on veut voir défiler la progression.
 *
 * Usage :
 *   php8.3 scripts/mmimail_sync.php [--account=12] [--folder="INBOX/2024"]
 *                                   [--limit=100] [--sleep=200000]
 */

if (PHP_SAPI !== 'cli') {
	die("Ce script ne s'exécute qu'en ligne de commande.\n");
}

define('NOREQUIRESOC', '1');
define('NOREQUIRETRAN', '1');
define('NOLOGIN', '1');
define('NOREQUIREMENU', '1');
define('NOREQUIREHTML', '1');
define('NOREQUIREAJAX', '1');
define('NOSESSION', '1');

$script_dir = dirname(__FILE__);
require_once $script_dir.'/../../../master.inc.php';
require_once $script_dir.'/../class/mmimailsync.class.php';

global $db;

$opts = getopt('', array('account::', 'folder::', 'limit::', 'sleep::', 'dry-run'));
$limit = (int) (isset($opts['limit']) ? $opts['limit'] : 0);

$sync = new MmimailSync($db);
$sync->sleep_between_batches = (int) (isset($opts['sleep']) ? $opts['sleep'] : 0);
$sync->dry_run = isset($opts['dry-run']);

$start = microtime(true);

if (!empty($opts['account'])) {
	$account = new MmimailAccount($db);
	if ($account->fetch((int) $opts['account']) <= 0) {
		die("Compte introuvable.\n");
	}
	if (!empty($opts['folder'])) {
		$protocol = $sync->openProtocol($account);
		if ($protocol === null) {
			die("Connexion impossible : ".$sync->error."\n");
		}
		$stored = $sync->syncFolder($protocol, $account, $opts['folder'], $limit);
		$protocol->logout();
		echo $stored." message(s) enregistré(s) dans ".$opts['folder']."\n";
	} else {
		$sync->syncAccount($account, $limit);
	}
} else {
	$sync->run($limit);
}

printf("%s — %.1f s\n", json_encode($sync->stats), microtime(true) - $start);
if ($sync->error !== '') {
	echo "dernière erreur : ".$sync->error."\n";
	exit(1);
}
exit(0);
