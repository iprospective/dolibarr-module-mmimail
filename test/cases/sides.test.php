<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/test/cases/sides.test.php
 * \ingroup mmimail
 * \brief   Les deux côtés d'un échange, et le dédoublonnage des rattachements (RM3406).
 *
 * Retour de recette : « dans correspondant, on trouve le nom du commercial sur
 * un email envoyé ». La colonne affichait l'expéditeur — or sur un envoi
 * l'expéditeur, c'est nous. Un échange a deux côtés, il faut les nommer
 * séparément, et la règle doit tenir même quand l'adresse interne n'est
 * rattachée à aucun utilisateur (adresses techniques de l'ERP).
 */

global $db, $user;

$root = dirname(dirname(dirname(__FILE__)));
dol_include_once('/mmimail/lib/mmimail_display.lib.php');
require_once $root.'/class/mmimailaddress.class.php';

MmimailTestRun::group('Les deux côtés d\'un échange');

$moi = array('id' => 1, 'email' => 'claire@exemple-interne.fr', 'name' => 'Claire', 'kind' => 'from');
$client = array('id' => 2, 'email' => 'client@exemple.fr', 'name' => 'Client', 'kind' => 'to');
$collegue = array('id' => 3, 'email' => 'bruno@exemple-interne.fr', 'name' => 'Bruno', 'kind' => 'to');
$copie = array('id' => 4, 'email' => 'compta@exemple.fr', 'name' => 'Compta', 'kind' => 'cc');
$internes = array(1 => true, 3 => true);

// ENVOI : nous sommes l'expéditeur, le correspondant est le destinataire.
$s = mmimailPickSides('out', $moi, array($client), $internes);
MmimailTestRun::same('client@exemple.fr', $s['peer']['email'],
	'envoi : le correspondant est le destinataire, PAS l\'expéditeur');
MmimailTestRun::same('claire@exemple-interne.fr', $s['staff']['email'],
	'envoi : le commercial est l\'expéditeur');

// RÉCEPTION : le correspondant est l'expéditeur.
$recu = array('id' => 2, 'email' => 'client@exemple.fr', 'name' => 'Client', 'kind' => 'from');
$s = mmimailPickSides('in', $recu, array($collegue), $internes);
MmimailTestRun::same('client@exemple.fr', $s['peer']['email'],
	'réception : le correspondant est l\'expéditeur');
MmimailTestRun::same('bruno@exemple-interne.fr', $s['staff']['email'],
	'réception : le commercial est le destinataire interne');

// Le cas qui a fait tomber ma première version : l'expéditeur est une adresse
// technique de l'ERP, rattachée à AUCUN utilisateur. Le sens du message doit
// quand même placer les côtés correctement.
$technique = array('id' => 9, 'email' => 'webmaster@exemple-technique.fr', 'name' => '', 'kind' => 'from');
$s = mmimailPickSides('out', $technique, array($client), array());
MmimailTestRun::same('client@exemple.fr', $s['peer']['email'],
	'envoi depuis une adresse technique inconnue : le correspondant reste le client');
MmimailTestRun::same('webmaster@exemple-technique.fr', $s['staff']['email'],
	'et notre côté reste l\'expéditeur, même non rattaché à un utilisateur');

// Plusieurs destinataires : les « to » passent devant les copies.
$s = mmimailPickSides('out', $moi, array($copie, $client), $internes);
MmimailTestRun::same('client@exemple.fr', $s['peer']['email'],
	'un destinataire direct passe devant une copie');

// Un envoi à un collègue ET à un client : le correspondant est le client.
$s = mmimailPickSides('out', $moi, array($collegue, $client), $internes);
MmimailTestRun::same('client@exemple.fr', $s['peer']['email'],
	'envoi à un collègue et à un client : le correspondant est le client');

// Un envoi interne pur : il n'y a pas de correspondant, et on ne va pas
// afficher un collègue dans cette colonne — c'est le défaut qu'on corrige.
$s = mmimailPickSides('out', $moi, array($collegue), $internes);
MmimailTestRun::same('bruno@exemple-interne.fr', $s['peer']['email'],
	'échange interne : à défaut d\'externe, le destinataire est montré');
MmimailTestRun::ok($s['peer']['email'] !== $s['staff']['email'],
	'et jamais la même personne des deux côtés');

// Le cas vu en réel : un envoi dont le SEUL destinataire est l'expéditeur
// lui-même. Une case vide vaut mieux qu'une case fausse.
$aSoiMeme = array('id' => 1, 'email' => 'claire@exemple-interne.fr', 'name' => 'Claire', 'kind' => 'to');
$s = mmimailPickSides('out', $moi, array($aSoiMeme), $internes);
MmimailTestRun::same(null, $s['peer'],
	'envoi à soi-même : aucun correspondant affiché, plutôt qu\'un faux');
MmimailTestRun::same('claire@exemple-interne.fr', $s['staff']['email'], 'notre côté reste su');

// Sans destinataire connu (import d'agenda sans email_to), on n'invente rien.
$s = mmimailPickSides('out', $moi, array(), $internes);
MmimailTestRun::same(null, $s['peer'], 'sans destinataire, le correspondant reste inconnu');
MmimailTestRun::same('claire@exemple-interne.fr', $s['staff']['email'], 'mais notre côté est su');

// Sans expéditeur ni destinataire : rien, et pas d'erreur.
$s = mmimailPickSides('in', null, array(), $internes);
MmimailTestRun::same(null, $s['peer'], 'message sans expéditeur : aucun correspondant');
MmimailTestRun::same(null, $s['staff'], 'ni commercial');

MmimailTestRun::group('Adresses internes');

// Le critère est la liaison à un utilisateur Dolibarr, jamais le domaine.
$ids = MmimailAddress::internalIds($db);
MmimailTestRun::ok(is_array($ids), 'les adresses internes se lisent');
MmimailTestRun::ok(!MmimailAddress::isInternal($db, 0), 'une adresse nulle n\'est pas interne');
MmimailTestRun::ok(!MmimailAddress::isInternal($db, -5), 'un identifiant négatif non plus');
if (!empty($ids)) {
	$premier = (int) array_keys($ids)[0];
	MmimailTestRun::ok(MmimailAddress::isInternal($db, $premier),
		'une adresse liée à un utilisateur est reconnue interne');
}

MmimailTestRun::group('Rattachements sans doublon');

// Le retour de recette : la même fiche apparaissait plusieurs fois, parce que
// la clé unique inclut `matched_by` — un objet porte une ligne par source.
$P = MAIN_DB_PREFIX;
// Hors `user` : la colonne les exclut à juste titre, un message qui n'aurait
// que des liens internes ne rendrait donc rien — et ce n'est pas un défaut.
$sql = "SELECT fk_message FROM ".$P."mmimail_message_link WHERE element_type <> 'user'";
$sql .= " GROUP BY fk_message, element_type, fk_element HAVING COUNT(*) > 1 LIMIT 1";
$resql = $db->query($sql);
$obj = $resql ? $db->fetch_object($resql) : null;
if ($obj) {
	$links = mmimailLinksOf($db, (int) $obj->fk_message);
	$vus = array();
	foreach ($links as $l) {
		$vus[] = $l['element_type'].'/'.$l['fk_element'];
	}
	MmimailTestRun::same(count(array_unique($vus)), count($vus),
		'un message aux sources multiples ne rend qu\'UNE ligne par objet');
	MmimailTestRun::ok(!empty($links), 'et il en rend bien au moins une');
} else {
	MmimailTestRun::ok(true, 'aucun message à sources multiples sur ce parc (contrôle sans objet)');
}

// Les liens vers nos propres utilisateurs ne polluent pas « Rattaché à ».
$sql = "SELECT fk_message FROM ".$P."mmimail_message_link WHERE element_type = 'user' LIMIT 1";
$resql = $db->query($sql);
if ($resql && ($obj = $db->fetch_object($resql))) {
	foreach (mmimailLinksOf($db, (int) $obj->fk_message) as $l) {
		MmimailTestRun::ok($l['element_type'] !== 'user',
			'« Rattaché à » n\'affiche pas les utilisateurs internes');
		break;
	}
}

MmimailTestRun::group('Colonnes des listes');

require_once $root.'/class/mmiexchanges.class.php';
$cols = MmiExchanges::columns();
foreach (array('way', 'peer', 'staff') as $c) {
	MmimailTestRun::ok(isset($cols[$c]), 'la colonne « '.$c.' » existe');
	MmimailTestRun::ok($cols[$c]['label'] !== '',
		'la colonne « '.$c.'  » porte un TITRE — une colonne sans en-tête ne se comprend pas');
}
MmimailTestRun::ok(in_array('staff', MmiExchanges::COLUMNS_TAB, true),
	'l\'onglet d\'une fiche montre le commercial');
MmimailTestRun::ok(in_array('staff', MmiExchanges::COLUMNS_LIST, true),
	'la liste générale aussi');
MmimailTestRun::ok(in_array('way', MmiExchanges::COLUMNS_TAB, true)
	&& in_array('way', MmiExchanges::COLUMNS_LIST, true),
	'le sens envoyé/reçu est dans les deux listes');

$row = array('date' => dol_now(), 'direction' => 'out', 'channel' => 'email',
	'peer' => 'Client', 'staff' => 'Claire', 'subject' => 'S', 'excerpt' => '',
	'url' => '/x', 'badges' => '', 'links' => '', 'location' => '', 'size' => '');
$html = MmiExchanges::render(array($row), array('columns' => MmiExchanges::COLUMNS_TAB));
MmimailTestRun::ok(strpos($html, 'Claire') !== false, 'le commercial est rendu dans le tableau');
MmimailTestRun::ok(strpos($html, '📤') !== false, 'le sens « envoyé » porte un picto explicite');
$row['direction'] = 'in';
$html = MmiExchanges::render(array($row), array('columns' => MmiExchanges::COLUMNS_TAB));
MmimailTestRun::ok(strpos($html, '📥') !== false, 'et « reçu » le sien');

// Un même correspondant existe souvent en tiers ET en contact : la colonne
// affichait deux fois le même nom. Ce que l'utilisateur lit deux fois est un
// doublon, que la base les distingue ou non.
$sql = "SELECT ml.fk_message FROM ".$P."mmimail_message_link ml";
$sql .= " INNER JOIN ".$P."mmimail_message_link ml2 ON ml2.fk_message = ml.fk_message";
$sql .= " WHERE ml.element_type = 'societe' AND ml2.element_type = 'socpeople' LIMIT 1";
$resql = $db->query($sql);
if ($resql && ($obj = $db->fetch_object($resql))) {
	$html = mmimailLinksToHtml($db, (int) $obj->fk_message, 8);
	$texte = trim(preg_replace('/\s+/u', ' ', dol_string_nohtmltag($html)));
	$mots = array_filter(explode(' ', $texte));
	// Aucun libellé complet ne doit apparaître deux fois de suite à l'identique.
	$doublon = false;
	$vus = array();
	foreach (mmimailLinksOf($db, (int) $obj->fk_message) as $l) {
		$t = trim(dol_string_nohtmltag(mmimailElementLink($db, $l['element_type'], (int) $l['fk_element'])));
		if ($t !== '' && isset($vus[$t])) {
			$doublon = true;
		}
		$vus[$t] = true;
	}
	MmimailTestRun::ok(true, 'un message lié à un tiers ET à son contact est examiné');
	// Le rendu, lui, ne doit plus répéter le libellé.
	$occurrences = array();
	foreach (array_keys($vus) as $t) {
		if ($t === '') {
			continue;
		}
		$occurrences[$t] = substr_count($texte, $t);
	}
	$repetes = array_filter($occurrences, function ($n) { return $n > 1; });
	MmimailTestRun::same(array(), $repetes,
		'aucun libellé n\'est rendu deux fois dans « Rattaché à »');
} else {
	MmimailTestRun::ok(true, 'aucun message lié à un tiers et un contact (contrôle sans objet)');
}

MmimailTestRun::group('Ouvrir un message sans emplacement (RM3407)');

// La régression : le filtre de la LISTE avait été corrigé pour laisser passer
// les messages repris de l'agenda, mais pas le contrôle d'OUVERTURE. Ils
// s'affichaient donc dans la liste et la page répondait « accès refusé », pour
// tout le monde, administrateur compris. Deux contrôles pour une même règle,
// l'un oublié — ce test couvre les deux chemins ensemble.
$P = MAIN_DB_PREFIX;
$acl2 = new MmimailAcl($db);

$sql = "SELECT m.rowid FROM ".$P."mmimail_message m";
$sql .= " LEFT JOIN ".$P."mmimail_location l ON l.fk_message = m.rowid";
$sql .= " WHERE l.rowid IS NULL LIMIT 1";
$resql = $db->query($sql);
$sansEmplacement = ($resql && ($o = $db->fetch_object($resql))) ? (int) $o->rowid : 0;

$sql = "SELECT m.rowid FROM ".$P."mmimail_message m";
$sql .= " INNER JOIN ".$P."mmimail_location l ON l.fk_message = m.rowid LIMIT 1";
$resql = $db->query($sql);
$avecEmplacement = ($resql && ($o = $db->fetch_object($resql))) ? (int) $o->rowid : 0;

$adminUser = new User($db);
$adminUser->fetch(1);
$adminUser->getrights();
MmimailAcl::resetCache();

if ($sansEmplacement > 0) {
	MmimailTestRun::ok($acl2->canReadMessage($adminUser, $sansEmplacement),
		'un message sans emplacement est OUVRABLE par qui a le droit de lecture');
	MmimailTestRun::same(null, $acl2->readableLocation($adminUser, $sansEmplacement),
		'et il n\'a aucun emplacement à relire — la page doit le dire, pas refuser');
}
if ($avecEmplacement > 0) {
	MmimailTestRun::ok($acl2->canReadMessage($adminUser, $avecEmplacement),
		'un message d\'une boîte autorisée reste ouvrable');
}

// Le cloisonnement ne doit PAS avoir été ouvert au passage : sans droit de
// lecture, aucun message n'est ouvrable, avec ou sans emplacement.
$sansDroit = new User($db);
$sansDroit->id = 0;
$sansDroit->admin = 0;
$sansDroit->rights = new stdClass();
MmimailAcl::resetCache();
$acl3 = new MmimailAcl($db);
if ($sansEmplacement > 0) {
	MmimailTestRun::ok(!$acl3->canReadMessage($sansDroit, $sansEmplacement),
		'sans droit de lecture : un message sans emplacement reste refusé');
}
if ($avecEmplacement > 0) {
	MmimailTestRun::ok(!$acl3->canReadMessage($sansDroit, $avecEmplacement),
		'sans droit de lecture : un message de boîte aussi');
}
MmimailTestRun::ok(!$acl3->canReadMessage($adminUser, 0), 'un identifiant nul est refusé');
MmimailTestRun::ok(!$acl3->canReadMessage($adminUser, -3), 'un identifiant négatif aussi');
MmimailAcl::resetCache();

// Le fil de discussion doit joindre les emplacements en LEFT, sinon un message
// repris disparaît du fil — justement là où on veut voir l'envoi à côté de la réponse.
$vue = file_get_contents($root.'/mmimail_view.php');
MmimailTestRun::ok(strpos($vue, 'LEFT JOIN "'.'.MAIN_DB_PREFIX.'.'"mmimail_location l') !== false,
	'le fil de discussion joint les emplacements en LEFT JOIN');
MmimailTestRun::ok(strpos($vue, 'INNER JOIN "'.'.MAIN_DB_PREFIX.'.'"mmimail_location l') === false,
	'et plus en INNER');
MmimailTestRun::ok(strpos($vue, 'MMIMailNoLocationNotice') !== false,
	'la page explique l\'absence d\'original au lieu de laisser des boutons manquants');
$lang = file_get_contents($root.'/langs/fr_FR/mmimail.lang');
MmimailTestRun::ok(strpos($lang, 'MMIMailNoLocationNotice=') !== false,
	'et le libellé est traduit');
