<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/test/cases/langs.test.php
 * \ingroup mmimail
 * \brief   Les fichiers de langue restent en parité (RM4229).
 *
 * Le fichier anglais avait 154 clés de moins que le français : les lots n'avaient
 * alimenté que le français, et rien ne le signalait. Sur une instance en anglais,
 * ces écrans affichaient des clés brutes. Ce test empêche l'écart de se recreuser.
 */

$root = dirname(dirname(dirname(__FILE__)));

/**
 * Clés d'un fichier de langue, avec leurs valeurs et leurs doublons.
 */
function mmimailLangsLoad($file)
{
	$keys = array();
	$dups = array();
	foreach (file($file, FILE_IGNORE_NEW_LINES) as $line) {
		if (!preg_match('/^([A-Za-z0-9_]+)=(.*)$/', $line, $m)) {
			continue;
		}
		if (isset($keys[$m[1]])) {
			$dups[] = $m[1];
		}
		$keys[$m[1]] = $m[2];
	}

	return array($keys, $dups);
}

list($fr, $frDups) = mmimailLangsLoad($root.'/langs/fr_FR/mmimail.lang');
list($en, $enDups) = mmimailLangsLoad($root.'/langs/en_US/mmimail.lang');

MmimailTestRun::group('Langues : parité fr / en');

MmimailTestRun::ok(count($fr) > 100, 'le fichier français est lu ('.count($fr).' clés)');
$missingEn = array_diff(array_keys($fr), array_keys($en));
MmimailTestRun::same(array(), array_values($missingEn), 'toute clé française existe en anglais');
$missingFr = array_diff(array_keys($en), array_keys($fr));
MmimailTestRun::same(array(), array_values($missingFr), 'toute clé anglaise existe en français');
MmimailTestRun::same(array(), $frDups, 'aucune clé en double dans le fichier français');
MmimailTestRun::same(array(), $enDups, 'aucune clé en double dans le fichier anglais');

$args = array();
foreach ($fr as $k => $v) {
	if (isset($en[$k]) && substr_count($v, '%s') !== substr_count($en[$k], '%s')) {
		$args[] = $k;
	}
}
MmimailTestRun::same(array(), $args, 'chaque traduction attend autant de « %s » que l\'original');
$empty = array();
foreach ($en as $k => $v) {
	if (trim($v) === '') {
		$empty[] = $k;
	}
}
MmimailTestRun::same(array(), $empty, 'aucune traduction anglaise vide');
