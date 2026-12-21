<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/mmimail_list.php
 * \ingroup mmimail
 * \brief   Liste des emails indexés, avec recherche et filtres (RM3332).
 */

require_once dirname(__FILE__).'/main_load.inc.php';
dol_include_once('/mmimail/lib/mmimail.lib.php');
dol_include_once('/mmimail/lib/mmimail_display.lib.php');
dol_include_once('/mmimail/class/mmimailaccount.class.php');
dol_include_once('/mmimail/class/mmimailfolders.class.php');
require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';

global $conf, $db, $langs, $user;

$langs->loadLangs(array("mmimail@mmimail", "mails"));

if (empty($user->rights->mmimail->message->read) && empty($user->admin)) {
	accessforbidden();
}

$search = GETPOST('search', 'alphanohtml');
$accountFilter = GETPOSTINT('fk_account');
$folderFilter = GETPOST('folder', 'alphanohtml');
$direction = GETPOST('direction', 'aZ09');
// Filtres par colonne (RM4100)
$searchSubject = GETPOST('search_subject', 'alphanohtml');
$searchPeer = GETPOST('search_peer', 'alphanohtml');
$searchLinked = GETPOST('search_linked', 'alphanohtml');
$attachments = GETPOST('attachments', 'aZ09');
$dateFrom = dol_mktime(0, 0, 0, GETPOSTINT('datefrommonth'), GETPOSTINT('datefromday'), GETPOSTINT('datefromyear'));
$dateTo = dol_mktime(23, 59, 59, GETPOSTINT('datetomonth'), GETPOSTINT('datetoday'), GETPOSTINT('datetoyear'));
$page = GETPOSTINT('page') > 0 ? GETPOSTINT('page') : 0;
$limit = GETPOSTINT('limit') > 0 ? GETPOSTINT('limit') : $conf->liste_limit;
$offset = $limit * $page;

$filters = array('search' => $search, 'fk_account' => $accountFilter,
	'folder' => $folderFilter, 'direction' => $direction,
	'subject' => $searchSubject, 'peer' => $searchPeer, 'linked' => $searchLinked,
	'attachments' => $attachments, 'date_from' => $dateFrom, 'date_to' => $dateTo);

// Les filtres suivent la pagination : sans eux, la page 2 repartait sans filtre.
$param = mmimailQueryString(array(
	'search' => $search, 'fk_account' => $accountFilter, 'folder' => $folderFilter, 'direction' => $direction,
	'search_subject' => $searchSubject, 'search_peer' => $searchPeer, 'search_linked' => $searchLinked,
	'attachments' => $attachments,
	'datefromday' => $dateFrom ? dol_print_date($dateFrom, '%d') : '', 'datefrommonth' => $dateFrom ? dol_print_date($dateFrom, '%m') : '',
	'datefromyear' => $dateFrom ? dol_print_date($dateFrom, '%Y') : '',
	'datetoday' => $dateTo ? dol_print_date($dateTo, '%d') : '', 'datetomonth' => $dateTo ? dol_print_date($dateTo, '%m') : '',
	'datetoyear' => $dateTo ? dol_print_date($dateTo, '%Y') : '',
	'limit' => (GETPOSTINT('limit') > 0 ? $limit : ''),
));
$hasFilter = ($param !== '');
$fromWhere = mmimailListSql($db, $user, $filters);

$nbtotal = 0;
$resql = $db->query("SELECT COUNT(DISTINCT m.rowid) as nb".$fromWhere);
if ($resql && ($obj = $db->fetch_object($resql))) {
	$nbtotal = (int) $obj->nb;
}

// Plus de DISTINCT : la sélection passe par EXISTS, un message ne sort donc
// qu'une fois (RM3333). Le DISTINCT forçait un tri de tout l'ensemble.
$sql = "SELECT m.rowid, m.subject, m.date_msg, m.direction, m.has_attachments, m.size_bytes,";
$sql .= " m.fk_sender_address, a.email as sender_email, a.display_name_last as sender_name";
$sql .= $fromWhere;
$sql .= " ORDER BY m.date_msg DESC";
$sql .= $db->plimit($limit, $offset);

