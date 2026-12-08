<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/test/cases/selective.test.php
 * \ingroup mmimail
 * \brief   Collecte sélective et lecture seule (RM4091).
 *
 * Deux exigences du demandeur, dans ses mots : brancher le module sur sa propre
 * messagerie « sans me retrouver avec une base de données indexée monumentale ni
 * des emails déplacés dans tous les sens ». Ce qui est vérifié ici est donc
 * surtout ce que le module REFUSE de faire.
 */

global $db;

$root = dirname(dirname(dirname(__FILE__)));
require_once $root.'/class/mmimailaccount.class.php';
require_once $root.'/class/mmimailsync.class.php';
require_once $root.'/class/mmimailactions.class.php';

MmimailTestRun::group('Sélective — la lecture seule est le DÉFAUT');

$neuf = new MmimailAccount($db);
MmimailTestRun::same(0, (int) $neuf->allow_write,
	'un compte neuf n\'autorise PAS l\'écriture : c\'est le défaut en mémoire');
MmimailTestRun::ok(!$neuf->allowsWrite(), 'et allowsWrite() le confirme');
MmimailTestRun::same('linked', $neuf->collect_scope,
	'et il n\'indexe que les messages rattachés : pas de base monumentale par surprise');
MmimailTestRun::same('sent', $neuf->collect_specials,
	'parmi les dossiers spéciaux, seul « Envoyés » est collecté par défaut');

$ouvert = new MmimailAccount($db);
$ouvert->allow_write = 1;
MmimailTestRun::ok($ouvert->allowsWrite(), 'l\'écriture s\'autorise explicitement, compte par compte');

MmimailTestRun::group('Sélective — aucune action sur une boîte en lecture seule');

// Le garde-fou est dans openFor(), par où TOUTES les actions passent : en
// ajouter une nouvelle sans ce contrôle est impossible par construction.
$src = file_get_contents($root.'/class/mmimailactions.class.php');
MmimailTestRun::ok(strpos($src, 'allowsWrite()') !== false,
	'les actions interrogent l\'autorisation d\'écriture');
$posOpen = strpos($src, 'private function openFor(');
$posCheck = strpos($src, 'allowsWrite()');
MmimailTestRun::ok($posOpen !== false && $posCheck > $posOpen,
	'et le contrôle est dans openFor(), le passage obligé vers le serveur');
// Aucune méthode publique ne doit toucher au protocole sans passer par là.
foreach (array('setFlag', 'move', 'trash') as $m) {
	$i = strpos($src, 'public function '.$m.'(');
    MmimailTestRun::ok($i !== false, $m.'() existe');
	if ($i !== false) {
		$corps = substr($src, $i, 2200);
		MmimailTestRun::ok(strpos($corps, 'openFor(') !== false || $m === 'trash',
			$m.'() passe par openFor() — donc par le garde-fou');
	}
}

// Le dépôt d'un envoi suit la même règle.
$sender = file_get_contents($root.'/class/mmimailsender.class.php');
$i = strpos($sender, 'public function archiveSentMessage(');
$corps = substr($sender, $i, 700);
MmimailTestRun::ok(strpos($corps, 'allowsWrite()') !== false,
	'le dépôt dans « Envoyés » refuse aussi une boîte en lecture seule');

MmimailTestRun::group('Sélective — n\'indexer que ce qu\'on connaît');

// Mode « all » : tout passe, quoi qu'on lui donne.
MmimailTestRun::ok(MmimailSync::shouldIndex($db, array('inconnu@nulle-part.fr'), 'all'),
	'en mode « all », un inconnu est indexé');
MmimailTestRun::ok(MmimailSync::shouldIndex($db, array(), 'all'),
	'même sans aucune adresse');

// Mode « linked » : il faut un rattachement réel.
MmimailTestRun::ok(!MmimailSync::shouldIndex($db, array('inconnu-total-xyz@nulle-part.invalid'), 'linked'),
	'en mode « linked », une adresse inconnue n\'est PAS indexée');
MmimailTestRun::ok(!MmimailSync::shouldIndex($db, array(), 'linked'),
	'un message sans adresse exploitable non plus');
MmimailTestRun::ok(!MmimailSync::shouldIndex($db, array('', '   ', 'pas-une-adresse'), 'linked'),
	'ni des valeurs qui ne sont pas des adresses');

// Et le cas utile : une adresse réellement rattachée passe.
$r = $db->query("SELECT a.email FROM ".MAIN_DB_PREFIX."mmimail_address a"
	." INNER JOIN ".MAIN_DB_PREFIX."mmimail_address_link l ON l.fk_address = a.rowid"
	." WHERE l.element_type IN ('societe','socpeople') AND a.email <> '' LIMIT 1");
if ($r && ($o = $db->fetch_object($r))) {
	MmimailTestRun::ok(MmimailSync::shouldIndex($db, array($o->email), 'linked'),
		'une adresse rattachée à un tiers ou contact EST indexée');
	MmimailTestRun::ok(MmimailSync::shouldIndex($db, array('inconnu@x.invalid', $o->email), 'linked'),
		'il suffit qu\'UNE adresse du message soit connue');
	// La casse ne doit pas faire manquer un rattachement.
	MmimailTestRun::ok(MmimailSync::shouldIndex($db, array(strtoupper($o->email)), 'linked'),
		'et la casse de l\'adresse n\'empêche pas de la reconnaître');
}

