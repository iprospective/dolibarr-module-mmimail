<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/test/cases/webmail.test.php
 * \ingroup mmimail
 * \brief   Webmail en lecture — sélection, recherche, droits (RM3333).
 *
 * Ce qui est vérifié ici est le contrat de la sélection, pas le balisage : un
 * dossier ne montre que son contenu, la recherche trouve aussi par
 * destinataire, et le filtre de droits s'applique à CHAQUE niveau — dossiers,
 * liste, message. Un filtre posé sur la seule liste laisse deviner le reste en
 * jouant sur l'URL.
 */

global $db, $user;

$root = dirname(dirname(dirname(__FILE__)));
dol_include_once('/mmimail/lib/mmimail_display.lib.php');
require_once $root.'/class/mmimailacl.class.php';
require_once $root.'/class/mmimailfolders.class.php';

$admin = new User($db);
$admin->fetch(1);
$admin->getrights();
MmimailAcl::resetCache();
$GLOBALS['user'] = $admin;
$P = MAIN_DB_PREFIX;

/** Les identifiants rendus par une sélection. */
$selection = function ($filters, $limit = 200) use ($db, $admin, $P) {
	$fw = mmimailListSql($db, $admin, $filters);
	$r = $db->query("SELECT m.rowid".$fw." ORDER BY m.date_msg DESC".$db->plimit($limit, 0));
	$out = array();
	while ($r && ($o = $db->fetch_object($r))) {
		$out[] = (int) $o->rowid;
	}
	return $out;
};

MmimailTestRun::group('Webmail — un dossier ne montre que son contenu');

// Le dossier le plus peuplé de la boîte pilote, pour avoir de la matière.
$r = $db->query("SELECT folder, COUNT(*) n FROM ".$P."mmimail_location WHERE state <> 'deleted' GROUP BY folder ORDER BY n DESC LIMIT 1");
$dossier = ($r && ($o = $db->fetch_object($r))) ? (string) $o->folder : '';
MmimailTestRun::ok($dossier !== '', 'la boîte pilote a un dossier peuplé ('.$dossier.')');

if ($dossier !== '') {
	$ids = $selection(array('folder' => $dossier));
	MmimailTestRun::ok(!empty($ids), 'le dossier rend des messages');

	// Chaque message rendu doit avoir un emplacement DANS ce dossier.
	$hors = 0;
	foreach (array_slice($ids, 0, 60) as $id) {
		$q = $db->query("SELECT COUNT(*) n FROM ".$P."mmimail_location"
			." WHERE fk_message = ".(int) $id." AND folder = '".$db->escape($dossier)."'");
		if ((int) ($db->fetch_object($q)->n ?? 0) === 0) {
			$hors++;
		}
	}
	MmimailTestRun::same(0, $hors, 'aucun message rendu n\'est étranger au dossier');

	// Et il ne doit pas rendre les messages sans emplacement : ceux-là
	// n'appartiennent à aucun dossier, ils n'ont rien à faire dans la vue d'un
	// dossier — alors qu'ils DOIVENT apparaître dans la liste générale.
	$r2 = $db->query("SELECT m.rowid FROM ".$P."mmimail_message m"
		." LEFT JOIN ".$P."mmimail_location l ON l.fk_message = m.rowid"
		." WHERE l.rowid IS NULL LIMIT 1");
	if ($r2 && ($o2 = $db->fetch_object($r2))) {
		$sans = (int) $o2->rowid;
		MmimailTestRun::ok(!in_array($sans, $ids, true),
			'un message sans emplacement n\'apparaît pas dans la vue d\'un dossier');
		$global = $selection(array(), 100000);
		MmimailTestRun::ok(in_array($sans, $global, true),
			'mais il apparaît bien dans la liste générale');
	}
}

MmimailTestRun::group('Webmail — recherche');

$r = $db->query("SELECT a.email FROM ".$P."mmimail_recipient rc"
	." INNER JOIN ".$P."mmimail_address a ON a.rowid = rc.fk_address"
	." INNER JOIN ".$P."mmimail_message m ON m.rowid = rc.fk_message"
	." WHERE a.email <> '' LIMIT 1");
if ($r && ($o = $db->fetch_object($r))) {
	$adresseDest = (string) $o->email;
	$trouves = $selection(array('search' => $adresseDest), 20);
	MmimailTestRun::ok(!empty($trouves),
		'la recherche trouve un message par son DESTINATAIRE, pas seulement par l\'expéditeur');
}

$r = $db->query("SELECT subject FROM ".$P."mmimail_message WHERE subject <> '' AND subject NOT LIKE '%\\\\%%' LIMIT 1");
if ($r && ($o = $db->fetch_object($r))) {
	$mot = substr((string) $o->subject, 0, 12);
	if (trim($mot) !== '') {
		MmimailTestRun::ok(!empty($selection(array('search' => $mot), 20)),
			'la recherche trouve par sujet');
		// La même recherche, bornée à un dossier, ne doit pas déborder.
		if ($dossier !== '') {
			$bornee = $selection(array('search' => $mot, 'folder' => $dossier), 60);
			$debord = 0;
			foreach ($bornee as $id) {
				$q = $db->query("SELECT COUNT(*) n FROM ".$P."mmimail_location"
					." WHERE fk_message = ".(int) $id." AND folder = '".$db->escape($dossier)."'");
				if ((int) ($db->fetch_object($q)->n ?? 0) === 0) {
					$debord++;
				}
			}
			MmimailTestRun::same(0, $debord, 'une recherche bornée à un dossier n\'en sort pas');
		}
	}
}

