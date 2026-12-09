<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/test/cases/archive.test.php
 * \ingroup mmimail
 * \brief   Archivage annuel : dossiers cibles et garde-fous (RM3338).
 *
 * L'archivage est l'opération la moins réversible du module : elle déplace des
 * centaines de messages dans la messagerie de quelqu'un. Ce qui est vérifié ici
 * est donc surtout ce qu'elle refuse de faire.
 */

global $db;

$root = dirname(dirname(dirname(__FILE__)));
require_once $root.'/class/mmimailarchive.class.php';

MmimailTestRun::group('Archivage — le dossier cible');

// Un REÇU va à la racine : on cherche « mes archives de 2023 » sans se souvenir
// du dossier d'origine.
MmimailTestRun::same('Archives/2023', MmimailArchive::targetFolder(2023, '/', false),
	'un reçu va sous Archives/AAAA');
// Un ENVOYÉ reste sous les Envoyés : on le cherche là.
MmimailTestRun::same('Sent/2023', MmimailArchive::targetFolder(2023, '/', true, 'Sent'),
	'un envoyé va sous le dossier d\'envois');
MmimailTestRun::same('Elements envoyes/2023',
	MmimailArchive::targetFolder(2023, '/', true, 'Elements envoyes'),
	'quel que soit le nom de ce dossier');

// Le séparateur du serveur, pas celui qu'on suppose : Dovecot et Courier
// utilisent le point, et composer « Archives/2023 » créerait un dossier au nom
// littéral « Archives/2023 ».
MmimailTestRun::same('Archives.2023', MmimailArchive::targetFolder(2023, '.', false),
	'le séparateur « . » est respecté');
MmimailTestRun::same('INBOX.Sent.2023', MmimailArchive::targetFolder(2023, '.', true, 'INBOX.Sent'),
	'et sur un chemin déjà hiérarchique');
MmimailTestRun::same('Archives/2023', MmimailArchive::targetFolder(2023, '', false),
	'séparateur absent : « / » par défaut');

// Les dates d'en-tête fantaisistes existent : il ne faut pas créer de dossier
// « Archives/1899 » ni « Archives/0 ».
foreach (array(0, -1, 1899, 1970, 2500, 99999) as $absurde) {
	MmimailTestRun::same('', MmimailArchive::targetFolder($absurde, '/', false),
		'année hors bornes refusée : '.$absurde);
}
MmimailTestRun::same('', MmimailArchive::targetFolder(2023, '/', true, ''),
	'un envoyé sans dossier d\'envois connu : rien plutôt qu\'un dossier deviné');

MmimailTestRun::group('Archivage — il refuse une boîte en lecture seule');

$admin = new User($db);
$admin->fetch(1);
$admin->getrights();
$archive = new MmimailArchive($db);

$lecture = new MmimailAccount($db);
$lecture->id = 999001;
$lecture->allow_write = 0;
$lecture->hierarchy_delimiter = '/';
MmimailTestRun::same(-1, $archive->run($admin, $lecture, 2020, false),
	'déplacer est REFUSÉ sur une boîte en lecture seule');
MmimailTestRun::ok(strpos($archive->error, 'LECTURE SEULE') !== false,
	'et la raison est dite en toutes lettres');

// En revanche, SIMULER doit rester possible : c'est ainsi qu'on regarde ce que
// l'archivage ferait, sans rien engager.
$res = $archive->run($admin, $lecture, 2020, true);
MmimailTestRun::ok($res >= 0, 'la simulation est permise même en lecture seule');

MmimailTestRun::group('Archivage — les propositions écartent l\'année en cours');

