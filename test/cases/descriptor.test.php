<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/test/cases/descriptor.test.php
 * \ingroup mmimail
 * \brief   Écart entre le descripteur et la base : onglets morts, hooks inactifs (RM3375).
 *
 * Le cas fondateur est le premier testé : un onglet PRÉSENT des deux côtés mais
 * dont la page a été supprimée. Une comparaison qui ne regarde que les chaînes
 * le déclarerait sain — et c'est exactement ce que l'utilisateur voyait : un
 * onglet « Emails » qui menait à une erreur.
 */

global $db;

$root = dirname(dirname(dirname(__FILE__)));
require_once $root.'/lib/mmimail_descriptor.lib.php';

MmimailTestRun::group('Descripteur et base');

$TAB_EXCHANGES = 'thirdparty:+mmimail:MMIExchangeTabTitle:mmimail@mmimail:$user->rights->mmimail->message->read:/mmimail/exchanges.php?objecttype=societe&id=__ID__';
$TAB_OLD = 'thirdparty:+mmimail:MMIMailTabTitle:mmimail@mmimail:$user->rights->mmimail->message->read:/mmimail/mmimail_tab.php?objecttype=societe&id=__ID__';
$HOOKS = array('mail', 'main', 'mmiexchangestab');

// L'URL se lit malgré les « : » de la condition de droits.
MmimailTestRun::same('/mmimail/exchanges.php', mmimailTabTarget($TAB_EXCHANGES),
	'la cible se lit malgré les deux-points de $user->rights');
MmimailTestRun::same('/mmimail/mmimail_tab.php', mmimailTabTarget($TAB_OLD),
	'la cible de l\'ancien onglet se lit aussi');
MmimailTestRun::same('', mmimailTabTarget('n\'importe quoi'),
	'une chaîne sans URL ne produit pas de cible inventée');
MmimailTestRun::same('', mmimailTabTarget(''), 'une chaîne vide non plus');

// --- LE cas de RM3375 : la page n'existe plus, la chaîne est identique.
$existe = function ($path) { return $path === '/mmimail/exchanges.php'; };
$diff = mmimailDescriptorCompare(array($TAB_OLD), array($TAB_OLD), $HOOKS, $HOOKS, $existe);
MmimailTestRun::ok($diff['drift'], 'un onglet vers une page supprimée est un écart, même si la chaîne concorde');
MmimailTestRun::same(array('/mmimail/mmimail_tab.php'), $diff['tabs_dead'],
	'la page morte est nommée');

// Sans sonde d'existence, on ne prétend pas savoir.
$diff = mmimailDescriptorCompare(array($TAB_OLD), array($TAB_OLD), $HOOKS, $HOOKS, null);
MmimailTestRun::same(array(), $diff['tabs_dead'], 'sans sonde, aucune page n\'est déclarée morte');
MmimailTestRun::ok(empty($diff['drift']), 'et l\'écart ne s\'invente pas');

// --- L'état réellement trouvé sur l'environnement : onglets périmés + hooks vides.
$diff = mmimailDescriptorCompare(array($TAB_EXCHANGES), array($TAB_OLD), $HOOKS, array(), $existe);
MmimailTestRun::ok($diff['drift'], 'onglet renommé et hooks vides : écart');
MmimailTestRun::same(array($TAB_EXCHANGES), $diff['tabs_missing'], 'l\'onglet attendu manque');
MmimailTestRun::same(array($TAB_OLD), $diff['tabs_stale'], 'l\'ancien onglet traîne encore');
MmimailTestRun::same($HOOKS, $diff['hooks_missing'], 'les trois hooks sont signalés inactifs');
MmimailTestRun::same(array(), $diff['hooks_stale'], 'aucun hook de trop');

// --- Base conforme : aucun écart, et surtout aucun faux positif.
$diff = mmimailDescriptorCompare(array($TAB_EXCHANGES), array($TAB_EXCHANGES), $HOOKS, $HOOKS, $existe);
MmimailTestRun::ok(empty($diff['drift']), 'base conforme : aucun écart');
MmimailTestRun::same(array(), $diff['tabs_dead'], 'aucune page morte');
MmimailTestRun::same(array(), $diff['hooks_missing'], 'aucun hook manquant');

// L'ordre des hooks ne doit pas créer un écart : la base les stocke comme elle veut.
$diff = mmimailDescriptorCompare(array(), array(), array('main', 'mail'), array('mail', 'main'), null);
MmimailTestRun::ok(empty($diff['drift']), 'l\'ordre des hooks n\'est pas un écart');

// Un hook retiré du descripteur mais resté actif : à dire, c'est du code appelé sans raison.
$diff = mmimailDescriptorCompare(array(), array(), array('mail'), array('mail', 'obsolete'), null);
MmimailTestRun::same(array('obsolete'), $diff['hooks_stale'], 'un hook de trop est signalé');
MmimailTestRun::ok($diff['drift'], 'et compte comme un écart');

// --- Lecture de la valeur stockée des hooks.
MmimailTestRun::same($HOOKS, mmimailParseStoredHooks('["mmiexchangestab","mail","main"]'),
	'les hooks se lisent depuis le JSON, triés');
MmimailTestRun::same(array(), mmimailParseStoredHooks('[]'), 'le cas qui a mordu : liste vide');
MmimailTestRun::same(array(), mmimailParseStoredHooks(''), 'constante absente');
MmimailTestRun::same(array(), mmimailParseStoredHooks('{pas du json'),
	'une valeur illisible est un écart, pas une exception');
MmimailTestRun::same(array('mail'), mmimailParseStoredHooks('{"data":["mail"],"entity":1}'),
	'la forme {data:…} est acceptée et « entity » n\'est pas un contexte');

// --- Ce que le descripteur déclare vraiment, lu sur l'objet.
require_once $root.'/core/modules/modMMIMail.class.php';
$module = new modMMIMail($db);
$attendus = mmimailExpectedTabs($module);
MmimailTestRun::ok(count($attendus) >= 3, 'le descripteur déclare au moins trois onglets');
$cibles = array();
foreach ($attendus as $t) {
	$cibles[] = mmimailTabTarget($t);
}
MmimailTestRun::ok(!in_array('/mmimail/mmimail_tab.php', $cibles, true),
	'aucun onglet ne pointe encore vers la page supprimée');
foreach (array_unique($cibles) as $cible) {
	MmimailTestRun::ok(file_exists(dirname($root).$cible),
		'la page de l\'onglet existe sur le disque : '.$cible);
}
$hooksAttendus = mmimailExpectedHooks($module);
MmimailTestRun::ok(in_array('mmiexchangestab', $hooksAttendus, true),
	'le contexte des échanges est déclaré');
MmimailTestRun::ok(in_array('mail', $hooksAttendus, true),
	'le contexte d\'envoi est déclaré');

MmimailTestRun::group('Descripteur — état du module annoncé honnêtement');

// 'development' est le marqueur natif de Dolibarr. Le module n'a pas été
// recetté en production : annoncer « 0.1 » ne dit rien à qui le découvre,
// alors que ce marqueur fait afficher un badge par le cœur.
$desc = file_get_contents(dirname(dirname(dirname(__FILE__))).'/core/modules/modMMIMail.class.php');
MmimailTestRun::ok(strpos($desc, "\$this->version = 'development';") !== false,
	'le module s\'annonce en développement, pas sous un faux numéro de version');
MmimailTestRun::ok(strpos($desc, 'RM3340') !== false,
	'et le commentaire rappelle où poser un vrai numéro (la MEP)');
