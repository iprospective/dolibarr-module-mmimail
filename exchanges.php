<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/exchanges.php
 * \ingroup mmimail
 * \brief   Onglet « Échanges » des fiches tiers, contact et projet (RM3332).
 *
 * L'onglet ne connaît aucun canal : il demande leurs lignes aux modules par le
 * hook `addExchangeRows` et les affiche dans l'ordre chronologique. Les emails
 * y arrivent par ce chemin, comme les SMS et les appels à venir.
 */

require_once dirname(__FILE__).'/main_load.inc.php';
dol_include_once('/mmimail/lib/mmimail_display.lib.php');
dol_include_once('/mmimail/class/mmimailacl.class.php');
dol_include_once('/mmimail/class/mmiexchanges.class.php');

global $conf, $db, $langs, $user, $hookmanager;

$langs->loadLangs(array("mmimail@mmimail", "companies", "mails", "projects"));

if (empty($user->rights->mmimail->message->read) && empty($user->admin)) {
	accessforbidden();
}

$id = GETPOSTINT('id');
$objectType = GETPOST('objecttype', 'aZ09');
$search = GETPOST('search', 'alphanohtml');
$page = GETPOSTINT('page') > 0 ? GETPOSTINT('page') : 0;
$limit = $conf->liste_limit;

$supported = array(
	'societe'   => array('/societe/class/societe.class.php', 'Societe', 'societe', 'societe_lire'),
	'socpeople' => array('/contact/class/contact.class.php', 'Contact', 'contact', 'contact_lire'),
	'projet'    => array('/projet/class/project.class.php', 'Project', 'projet', 'projet_lire'),
);
if (!isset($supported[$objectType]) || $id <= 0) {
	accessforbidden();
}

require_once DOL_DOCUMENT_ROOT.$supported[$objectType][0];
$className = $supported[$objectType][1];
$object = new $className($db);
if ($object->fetch($id) <= 0) {
	accessforbidden();
}

// Droit de voir la FICHE : on ne montre pas les emails d'un tiers à qui n'a pas
// accès au tiers lui-même.
$moduleRight = $supported[$objectType][2];
if (empty($user->rights->$moduleRight->lire) && empty($user->admin)) {
	accessforbidden();
}

llxHeader('', $langs->trans("MMIExchangeTabTitle"), '');

// En-tête de fiche standard, pour rester dans l'écran d'origine
$head = array();
if ($objectType === 'societe') {
	require_once DOL_DOCUMENT_ROOT.'/core/lib/company.lib.php';
	$head = societe_prepare_head($object);
	print dol_get_fiche_head($head, 'mmimail', $langs->trans("ThirdParty"), -1, 'company');
	dol_banner_tab($object, 'socid', '', 1);
} elseif ($objectType === 'socpeople') {
	require_once DOL_DOCUMENT_ROOT.'/core/lib/contact.lib.php';
	$head = contact_prepare_head($object);
	print dol_get_fiche_head($head, 'mmimail', $langs->trans("Contact"), -1, 'contact');
	dol_banner_tab($object, 'id', '', 1);
} else {
	require_once DOL_DOCUMENT_ROOT.'/core/lib/project.lib.php';
	$head = project_prepare_head($object);
	print dol_get_fiche_head($head, 'mmimail', $langs->trans("Project"), -1, 'project');
	dol_banner_tab($object, 'ref', '', 1);
}
print '<div class="underbanner clearboth"></div>';

print '<br>';

$channel = GETPOST('channel', 'aZ09');
$filters = array('search' => $search, 'channel' => $channel, 'limit' => $limit, 'offset' => $limit * $page);

// Le contexte de hook est celui du SOCLE : tout module sachant produire des
// échanges pour cette fiche y répond, quel que soit son canal.
$hookmanager->initHooks(array(MmiExchanges::HOOK_CONTEXT));
$rows = MmiExchanges::exchange_rows($objectType, $id, $hookmanager, $filters);

print '<form method="GET" action="'.$_SERVER["PHP_SELF"].'">';
print '<input type="hidden" name="id" value="'.$id.'">';
print '<input type="hidden" name="objecttype" value="'.dol_escape_htmltag($objectType).'">';
print '<input type="text" class="minwidth300" name="search" value="'.dol_escape_htmltag($search).'" placeholder="'.$langs->trans("MMIMailSearchPlaceholder").'"> ';
print '<select name="channel"><option value="">'.$langs->trans("MMIExchangeAllChannels").'</option>';
foreach (MmiExchanges::channels() as $code => $def) {
	print '<option value="'.$code.'"'.($channel == $code ? ' selected' : '').'>'.$def['icon'].' '.$langs->trans($def['label']).'</option>';
}
print '</select> ';
print '<input type="submit" class="button small" value="'.$langs->trans("Search").'">';
print ' <span class="opacitymedium">'.$langs->trans("MMIExchangeCount", count($rows)).'</span>';
print '</form><br>';

print MmiExchanges::render($rows);

print dol_get_fiche_end();

llxFooter();
$db->close();
