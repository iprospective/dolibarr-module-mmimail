<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/test/cases/apicalls.test.php
 * \ingroup mmimail
 * \brief   Toute fonction appelée par le module existe-t-elle ? (RM4056)
 *
 * Ce test vient d'un vrai défaut : `mmimail_webmail.php` appelait
 * `verifCsrfToken()`, qui n'existe NI dans Dolibarr 19 NI dans la 24 — je
 * l'avais supposée. Rien ne l'a signalé : `php -l` ne vérifie pas l'existence
 * des fonctions, les tests ne passaient pas par cette branche, et mes
 * vérifications HTTP n'étaient pas authentifiées, donc elles s'arrêtaient à
 * l'écran de connexion avant d'atteindre le code fautif.
 *
 * Le premier utilisateur qui aurait cliqué sur « marquer lu » aurait eu une
 * erreur fatale. D'où ce test, qui relève les appels de fonctions globales dans
 * tout le module et vérifie que chacune est déclarée quelque part.
 *
 * **Ce qu'il ne voit pas** : les appels dynamiques, `$f(...)` ou
 * `call_user_func($nom)`, invérifiables statiquement. Éprouvé le 2026-12-07 :
 * j'ai écrit `$opts_update_password_demande($o)` — une variable jamais définie,
 * donc non appelable — et ce test est resté vert. Il couvre les appels nommés,
 * qui sont la quasi-totalité du module ; pour le reste, il n'y a que la
 * relecture et l'exécution.
 */

$root = dirname(dirname(dirname(__FILE__)));

MmimailTestRun::group('API — toute fonction appelée existe');

/** Mots-clés du langage et constructions à ne pas confondre avec des appels. */
$ignores = array(
	'if', 'elseif', 'else', 'for', 'foreach', 'while', 'switch', 'case', 'return',
	'function', 'array', 'isset', 'unset', 'empty', 'list', 'echo', 'print',
	'require', 'require_once', 'include', 'include_once', 'new', 'clone', 'exit',
	'die', 'and', 'or', 'xor', 'catch', 'match', 'fn', 'use', 'global', 'static',
	'public', 'private', 'protected', 'class', 'interface', 'trait', 'extends',
	'implements', 'try', 'throw', 'instanceof', 'yield', 'declare', 'endif',
	'do', 'break', 'continue', 'const', 'define', 'defined', 'int', 'string',
	'float', 'bool', 'object', 'self', 'parent',
);

$fichiers = array();
foreach (array('', 'class/', 'lib/', 'core/modules/', 'core/triggers/', 'scripts/', 'admin/') as $d) {
	foreach ((array) glob($root.'/'.$d.'*.php') as $f) {
		$fichiers[] = $f;
	}
}
MmimailTestRun::ok(count($fichiers) > 20, count($fichiers).' fichiers PHP du module relevés');

// L'analyse passe par token_get_all() et non par une expression régulière :
// une regex attrape « VALUES( » dans une requête SQL, « new MmimailAcl( » et
// les noms de tables. L'analyseur de PHP, lui, distingue une chaîne d'un appel.
$appels = array();
foreach ($fichiers as $f) {
	$jetons = @token_get_all((string) file_get_contents($f));
	$n = count($jetons);
	for ($i = 0; $i < $n; $i++) {
		$j = $jetons[$i];
		if (!is_array($j) || $j[0] !== T_STRING) {
			continue;
		}
		// Ce qui suit doit être une parenthèse ouvrante.
		$k = $i + 1;
		while ($k < $n && is_array($jetons[$k]) && in_array($jetons[$k][0], array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT), true)) {
			$k++;
		}
		if ($k >= $n || $jetons[$k] !== '(') {
			continue;
		}
		// Ce qui précède ne doit pas en faire autre chose qu'un appel global :
		// « new X( » est une instanciation, « ->x( » et « ::x( » des méthodes,
		// « function x( » une déclaration.
		$k = $i - 1;
		while ($k >= 0 && is_array($jetons[$k]) && in_array($jetons[$k][0], array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT), true)) {
			$k--;
		}
		if ($k >= 0) {
			$av = $jetons[$k];
			if (is_array($av) && in_array($av[0], array(T_NEW, T_FUNCTION, T_OBJECT_OPERATOR,
				T_DOUBLE_COLON, T_CLASS, T_INTERFACE, T_TRAIT), true)) {
				continue;
			}
			if (defined('T_NULLSAFE_OBJECT_OPERATOR') && is_array($av) && $av[0] === T_NULLSAFE_OBJECT_OPERATOR) {
				continue;
			}
		}
		if (in_array(strtolower($j[1]), $ignores, true)) {
			continue;
		}
		$appels[$j[1]][] = basename($f);
	}
}
MmimailTestRun::ok(count($appels) > 30, count($appels).' fonctions distinctes appelées');

// Chacune doit être déclarée : dans PHP, dans le module, ou dans le cœur.
$introuvables = array();
foreach ($appels as $nom => $ou) {
	if (function_exists($nom)) {
		continue;
	}
	$trouve = false;
	foreach ($fichiers as $f) {
		if (preg_match('/function\s+'.preg_quote($nom, '/').'\s*\(/i', (string) file_get_contents($f))) {
			$trouve = true;
			break;
		}
	}
	if ($trouve) {
		continue;
	}
	$grep = shell_exec('grep -rlE '.escapeshellarg('function[[:space:]]+'.$nom.'[[:space:]]*\(')
		.' '.escapeshellarg(DOL_DOCUMENT_ROOT).' --include="*.php" 2>/dev/null | head -1');
	if (trim((string) $grep) !== '') {
		continue;
	}
	$introuvables[$nom] = array_unique($ou);
}

if (!empty($introuvables)) {
	foreach ($introuvables as $nom => $ou) {
		MmimailTestRun::ok(false, 'fonction INTROUVABLE : '.$nom.'() appelée dans '.implode(', ', $ou));
	}
} else {
	MmimailTestRun::ok(true, 'toutes les fonctions appelées sont déclarées quelque part');
}

MmimailTestRun::group('API — le jeton CSRF passe par le mécanisme du cœur');

$webmail = (string) file_get_contents($root.'/mmimail_webmail.php');
MmimailTestRun::ok(strpos($webmail, "define('CSRFCHECK_WITH_TOKEN', 1)") !== false,
	'la page force la vérification du jeton par le cœur');
MmimailTestRun::ok(strpos($webmail, 'verifCsrfToken') === false,
	'et n\'appelle plus la fonction inventée qui n\'existe pas');
// La constante doit être définie AVANT le chargement, sinon elle ne sert à rien.
$posConst = strpos($webmail, "define('CSRFCHECK_WITH_TOKEN', 1)");
$posLoad = strpos($webmail, 'main_load.inc.php');
MmimailTestRun::ok($posConst !== false && $posLoad !== false && $posConst < $posLoad,
	'et elle est définie avant le chargement du cœur, sinon elle est ignorée');
