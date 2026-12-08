<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/test/cases/folders.test.php
 * \ingroup mmimail
 * \brief   Arborescence des dossiers du webmail (RM3333).
 *
 * Trois pièges, tous rencontrés sur la boîte pilote, et tous invisibles à l'œil
 * si on se contente d'un tri alphabétique :
 *   - la collecte connaît « Sent/2024 » sans rien savoir de « Sent » : la
 *     branche doit exister quand même, sinon le dossier annuel n'apparaît pas ;
 *   - replier un parent ne doit pas faire disparaître ses messages du compte ;
 *   - les dossiers spéciaux doivent rester groupés en tête, comme dans tout
 *     client de messagerie, et non dispersés dans l'ordre alphabétique.
 */

global $db, $user;

$root = dirname(dirname(dirname(__FILE__)));
require_once $root.'/class/mmimailfolders.class.php';

MmimailTestRun::group('Arborescence des dossiers');

// Le cas réel de la boîte pilote : des dossiers annuels sans leur parent.
$plat = array(
	array('folder' => 'INBOX/2025', 'total' => 305, 'unread' => 12),
	array('folder' => 'Sent/2023', 'total' => 559, 'unread' => 0),
	array('folder' => 'Sent/2024', 'total' => 2067, 'unread' => 0),
	array('folder' => 'Sent/2025', 'total' => 875, 'unread' => 3),
	array('folder' => 'Spam', 'total' => 25, 'unread' => 25),
	array('folder' => 'Trash', 'total' => 56, 'unread' => 1),
);
$arbre = MmimailFolders::buildTree($plat, '/');
$chemins = array_column($arbre, 'path');

MmimailTestRun::ok(in_array('Sent', $chemins, true),
	'le parent « Sent » est créé alors que la collecte ne le connaît pas');
MmimailTestRun::ok(in_array('INBOX', $chemins, true), 'et « INBOX » aussi');
MmimailTestRun::same(8, count($arbre), 'six dossiers connus plus deux parents déduits');

$parSon = array();
foreach ($arbre as $n) {
	$parSon[$n['path']] = $n;
}
MmimailTestRun::same(false, $parSon['Sent']['own'],
	'un parent déduit est marqué comme n\'ayant rien en propre');
MmimailTestRun::same(0, $parSon['Sent']['total'], 'et son compteur propre est à zéro');
MmimailTestRun::same(true, $parSon['Sent/2024']['own'], 'un dossier réel est marqué comme tel');
MmimailTestRun::same(2067, $parSon['Sent/2024']['total'], 'avec son compteur');
MmimailTestRun::same(0, $parSon['Sent']['depth'], 'la profondeur de « Sent » est 0');
MmimailTestRun::same(1, $parSon['Sent/2024']['depth'], 'celle de « Sent/2024 » est 1');

// Les cumuls : replier « Sent » ne doit pas cacher 3 501 messages.
$cumul = MmimailFolders::withSubtotals($arbre, '/');
$parCumul = array();
foreach ($cumul as $n) {
	$parCumul[$n['path']] = $n;
}
MmimailTestRun::same(3501, $parCumul['Sent']['total_tree'],
	'« Sent » replié totalise ses trois années (559 + 2067 + 875)');
MmimailTestRun::same(3, $parCumul['Sent']['unread_tree'], 'et cumule les non-lus');
MmimailTestRun::same(2067, $parCumul['Sent/2024']['total_tree'],
	'une feuille ne cumule que ses propres messages');
MmimailTestRun::same(305, $parCumul['INBOX']['total_tree'], 'INBOX cumule son année');
MmimailTestRun::same(25, $parCumul['Spam']['total_tree'], 'un dossier sans enfant est inchangé');

// Un préfixe partiel ne doit PAS être compté comme un enfant : « Sentinelle »
// n'appartient pas à « Sent ». Sans le séparateur dans la comparaison, un
// strpos() naïf les confond.
$piege = MmimailFolders::withSubtotals(
	MmimailFolders::buildTree(array(
		array('folder' => 'Sent', 'total' => 1, 'unread' => 0),
		array('folder' => 'Sentinelle', 'total' => 100, 'unread' => 0),
	), '/'), '/');
