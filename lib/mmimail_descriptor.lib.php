<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/lib/mmimail_descriptor.lib.php
 * \ingroup mmimail
 * \brief   Comparaison du descripteur du module avec ce que porte la base (RM3375).
 *
 * La comparaison elle-même est PURE (`mmimailDescriptorCompare`) : elle prend
 * deux photos et rend l'écart, sans base ni disque. C'est ce qui permet de la
 * tester, y compris le cas qui a mordu — un onglet dont la page a disparu.
 */

/**
 * Onglets attendus par le descripteur, sous leur forme de stockage.
 *
 * @param  object $module Instance du descripteur (modMMIMail)
 * @return array          Chaînes « objet:+code:Titre:langs:droit:url »
 */
function mmimailExpectedTabs($module)
{
	$out = array();
	foreach ((array) $module->tabs as $tab) {
		if (is_array($tab) && isset($tab['data'])) {
			$tab = $tab['data'];
		}
		if (is_string($tab) && $tab !== '') {
			$out[] = $tab;
		}
	}
	return $out;
}

/**
 * Onglets réellement enregistrés en base, dans l'ordre de leurs constantes.
 *
 * @param  DoliDB $db     Base
 * @param  int    $entity Entité
 * @return array          Chaînes d'onglets
 */
function mmimailStoredTabs($db, $entity = 1)
{
	$out = array();
	$sql = "SELECT name, value FROM ".MAIN_DB_PREFIX."const";
	$sql .= " WHERE ".$db->decrypt('name')." LIKE 'MAIN_MODULE_MMIMAIL_TABS_%'";
	$sql .= " AND entity = ".((int) $entity);
	$sql .= " ORDER BY name";
	$resql = $db->query($sql);
	while ($resql && ($obj = $db->fetch_object($resql))) {
		$value = (string) $obj->value;
		if ($value !== '') {
			$out[] = $value;
		}
	}
	return $out;
}

/**
 * Contextes de hook déclarés par le descripteur.
 *
 * @param  object $module Instance du descripteur
 * @return array          Contextes, triés
 */
function mmimailExpectedHooks($module)
{
	$parts = (array) $module->module_parts;
	$hooks = isset($parts['hooks']) ? $parts['hooks'] : array();
	if (is_array($hooks) && isset($hooks['data'])) {
		$hooks = $hooks['data'];
	}
	$out = array();
	foreach ((array) $hooks as $h) {
		if (is_string($h) && $h !== '' && $h !== 'entity') {
			$out[] = $h;
		}
	}
	sort($out);
	return $out;
}

/**
 * Contextes de hook enregistrés en base.
 *
 * Dolibarr les stocke en JSON. Une valeur illisible est traitée comme vide :
 * c'est un écart à signaler, pas une exception à lever.
 *
 * @param  DoliDB $db     Base
 * @param  int    $entity Entité
 * @return array          Contextes, triés
 */
function mmimailStoredHooks($db, $entity = 1)
{
	$sql = "SELECT value FROM ".MAIN_DB_PREFIX."const";
	$sql .= " WHERE ".$db->decrypt('name')." LIKE 'MAIN_MODULE_MMIMAIL_HOOKS'";
	$sql .= " AND entity = ".((int) $entity);
	$resql = $db->query($sql);
	$raw = ($resql && ($obj = $db->fetch_object($resql))) ? (string) $obj->value : '';
	return mmimailParseStoredHooks($raw);
}

/**
 * Analyse la valeur stockée des hooks. Pure.
 *
 * @param  string $raw Valeur brute de la constante
 * @return array       Contextes, triés
 */
function mmimailParseStoredHooks($raw)
{
	$raw = trim((string) $raw);
	if ($raw === '' || $raw === '[]') {
		return array();
	}
	$decoded = json_decode($raw, true);
	if (!is_array($decoded)) {
		return array();
	}
	if (isset($decoded['data']) && is_array($decoded['data'])) {
		$decoded = $decoded['data'];
	}
	$out = array();
	foreach ($decoded as $h) {
		if (is_string($h) && $h !== '' && $h !== 'entity') {
			$out[] = $h;
		}
	}
	sort($out);
	return $out;
}

/**
 * Entrées de menu attendues par le descripteur, par leur URL.
 *
 * L'URL identifie une entrée mieux que son libellé : deux entrées partagent
 * souvent le même titre (une en haut, une à gauche), et le libellé est une clé
 * de traduction qui peut changer sans que l'entrée bouge.
 *
 * @param  object $module Instance du descripteur
 * @return array          URLs attendues, dédoublonnées
 */
function mmimailExpectedMenuUrls($module)
{
	$out = array();
	foreach ((array) $module->menu as $entry) {
		if (is_array($entry) && !empty($entry['url'])) {
			$out[] = (string) $entry['url'];
		}
	}

	return array_values(array_unique($out));
}