$resql = $db->query($sql);

llxHeader('', $langs->trans("MMIMailMessages"), '');

$title = $langs->trans("MMIMailMessages");
// Le sélecteur « nombre par page » de Dolibarr soumet le formulaire QUI
// L'ENTOURE : ouvert après lui, il restait orphelin et ne faisait rien (RM4267).
// Le formulaire des filtres l'englobe donc : changer le nombre garde les filtres.
print '<form method="GET" action="'.$_SERVER["PHP_SELF"].'">';
print_barre_liste($title, $page, $_SERVER["PHP_SELF"], $param, '', '', '', $nbtotal, $nbtotal, 'email', 0, '', '', $limit);

// --- Filtres
$accounts = (new MmimailAccount($db))->fetchAll();
dol_include_once('/mmimail/class/mmimailacl.class.php');
dol_include_once('/mmimail/class/mmiexchanges.class.php');
$acl = new MmimailAcl($db);
$allowed = $acl->allowedAccounts($user);

// Un seul formulaire englobe la recherche et le tableau : les filtres sous les
// colonnes et la recherche plein texte partent ensemble.
$form = new Form($db);
print '<div class="divsearchfield">';
print '<input type="text" class="minwidth300" name="search" value="'.dol_escape_htmltag($search).'" placeholder="'.$langs->trans("MMIMailSearchPlaceholder").'"> ';
print '<input type="submit" class="button small" value="'.$langs->trans("Search").'">';
print '</div><br>';

// Filtres par colonne (RM4100), chacun sous sa colonne.
$selAccount = '<select name="fk_account" class="maxwidth150"><option value="">'.$langs->trans("MMIMailAllAccounts").'</option>';
foreach ((array) $accounts as $one) {
	if (!in_array($one->id, $allowed, true)) {
		continue;
	}
	$selAccount .= '<option value="'.$one->id.'"'.($accountFilter == $one->id ? ' selected' : '').'>'.dol_escape_htmltag($one->label).'</option>';
}
$selAccount .= '</select>';
$selFolder = '<select name="folder" class="maxwidth150"><option value="">'.$langs->trans("MMIMailAllFolders").'</option>';
if (!empty($allowed)) {
	$resf = $db->query("SELECT DISTINCT folder FROM ".MAIN_DB_PREFIX."mmimail_location WHERE fk_account IN (".implode(',', array_map('intval', $allowed)).") AND state <> 'deleted' ORDER BY folder");
	while ($resf && ($of = $db->fetch_object($resf))) {
		$selFolder .= '<option value="'.dol_escape_htmltag($of->folder).'"'.($folderFilter === $of->folder ? ' selected' : '').'>'.dol_escape_htmltag(MmimailFolders::displayName($of->folder)).'</option>';
	}
}
$selFolder .= '</select>';
$columnFilters = array(
	'date'     => $form->selectDate($dateFrom ?: -1, 'datefrom', 0, 0, 1, '', 1, 0, 0, '', '', '', '', 1, '', $langs->trans("From"))
		.'<br>'.$form->selectDate($dateTo ?: -1, 'dateto', 0, 0, 1, '', 1, 0, 0, '', '', '', '', 1, '', $langs->trans("to")),
	'way'      => '<select name="direction"><option value="">'.$langs->trans("MMIMailAllDirections").'</option>'
		.'<option value="in"'.($direction == 'in' ? ' selected' : '').'>'.$langs->trans("MMIMailReceived").'</option>'
		.'<option value="out"'.($direction == 'out' ? ' selected' : '').'>'.$langs->trans("MMIMailSent").'</option></select>',
	'peer'     => '<input type="text" class="maxwidth125" name="search_peer" value="'.dol_escape_htmltag($searchPeer).'">',
	'subject'  => '<input type="text" class="maxwidth200" name="search_subject" value="'.dol_escape_htmltag($searchSubject).'">',
	'links'    => '<input type="text" class="maxwidth150" name="search_linked" value="'.dol_escape_htmltag($searchLinked).'">',
	'location' => $selAccount.'<br>'.$selFolder,
	'size'     => '<select name="attachments" title="'.dol_escape_htmltag($langs->trans("MMIMailAttachments")).'"><option value="">📎</option>'
		.'<option value="yes"'.($attachments === 'yes' ? ' selected' : '').'>'.$langs->trans("Yes").'</option>'
		.'<option value="no"'.($attachments === 'no' ? ' selected' : '').'>'.$langs->trans("No").'</option></select> '
		.'<button type="submit" class="liste_titre button_search" name="button_search" value="1">'.img_picto($langs->trans("Search"), 'search').'</button>'
		.($hasFilter ? ' <a class="liste_titre button_removefilter" href="'.$_SERVER["PHP_SELF"].'" title="'.dol_escape_htmltag($langs->trans("RemoveFilter")).'">'.img_picto($langs->trans("RemoveFilter"), 'searchclear').'</a>' : ''),
);

