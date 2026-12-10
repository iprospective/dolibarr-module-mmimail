<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/test/cases/directory.test.php
 * \ingroup mmimail
 * \brief   Carnet d'adresses : recherche, déduplication, noms (RM3336).
 */

global $db;

$root = dirname(dirname(dirname(__FILE__)));
require_once $root.'/class/mmimaildirectory.class.php';

MmimailTestRun::group('Carnet — déduire un nom d\'une adresse');

// Le libellé de l'en-tête vaut toujours mieux que ce qu'on devine.
$n = MmimailDirectory::nameFrom('jd@x.fr', 'Jean Dupont');
MmimailTestRun::same('Jean', $n['firstname'], 'libellé « Jean Dupont » : prénom');
MmimailTestRun::same('Dupont', $n['lastname'], 'et nom');

// « Dupont, Jean » : les clients écrivent aussi dans cet ordre.
$n2 = MmimailDirectory::nameFrom('jd@x.fr', 'Dupont, Jean');
MmimailTestRun::same('Jean', $n2['firstname'], 'forme « Nom, Prénom » : prénom');
MmimailTestRun::same('Dupont', $n2['lastname'], 'et nom');

// Un prénom composé : le DERNIER mot est le nom.
$n3 = MmimailDirectory::nameFrom('x@x.fr', 'Jean Pierre Dupont');
MmimailTestRun::same('Jean Pierre', $n3['firstname'], 'prénom composé conservé');
MmimailTestRun::same('Dupont', $n3['lastname'], 'et le dernier mot fait le nom');

// Un seul mot : c'est un nom, pas un prénom.
$n4 = MmimailDirectory::nameFrom('x@x.fr', 'Durand');
MmimailTestRun::same('', $n4['firstname'], 'un seul mot : pas de prénom');
MmimailTestRun::same('Durand', $n4['lastname'], 'et il sert de nom');

// Faute de libellé, la partie locale de l'adresse.
$n5 = MmimailDirectory::nameFrom('jean.dupont@x.fr', '');
MmimailTestRun::same('Jean', $n5['firstname'], 'sans libellé : « jean.dupont » donne le prénom');
MmimailTestRun::same('Dupont', $n5['lastname'], 'et le nom, capitalisés');
$n6 = MmimailDirectory::nameFrom('marie-claire_martin@x.fr', '');
MmimailTestRun::same('Marie Claire', $n6['firstname'], 'tirets et soulignés font des séparateurs');
MmimailTestRun::same('Martin', $n6['lastname'], 'et le dernier mot le nom');

// Ce dont on ne peut rien tirer : un champ vide vaut mieux qu'un nom inventé.
foreach (array('12345@x.fr', '@x.fr', 'x@', '') as $muet) {
	$r = MmimailDirectory::nameFrom($muet, '');
	MmimailTestRun::ok(is_array($r) && isset($r['lastname']),
		'adresse muette « '.$muet.' » : rend une structure sans lever');
}
$chiffres = MmimailDirectory::nameFrom('12345@x.fr', '');
MmimailTestRun::same('', $chiffres['lastname'], 'une partie locale numérique ne donne pas de nom');

// Un libellé qui est en fait une adresse ne doit pas devenir un nom.
$n7 = MmimailDirectory::nameFrom('jean.dupont@x.fr', 'jean.dupont@x.fr');
MmimailTestRun::same('Dupont', $n7['lastname'],
	'un libellé qui répète l\'adresse est ignoré au profit de la partie locale');

MmimailTestRun::group('Carnet — pas deux fois la même adresse');

// Une adresse peut être sur un contact ET sur son tiers. On garde le contact :
// écrire à une personne vaut mieux qu'écrire à une société.
$lignes = array(
	array('email' => 'contact@acme.fr', 'label' => 'ACME SARL', 'type' => 'societe', 'id' => 1),
	array('email' => 'contact@acme.fr', 'label' => 'Jean Dupont', 'type' => 'socpeople', 'id' => 7),
	array('email' => 'autre@acme.fr', 'label' => 'Marie', 'type' => 'socpeople', 'id' => 8),
);
$propre = MmimailDirectory::dedupe($lignes);
MmimailTestRun::same(2, count($propre), 'deux adresses distinctes restent');
$parEmail = array();
foreach ($propre as $l) {
	$parEmail[$l['email']] = $l['type'];
}
MmimailTestRun::same('socpeople', $parEmail['contact@acme.fr'],
	'le CONTACT est retenu plutôt que le tiers : on écrit à une personne');

// La casse ne doit pas créer deux entrées.
$casse = MmimailDirectory::dedupe(array(
	array('email' => 'X@Acme.FR', 'label' => 'A', 'type' => 'societe', 'id' => 1),
	array('email' => 'x@acme.fr', 'label' => 'B', 'type' => 'socpeople', 'id' => 2),
));
MmimailTestRun::same(1, count($casse), 'la casse ne crée pas de doublon');
MmimailTestRun::same(array(), MmimailDirectory::dedupe(array()), 'aucune ligne : rien');
MmimailTestRun::same(array(), MmimailDirectory::dedupe(array(array('label' => 'sans email'))),
	'une ligne sans adresse est écartée');

MmimailTestRun::group('Carnet — la recherche');

$carnet = new MmimailDirectory($db);
// Sous deux caractères, toute la base remonterait.
MmimailTestRun::same(array(), $carnet->search('a'), 'un seul caractère : on ne cherche pas');
MmimailTestRun::same(array(), $carnet->search(''), 'ni une chaîne vide');
MmimailTestRun::same(array(), $carnet->search('  '), 'ni des espaces');

// Une recherche réelle, sur une base qui contient des contacts.
$r = $db->query("SELECT lastname FROM ".MAIN_DB_PREFIX."socpeople WHERE email <> '' AND LENGTH(lastname) > 3 LIMIT 1");
if ($r && ($o = $db->fetch_object($r))) {
	$terme = substr((string) $o->lastname, 0, 4);
	$res = $carnet->search($terme, 5);
	MmimailTestRun::ok(is_array($res), 'la recherche rend un tableau');
	MmimailTestRun::ok(!empty($res), 'et trouve le contact dont on a pris le nom : '.$terme);
	foreach ($res as $l) {
		MmimailTestRun::ok(!empty($l['email']) && strpos($l['email'], '@') !== false,
			'chaque résultat porte une adresse exploitable');
		MmimailTestRun::ok(isset($l['type']) && in_array($l['type'], array('socpeople', 'societe', 'user'), true),
			'et un type connu : '.$l['type']);
		MmimailTestRun::ok(array_key_exists('hint', $l),
			'avec de quoi le distinguer d\'un homonyme');
		break;
	}
}

MmimailTestRun::group('Carnet — ne jamais dupliquer un contact');

$admin = new User($db);
$admin->fetch(1);
$r = $db->query("SELECT email FROM ".MAIN_DB_PREFIX."socpeople WHERE email <> '' LIMIT 1");
if ($r && ($o = $db->fetch_object($r))) {
	$res = $carnet->createContact($admin, (string) $o->email, 'Test Doublon');
	MmimailTestRun::same(-1, $res, 'créer un contact sur une adresse déjà prise est REFUSÉ');
	MmimailTestRun::ok(strpos($carnet->error, 'déjà cette adresse') !== false,
		'et la raison dit quelle fiche la porte déjà');
}
MmimailTestRun::same(-1, $carnet->createContact($admin, 'pas-une-adresse'),
	'une adresse inexploitable est refusée');
MmimailTestRun::same(-1, $carnet->createContact($admin, ''), 'une adresse vide aussi');