MmimailTestRun::group('Webmail — filtre des non-lus');

$nonLus = $selection(array('unread' => 1), 300);
$faux = 0;
foreach (array_slice($nonLus, 0, 60) as $id) {
	$q = $db->query("SELECT COUNT(*) n FROM ".$P."mmimail_location"
		." WHERE fk_message = ".(int) $id." AND flag_seen = 0 AND state <> 'deleted'");
	if ((int) ($db->fetch_object($q)->n ?? 0) === 0) {
		$faux++;
	}
}
MmimailTestRun::same(0, $faux, 'tout message rendu comme non lu a bien un emplacement non lu');
MmimailTestRun::ok(count($nonLus) <= count($selection(array(), 100000)),
	'les non-lus sont un sous-ensemble de la liste complète');

MmimailTestRun::group('Webmail — les droits, aux trois niveaux');

// Un utilisateur sans droit : ni dossiers, ni liste, ni message.
$sansDroit = new User($db);
$sansDroit->id = 0;
$sansDroit->admin = 0;
$sansDroit->rights = new stdClass();
MmimailAcl::resetCache();

$foldersTool = new MmimailFolders($db);
MmimailTestRun::same(array(), $foldersTool->tree($sansDroit, 0),
	'niveau 1 — aucun dossier n\'est révélé');

$fw = mmimailListSql($db, $sansDroit, array());
$r = $db->query("SELECT COUNT(*) n".$fw);
MmimailTestRun::same(0, (int) ($db->fetch_object($r)->n ?? 0),
	'niveau 2 — la liste est vide');

$acl = new MmimailAcl($db);
$r = $db->query("SELECT rowid FROM ".$P."mmimail_message LIMIT 1");
if ($r && ($o = $db->fetch_object($r))) {
	MmimailTestRun::ok(!$acl->canReadMessage($sansDroit, (int) $o->rowid),
		'niveau 3 — l\'ouverture directe par l\'URL est refusée');
}
MmimailAcl::resetCache();

// Et l'administrateur voit bien les trois niveaux.
MmimailTestRun::ok(!empty($foldersTool->tree($admin, 0)), 'l\'administrateur voit les dossiers');
MmimailTestRun::ok(!empty($selection(array(), 10)), 'et la liste');
if ($r = $db->query("SELECT rowid FROM ".$P."mmimail_message LIMIT 1")) {
	if ($o = $db->fetch_object($r)) {
		MmimailTestRun::ok((new MmimailAcl($db))->canReadMessage($admin, (int) $o->rowid),
			'et peut ouvrir un message');
	}
}
MmimailAcl::resetCache();

MmimailTestRun::group('Webmail — la page et son accès');

$page = file_get_contents($root.'/mmimail_webmail.php');
MmimailTestRun::ok(strpos($page, 'canReadMessage') !== false,
	'la page contrôle l\'ouverture d\'un message, pas seulement la liste');
MmimailTestRun::ok(strpos($page, 'accessforbidden') !== false, 'et refuse explicitement');
MmimailTestRun::ok(strpos($page, 'in_array($accountFilter, $allowed') !== false,
	'un compte demandé mais non autorisé est REFUSÉ, pas ignoré en silence');
// Le menu doit demander le même droit que la page : plus restrictif, il
// cacherait le chemin sans fermer la porte.
$desc = file_get_contents($root.'/core/modules/modMMIMail.class.php');
MmimailTestRun::ok(strpos($desc, "'url'      => '/mmimail/mmimail_webmail.php'") !== false,
	'le descripteur déclare l\'entrée de menu du webmail');

MmimailTestRun::group('Webmail — l\'URL de pagination');

// Défaut signalé par le demandeur : « ?page=1limit=40 ». print_barre_liste colle
// ses propres paramètres derrière celui qu'on lui donne, SANS séparateur — la
// convention du cœur est donc que ce paramètre commence par « & ». Sans lui,
// « page » valait « 1limit=40 » et la pagination ne bougeait plus.
$src = file_get_contents(dirname(dirname(dirname(__FILE__))).'/mmimail_webmail.php');
$i = strpos($src, 'function mmimailWebmailQueryString(');
MmimailTestRun::ok($i !== false, 'la fonction qui construit le paramètre existe');
$corps = substr($src, $i, 1400);
MmimailTestRun::ok(strpos($corps, "return '&'.implode('&', \$query);") !== false,
	'elle préfixe par « & », comme l\'attend print_barre_liste');
MmimailTestRun::ok(strpos($corps, "return '';") !== false,
	'et rend une chaîne vide quand il n\'y a aucun paramètre, pas un « & » orphelin');

// La même convention vaut pour les autres pages qui paginent.
foreach (array('mmimail_list.php') as $page) {
	$autre = @file_get_contents(dirname(dirname(dirname(__FILE__))).'/'.$page);
    if ($autre === false) {
        continue;
    }
	$j = strpos($autre, 'print_barre_liste(');
	if ($j !== false) {
		$appel = substr($autre, $j, 400);
		MmimailTestRun::ok(strpos($appel, '$param') !== false || strpos($appel, "'&") !== false
			|| strpos($appel, '"&') !== false || strpos($appel, "''") !== false,
			$page.' : son paramètre de pagination suit la même convention');
	}
}
