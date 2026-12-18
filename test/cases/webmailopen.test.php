<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/test/cases/webmailopen.test.php
 * \ingroup mmimail
 * \brief   Le message cliqué dans le webmail est mis sous les yeux (RM4257).
 *
 * Le message ouvert s'affiche sous la liste, après ses 50 lignes. La page
 * revenant en haut, un clic semblait ne rien faire.
 *
 * Ce qui est protégé :
 *   1. le lien d'une ligne vise l'ancre du message ouvert ;
 *   2. le bloc du message porte cette ancre ;
 *   3. après une action (page revenue sans ancre), la page défile quand même jusqu'au message ;
 *   4. « Fermer » ramène à la liste.
 */

$root = dirname(dirname(dirname(__FILE__)));
$page = file_get_contents($root.'/mmimail_webmail.php');

MmimailTestRun::group('Webmail : le message ouvert est visible');

MmimailTestRun::ok(strpos($page, "mmimailWebmailUrl(array('id' => (int) \$obj->rowid)).'#mmimail-open'") !== false,
	'le lien d\'une ligne vise l\'ancre du message ouvert');
MmimailTestRun::same(1, substr_count($page, 'id="mmimail-open"'), 'le bloc du message porte l\'ancre, une seule fois');
MmimailTestRun::ok(strpos($page, 'getElementById("mmimail-open")') !== false && strpos($page, 'scrollIntoView()') !== false,
	'sans ancre dans l\'URL (après une action), la page défile jusqu\'au message');
MmimailTestRun::ok(strpos($page, "mmimailWebmailUrl(array('id' => 0)).'#mmimail-list\">'") !== false && strpos($page, 'id="mmimail-list"') !== false,
	'« Fermer » ramène à la liste');
// L'ancre ne doit pas se glisser dans les paramètres : elle suit l'URL, jamais
// une valeur de la query string (qui casserait la pagination).
MmimailTestRun::ok(strpos($page, "'#mmimail-open', 'page'") === false, 'l\'ancre n\'entre pas dans les paramètres de l\'URL');