// Les lignes prennent la forme commune des échanges, puis c'est LE rendu du socle
// qui les affiche — le même que l'onglet d'une fiche. Deux tableaux écrits à la
// main auraient divergé à la première colonne ajoutée (RM3377).
$lignesPage = array();
while ($resql && ($obj = $db->fetch_object($resql))) {
	$lignesPage[] = $obj;
}
// Rattachements de toute la page en une requête, libellés en une par type de
// fiche (RM4274) : chaque fiche était rechargée en entier, 1,1 s pour 200 lignes.
mmimailPreloadLinks($db, array_map(function ($o) {
	return (int) $o->rowid;
}, $lignesPage));
// État lu / suivi d'après la base (RM4307). Ici on l'affiche seulement : on
// agit sur un message depuis le webmail.
$drapeaux = mmimailFlagsOf($db, $user, array_map(function ($o) {
	return (int) $o->rowid;
}, $lignesPage), $filters);
$rows = array();
foreach ($lignesPage as $obj) {
	$etat = isset($drapeaux[(int) $obj->rowid]) ? $drapeaux[(int) $obj->rowid] : array('seen' => true, 'flagged' => false, 'location' => 0);
	// Une seule résolution des deux côtés par ligne : l'appeler deux fois
	// doublerait les requêtes de la page.
	$sides = mmimailSidesOf($db, (int) $obj->rowid);
	$peerAddr = $sides['peer'];
	$rows[] = array(
		'date'      => $db->jdate($obj->date_msg),
		'channel'   => 'email',
		'direction' => $obj->direction,
		'peer'      => $peerAddr
			? mmimailPeerLink($db, (int) $peerAddr['id'],
				(string) ($peerAddr['name'] !== '' ? $peerAddr['name'] : $peerAddr['email']))
			: mmimailPeerLink($db, (int) $obj->fk_sender_address,
				(string) ($obj->sender_name ?: $obj->sender_email)),
		'staff'     => mmimailStaffLink($db, $sides['staff']),
		'subject'   => dol_escape_htmltag((string) $obj->subject),
		'excerpt'   => '',
		'url'       => dol_buildpath('/mmimail/mmimail_view.php', 1).'?id='.(int) $obj->rowid,
		'badges'    => (!empty($obj->has_attachments) ? '<span title="'.$langs->trans("MMIMailHasAttachment").'">📎</span>' : ''),
		'links'     => mmimailLinksToHtml($db, (int) $obj->rowid),
		'location'  => mmimailLocationLabel($db, (int) $obj->rowid, $user),
		'size'      => mmimailHumanSize((int) $obj->size_bytes),
		'unread'    => !$etat['seen'],
		'flag'      => mmimailFlagStar($etat['flagged']),
	);
}

print MmiExchanges::render($rows, array(
	'columns' => MmiExchanges::COLUMNS_LIST,
	'empty'   => $langs->trans("MMIMailNoMessage"),
	'filters' => $columnFilters,
));
print '</form>';

llxFooter();
$db->close();