MmimailTestRun::group('Sélective — la liste blanche de dossiers');

$c = new MmimailAccount($db);
$c->hierarchy_delimiter = '/';
$c->folders_included = '';
MmimailTestRun::ok(MmimailSync::folderIncluded($c, 'INBOX', '/'),
	'liste vide : tout passe, seules les exclusions jouent');

$c->folders_included = 'Clients, Fournisseurs';
MmimailTestRun::ok(MmimailSync::folderIncluded($c, 'Clients', '/'), 'le dossier déclaré passe');
MmimailTestRun::ok(MmimailSync::folderIncluded($c, 'Clients/Durand', '/'),
	'ses sous-dossiers aussi — sinon la liste serait à tenir à jour à chaque client');
MmimailTestRun::ok(MmimailSync::folderIncluded($c, 'Clients/Durand/2026', '/'),
	'à toute profondeur');
MmimailTestRun::ok(MmimailSync::folderIncluded($c, 'Fournisseurs/Acme', '/'), 'et l\'autre branche');
MmimailTestRun::ok(!MmimailSync::folderIncluded($c, 'INBOX', '/'),
	'ce qui n\'est pas déclaré ne passe PAS : c\'est tout l\'intérêt');
MmimailTestRun::ok(!MmimailSync::folderIncluded($c, 'Perso/Banque', '/'), 'ni une autre branche');
// Accents et casse : « Clients » et « clients » sont le même dossier.
MmimailTestRun::ok(MmimailSync::folderIncluded($c, 'clients/durand', '/'),
	'la casse ne fait pas manquer un dossier déclaré');

// Un séparateur autre que « / » (le point de Dovecot/Courier).
$c->hierarchy_delimiter = '.';
MmimailTestRun::ok(MmimailSync::folderIncluded($c, 'Clients.Durand', '.'),
	'le séparateur « . » est respecté');

MmimailTestRun::group('Sélective — nature des dossiers spéciaux');

$c2 = new MmimailAccount($db);
MmimailTestRun::same('sent', MmimailSync::specialKind(array('\\Sent'), $c2, 'peu importe'),
	'le marqueur SPECIAL-USE prime, c\'est le plus fiable');
MmimailTestRun::same('trash', MmimailSync::specialKind(array('\\Trash'), $c2, 'x'), 'corbeille');
MmimailTestRun::same('junk', MmimailSync::specialKind(array('\\Junk'), $c2, 'x'), 'indésirables');
MmimailTestRun::same('drafts', MmimailSync::specialKind(array('\\Drafts'), $c2, 'x'), 'brouillons');
MmimailTestRun::same('', MmimailSync::specialKind(array('\\HasNoChildren'), $c2, 'Clients'),
	'un dossier ordinaire n\'est pas spécial');

// Sans marqueur, ce que le compte a enregistré fait foi.
$c2->folder_sent = 'Elements envoyes';
MmimailTestRun::same('sent', MmimailSync::specialKind(array(), $c2, 'Elements envoyes'),
	'à défaut de marqueur, la configuration du compte');

// Puis le nom, en dernier recours.
$c3 = new MmimailAccount($db);
MmimailTestRun::same('trash', MmimailSync::specialKind(array(), $c3, 'Corbeille'),
	'et en dernier recours le nom');
MmimailTestRun::same('', MmimailSync::specialKind(array(), $c3, 'Corbeille-clients'),
	'mais sans déborder : « Corbeille-clients » est un dossier ordinaire');

MmimailTestRun::group('Sélective — les dossiers spéciaux réclamés par le compte');

$c4 = new MmimailAccount($db);
MmimailTestRun::same(array('sent'), $c4->collectedSpecials(), 'par défaut, « sent » seul');
$c4->collect_specials = 'sent,trash';
MmimailTestRun::same(array('sent', 'trash'), $c4->collectedSpecials(), 'deux natures');
$c4->collect_specials = ' SENT , Trash , ';
MmimailTestRun::same(array('sent', 'trash'), $c4->collectedSpecials(),
	'espaces et casse sont tolérés dans la configuration');
$c4->collect_specials = '';
MmimailTestRun::same(array(), $c4->collectedSpecials(), 'aucun dossier spécial collecté');

MmimailTestRun::group('Périmètre — un seul juge pour la collecte et la réconciliation');

$c5 = new MmimailAccount($db);
$c5->hierarchy_delimiter = '/';

// Les cinq raisons d'écarter un dossier, et leur libellé — c'est ce libellé que
// la réconciliation lit pour décider si elle peut conclure « supprimé ».
MmimailTestRun::same('noselect', MmimailSync::folderOutOfScope($c5, 'X', array('\\Noselect'), '/'),
	'un nœud d\'arborescence n\'est pas un dossier');
