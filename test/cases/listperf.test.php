<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/test/cases/listperf.test.php
 * \ingroup mmimail
 * \brief   Liste : nombre par page et recherche par correspondant (RM4267).
 *
 * Ce qui est protégé :
 *   1. le sélecteur « nombre par page » est DANS un formulaire (liste et webmail) —
 *      sinon il ne soumet rien ;
 *   2. la recherche par correspondant donne EXACTEMENT les mêmes messages par la
 *      voie rapide (adresses puis messages) que par la recherche directe ;
 *   3. sans adresse correspondante, aucune requête lourde : aucun message ;
 *   4. une fiche rattachée n'est chargée qu'une fois par page.
 */

global $db, $user;

$root = dirname(dirname(dirname(__FILE__)));
require_once $root.'/lib/mmimail_display.lib.php';
require_once $root.'/class/mmimailacl.class.php';
MmimailAcl::resetCache();

MmimailTestRun::group('Liste : le nombre par page');

foreach (array('mmimail_list.php', 'mmimail_webmail.php') as $f) {
	$page = file_get_contents($root.'/'.$f);
	$i = strpos($page, 'print_barre_liste(');
	$avant = substr($page, 0, $i);
	$ouvert = substr_count($avant, "print '<form") - substr_count($avant, "print '</form>';");
	MmimailTestRun::ok($i !== false && $ouvert >= 1, $f.' : le sélecteur est dans un formulaire');
}
$wm = file_get_contents($root.'/mmimail_webmail.php');
MmimailTestRun::ok(strpos($wm, "'fk_account' => \$accountFilter, 'folder' => \$folder, 'onlyfolder' => \$onlyFolder,\n\t'search' => \$search, 'unread' => \$unread) as \$k => \$v)") !== false,
	'webmail : changer le nombre garde dossier, options et recherche');

MmimailTestRun::group('Liste : recherche par correspondant');

// Un correspondant réel de la base : le plus fréquent parmi les expéditeurs.
$r = $db->query("SELECT a.email FROM ".MAIN_DB_PREFIX."mmimail_message m INNER JOIN ".MAIN_DB_PREFIX."mmimail_address a ON a.rowid = m.fk_sender_address"
	." GROUP BY a.email ORDER BY COUNT(*) DESC LIMIT 1");