/**
 * Entrées de menu réellement enregistrées pour ce module.
 *
 * @param  DoliDB $db     Base
 * @param  int    $entity Entité
 * @return array          URLs présentes, dédoublonnées
 */
function mmimailStoredMenuUrls($db, $entity = 1)
{
	$out = array();
	$sql = "SELECT url FROM ".MAIN_DB_PREFIX."menu";
	$sql .= " WHERE module = 'mmimail' AND entity = ".((int) $entity);
	$resql = $db->query($sql);
	while ($resql && ($obj = $db->fetch_object($resql))) {
		$url = (string) $obj->url;
		if ($url !== '') {
			$out[] = $url;
		}
	}

	return array_values(array_unique($out));
}

/**
 * URL portée par une chaîne d'onglet, sans ses paramètres.
 *
 * Le format Dolibarr est « objet:+code:Titre:langs:condition:url », mais la
 * condition contient des « : » (`$user->rights->…`) et l'URL aussi. On prend
 * donc ce qui suit le dernier « :/ » — la seule marque fiable du début du chemin.
 *
 * @param  string $tab Chaîne d'onglet
 * @return string      Chemin relatif, ou '' si absent
 */
function mmimailTabTarget($tab)
{
	$tab = (string) $tab;
	$pos = strrpos($tab, ':/');
	if ($pos === false) {
		return '';
	}
	$url = substr($tab, $pos + 1);
	$q = strpos($url, '?');
	return $q === false ? $url : substr($url, 0, $q);
}

/**
 * Compare deux photos du descripteur. PURE — testée sans base ni disque.
 *
 * `$exists` est une fonction qui dit si un chemin d'onglet existe ; c'est ce qui
 * permet de détecter le vrai symptôme de RM3375 — un onglet vivant en base qui
 * mène à une page supprimée. Sans elle, un onglet « présent des deux côtés »
 * passerait pour sain alors qu'il renvoie une erreur à l'utilisateur.
 *
 * @param  array         $expectedTabs  Onglets du descripteur
 * @param  array         $storedTabs    Onglets en base
 * @param  array         $expectedHooks Contextes du descripteur
 * @param  array         $storedHooks   Contextes en base
 * @param  callable|null $exists        fn(string $path): bool
 * @return array                        Détail de l'écart
 */
function mmimailDescriptorCompare($expectedTabs, $storedTabs, $expectedHooks, $storedHooks, $exists = null, $expectedMenus = null, $storedMenus = null)
{
	$expectedTabs = array_values((array) $expectedTabs);
	$storedTabs = array_values((array) $storedTabs);

	$missing = array_values(array_diff($expectedTabs, $storedTabs));
	$stale = array_values(array_diff($storedTabs, $expectedTabs));

	$dead = array();
	if (is_callable($exists)) {
		foreach ($storedTabs as $tab) {
			$target = mmimailTabTarget($tab);
			if ($target !== '' && !call_user_func($exists, $target)) {
				$dead[] = $target;
			}
		}
		$dead = array_values(array_unique($dead));
	}

	$hooksExpected = array_values((array) $expectedHooks);
	$hooksStored = array_values((array) $storedHooks);
	$hooksMissing = array_values(array_diff($hooksExpected, $hooksStored));
	$hooksStale = array_values(array_diff($hooksStored, $hooksExpected));

	// Les MENUS (RM3333) : une entrée ajoutée au descripteur après l'activation
	// du module n'apparaît jamais, exactement comme un onglet. Le piège de
	// RM3375 avait un troisième endroit, que je n'avais pas couvert — le menu
	// du webmail manquait en base sans que l'outil le dise.
	$menusMissing = array();
	$menusStale = array();
	if ($expectedMenus !== null && $storedMenus !== null) {
		$menusMissing = array_values(array_diff((array) $expectedMenus, (array) $storedMenus));
		$menusStale = array_values(array_diff((array) $storedMenus, (array) $expectedMenus));
	}

	$drift = (!empty($missing) || !empty($stale) || !empty($dead)
		|| !empty($hooksMissing) || !empty($hooksStale)
		|| !empty($menusMissing) || !empty($menusStale));

	return array(
		'drift'          => $drift,
		'menus_expected' => (array) $expectedMenus,
		'menus_stored'   => (array) $storedMenus,
		'menus_missing'  => $menusMissing,
		'menus_stale'    => $menusStale,
		'tabs_expected'  => $expectedTabs,
		'tabs_stored'    => $storedTabs,
		'tabs_missing'   => $missing,
		'tabs_stale'     => $stale,
		'tabs_dead'      => $dead,
		'hooks_expected' => $hooksExpected,
		'hooks_stored'   => $hooksStored,
		'hooks_missing'  => $hooksMissing,
		'hooks_stale'    => $hooksStale,
	);
}

