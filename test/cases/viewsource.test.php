<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/test/cases/viewsource.test.php
 * \ingroup mmimail
 * \brief   Source d'affichage d'un message : original relu en IMAP ou texte indexé (RM4101).
 *
 * Ce qui est protégé :
 *   1. sans réglage, un message s'affiche depuis l'original relu sur le serveur ;
 *   2. le bouton de bascule pose un choix EXPLICITE, qui l'emporte sur l'option —
 *      sans quoi, l'option valant « original », on ne pourrait plus revenir au
 *      texte indexé ;
 *   3. une valeur d'option inconnue retombe sur le défaut, sans erreur ;
 *   4. un serveur muet ne rend pas le message illisible : repli sur le texte indexé.
 */

$root = dirname(dirname(dirname(__FILE__)));
require_once $root.'/lib/mmimail_display.lib.php';

// ── 1 à 3. La décision ──────────────────────────────────────────────────────

MmimailTestRun::group('Source d\'affichage : décision');

MmimailTestRun::same('imap', mmimailViewSource(''), 'SANS RÉGLAGE : l\'original relu sur le serveur');
MmimailTestRun::same('imap', mmimailViewSource('imap'), 'option « original »');
MmimailTestRun::same('indexed', mmimailViewSource('indexed'), 'option « texte indexé » : le comportement antérieur');
MmimailTestRun::same('imap', mmimailViewSource('n-importe-quoi'), 'une valeur inconnue retombe sur le défaut');

MmimailTestRun::same('indexed', mmimailViewSource('imap', '0'),
	'le bouton « texte indexé » l\'emporte sur l\'option « original »');
MmimailTestRun::same('imap', mmimailViewSource('indexed', '1'),
	'le bouton « voir l\'original » l\'emporte sur l\'option « texte indexé »');
MmimailTestRun::same('imap', mmimailViewSource('imap', null), 'paramètre absent : l\'option décide');
MmimailTestRun::same('indexed', mmimailViewSource('indexed', ''), 'paramètre vide : l\'option décide');

// ── La page ─────────────────────────────────────────────────────────────────

MmimailTestRun::group('Source d\'affichage : la page');

$view = file_get_contents($root.'/mmimail_view.php');
MmimailTestRun::ok(strpos($view, "getDolGlobalString('MMIMAIL_VIEW_SOURCE', 'imap')") !== false,
	'la page lit l\'option, avec « original » pour défaut');
MmimailTestRun::ok(strpos($view, "GETPOSTISSET('original')") !== false,
	'elle distingue un paramètre ABSENT d\'un paramètre à 0');
MmimailTestRun::ok(strpos($view, "'&original=0'") !== false || strpos($view, '&original=0') !== false,
	'le bouton « texte indexé » pose original=0 explicitement');
MmimailTestRun::ok(strpos($view, "'&original='.(\$showOriginal ? '1' : '0')") !== false,
	'le lien des en-têtes conserve la source affichée');

// ── 4. Le repli ─────────────────────────────────────────────────────────────

MmimailTestRun::ok(strpos($view, 'MMIMailOriginalUnavailable') !== false && strpos($view, '$original = null;') !== false,
	'si le serveur ne répond pas, l\'original est abandonné avec un avertissement');
MmimailTestRun::ok(strpos($view, ": (string) \$message->body_text;") !== false,
	'et le texte indexé s\'affiche à la place');

// ── Le réglage ──────────────────────────────────────────────────────────────

MmimailTestRun::group('Source d\'affichage : le réglage');

$setup = file_get_contents($root.'/admin/setup.php');
MmimailTestRun::ok(strpos($setup, "dol_include_once('/mmimail/lib/mmimail_display.lib.php')") !== false,
	'la page de réglages charge la fonction qu\'elle appelle');
MmimailTestRun::ok(strpos($setup, "in_array(\$viewSource, array('imap', 'indexed'), true)") !== false,
	'seules les valeurs connues sont enregistrées');
foreach (array('MMIMailViewSource', 'MMIMailViewSourceHelp', 'MMIMailViewSourceImap', 'MMIMailViewSourceIndexed',
	'MMIMailViewOriginal', 'MMIMailBodyStored', 'MMIMailOriginalUnavailable') as $key) {
	foreach (array('fr_FR', 'en_US') as $lang) {
		$file = file_get_contents($root.'/langs/'.$lang.'/mmimail.lang');
		MmimailTestRun::ok(preg_match('/^'.$key.'=/m', $file) === 1, $key.' traduit en '.$lang);
	}
}