// Archiver ce sur quoi on travaille encore n'a pas de sens, et c'est l'erreur
// qu'on commet quand une liste propose tout.
$compte = new MmimailAccount($db);
$r = $db->query("SELECT rowid FROM ".MAIN_DB_PREFIX."mmimail_account LIMIT 1");
if ($r && ($o = $db->fetch_object($r))) {
	$compte->fetch((int) $o->rowid);
	$propositions = $archive->survey($compte, 2);
	$annees = array();
	foreach ($propositions as $p) {
		$annees[] = (int) $p['year'];
	}
	$cette = (int) date('Y');
	MmimailTestRun::ok(!in_array($cette, $annees, true),
		'l\'année en cours n\'est jamais proposée');
	MmimailTestRun::ok(!in_array($cette - 1, $annees, true),
		'ni la précédente, avec une garde de 2 ans');

	// Chaque proposition doit être cohérente : une année, un volume, et des
	// mouvements dont la source diffère de la cible.
	foreach ($propositions as $p) {
		MmimailTestRun::ok($p['messages'] > 0, 'proposition '.$p['year'].' : un volume non nul');
		foreach ((array) $p['folders'] as $m) {
			MmimailTestRun::ok($m['from'] !== $m['to'],
				'et aucun déplacement d\'un dossier vers lui-même ('.$m['from'].')');
		}
	}
	if (empty($propositions)) {
		MmimailTestRun::ok(true, 'aucune année à archiver sur cette boîte (index récent)');
	}
}

MmimailTestRun::group('Archivage — aucun effacement');

$src = file_get_contents($root.'/class/mmimailarchive.class.php');
MmimailTestRun::ok(strpos($src, '->expunge(') === false,
	'expunge() n\'est jamais appelé : archiver n\'est pas supprimer');
MmimailTestRun::ok(strpos($src, "'\\\\Deleted'") === false && strpos($src, '\\Deleted') === false,
	'et le drapeau \\Deleted n\'est jamais posé');
MmimailTestRun::ok(strpos($src, 'moveMessage(') !== false,
	'le déplacement passe par MOVE, qui conserve le message');
MmimailTestRun::ok(strpos($src, 'allowsWrite()') !== false,
	'et l\'autorisation d\'écriture est vérifiée');

MmimailTestRun::group('Archivage — ce qui ne s\'archive JAMAIS');

// Défauts trouvés en regardant les propositions sur une vraie boîte : « Spam »
// et « Trash » partaient vers Archives/2024. Archiver ce que l'utilisateur a
// jeté le ferait ressurgir là où l'on va chercher ce qu'on veut garder.
$cpt = new MmimailAccount($db);
$cpt->folder_trash = 'Trash';
$cpt->folder_junk = 'Spam';
$cpt->folder_drafts = 'Drafts';
$cpt->folder_sent = 'Sent';

MmimailTestRun::ok(MmimailArchive::isNotArchivable('Trash', $cpt), 'la corbeille ne s\'archive pas');
MmimailTestRun::ok(MmimailArchive::isNotArchivable('Spam', $cpt), 'les indésirables non plus');
MmimailTestRun::ok(MmimailArchive::isNotArchivable('Drafts', $cpt),
	'ni les brouillons : ils n\'ont jamais été envoyés');
MmimailTestRun::ok(MmimailArchive::isNotArchivable('', $cpt), 'un dossier vide est écarté');

// Et ce qui DOIT s'archiver.
MmimailTestRun::ok(!MmimailArchive::isNotArchivable('INBOX', $cpt), 'INBOX s\'archive');
MmimailTestRun::ok(!MmimailArchive::isNotArchivable('INBOX/2023', $cpt), 'ses sous-dossiers aussi');
MmimailTestRun::ok(!MmimailArchive::isNotArchivable('Sent', $cpt),
	'les Envoyés s\'archivent — vers leur propre sous-dossier annuel');
MmimailTestRun::ok(!MmimailArchive::isNotArchivable('01 - Clients', $cpt),
	'un dossier de rangement ordinaire s\'archive');
// Les noms voisins ne doivent pas être pris pour des dossiers spéciaux.
MmimailTestRun::ok(!MmimailArchive::isNotArchivable('Trash-clients', $cpt),
	'« Trash-clients » est un dossier ordinaire, pas la corbeille');

MmimailTestRun::group('Archivage — c\'est le dossier qui décide, pas la direction');

