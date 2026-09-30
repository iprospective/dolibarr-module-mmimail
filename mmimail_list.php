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

$sql = "SELECT DISTINCT m.rowid, m.subject, m.date_msg, m.direction, m.has_attachments, m.size_bytes,";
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

print '<div class="div-table-responsive">';
print '<table class="tagtable liste">';
print '<tr class="liste_titre">';
print '<th>'.$langs->trans("Date").'</th>';
print '<th></th>';
print '<th>'.$langs->trans("MMIMailFrom").'</th>';
print '<th>'.$langs->trans("Subject").'</th>';
print '<th>'.$langs->trans("MMIMailLinkedTo").'</th>';
print '<th>'.$langs->trans("MMIMailLocation").'</th>';
print '<th class="right">'.$langs->trans("Size").'</th>';
print '</tr>';

$nb = 0;
while ($resql && ($obj = $db->fetch_object($resql))) {
	$nb++;
	$url = dol_buildpath('/mmimail/mmimail_view.php', 1).'?id='.$obj->rowid;
	print '<tr class="oddeven">';
	print '<td class="nowraponall">'.dol_print_date($db->jdate($obj->date_msg), 'dayhour').'</td>';
	print '<td class="center">'.mmimailDirectionBadge($obj->direction).'</td>';
	print '<td class="tdoverflowmax200" title="'.dol_escape_htmltag((string) $obj->sender_email).'">';
	print mmimailPeerLink($db, (int) $obj->fk_sender_address, (string) ($obj->sender_name ?: $obj->sender_email));
	print '</td>';
	print '<td class="tdoverflowmax300"><a href="'.$url.'">';
	print dol_escape_htmltag((string) ($obj->subject !== '' ? $obj->subject : '('.$langs->trans("NoSubject").')'));
	print '</a>'.($obj->has_attachments ? ' <span title="'.$langs->trans("MMIMailHasAttachment").'">📎</span>' : '').'</td>';
	print '<td class="tdoverflowmax300">'.mmimailLinksToHtml($db, (int) $obj->rowid).'</td>';
	print '<td class="tdoverflowmax200 opacitymedium small">'.dol_escape_htmltag(mmimailLocationLabel($db, (int) $obj->rowid, $user)).'</td>';
	print '<td class="right opacitymedium small">'.mmimailHumanSize((int) $obj->size_bytes).'</td>';
	print '</tr>';
}
if ($nb === 0) {
	print '<tr class="oddeven"><td colspan="7" class="opacitymedium center">'.$langs->trans("MMIMailNoMessage").'</td></tr>';
}
print '</table></div>';

llxFooter();
$db->close();
