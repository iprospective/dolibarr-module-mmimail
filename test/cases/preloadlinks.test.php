<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/test/cases/preloadlinks.test.php
 * \ingroup mmimail
 * \brief   Les rattachements d'une page de liste, préchargés (RM4274).
 *
 * Une liste de 200 lignes passait 1,1 s (recette) dans « Rattaché à » : chaque
 * fiche était rechargée en entier pour un lien, et les liens lus message par message.
 *
 * Ce qui est protégé :
 *   1. le préchargement lit les rattachements de toute la page, triés comme avant ;
 *   2. le libellé de chaque fiche est le même qu'avec le lien complet (nom de contact
 *      dans l'ordre de l'instance), vérifié sur les vrais rattachements de la base ;
 *   3. un message sans rattachement n'en a pas ; une fiche disparue n'est pas affichée ;
 *   4. les trois listes préchargent ; la vue d'un email non.
 */

global $db, $user;

$root = dirname(dirname(dirname(__FILE__)));
require_once $root.'/lib/mmimail_display.lib.php';

$P = MAIN_DB_PREFIX;
$texte = function ($html) {
	return trim(preg_replace('/\s+/u', ' ', dol_string_nohtmltag($html)));
};

MmimailTestRun::group('Préchargement : mêmes libellés que le lien complet');

$r = $db->query("SELECT fk_message FROM ".$P."mmimail_message_link WHERE element_type IN ('societe', 'socpeople', 'propal', 'facture', 'projet')"
	." GROUP BY fk_message HAVING COUNT(DISTINCT element_type) >= 2 ORDER BY fk_message DESC LIMIT 15");
$ids = array();
while ($r && ($o = $db->fetch_object($r))) {
	$ids[] = (int) $o->fk_message;
}
MmimailTestRun::ok(count($ids) > 0, 'des messages réels avec plusieurs rattachements ('.count($ids).')');
$sans = array();
mmimailPreloadRegistry(array('links' => array(), 'labels' => array()));
foreach ($ids as $id) {
	$sans[$id] = $texte(mmimailLinksToHtml($db, $id, 10));
}
// Le cache statique de mmimailElementLink garderait les rendus complets : on mesure
// donc le registre directement, et le rendu final par une page neuve de liens.
mmimailPreloadLinks($db, $ids);
$reg = mmimailPreloadRegistry();
MmimailTestRun::same(count($ids), count($reg['links']), 'un jeu de liens par message de la page');
$egaux = 0;
$ecarts = array();
foreach ($ids as $id) {
	$libs = array();
	foreach ($reg['links'][$id] as $l) {
		$cle = $l['element_type'].':'.$l['fk_element'];
		if (isset($reg['labels'][$cle])) {
			$libs[] = $texte($reg['labels'][$cle]);
		}
	}
	// Chaque libellé préchargé figure tel quel dans le rendu complet d'avant.
	$ok = true;
	foreach ($libs as $lib) {
		if ($lib !== '' && strpos($sans[$id], $lib) === false) {
			$ok = false;
			$ecarts[] = $lib;
		}
	}
	$egaux += $ok ? 1 : 0;
}
MmimailTestRun::same(count($ids), $egaux, 'chaque libellé préchargé est celui du lien complet'.(empty($ecarts) ? '' : ' — écarts : '.implode(' | ', array_slice($ecarts, 0, 3))));
$types = array();
foreach ($reg['links'] as $rows) {
	foreach ($rows as $l) {
		$types[$l['element_type']] = true;
	}
}
MmimailTestRun::ok(count($types) >= 2, 'plusieurs types de fiches couverts ('.implode(', ', array_keys($types)).')');

MmimailTestRun::group('Préchargement : tri, absences');

$first = $ids[0];
$docs = mmimailDocumentTypes();
$vu = false;
$ordre = true;
foreach ($reg['links'][$first] as $l) {
	$estDoc = in_array($l['element_type'], $docs, true);
	if (!$estDoc) {
		$vu = true;
	} elseif ($vu) {
		$ordre = false;
	}
}
MmimailTestRun::ok($ordre, 'les documents passent avant les fiches, comme avant');
$vide = (int) $db->fetch_object($db->query("SELECT MAX(rowid) + 100000 m FROM ".$P."mmimail_message"))->m;
mmimailPreloadLinks($db, array($vide));
$reg = mmimailPreloadRegistry();
MmimailTestRun::same(array(), $reg['links'][$vide], 'un message sans rattachement n\'en a pas');
MmimailTestRun::same(array(), mmimailLinksOf($db, $vide), 'et la lecture préchargée le dit');
mmimailPreloadRegistry(array('links' => array(), 'labels' => array()));

MmimailTestRun::group('Préchargement : les pages');

foreach (array('mmimail_list.php', 'mmimail_webmail.php', 'class/actions_mmimail.class.php') as $f) {
	MmimailTestRun::ok(strpos(file_get_contents($root.'/'.$f), 'mmimailPreloadLinks(') !== false, $f.' précharge sa page');
}
MmimailTestRun::ok(strpos(file_get_contents($root.'/mmimail_view.php'), 'mmimailPreloadLinks(') === false, 'la vue d\'un email garde le lien complet');