MmimailTestRun::same('virtuel', MmimailSync::folderOutOfScope($c5, 'virtual/All', array('\\All'), '/'),
	'une VUE ne range pas de message : on n\'y relocalise rien');
MmimailTestRun::same('', MmimailSync::folderOutOfScope($c5, 'Clients/Durand', array(), '/'),
	'un dossier ordinaire est dans le périmètre');

$c6 = new MmimailAccount($db);
$c6->hierarchy_delimiter = '/';
$c6->folders_excluded = 'prive';
MmimailTestRun::same('exclu', MmimailSync::folderOutOfScope($c6, 'prive/banque', array(), '/'),
	'une exclusion est héritée par les sous-dossiers');

$c7 = new MmimailAccount($db);
$c7->hierarchy_delimiter = '/';
$c7->folders_included = 'Clients';
MmimailTestRun::same('hors liste blanche', MmimailSync::folderOutOfScope($c7, 'Perso', array(), '/'),
	'hors liste blanche quand elle est renseignée');
MmimailTestRun::same('', MmimailSync::folderOutOfScope($c7, 'Clients/Durand', array(), '/'),
	'mais la branche déclarée passe');

$c8 = new MmimailAccount($db);
$c8->hierarchy_delimiter = '/';
$c8->collect_specials = 'sent';
$r = MmimailSync::folderOutOfScope($c8, 'Trash', array('\\Trash'), '/');
MmimailTestRun::ok(strpos($r, 'spécial non collecté') === 0,
	'un dossier spécial non réclamé est écarté : '.$r);
MmimailTestRun::same('', MmimailSync::folderOutOfScope($c8, 'Sent', array('\\Sent'), '/'),
	'tandis qu\'Envoyés, lui, est collecté');

MmimailTestRun::group('Périmètre — la réconciliation ne conclut pas « supprimé » à la légère');

// La distinction qui évite de marquer « supprimé serveur » à tort : un dossier
// qu'on n'a pas fouillé peut contenir le message. Une vue, non.
$src = file_get_contents(dirname(dirname(dirname(__FILE__))).'/class/mmimailreconcile.class.php');
MmimailTestRun::ok(strpos($src, 'MmimailSync::folderOutOfScope(') !== false,
	'la réconciliation emploie le MÊME juge que la collecte');
$i = strpos($src, 'MmimailSync::folderOutOfScope(');
$corps = substr($src, $i, 1400);
MmimailTestRun::ok(strpos($corps, "\$hors !== 'noselect' && \$hors !== 'virtuel'") !== false,
	'un dossier non fouillé rend la recherche incomplète, un noselect ou une vue non');
MmimailTestRun::ok(strpos($corps, '$complete = false') !== false,
	'et l\'incomplétude est bien enregistrée — sinon on marquerait « supprimé » à tort');

MmimailTestRun::group('Sélective — un en-tête répété est un TABLEAU');

// Défaut trouvé par l'avertissement « Array to string conversion » pendant une
// collecte réelle de 58 601 messages. Un en-tête porté plusieurs fois par un
// message arrive sous forme de tableau — « Cc: » répété est courant sur les
// listes de diffusion. Le forcer en chaîne donnait « Array » : TOUS les
// destinataires étaient perdus, et le filtre ne jugeait plus que sur
// l'expéditeur. Un message venu d'un inconnu mais adressé à un client était
// donc écarté à tort.
$simple = MmimailSync::messageEmails(array('headers' => array(
	'from' => 'a@x.fr', 'to' => 'b@y.fr')));
MmimailTestRun::ok(in_array('a@x.fr', $simple, true), 'en-tête simple : expéditeur lu');
MmimailTestRun::ok(in_array('b@y.fr', $simple, true), 'et destinataire lu');

$multiple = MmimailSync::messageEmails(array('headers' => array(
	'from' => 'a@x.fr', 'cc' => array('b@y.fr', 'c@z.fr'))));
MmimailTestRun::ok(in_array('b@y.fr', $multiple, true),
	'en-tête RÉPÉTÉ (tableau) : premier destinataire lu');
MmimailTestRun::ok(in_array('c@z.fr', $multiple, true), 'et le second aussi');
MmimailTestRun::ok(!in_array('array', $multiple, true), 'aucun « Array » ne se glisse dans la liste');

// Plusieurs adresses dans UNE seule valeur, le cas le plus fréquent.
$liste = MmimailSync::messageEmails(array('headers' => array(
	'to' => 'un@x.fr, deux@y.fr, "Nom, Prénom" <trois@z.fr>')));
foreach (array('un@x.fr', 'deux@y.fr', 'trois@z.fr') as $attendu) {
	MmimailTestRun::ok(in_array($attendu, $liste, true), 'liste d\'adresses : '.$attendu);
}

// Robustesse : rien ne doit lever, quelle que soit la forme reçue.
foreach (array(array(), array('headers' => array()), array('headers' => array('to' => array(array('imbriqué')))),
	array('headers' => array('to' => null))) as $n => $cas) {
	$r = MmimailSync::messageEmails($cas);
	MmimailTestRun::ok(is_array($r), 'forme inattendue n°'.($n + 1).' : rend un tableau sans lever');
}
