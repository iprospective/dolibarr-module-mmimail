<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/scripts/mmimail_reconcile.php
 * \ingroup mmimail
 * \brief   Réconciliation des emplacements en ligne de commande (RM3330).
 *
 * Usage : php8.3 scripts/mmimail_reconcile.php [--limit=500]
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
require_once $script_dir.'/../class/mmimailreconcile.class.php';

global $db;

$opts = getopt('', array('limit::'));
$limit = (int) (isset($opts['limit']) ? $opts['limit'] : 0);

$start = microtime(true);
$reconcile = new MmimailReconcile($db);
$res = $reconcile->run($limit);

echo $reconcile->output."\n";
printf("durée : %.1f s\n", microtime(true) - $start);

if ($res < 0) {
	echo "ERREUR : ".$reconcile->error."\n";
	exit(1);
}
exit(0);