$o = $r ? $db->fetch_object($r) : null;
if ($o && strpos((string) $o->email, '@') !== false) {
	$cherche = substr((string) $o->email, 0, strpos((string) $o->email, '@'));
	$rapide = function ($peer) use ($db, $user) {
		$res = $db->query("SELECT m.rowid".mmimailListSql($db, $user, array('peer' => $peer))." ORDER BY m.rowid");
		$ids = array();
		while ($res && ($x = $db->fetch_object($res))) {
			$ids[] = (int) $x->rowid;
		}
		return $ids;
	};
	// La référence : la recherche directe, telle qu'avant RM4267.
	$like = "'%".$db->escape($db->escapeforlike($cherche))."%'";
	$P = MAIN_DB_PREFIX;
	$ref = $db->query("SELECT m.rowid FROM ".$P."mmimail_message m LEFT JOIN ".$P."mmimail_address a ON a.rowid = m.fk_sender_address"
		." WHERE 1 = 1".(new MmimailAcl($db))->sqlFilterExists($user, 'm')
		." AND (a.email LIKE ".$like." OR a.display_name_last LIKE ".$like
		." OR EXISTS (SELECT 1 FROM ".$P."mmimail_recipient rp INNER JOIN ".$P."mmimail_address rpa ON rpa.rowid = rp.fk_address"
		." WHERE rp.fk_message = m.rowid AND (rpa.email LIKE ".$like." OR rpa.display_name_last LIKE ".$like.")))"
		." ORDER BY m.rowid");
	$attendu = array();
	while ($ref && ($x = $db->fetch_object($ref))) {
		$attendu[] = (int) $x->rowid;
	}
	$obtenu = $rapide($cherche);
	MmimailTestRun::ok(count($attendu) > 0, 'un correspondant réel a des messages ('.count($attendu).')');
	MmimailTestRun::same($attendu, $obtenu, 'au-delà du plafond (voie de repli) : exactement les mêmes messages que la recherche directe');
	MmimailTestRun::same(null, count($attendu) > MMIMAIL_PEER_MAX_MESSAGES ? mmimailPeerMessageIds($db, mmimailPeerAddressIds($db, $cherche)) : null,
		'au-delà du plafond, la liste de messages est abandonnée');
	$direct = function ($peer) use ($db, $user, $P) {
		$like = "'%".$db->escape($db->escapeforlike($peer))."%'";
		$res = $db->query("SELECT m.rowid FROM ".$P."mmimail_message m LEFT JOIN ".$P."mmimail_address a ON a.rowid = m.fk_sender_address"
			." WHERE 1 = 1".(new MmimailAcl($db))->sqlFilterExists($user, 'm')
			." AND (a.email LIKE ".$like." OR a.display_name_last LIKE ".$like
			." OR EXISTS (SELECT 1 FROM ".$P."mmimail_recipient rp INNER JOIN ".$P."mmimail_address rpa ON rpa.rowid = rp.fk_address"
			." WHERE rp.fk_message = m.rowid AND (rpa.email LIKE ".$like." OR rpa.display_name_last LIKE ".$like.")))"
			." ORDER BY m.rowid");
		$ids = array();
		while ($res && ($x = $db->fetch_object($res))) {
			$ids[] = (int) $x->rowid;
		}
		return $ids;
	};
	// Un correspondant moins fréquent (entre 20 et 500 messages) : la voie rapide.
	$r = $db->query("SELECT a.email FROM ".$P."mmimail_message m INNER JOIN ".$P."mmimail_address a ON a.rowid = m.fk_sender_address"
		." GROUP BY a.email HAVING COUNT(*) BETWEEN 20 AND 500 ORDER BY COUNT(*) DESC LIMIT 1");
	$o2 = $r ? $db->fetch_object($r) : null;
	if ($o2 && strpos((string) $o2->email, '@') !== false) {
		$c2 = substr((string) $o2->email, 0, strpos((string) $o2->email, '@'));
		$att2 = $direct($c2);
		$ids2 = mmimailPeerMessageIds($db, (array) mmimailPeerAddressIds($db, $c2));
		MmimailTestRun::ok(is_array($ids2), 'correspondant moins fréquent ('.count($att2).' messages) : la voie rapide est prise');
		MmimailTestRun::same($att2, $rapide($c2), 'voie rapide : exactement les mêmes messages que la recherche directe');
	}
}
MmimailTestRun::same(array(), mmimailPeerAddressIds($db, 'zz-aucune-adresse-'.mt_rand().'-xx'), 'aucune adresse : liste vide');
MmimailTestRun::ok(strpos(mmimailListSql($db, $user, array('peer' => 'zz-aucune-adresse-'.mt_rand().'-xx')), 'AND 1 = 0') !== false,
	'aucune adresse : aucun message, sans requête lourde');
MmimailTestRun::same(array(), mmimailPeerAddressIds($db, '   '), 'recherche vide : rien');

MmimailTestRun::group('Liste : une fiche chargée une fois');

$lib = file_get_contents($root.'/lib/mmimail_display.lib.php');
$f = strpos($lib, 'function mmimailElementLink(');
$corps = substr($lib, $f, 3000);
MmimailTestRun::ok(strpos($corps, 'static $cache = array();') !== false && strpos($corps, 'array_key_exists($cle, $cache)') !== false
	&& strpos($corps, 'return $cache[$cle] = $object->getNomUrl(') !== false, 'le rendu d\'une fiche est gardé pour la page');
$r = $db->query("SELECT element_type, fk_element FROM ".MAIN_DB_PREFIX."mmimail_message_link WHERE element_type = 'societe' LIMIT 1");
if ($r && ($o = $db->fetch_object($r))) {
	$t = microtime(true); $a = mmimailElementLink($db, 'societe', (int) $o->fk_element); $premier = microtime(true) - $t;
	$t = microtime(true); $b = mmimailElementLink($db, 'societe', (int) $o->fk_element); $second = microtime(true) - $t;
	MmimailTestRun::ok($a === $b && $second < $premier, 'le second rendu d\'une même fiche est identique et ne la recharge pas');
}