// Un courrier reçu dans INBOX mais marqué « sortant » — copie à soi-même,
// retour de liste — n'a rien à faire dans les Envoyés archivés. Deux messages
// partaient ainsi vers Sent/2023 sur une vraie boîte.
$srcA = file_get_contents($root.'/class/mmimailarchive.class.php');
MmimailTestRun::ok(strpos($srcA, "\$o->direction === 'out'") === false,
	'la direction du message n\'entre plus dans le choix du dossier cible');
// Écrit sur le COMPORTEMENT et non sur une ligne de code : ma première version
// vérifiait la présence d'une expression exacte, et ma propre correction
// suivante l'a remplacée par belongsTo() — le test a cassé alors que la règle
// était devenue plus juste. Un test couplé à l'implémentation casse sur les
// bonnes nouvelles comme sur les mauvaises.
MmimailTestRun::ok(strpos($srcA, 'self::belongsTo(') !== false,
	'le dossier d\'origine décide, en tenant compte des sous-dossiers');
$cpt2 = new MmimailAccount($db);
$cpt2->folder_sent = 'Sent';
MmimailTestRun::ok(MmimailArchive::belongsTo('Sent/2023', $cpt2->folder_sent, '/'),
	'et « Sent/2023 » est bien reconnu comme un dossier d\'envois');
MmimailTestRun::ok(!MmimailArchive::belongsTo('INBOX/2023', $cpt2->folder_sent, '/'),
	'tandis qu\'« INBOX/2023 » ne l\'est pas, quelle que soit la direction des messages');

MmimailTestRun::group('Archivage — un sous-dossier appartient à son parent');

// « Sent/2023 » est un dossier d'envois, pas un dossier reçu. Sans cela, les
// envois déjà rangés par année étaient traités comme des messages reçus et
// partaient vers Archives — 559 messages sur une vraie boîte.
MmimailTestRun::ok(MmimailArchive::belongsTo('Sent', 'Sent', '/'), 'un dossier est le sien');
MmimailTestRun::ok(MmimailArchive::belongsTo('Sent/2023', 'Sent', '/'), 'son sous-dossier aussi');
MmimailTestRun::ok(MmimailArchive::belongsTo('Sent/2023/01', 'Sent', '/'), 'à toute profondeur');
MmimailTestRun::ok(MmimailArchive::belongsTo('INBOX.Sent.2023', 'INBOX.Sent', '.'),
	'avec le séparateur « . »');

// Et ce qui n'appartient PAS, en particulier les noms voisins.
MmimailTestRun::ok(!MmimailArchive::belongsTo('Sentinelle', 'Sent', '/'),
	'« Sentinelle » n\'est pas sous « Sent » : le séparateur fait la frontière');
MmimailTestRun::ok(!MmimailArchive::belongsTo('INBOX/Sent', 'Sent', '/'),
	'un « Sent » ailleurs dans l\'arborescence n\'est pas celui-là');
MmimailTestRun::ok(!MmimailArchive::belongsTo('INBOX', 'Sent', '/'), 'INBOX non plus');
MmimailTestRun::ok(!MmimailArchive::belongsTo('Sent/2023', '', '/'),
	'sans dossier de référence, rien n\'appartient');
MmimailTestRun::ok(!MmimailArchive::belongsTo('', 'Sent', '/'), 'un dossier vide non plus');

MmimailTestRun::group('Archivage — un dossier déjà rangé n\'est pas reproposé');

// Un seul test l'assure : la cible d'un dossier est-elle lui-même ? J'avais
// ajouté en plus une règle « se termine par l'année », qui écartait aussi
// « INBOX/2023 » — lequel doit bien être archivé — et ne proposait donc plus
// rien du tout. Une seule règle suffit, et le code ne doit pas en contenir deux.
$srcB = file_get_contents($root.'/class/mmimailarchive.class.php');
MmimailTestRun::ok(strpos($srcB, 'alreadyFiled') === false,
	'la règle redondante a bien été retirée, pas seulement désactivée');
MmimailTestRun::ok(strpos($srcB, "if ((string) \$o->folder === \$cible)") !== false,
	'et le test qui suffit est présent');
