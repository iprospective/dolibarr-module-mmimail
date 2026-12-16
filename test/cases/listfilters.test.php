<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/test/cases/listfilters.test.php
 * \ingroup mmimail
 * \brief   Filtres par colonne de la liste des emails (RM4100).
 *
 * Quatre messages construits pour que chaque filtre ait un cas qui le
 * distingue : un correspondant présent en expéditeur ET en destinataire, un
 * message avec pièce jointe, deux mois différents, un rattachement — et un
 * sujet « 1000 euros » qu'un filtre « 100% » mal échappé ramènerait à tort.
 *
 * Ce qui est protégé :
 *   1. chaque filtre isolément, et leur combinaison ;
 *   2. « % » et « _ » saisis sont cherchés tels quels, pas pris pour des jokers ;
 *   3. une apostrophe ne casse pas la requête ;
 *   4. les filtres suivent la pagination (« & » initial, rien d'orphelin) ;
 *   5. le rendu commun est inchangé quand on ne demande pas de ligne de filtres.
 */

global $db, $user;

$root = dirname(dirname(dirname(__FILE__)));
require_once $root.'/lib/mmimail_display.lib.php';
require_once $root.'/class/mmimailmessage.class.php';
require_once $root.'/class/mmimailaccount.class.php';
require_once $root.'/class/mmiexchanges.class.php';

$P = MAIN_DB_PREFIX;
$suffix = dol_print_date(dol_now(), '%Y%m%d%H%M%S').mt_rand(100, 999);
$tag = 'TESTlf'.$suffix;

// ── 4. Paramètres de pagination ─────────────────────────────────────────────

MmimailTestRun::group('Filtres de liste : paramètres de pagination');

MmimailTestRun::same('', mmimailQueryString(array()), 'aucun filtre : chaîne vide, pas de « & » orphelin');
MmimailTestRun::same('', mmimailQueryString(array('a' => '', 'b' => 0, 'c' => '0', 'd' => null)),
	'les valeurs vides ne sont pas transmises');
MmimailTestRun::same('&search_peer=dupont&direction=in', mmimailQueryString(array('search_peer' => 'dupont', 'x' => '', 'direction' => 'in')),
	'préfixé par « & », comme l\'attend print_barre_liste');
MmimailTestRun::same('&search_subject=100%25+%26+co', mmimailQueryString(array('search_subject' => '100% & co')),
	'les valeurs sont encodées : un « & » saisi ne coupe pas l\'URL');

$page = file_get_contents($root.'/mmimail_list.php');
$i = strpos($page, 'print_barre_liste(');
MmimailTestRun::ok($i !== false && strpos(substr($page, $i, 120), '$param') !== false,
	'la liste transmet ses filtres à la pagination');
foreach (array('search_subject', 'search_peer', 'search_linked', 'attachments', 'datefromday', 'datetoyear', 'direction', 'folder', 'fk_account') as $k) {
	MmimailTestRun::ok(strpos($page, "'".$k."' =>") !== false, 'le filtre « '.$k.' » est dans les paramètres de pagination');
}

// ── 1 à 3. Les filtres SQL ──────────────────────────────────────────────────

MmimailTestRun::group('Filtres de liste : chaque colonne');

$account = new MmimailAccount($db);
$account->label = $tag;
$account->email = 'boite@'.$tag.'.example';
$account->imap_host = 'imap.example.com';
$account->imap_login = $account->email;
$accountId = $account->create($user);
// Le cache des droits est statique : rempli par un test précédent, il ne connaît
// pas ce compte tout juste créé, et la liste filtrerait tout.
require_once $root.'/class/mmimailacl.class.php';
MmimailAcl::resetCache();

$dupont = 'dupont@'.$tag.'.example';
$msgTool = new MmimailMessage($db);
/**
 * Un message de test.
 */
function mmimailLfMessage($msgTool, $accountId, $uid, $subject, $from, $to, $date, $direction, $withAttachment)
{
	$headers = array('message_id' => 'lf-'.$uid.'-'.mt_rand().'@example.com', 'date' => $date, 'subject' => $subject,
		'from' => $from, 'from_name' => '', 'to' => array(array('email' => $to, 'name' => '')),
		'cc' => array(), 'bcc' => array(), 'in_reply_to' => '', 'references' => array(),
		'thread_key' => 'lf-'.$uid, 'is_bulk' => false);
	$att = $withAttachment ? array(array('filename' => 'devis.pdf', 'mimetype' => 'application/pdf', 'filesize' => 1000, 'part_id' => '2')) : array();

	return (int) $msgTool->store(array('headers' => $headers, 'body' => array('text' => 'corps', 'truncated' => false),
		'attachments' => $att, 'direction' => $direction, 'size' => 2000),
		array('fk_account' => $accountId, 'folder' => 'INBOX', 'uidvalidity' => 1, 'uid' => $uid, 'flags' => array()));
}
$nov = dol_mktime(10, 0, 0, 11, 10, 2026);
$dec = dol_mktime(10, 0, 0, 12, 5, 2026);
$dec2 = dol_mktime(10, 0, 0, 12, 10, 2026);
$m1 = mmimailLfMessage($msgTool, $accountId, 9101, 'Devis piscine', $dupont, $account->email, $nov, 'in', true);
$m2 = mmimailLfMessage($msgTool, $accountId, 9102, 'Facture décembre', $account->email, $dupont, $dec, 'out', false);
$m3 = mmimailLfMessage($msgTool, $accountId, 9103, 'Offre 100% remboursée', 'autre@'.$tag.'.example', $account->email, $dec2, 'in', false);
$m4 = mmimailLfMessage($msgTool, $accountId, 9104, 'Acompte de 1000 euros', 'autre@'.$tag.'.example', $account->email, $dec2, 'in', false);
MmimailTestRun::ok($m1 > 0 && $m2 > 0 && $m3 > 0 && $m4 > 0, 'quatre messages de test indexés');

// Un contact rattaché au premier message.
$author = (int) $db->fetch_object($db->query("SELECT MIN(rowid) r FROM ".$P."user WHERE statut = 1"))->r;
$db->query("INSERT INTO ".$P."socpeople (entity, lastname, firstname, email, datec, statut, fk_user_creat)"
	." VALUES (1, 'Zorglubovitch".$suffix."', 'Anne', 'anne@".$tag.".example', '".$db->idate(dol_now())."', 1, ".$author.")");
$contactId = (int) $db->last_insert_id($P.'socpeople');
$db->query("INSERT INTO ".$P."mmimail_message_link (fk_message, element_type, fk_element, matched_by, date_creation)"
	." VALUES (".$m1.", 'socpeople', ".$contactId.", 'test', '".$db->idate(dol_now())."')");

/**
 * Les messages de test que retient un jeu de filtres, sous forme « 1234 ».
 */
function mmimailLfRun($db, $user, $accountId, $filters, $ids)
{
	$filters['fk_account'] = $accountId;
	$sql = "SELECT m.rowid".mmimailListSql($db, $user, $filters)." ORDER BY m.rowid";
	$res = $db->query($sql);
	if (!$res) {
		return 'ERREUR SQL : '.$db->lasterror();
	}
	$out = '';
	while ($o = $db->fetch_object($res)) {
		$k = array_search((int) $o->rowid, $ids, true);
		if ($k !== false) {
			$out .= $k;
		}
	}

	return $out;
}
$ids = array(1 => $m1, 2 => $m2, 3 => $m3, 4 => $m4);
$run = function ($filters) use ($db, $user, $accountId, $ids) {
	return mmimailLfRun($db, $user, $accountId, $filters, $ids);
};

MmimailTestRun::same('1234', $run(array()), 'sans filtre : les quatre');
MmimailTestRun::same('1', $run(array('subject' => 'devis')), 'sujet « devis » (casse ignorée)');
MmimailTestRun::same('12', $run(array('peer' => 'dupont')),
	'correspondant « dupont » : en EXPÉDITEUR du 1, en DESTINATAIRE du 2');
MmimailTestRun::same('2', $run(array('direction' => 'out')), 'sens : envoyés');
MmimailTestRun::same('1', $run(array('attachments' => 'yes')), 'avec pièce jointe');
MmimailTestRun::same('234', $run(array('attachments' => 'no')), 'sans pièce jointe');
MmimailTestRun::same('1234', $run(array('attachments' => 'peut-être')), 'une valeur de pièce jointe inconnue est ignorée');
MmimailTestRun::same('234', $run(array('date_from' => dol_mktime(0, 0, 0, 12, 1, 2026))), 'à partir du 1er décembre');
MmimailTestRun::same('1', $run(array('date_to' => dol_mktime(23, 59, 59, 11, 30, 2026))), 'jusqu\'au 30 novembre inclus');
MmimailTestRun::same('2', $run(array('date_from' => dol_mktime(0, 0, 0, 12, 5, 2026), 'date_to' => dol_mktime(23, 59, 59, 12, 5, 2026))),
	'une seule journée, bornes incluses');
MmimailTestRun::same('1', $run(array('linked' => 'zorglubovitch'.$suffix)), 'rattaché au contact, par son nom');
MmimailTestRun::same('1', $run(array('linked' => 'Anne Zorglub')), 'par prénom et nom');

MmimailTestRun::group('Filtres de liste : combinaisons et échappement');

MmimailTestRun::same('1', $run(array('peer' => 'dupont', 'direction' => 'in')), 'correspondant ET sens se combinent');
MmimailTestRun::same('', $run(array('peer' => 'dupont', 'attachments' => 'yes', 'direction' => 'out')), 'trois filtres incompatibles : rien');
MmimailTestRun::same('3', $run(array('subject' => '100%')),
	'« 100% » est cherché TEL QUEL : « 1000 euros » ne ressort pas');
MmimailTestRun::same('', $run(array('subject' => 'Devis_piscine')), 'un « _ » saisi n\'est pas un joker');
MmimailTestRun::ok(strpos($run(array('peer' => "o'brien", 'subject' => "l'offre", 'linked' => "d'Artagnan")), 'ERREUR') === false,
	'une apostrophe ne casse pas la requête');
MmimailTestRun::same('34', $run(array('search' => 'autre@'.$tag)), 'la recherche plein texte reste disponible');
MmimailTestRun::same('4', $run(array('search' => 'autre@'.$tag, 'subject' => 'acompte')), 'et se combine aux filtres de colonne');

// ── 5. Le rendu commun ──────────────────────────────────────────────────────

MmimailTestRun::group('Filtres de liste : rendu');

$rows = array(array('date' => dol_now(), 'channel' => 'email', 'direction' => 'in', 'peer' => 'P', 'staff' => '', 'subject' => 'S',
	'excerpt' => '', 'url' => '', 'badges' => '', 'links' => '', 'location' => '', 'size' => '1 Ko', 'module' => 'mmimail'));
$base = array('columns' => MmiExchanges::COLUMNS_LIST);
$plain = MmiExchanges::render($rows, $base);
MmimailTestRun::same($plain, MmiExchanges::render($rows, $base + array('filters' => array())),
	'sans filtre demandé, le rendu est STRICTEMENT inchangé');
MmimailTestRun::ok(strpos($plain, 'liste_titre_filter') === false, 'et ne contient pas de ligne de filtres');

$with = MmiExchanges::render($rows, $base + array('filters' => array('subject' => '<input name="search_subject">', 'size' => '<b>OK</b>')));
$head = strpos($with, 'class="liste_titre"');
$filterRow = strpos($with, 'liste_titre_filter');
$firstData = strpos($with, 'class="oddeven"');
MmimailTestRun::ok($head !== false && $filterRow > $head && $filterRow < $firstData, 'la ligne de filtres est SOUS les en-têtes, avant les données');
preg_match('/<tr class="liste_titre_filter">(.*?)<\/tr>/s', $with, $m);
$cells = isset($m[1]) ? substr_count($m[1], '<td') : 0;
MmimailTestRun::same(count(MmiExchanges::COLUMNS_LIST), $cells, 'une cellule par colonne');
$pos = array_search('subject', MmiExchanges::COLUMNS_LIST, true);
$parts = isset($m[1]) ? explode('</td>', $m[1]) : array();
MmimailTestRun::ok(isset($parts[$pos]) && strpos($parts[$pos], 'search_subject') !== false, 'le filtre de sujet est sous la colonne Sujet');

// ── Nettoyage ───────────────────────────────────────────────────────────────

$in = implode(',', array_map('intval', array($m1, $m2, $m3, $m4)));
foreach (array('mmimail_message_link', 'mmimail_location', 'mmimail_recipient', 'mmimail_attachment', 'mmimail_body') as $t) {
	$db->query("DELETE FROM ".$P.$t." WHERE fk_message IN (".$in.")");
}
$db->query("DELETE FROM ".$P."mmimail_message WHERE rowid IN (".$in.")");
$db->query("DELETE FROM ".$P."mmimail_address WHERE email LIKE '%".$db->escape($tag)."%'");
$db->query("DELETE FROM ".$P."socpeople WHERE rowid = ".(int) $contactId);
$db->query("DELETE FROM ".$P."mmimail_account WHERE rowid = ".(int) $accountId);
