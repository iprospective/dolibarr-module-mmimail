<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/exchanges.php
 * \ingroup mmimail
 * \brief   Onglet « Échanges » des fiches Dolibarr (RM3332, généralisé RM3377).
 *
 * L'onglet ne connaît aucun canal : il demande leurs lignes aux modules par le
 * hook `addExchangeRows` et les affiche dans l'ordre chronologique. Les emails
 * y arrivent par ce chemin, comme les SMS et les appels à venir.
 *
 * Il ne connaît pas davantage les TYPES d'objet : `MmiExchanges::objectTypes()`
 * dit comment charger une fiche, bâtir son en-tête et vérifier ses droits. Cette
 * page ne porte donc aucun `if` par type — en ajouter un revient à ajouter une
 * ligne dans la table, que le descripteur lit au même endroit.
 */

// Le jeton est vérifié par le cœur pour toute requête portant un « action »
// ou « domaction » : déclarer un domaine décide ce qui entre dans l'index.
define('CSRFCHECK_WITH_TOKEN', 1);

require_once dirname(__FILE__).'/main_load.inc.php';
dol_include_once('/mmimail/lib/mmimail_display.lib.php');
dol_include_once('/mmimail/class/mmimailacl.class.php');
dol_include_once('/mmimail/class/mmiexchanges.class.php');

global $conf, $db, $langs, $user, $hookmanager;

$langs->loadLangs(array("mmimail@mmimail", "companies", "mails", "projects", "propal",
	"orders", "bills", "contracts", "sendings", "interventions", "members", "ticket",
	"supplier_proposal", "users"));

if (empty($user->rights->mmimail->message->read) && empty($user->admin)) {
	accessforbidden();
}

$id = GETPOSTINT('id');
$objectType = GETPOST('objecttype', 'aZ09');
$search = GETPOST('search', 'alphanohtml');
$page = GETPOSTINT('page') > 0 ? GETPOSTINT('page') : 0;
$limit = $conf->liste_limit;

$type = MmiExchanges::objectType($objectType);
if ($type === null || $id <= 0) {
	accessforbidden();
}

require_once DOL_DOCUMENT_ROOT.$type['file'];
$className = $type['class'];
$object = new $className($db);
if ($object->fetch($id) <= 0) {
	accessforbidden();
}

// Droit de voir la FICHE : on ne montre pas les échanges d'un objet à qui n'a pas
// accès à l'objet lui-même. On délègue à `restrictedArea()` du cœur plutôt que de
// lire `$user->rights->…` : elle vérifie AUSSI que l'objet est dans le périmètre
// de l'utilisateur (entité, tiers rattaché), ce qu'une lecture de droit ignore.
// Mode 1 : elle rend 0 au lieu d'arrêter le script, on garde la main sur le refus.
if (!restrictedArea($user, $type['feature'], $object, $type['share'], $type['feature2'],
		$type['keyfield'], 'rowid', 0, 1)) {
	accessforbidden();
}

// ──────────── Domaines déclarés du tiers : ajout et retrait (RM4098) ────────
// Seulement sur une fiche TIERS : un domaine appartient à une entreprise, pas à
// un contact. Le droit exigé est celui d'administrer les comptes — déclarer un
// domaine décide ce qui entre dans l'index.
$domAction = GETPOST('domaction', 'aZ09');
$domMessage = '';
$domErreur = false;
if ($objectType === 'societe' && $domAction !== '' && $id > 0) {
	if (!$user->hasRight('mmimail', 'account', 'admin') && empty($user->admin)) {
		accessforbidden();
	}
	dol_include_once('/mmimail/class/mmimaildomain.class.php');
	$gestion = new MmimailDomain($db);
	if ($domAction === 'add') {
		$res = $gestion->add($user, GETPOST('domain', 'alphanohtml'), $id,
			GETPOSTINT('with_subdomains') ? true : false,
			GETPOSTINT('collect') ? true : false);
		if ($res > 0) {
			$domMessage = $langs->trans('MMIMailDomainAdded');
		} else {
			$domMessage = $gestion->error;
			$domErreur = true;
		}
	} elseif ($domAction === 'remove') {
		$res = $gestion->remove(GETPOSTINT('domid'));
		$domMessage = ($res > 0) ? $langs->trans('MMIMailDomainRemoved') : $gestion->error;
		$domErreur = ($res <= 0);
	}
}

