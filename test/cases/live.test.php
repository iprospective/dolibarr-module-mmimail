<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/test/cases/live.test.php
 * \ingroup mmimail
 * \brief   Vue live IMAP : pagination et correspondants inconnus (RM4099).
 */

global $db;

$root = dirname(dirname(dirname(__FILE__)));
require_once $root.'/class/mmimaillive.class.php';

MmimailTestRun::group('Vue live — paginer sur la POSITION, pas sur l\'UID');

// Les UID ont des trous : un message effacé en laisse un. « UID 100 à 150 » ne
// donne donc pas cinquante messages, alors que « les cinquante derniers » en
// donne toujours cinquante.
$p0 = MmimailLive::windowFor(1000, 0, 50);
MmimailTestRun::same(951, $p0['from'], 'page 0 : commence au 951e');
MmimailTestRun::same(1000, $p0['to'], 'et finit au dernier — les plus récents d\'abord');

$p1 = MmimailLive::windowFor(1000, 1, 50);
MmimailTestRun::same(901, $p1['from'], 'page 1 : les cinquante précédents');
MmimailTestRun::same(950, $p1['to'], 'sans chevauchement avec la page 0');

// Dernière page partielle : un dossier de 1000 messages par 300 donne 100 au
// dernier écran, pas une fenêtre qui descend sous 1.
$dernier = MmimailLive::windowFor(1000, 3, 300);
MmimailTestRun::same(1, $dernier['from'], 'la dernière page s\'arrête au premier message');
MmimailTestRun::same(100, $dernier['to'], 'et ne contient que ce qui reste');

// Au-delà de la fin : rien, pas une fenêtre négative.
MmimailTestRun::same(array(), MmimailLive::windowFor(100, 5, 50), 'page au-delà de la fin : vide');
MmimailTestRun::same(array(), MmimailLive::windowFor(0, 0, 50), 'dossier vide : vide');

// Un dossier plus petit qu'une page.
$petit = MmimailLive::windowFor(7, 0, 50);
MmimailTestRun::same(1, $petit['from'], 'petit dossier : du premier');
MmimailTestRun::same(7, $petit['to'], 'au dernier');

// Garde-fous : des valeurs absurdes ne doivent pas produire de fenêtre absurde.
$neg = MmimailLive::windowFor(-5, 0, 50);
MmimailTestRun::same(array(), $neg, 'un nombre de messages négatif ne donne rien');
$l0 = MmimailLive::windowFor(100, 0, 0);
MmimailTestRun::ok(!empty($l0) && $l0['to'] === 100, 'une taille de page nulle est ramenée à 1');

MmimailTestRun::group('Vue live — les correspondants inconnus, par domaine');

// Ce qui est DÉJÀ rattaché, ou couvert par un domaine déclaré, n'est pas un
// inconnu : c'est tout l'intérêt de la vue.
$lignes = array(
	array('from' => 'a@eoris.fr', 'linked' => array(), 'domain_soc' => 0),
	array('from' => 'b@eoris.fr', 'linked' => array(), 'domain_soc' => 0),
	array('from' => 'c@eoris.fr', 'linked' => array(), 'domain_soc' => 0),
	array('from' => 'un@plateforme.com', 'linked' => array(), 'domain_soc' => 0),
	array('from' => 'un@plateforme.com', 'linked' => array(), 'domain_soc' => 0),
	array('from' => 'un@plateforme.com', 'linked' => array(), 'domain_soc' => 0),
	array('from' => 'un@plateforme.com', 'linked' => array(), 'domain_soc' => 0),
	array('from' => 'client@connu.fr', 'linked' => array(array('element_type' => 'societe', 'fk_element' => 3)), 'domain_soc' => 0),
	array('from' => 'x@declare.fr', 'linked' => array(), 'domain_soc' => 12),
);
$inconnus = MmimailLive::unknownByDomain($lignes);

MmimailTestRun::ok(!isset($inconnus['connu.fr']),
	'une adresse déjà rattachée n\'est pas un inconnu');
MmimailTestRun::ok(!isset($inconnus['declare.fr']),
	'un domaine déjà déclaré non plus');
MmimailTestRun::ok(isset($inconnus['eoris.fr']), 'eoris.fr est un inconnu');
MmimailTestRun::ok(isset($inconnus['plateforme.com']), 'plateforme.com aussi');

// LE tri qui compte : une entreprise se reconnaît à ce que PLUSIEURS personnes
// y écrivent. Une plateforme envoie beaucoup depuis une seule adresse.
$ordre = array_keys($inconnus);
MmimailTestRun::same('eoris.fr', $ordre[0],
	'3 adresses distinctes passent devant 4 messages d\'une seule : c\'est le signe d\'une entreprise');
MmimailTestRun::same(3, count($inconnus['eoris.fr']['adresses']), 'eoris.fr : 3 adresses');
MmimailTestRun::same(1, count($inconnus['plateforme.com']['adresses']), 'plateforme.com : 1 seule');
MmimailTestRun::same(4, $inconnus['plateforme.com']['messages'], 'mais 4 messages');

// Robustesse.
MmimailTestRun::same(array(), MmimailLive::unknownByDomain(array()), 'aucune ligne : rien');
$sales = MmimailLive::unknownByDomain(array(
	array('from' => '', 'linked' => array(), 'domain_soc' => 0),
	array('from' => 'pas-une-adresse', 'linked' => array(), 'domain_soc' => 0),
	array('linked' => array(), 'domain_soc' => 0),
));
MmimailTestRun::same(array(), $sales, 'des adresses inexploitables ne créent pas de domaine');

MmimailTestRun::group('Vue live — elle ne doit RIEN écrire');

$src = file_get_contents($root.'/class/mmimaillive.class.php');
MmimailTestRun::ok(strpos($src, 'examineFolder(') !== false,
	'le dossier est ouvert en EXAMINE, donc en lecture seule');
MmimailTestRun::ok(strpos($src, 'selectFolder(') === false,
	'et jamais en SELECT, qui autoriserait le serveur à modifier les drapeaux');
MmimailTestRun::ok(strpos($src, 'BODY.PEEK[HEADER]') !== false,
	'les en-têtes sont lus avec PEEK : regarder ne marque pas comme lu');
foreach (array('INSERT INTO', 'UPDATE ', 'DELETE FROM', '->store(', '->appendMessage(') as $ecriture) {
	MmimailTestRun::ok(strpos($src, $ecriture) === false,
		'aucune écriture : « '.trim($ecriture).' » absent');
}
