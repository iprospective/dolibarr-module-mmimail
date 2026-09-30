<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/scripts/mmimail_rematch.php
 * \ingroup mmimail
 * \brief   Recalcule le rattachement des emails aux fiches Dolibarr (RM3328).
 *
 * Usage :
 *   php8.3 scripts/mmimail_rematch.php --all            # tout reconstruire
 *   php8.3 scripts/mmimail_rematch.php --since=2026-01-01
 *   php8.3 scripts/mmimail_rematch.php --element=socpeople:1234
 *   php8.3 scripts/mmimail_rematch.php --domains        # rattachement par domaine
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
require_once $script_dir.'/../class/mmimailmatcher.class.php';

global $db;

$opts = getopt('', array('all', 'since:', 'element:', 'domains', 'objects', 'threads', 'limit::'));
if (empty($opts)) {
	die("Rien à faire : préciser --all, --since=, --element= ou --domains.\n");
}

$matcher = new MmimailMatcher($db);
$limit = (int) (isset($opts['limit']) ? $opts['limit'] : 0);
$start = microtime(true);
$done = 0;

if (isset($opts['all'])) {
	echo "reconstruction complète (liens d'adresses puis rattachements)…\n";
	$done = $matcher->rebuildAll($limit);
} elseif (isset($opts['since'])) {
	$ts = strtotime($opts['since']);
	if ($ts === false) {
		die("Date illisible : ".$opts['since']."\n");
	}
	echo "rattachement des messages depuis ".dol_print_date($ts, 'day')."…\n";
	$done = $matcher->rematchAll($ts);
} elseif (isset($opts['element'])) {
	$parts = explode(':', $opts['element']);
	if (count($parts) !== 2) {
		die("Format attendu : --element=socpeople:1234\n");
	}
	echo "rattachement pour ".$parts[0]." #".$parts[1]."…\n";
	$done = $matcher->rematchElement($parts[0], (int) $parts[1]);
}

if (isset($opts['objects']) || isset($opts['all'])) {
	echo "rattachement aux documents (devis, commandes, factures)…\n";
	$byTrack = $matcher->matchByTrackid(0);
	echo "  depuis le trackid du message : ".max(0, $byTrack)."\n";
	if ($byTrack >= 0) {
		$done = max(0, $done) + $byTrack;
	}
	$byEvent = $matcher->matchByActioncomm(0);
	$byRef = $matcher->matchByReference((int) (isset($opts['limit']) ? $opts['limit'] : 0));
	echo "  depuis les envois Dolibarr : ".max(0, $byEvent)."\n";
	echo "  depuis les références citées : ".max(0, $byRef)."\n";
	if ($byEvent >= 0 && $byRef >= 0) {
		$done = max(0, $done) + $byEvent + $byRef;
	}
}

if (isset($opts['threads']) || isset($opts['all']) || isset($opts['objects'])) {
	echo "propagation des documents au fil de discussion…\n";
	$byThread = $matcher->matchByThread(0);
	echo "  depuis le fil : ".max(0, $byThread)."\n";
	if ($byThread >= 0) {
		$done = max(0, $done) + $byThread;
	}
}

if (isset($opts['domains'])) {
	echo "rattachement par domaine…\n";
	$byDomain = $matcher->matchByDomain($limit);
	if ($byDomain >= 0) {
		$done = max(0, $done) + $byDomain;
	}
}

if ($done < 0) {
	echo "ERREUR : ".$matcher->error."\n";
	exit(1);
}

printf("%d rattachement(s) posé(s) en %.1f s — détail : %s\n", $done, microtime(true) - $start, json_encode($matcher->stats));
exit(0);