$form = new Form($db);

llxHeader('', $langs->trans("MMIExchangeTabTitle"), '');

// En-tête de fiche standard, pour rester dans l'écran d'origine.
require_once DOL_DOCUMENT_ROOT.$type['lib'];
$head = call_user_func($type['head'], $object);
print dol_get_fiche_head($head, 'mmimail', $langs->trans($type['label']), -1, $type['picto']);
dol_banner_tab($object, $type['banner'], '', 1);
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

// ─────────────────── Domaines déclarés (RM4098) ─────────────────────────────
if ($objectType === 'societe' && $id > 0) {
	dol_include_once('/mmimail/class/mmimaildomain.class.php');
	$gestion = new MmimailDomain($db);
	$siens = $gestion->forThirdparty($id);
	$peutGerer = ($user->hasRight('mmimail', 'account', 'admin') || !empty($user->admin));

	if ($domMessage !== '') {
		print '<div class="'.($domErreur ? 'error' : 'info').'">'.dol_escape_htmltag($domMessage).'</div>';
	}

	print '<div class="div-table-responsive-no-min"><table class="noborder centpercent">';
	print '<tr class="liste_titre"><td colspan="4">'.$langs->trans('MMIMailDomainsTitle');
	print ' '.$form->textwithpicto('', $langs->trans('MMIMailDomainsHelp')).'</td></tr>';

	if (empty($siens)) {
		print '<tr class="oddeven"><td colspan="4" class="opacitymedium">'
			.$langs->trans('MMIMailDomainsNone').'</td></tr>';
	}
	foreach ($siens as $d) {
		print '<tr class="oddeven">';
		print '<td><strong>'.dol_escape_htmltag($d->domain).'</strong></td>';
		print '<td>'.(!empty($d->with_subdomains)
			? '<span class="opacitymedium small">'.$langs->trans('MMIMailDomainWithSub').'</span>'
			: '<span class="opacitymedium small">'.$langs->trans('MMIMailDomainExactOnly').'</span>').'</td>';
		print '<td>'.(!empty($d->collect)
			? '<span class="badge badge-status4 badge-status">'.$langs->trans('MMIMailDomainCollected').'</span>'
			: '<span class="opacitymedium small">'.$langs->trans('MMIMailDomainLinkOnly').'</span>').'</td>';
		print '<td class="right">';
		if ($peutGerer) {
			print '<a href="'.$_SERVER['PHP_SELF'].'?objecttype=societe&id='.$id
				.'&domaction=remove&domid='.((int) $d->rowid).'&token='.newToken().'"';
			print ' class="button button-cancel small">'.$langs->trans('Delete').'</a>';
		}
		print '</td></tr>';
	}

	if ($peutGerer) {
		print '<tr class="oddeven"><td colspan="4">';
		print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'">';
		print '<input type="hidden" name="token" value="'.newToken().'">';
		print '<input type="hidden" name="objecttype" value="societe">';
		print '<input type="hidden" name="id" value="'.$id.'">';
		print '<input type="hidden" name="domaction" value="add">';
		print '<input type="text" name="domain" class="minwidth200" placeholder="'
			.$langs->trans('MMIMailDomainPlaceholder').'"> ';
		print '<label class="paddingright"><input type="checkbox" name="with_subdomains" value="1" checked> '
			.$langs->trans('MMIMailDomainWithSub').'</label>';
		print '<label class="paddingright"><input type="checkbox" name="collect" value="1" checked> '
			.$langs->trans('MMIMailDomainCollect').'</label>';
		print '<input type="submit" class="button small" value="'.$langs->trans('Add').'">';
		print '</form></td></tr>';
	}
	print '</table></div><br>';
}

print MmiExchanges::render($rows, array('columns' => MmiExchanges::COLUMNS_TAB));

print dol_get_fiche_end();

llxFooter();
$db->close();