foreach ($piege as $n) {
	if ($n['path'] === 'Sent') {
		MmimailTestRun::same(1, $n['total_tree'],
			'« Sentinelle » n\'est pas comptée dans « Sent » — le séparateur compte');
	}
}

MmimailTestRun::group('Ordre d\'affichage des dossiers');

MmimailTestRun::ok(MmimailFolders::compare('Sent', 'Sent/2024', '/') < 0,
	'un parent passe avant ce qu\'il contient');
MmimailTestRun::ok(MmimailFolders::compare('Sent/2023', 'Sent/2024', '/') < 0,
	'les années se suivent');
MmimailTestRun::ok(MmimailFolders::compare('INBOX', 'Sent', '/') < 0,
	'la boîte de réception passe en premier');
MmimailTestRun::ok(MmimailFolders::compare('Sent', 'Trash', '/') < 0,
	'la corbeille passe après les envois');
// Les dossiers SPÉCIAUX passent avant les dossiers personnels, comme dans
// Roundcube ou Thunderbird : réception, brouillons, envoyés, indésirables,
// corbeille, PUIS le classement. J'avais d'abord écrit l'inverse dans ce test —
// le code avait raison, pas moi.
MmimailTestRun::ok(MmimailFolders::compare('Trash', 'Clients', '/') < 0,
	'la corbeille reste groupée avec les dossiers spéciaux, avant le classement');
MmimailTestRun::ok(MmimailFolders::compare('Clients', 'Fournisseurs', '/') < 0,
	'deux dossiers ordinaires restent alphabétiques');
MmimailTestRun::same(0, MmimailFolders::compare('Sent', 'Sent', '/'),
	'un dossier est égal à lui-même');
MmimailTestRun::ok(MmimailFolders::specialRank('INBOX') < MmimailFolders::specialRank('Clients'),
	'un dossier spécial est mieux classé qu\'un dossier ordinaire');
MmimailTestRun::same(MmimailFolders::specialRank('inbox'), MmimailFolders::specialRank('INBOX'),
	'la casse n\'entre pas en jeu pour les dossiers spéciaux');

// L'ordre final, sur le cas réel.
MmimailTestRun::same(
	array('INBOX', 'INBOX/2025', 'Sent', 'Sent/2023', 'Sent/2024', 'Sent/2025', 'Spam', 'Trash'),
	array_column($arbre, 'path'),
	'l\'arbre complet sort dans l\'ordre attendu');

MmimailTestRun::group('Dossiers — cas limites');

MmimailTestRun::same(array(), MmimailFolders::buildTree(array(), '/'), 'aucune entrée : arbre vide');
MmimailTestRun::same(array(), MmimailFolders::buildTree(null, '/'), 'entrée nulle : arbre vide');
$vide = MmimailFolders::buildTree(array(array('folder' => ''), array('folder' => 'A')), '/');
MmimailTestRun::same(1, count($vide), 'un nom de dossier vide est ignoré');

// Un séparateur différent (Courier utilise le point) doit être respecté.
$point = MmimailFolders::buildTree(array(array('folder' => 'INBOX.Sent.2024', 'total' => 5)), '.');
MmimailTestRun::same(3, count($point), 'séparateur « . » : trois niveaux reconnus');
MmimailTestRun::same('2024', $point[2]['name'], 'et le dernier segment est le nom affiché');

// Un séparateur vide ne doit pas tout casser : on retombe sur « / ».
$defaut = MmimailFolders::buildTree(array(array('folder' => 'Sent/2024', 'total' => 1)), '');
MmimailTestRun::same(2, count($defaut), 'séparateur vide : on retombe sur « / »');

MmimailTestRun::group('Dossiers — lecture réelle et droits');

