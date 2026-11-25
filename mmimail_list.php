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

global $conf, $db, $langs, $user;

$langs->loadLangs(array("mmimail@mmimail", "mails"));

if (empty($user->rights->mmimail->message->read) && empty($user->admin)) {
	accessforbidden();
}

$search = GETPOST('search', 'alphanohtml');
$accountFilter = GETPOSTINT('fk_account');
$folderFilter = GETPOST('folder', 'alphanohtml');
$direction = GETPOST('direction', 'aZ09');
$page = GETPOSTINT('page') > 0 ? GETPOSTINT('page') : 0;
$limit = GETPOSTINT('limit') > 0 ? GETPOSTINT('limit') : $conf->liste_limit;
$offset = $limit * $page;

$filters = array('search' => $search, 'fk_account' => $accountFilter,
	'folder' => $folderFilter, 'direction' => $direction);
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
print_barre_liste($title, $page, $_SERVER["PHP_SELF"], '', '', '', '', $nbtotal, $nbtotal, 'email', 0, '', '', $limit);

// --- Filtres
$accounts = (new MmimailAccount($db))->fetchAll();
dol_include_once('/mmimail/class/mmimailacl.class.php');
dol_include_once('/mmimail/class/mmiexchanges.class.php');
$acl = new MmimailAcl($db);
$allowed = $acl->allowedAccounts($user);

print '<form method="GET" action="'.$_SERVER["PHP_SELF"].'">';
print '<div class="divsearchfield">';
print '<input type="text" class="minwidth300" name="search" value="'.dol_escape_htmltag($search).'" placeholder="'.$langs->trans("MMIMailSearchPlaceholder").'"> ';
print '<select name="fk_account"><option value="">'.$langs->trans("MMIMailAllAccounts").'</option>';
foreach ((array) $accounts as $one) {
	if (!in_array($one->id, $allowed, true)) {
		continue;
	}
	print '<option value="'.$one->id.'"'.($accountFilter == $one->id ? ' selected' : '').'>'.dol_escape_htmltag($one->label).'</option>';
}
print '</select> ';
print '<select name="direction">';
print '<option value="">'.$langs->trans("MMIMailAllDirections").'</option>';
print '<option value="in"'.($direction == 'in' ? ' selected' : '').'>'.$langs->trans("MMIMailReceived").'</option>';
print '<option value="out"'.($direction == 'out' ? ' selected' : '').'>'.$langs->trans("MMIMailSent").'</option>';
print '</select> ';
print '<input type="submit" class="button small" value="'.$langs->trans("Search").'">';
if ($search !== '' || $accountFilter || $direction !== '') {
	print ' <a class="button button-cancel small" href="'.$_SERVER["PHP_SELF"].'">'.$langs->trans("Reset").'</a>';
}
print '</div></form><br>';

// Les lignes prennent la forme commune des échanges, puis c'est LE rendu du socle
// qui les affiche — le même que l'onglet d'une fiche. Deux tableaux écrits à la
// main auraient divergé à la première colonne ajoutée (RM3377).
$rows = array();
while ($resql && ($obj = $db->fetch_object($resql))) {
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
	);
}

print MmiExchanges::render($rows, array(
	'columns' => MmiExchanges::COLUMNS_LIST,
	'empty'   => $langs->trans("MMIMailNoMessage"),
));

llxFooter();
$db->close();
