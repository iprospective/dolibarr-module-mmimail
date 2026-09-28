<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/test/bootstrap.inc.php
 * \ingroup mmimail
 * \brief   Amorçage CLI des tests : Dolibarr sans authentification web.
 *
 * On charge master.inc.php (et NON main.inc.php, qui réapplique l'authentification
 * et renvoie la page de connexion en ligne de commande). $langs et $user ne sont
 * pas fournis par master.inc.php : on les construit ici.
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

$mmimail_root = dirname(dirname(__FILE__));                 // .../custom/mmimail
$dolibarr_htdocs = dirname(dirname($mmimail_root));          // .../htdocs

if (empty($_SERVER['HTTP_HOST'])) {
	$_SERVER['HTTP_HOST'] = 'localhost';
}

require_once $dolibarr_htdocs.'/master.inc.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/translate.class.php';
require_once DOL_DOCUMENT_ROOT.'/user/class/user.class.php';

global $db, $conf, $langs, $user;

$langs = new Translate('', $conf);
$langs->setDefaultLang('fr_FR');

$user = new User($db);
if ($user->fetch(1) <= 0) {
	die("Impossible de charger l'utilisateur 1 pour les tests.\n");
}
$user->getrights();

require_once $mmimail_root.'/class/mmimailaccount.class.php';
require_once $mmimail_root.'/class/mmimailconnector.class.php';
require_once $mmimail_root.'/test/testcase.inc.php';