$folders = new MmimailFolders($db);
$admin = new User($db);
$admin->fetch(1);
$admin->getrights();
MmimailAcl::resetCache();
$reel = $folders->tree($admin, 0);
MmimailTestRun::ok(is_array($reel), 'l\'arbre se lit sur la base');
MmimailTestRun::ok(!empty($reel), 'et la boîte pilote a des dossiers');
foreach ($reel as $n) {
	foreach (array('name', 'path', 'depth', 'total', 'unread', 'total_tree') as $k) {
		MmimailTestRun::ok(isset($n[$k]), 'chaque nœud porte « '.$k.' »');
	}
	break;
}
MmimailTestRun::same('/', $folders->separator(0), 'le séparateur du compte est lu');

// Le filtre de droits s'applique aussi à l'arborescence : sans boîte autorisée,
// on ne doit pas même apprendre les NOMS des dossiers.
$sansDroit = new User($db);
$sansDroit->id = 0;
$sansDroit->admin = 0;
$sansDroit->rights = new stdClass();
MmimailAcl::resetCache();
MmimailTestRun::same(array(), $folders->tree($sansDroit, 0),
	'sans boîte autorisée, aucun dossier n\'est révélé');
MmimailAcl::resetCache();

MmimailTestRun::group('Dossiers — les accents, encodés en UTF-7 modifié par IMAP');

// IMAP n'encode pas les noms en UTF-8 mais en UTF-7 MODIFIÉ (RFC 3501 §5.1.3) :
// « é » s'y écrit « &AOk- ». Un dossier « Asso Bénévolat » arrivait donc du
// serveur sous la forme « Asso B&AOk-n&AOk-volat », et s'affichait tel quel.
// Signalé par le demandeur sur sa propre boîte.
MmimailTestRun::same('Asso Bénévolat', MmimailFolders::displayName('Asso B&AOk-n&AOk-volat'),
	'deux « é » dans un même nom');
MmimailTestRun::same('Relevé', MmimailFolders::displayName('Relev&AOk-'), 'un « é » final');
MmimailTestRun::same('Envoyés', MmimailFolders::displayName('Envoy&AOk-s'), '« Envoyés »');
MmimailTestRun::same('Café', MmimailFolders::displayName('Caf&AOk-'), 'un mot court');

// Le chemin complet, séparateurs compris.
MmimailTestRun::same('INBOX.01 - Clients.Asso Bénévolat',
	MmimailFolders::displayName('INBOX.01 - Clients.Asso B&AOk-n&AOk-volat'),
	'un chemin entier est décodé, séparateurs conservés');

// Ce qui n'est pas encodé doit sortir INTACT : c'est la grande majorité des
// dossiers, et une conversion hasardeuse les abîmerait.
foreach (array('INBOX', 'INBOX.01 - Clients', 'Sent', 'INBOX.40 - Newsletters',
	'Clients/Durand', '') as $nu) {
	MmimailTestRun::same($nu, MmimailFolders::displayName($nu),
		'laissé intact : '.($nu !== '' ? $nu : '(chaîne vide)'));
}

// Une séquence invalide ne doit pas vider le nom : illisible vaut mieux que rien.
$casse = MmimailFolders::displayName('Dossier &INVALIDE');
MmimailTestRun::ok($casse !== '' && is_string($casse),
	'une séquence douteuse rend quand même un nom, jamais une chaîne vide');

// Et surtout : le CHEMIN reste la clé technique, non décodée. Le décoder en
// base casserait toutes les commandes IMAP (SELECT, EXAMINE, MOVE).
$src = file_get_contents(dirname(dirname(dirname(__FILE__))).'/class/mmimailfolders.class.php');
$i = strpos($src, "'name' => self::displayName(");
MmimailTestRun::ok($i !== false, 'l\'arbre décode le NOM affiché');
$ligne = substr($src, $i, 120);
MmimailTestRun::ok(strpos($ligne, "'path' => \$courant") !== false,
	'et garde le CHEMIN brut à côté — c\'est lui qu\'IMAP attend');