/**
 * Écart entre le descripteur et la base, pour ce module.
 *
 * @param  DoliDB $db     Base
 * @param  object $module Instance du descripteur
 * @param  int    $entity Entité
 * @return array          Détail de l'écart (cf. mmimailDescriptorCompare)
 */
function mmimailDescriptorDiff($db, $module, $entity = 1)
{
	$root = dirname(dirname(dirname(__FILE__)));   // htdocs/custom
	return mmimailDescriptorCompare(
		mmimailExpectedTabs($module),
		mmimailStoredTabs($db, $entity),
		mmimailExpectedHooks($module),
		mmimailStoredHooks($db, $entity),
		function ($path) use ($root) {
			return file_exists($root.$path);
		},
		mmimailExpectedMenuUrls($module),
		mmimailStoredMenuUrls($db, $entity)
	);
}

/**
 * Affiche un écart en clair, en disant ce que chaque ligne coûte.
 *
 * @param  array  $diff  Résultat de mmimailDescriptorCompare
 * @param  string $title Titre du bloc
 * @return void
 */
function mmimailDescriptorPrint($diff, $title = 'Descripteur')
{
	print '== '.$title." ==\n";
	print '  onglets : '.count($diff['tabs_stored']).' en base, '
		.count($diff['tabs_expected'])." attendu(s)\n";
	print '  hooks   : '.(count($diff['hooks_stored']) ? implode(', ', $diff['hooks_stored']) : '(aucun)')
		.' en base, '.(count($diff['hooks_expected']) ? implode(', ', $diff['hooks_expected']) : '(aucun)')
		." attendu(s)\n";
	if (isset($diff['menus_expected'])) {
		print '  menus   : '.count((array) $diff['menus_stored']).' en base, '
			.count((array) $diff['menus_expected'])." attendu(s)\n";
	}

	foreach ($diff['tabs_dead'] as $target) {
		print '  ✗ onglet vers une page INEXISTANTE : '.$target
			." — l'utilisateur tombe sur une erreur\n";
	}
	foreach ($diff['tabs_missing'] as $tab) {
		print '  ✗ onglet déclaré mais absent de la base : '.mmimailTabTarget($tab)."\n";
	}
	foreach ($diff['tabs_stale'] as $tab) {
		print '  ⚠ onglet en base que le descripteur ne déclare plus : '.mmimailTabTarget($tab)."\n";
	}
	foreach ($diff['hooks_missing'] as $h) {
		print '  ✗ hook déclaré mais inactif : '.$h
			." — le code existe et n'est jamais appelé\n";
	}
	foreach ($diff['hooks_stale'] as $h) {
		print '  ⚠ hook en base que le descripteur ne déclare plus : '.$h."\n";
	}
	foreach ((array) (isset($diff['menus_missing']) ? $diff['menus_missing'] : array()) as $u) {
		print '  ✗ entrée de menu déclarée mais absente de la base : '.$u
			." — la page existe et rien n'y mène\n";
	}
	foreach ((array) (isset($diff['menus_stale']) ? $diff['menus_stale'] : array()) as $u) {
		print '  ⚠ entrée de menu en base que le descripteur ne déclare plus : '.$u."\n";
	}
	if (empty($diff['drift'])) {
		print "  ✓ base conforme au descripteur\n";
	}
}

/**
 * Réécrit en base les onglets, hooks et menus du descripteur, puis relit.
 *
 * Partagé par `scripts/mmimail_refresh_descriptor.php` et la page de
 * maintenance (RM4214). Les droits attribués ne sont pas touchés : on ne
 * réécrit que ce que le descripteur déclare, pas ce que l'administrateur a
 * accordé.
 *
 * La relecture est faite en base, pas dans $conf : les constantes y sont mises
 * en cache pour la durée du processus, et une écriture acceptée n'est pas une
 * écriture appliquée.
 *
 * @param  DoliDB     $db     Base
 * @param  modMMIMail $module Descripteur
 * @param  int        $entity Entité
 * @return array              errors (int), error (string), after (diff relu)
 */
function mmimailDescriptorApply($db, $module, $entity = 1)
{
	$err = 0;
	$err += (int) $module->delete_tabs();
	$err += (int) $module->insert_tabs();
	$err += (int) $module->delete_module_parts();
	$err += (int) $module->insert_module_parts();
	$err += (int) $module->delete_menus();
	$err += (int) $module->insert_menus();

	return array(
		'errors' => $err,
		'error'  => (string) $module->error,
		'after'  => mmimailDescriptorDiff($db, $module, (int) $entity),
	);
}
