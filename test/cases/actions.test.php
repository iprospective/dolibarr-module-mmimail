<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/test/cases/actions.test.php
 * \ingroup mmimail
 * \brief   Actions du webmail : garde-fous et contrôle d'accès (RM3334).
 *
 * Ces actions écrivent dans le courrier de quelqu'un. Ce qui est vérifié ici
 * est donc d'abord ce qu'elles REFUSENT de faire : poser un drapeau non prévu,
 * effacer définitivement, agir sur une boîte qu'on n'a pas le droit de lire.
 */

global $db, $user;

$root = dirname(dirname(dirname(__FILE__)));
require_once $root.'/class/mmimailactions.class.php';

MmimailTestRun::group('Actions — la liste blanche des drapeaux');

MmimailTestRun::same('\\Seen', MmimailActions::flagToImap('seen'), 'seen est géré');
MmimailTestRun::same('\\Flagged', MmimailActions::flagToImap('flagged'), 'flagged est géré');
MmimailTestRun::same('\\Answered', MmimailActions::flagToImap('answered'), 'answered est géré');
MmimailTestRun::same('\\Seen', MmimailActions::flagToImap('  SEEN  '),
	'la casse et les espaces ne contournent pas la liste');

// Le garde-fou central du ticket : « aucune action ne provoque d'effacement
// définitif non demandé ». \Deleted n'est pas posable depuis le webmail.
MmimailTestRun::same('', MmimailActions::flagToImap('deleted'),
	'\\Deleted n\'est PAS posable : supprimer passe par la Corbeille');
MmimailTestRun::same('', MmimailActions::flagToImap('Deleted'), 'même avec une majuscule');
MmimailTestRun::same('', MmimailActions::flagToImap('\\Deleted'), 'même sous sa forme IMAP');
MmimailTestRun::same('', MmimailActions::flagToImap('recent'), 'un drapeau inconnu est refusé');
MmimailTestRun::same('', MmimailActions::flagToImap(''), 'une chaîne vide est refusée');
MmimailTestRun::ok(!in_array('\\Deleted', MmimailActions::FLAGS, true),
	'\\Deleted n\'est pas dans la liste blanche');

MmimailTestRun::group('Actions — la colonne correspondante');

MmimailTestRun::same('flag_seen', MmimailActions::flagToColumn('seen'), 'seen → flag_seen');
MmimailTestRun::same('flag_flagged', MmimailActions::flagToColumn('flagged'), 'flagged → flag_flagged');
MmimailTestRun::same('', MmimailActions::flagToColumn('deleted'),
	'pas de colonne pour un drapeau refusé — donc pas de SQL construit avec');
// Une colonne est injectée telle quelle dans la requête : elle NE DOIT venir
// que de la liste blanche, jamais d'un paramètre.
foreach (array('seen; DROP TABLE x', 'seen OR 1=1', '../seen') as $vilain) {
	MmimailTestRun::same('', MmimailActions::flagToColumn($vilain),
		'une tentative d\'injection ne produit aucune colonne : '.substr($vilain, 0, 16));
}

MmimailTestRun::group('Actions — aucun effacement définitif dans le code');

$src = file_get_contents($root.'/class/mmimailactions.class.php');
MmimailTestRun::ok(strpos($src, '->expunge(') === false,
	'expunge() n\'est jamais appelé — c\'est lui qui perdrait les messages');
MmimailTestRun::ok(strpos($src, 'deleteMessage') === false,
	'aucune suppression directe de message');

MmimailTestRun::group('Actions — contrôle d\'accès à l\'emplacement');

$actions = new MmimailActions($db);
MmimailAcl::resetCache();

// Un utilisateur sans droit n'obtient aucun emplacement, donc aucune action.
$sansDroit = new User($db);
$sansDroit->id = 0;
$sansDroit->admin = 0;
$sansDroit->rights = new stdClass();

$r = $db->query("SELECT rowid FROM ".MAIN_DB_PREFIX."mmimail_location LIMIT 1");
if ($r && ($o = $db->fetch_object($r))) {
	$id = (int) $o->rowid;
	MmimailTestRun::same(null, $actions->location($sansDroit, $id),
		'sans droit : l\'emplacement n\'est pas même lisible');
	MmimailTestRun::same(-1, $actions->setFlag($sansDroit, $id, 'seen', true),
		'sans droit : poser un drapeau est refusé');
	MmimailTestRun::same(-1, $actions->trash($sansDroit, $id),
		'sans droit : mettre à la corbeille est refusé');

	// Et l'administrateur, lui, voit bien l'emplacement — sinon le test
	// précédent ne prouverait rien (il pourrait échouer pour une autre raison).
	$admin = new User($db);
	$admin->fetch(1);
	$admin->getrights();
	MmimailAcl::resetCache();
	MmimailTestRun::ok($actions->location($admin, $id) !== null,
		'l\'administrateur, lui, lit bien cet emplacement');
}
MmimailAcl::resetCache();

MmimailTestRun::group('Actions — un emplacement inexistant');

$admin2 = new User($db);
$admin2->fetch(1);
$admin2->getrights();
MmimailAcl::resetCache();
MmimailTestRun::same(null, $actions->location($admin2, 999999999),
	'un identifiant qui n\'existe pas ne donne rien, même en administrateur');
MmimailTestRun::same(-1, $actions->setFlag($admin2, 999999999, 'seen', true),
	'et aucune action ne s\'y applique');
MmimailTestRun::same(-1, $actions->setFlag($admin2, 999999999, 'deleted', true),
	'le drapeau est refusé AVANT même de chercher l\'emplacement');
MmimailAcl::resetCache();

MmimailTestRun::group('Actions — readableLocation porte les drapeaux');

// Le webmail s'en sert pour choisir entre « marquer lu » et « marquer non lu ».
// Sans ces colonnes le bouton affichait toujours le même libellé — défaut
// trouvé en branchant l'interface, pas par le hasard.
$aclD = new MmimailAcl($db);
MmimailAcl::resetCache();
$adminD = new User($db);
$adminD->fetch(1);
$adminD->getrights();
$r = $db->query("SELECT fk_message FROM ".MAIN_DB_PREFIX."mmimail_location LIMIT 1");
if ($r && ($o = $db->fetch_object($r))) {
	$loc = $aclD->readableLocation($adminD, (int) $o->fk_message);
	MmimailTestRun::ok($loc !== null, 'un emplacement lisible est bien rendu');
	if ($loc !== null) {
		foreach (array('flag_seen', 'flag_flagged', 'flag_answered', 'flag_draft') as $c) {
			MmimailTestRun::ok(property_exists($loc, $c), $c.' est présent');
		}
		MmimailTestRun::ok(property_exists($loc, 'rowid'),
			'et rowid, dont les actions ont besoin pour viser l\'emplacement');
	}
}
MmimailAcl::resetCache();
