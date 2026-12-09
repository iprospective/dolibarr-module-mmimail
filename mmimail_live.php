<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/mmimail_live.php
 * \ingroup mmimail
 * \brief   Vue « live » : la boîte telle qu'elle est, pas telle qu'on l'a indexée (RM4099).
 *
 * Le webmail lit l'index : il ne montre donc que ce qui a été collecté. En mode
 * « liés seulement », le prospect dont on voudrait créer la fiche est
 * précisément celui qu'on ne voit pas. Cette page lit le dossier EN DIRECT et
 * marque ensuite chaque message selon qu'il est indexé ou non.
 *
 * Elle n'écrit rien : `EXAMINE` et `BODY.PEEK`, aucune insertion. Regarder un
 * message ici ne l'indexe pas et ne le marque pas comme lu.
 */

// Le jeton est vérifié par le cœur : déclarer un domaine depuis cette page
// décide ce qui entrera dans l'index.
define('CSRFCHECK_WITH_TOKEN', 1);

require_once dirname(__FILE__).'/main_load.inc.php';
dol_include_once('/mmimail/lib/mmimail_display.lib.php');
dol_include_once('/mmimail/class/mmimailacl.class.php');
dol_include_once('/mmimail/class/mmimailaccount.class.php');
dol_include_once('/mmimail/class/mmimailfolders.class.php');
dol_include_once('/mmimail/class/mmimaillive.class.php');
dol_include_once('/mmimail/class/mmimaildomain.class.php');

global $conf, $db, $langs, $user;

$langs->loadLangs(array('mmimail@mmimail', 'mails', 'companies'));

if (empty($user->rights->mmimail->message->read) && empty($user->admin)) {
	accessforbidden();
}

$acl = new MmimailAcl($db);
$allowed = $acl->allowedAccounts($user);

$accountId = GETPOSTINT('fk_account');
$folder = GETPOST('folder', 'alphanohtml');
$page = GETPOSTINT('page') > 0 ? GETPOSTINT('page') : 0;
$limit = GETPOSTINT('limit') > 0 ? GETPOSTINT('limit') : 50;
$action = GETPOST('action', 'aZ09');

if ($accountId > 0 && !in_array($accountId, $allowed, true) && empty($user->admin)) {
	accessforbidden();
}

$form = new Form($db);
$message = '';
$erreur = false;

// ──────── déclarer un domaine depuis la liste des inconnus (RM4098) ─────────
if ($action === 'adddomain') {
	if (!$user->hasRight('mmimail', 'account', 'admin') && empty($user->admin)) {
		accessforbidden();
	}
	$gestion = new MmimailDomain($db);
	$res = $gestion->add($user, GETPOST('domain', 'alphanohtml'), GETPOSTINT('fk_soc'), true, true);
	if ($res > 0) {
		$message = $langs->trans('MMIMailDomainAdded');
	} else {
		$message = $gestion->error;
		$erreur = true;
	}
}

llxHeader('', $langs->trans('MMIMailLiveTitle'), '');
print load_fiche_titre($langs->trans('MMIMailLiveTitle'), '', 'email');

print '<div class="info">'.$langs->trans('MMIMailLiveIntro').'</div>';

// Choix de la boîte et du dossier.
$comptes = array();
foreach ((array) (new MmimailAccount($db))->fetchAll() as $one) {
	if (in_array((int) $one->id, $allowed, true)) {
		$comptes[] = $one;
	}
}
if (empty($comptes)) {
	print '<div class="warning">'.$langs->trans('MMIMailNoAccountReadable').'</div>';
	llxFooter();
	$db->close();
	exit;
}
if ($accountId <= 0) {
	$accountId = (int) $comptes[0]->id;
}

print '<form method="GET" action="'.$_SERVER['PHP_SELF'].'">';
print '<select name="fk_account" class="minwidth200">';
foreach ($comptes as $one) {
	print '<option value="'.((int) $one->id).'"'.($accountId == $one->id ? ' selected' : '').'>'
		.dol_escape_htmltag($one->label).'</option>';
}
print '</select> ';

$compte = new MmimailAccount($db);
$compte->fetch($accountId);

// Les dossiers, lus en direct eux aussi : on veut voir ceux qui ne sont PAS
// collectés, puisque c'est là que se trouvent les inconnus.
$connecteur = null;
$dossiers = array();
dol_include_once('/mmimail/class/mmimailconnector.class.php');
$connecteur = new MmimailConnector($db, $compte);
if ($connecteur->connect() >= 0) {
	$liste = $connecteur->listFolders();
	if (is_array($liste)) {
		foreach ($liste as $chemin => $info) {
			$p = is_array($info) ? (isset($info['path']) ? $info['path'] : $chemin) : $chemin;
			$flags = (is_array($info) && isset($info['flags'])) ? (array) $info['flags'] : array();
			$selectionnable = true;
			foreach ($flags as $f) {
				if (strtolower(trim((string) $f)) === '\\noselect') {
					$selectionnable = false;
				}
			}
			if ($selectionnable) {
				$dossiers[] = (string) $p;
			}
		}
	}
	$connecteur->disconnect();
}
sort($dossiers);
if ($folder === '' && !empty($dossiers)) {
	$folder = in_array('INBOX', $dossiers, true) ? 'INBOX' : $dossiers[0];
}

print '<select name="folder" class="minwidth300">';
foreach ($dossiers as $d) {
	print '<option value="'.dol_escape_htmltag($d).'"'.($folder === $d ? ' selected' : '').'>'
		.dol_escape_htmltag(MmimailFolders::displayName($d)).'</option>';
}
print '</select> ';
print '<input type="submit" class="button small" value="'.$langs->trans('MMIMailLiveLoad').'">';
print '</form><br>';

if ($message !== '') {
	print '<div class="'.($erreur ? 'error' : 'info').'">'.dol_escape_htmltag($message).'</div>';
}

if ($folder === '') {
	print '<div class="warning">'.$langs->trans('MMIMailLiveNoFolder').'</div>';
	llxFooter();
	$db->close();
	exit;
}

// ──────────────────────────── la lecture directe ────────────────────────────
$live = new MmimailLive($db);
$lignes = $live->page($compte, $folder, $page, $limit);
if ($lignes === null) {
	print '<div class="error">'.dol_escape_htmltag($live->error).'</div>';
	llxFooter();
	$db->close();
	exit;
}

$param = '&fk_account='.$accountId.'&folder='.urlencode($folder).'&limit='.$limit;
print_barre_liste(
	dol_escape_htmltag(MmimailFolders::displayName($folder)),
	$page, $_SERVER['PHP_SELF'], $param, '', '', '', count($lignes), $live->total, 'email', 0, '', '', $limit
);

$indexes = 0;
foreach ($lignes as $l) {
	if (!empty($l['indexed'])) {
		$indexes++;
	}
}
print '<div class="opacitymedium">'.$langs->trans('MMIMailLiveCounts', count($lignes), $indexes,
	count($lignes) - $indexes).'</div>';

print '<div class="div-table-responsive"><table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<td>'.$langs->trans('Date').'</td>';
print '<td>'.$langs->trans('MMIMailFrom').'</td>';
print '<td>'.$langs->trans('Subject').'</td>';
print '<td>'.$langs->trans('MMIMailLiveState').'</td>';
print '<td>'.$langs->trans('MMIMailLinkedTo').'</td>';
print '</tr>';

foreach ($lignes as $l) {
	print '<tr class="oddeven'.(empty($l['seen']) ? ' bold' : '').'">';
	print '<td class="nowraponall">'.dol_print_date($l['date'], 'dayhour').'</td>';
	print '<td class="tdoverflowmax200" title="'.dol_escape_htmltag($l['from']).'">';
	print dol_escape_htmltag($l['from_name'] !== '' ? $l['from_name'] : $l['from']);
	print '</td>';
	print '<td class="tdoverflowmax300">'.dol_escape_htmltag($l['subject']).'</td>';
	print '<td class="nowraponall">';
	if (!empty($l['indexed'])) {
		print '<a href="'.dol_buildpath('/mmimail/mmimail_view.php', 1).'?id='.((int) $l['indexed']).'">';
		print '<span class="badge badge-status4 badge-status">'.$langs->trans('MMIMailLiveIndexed').'</span></a>';
	} else {
		print '<span class="opacitymedium small">'.$langs->trans('MMIMailLiveNotIndexed').'</span>';
	}
	print '</td><td class="nowraponall">';
	if (!empty($l['linked'])) {
		print mmimailLinksFromPairs($db, $l['linked']);
	} elseif (!empty($l['domain_soc'])) {
		print '<span class="opacitymedium small">'.$langs->trans('MMIMailLiveByDomain').'</span>';
	} else {
		print '<span class="opacitymedium small">—</span>';
	}
	print '</td></tr>';
}
if (empty($lignes)) {
	print '<tr class="oddeven"><td colspan="5" class="opacitymedium">'
		.$langs->trans('MMIMailLiveEmpty').'</td></tr>';
}
print '</table></div>';

// ─────────── les correspondants inconnus de cette page, par domaine ─────────
$inconnus = MmimailLive::unknownByDomain($lignes);
if (!empty($inconnus)) {
	print '<br><div class="div-table-responsive-no-min"><table class="noborder centpercent">';
	print '<tr class="liste_titre"><td colspan="3">'.$langs->trans('MMIMailLiveUnknownTitle');
	print ' '.$form->textwithpicto('', $langs->trans('MMIMailLiveUnknownHelp')).'</td></tr>';
	$peutGerer = ($user->hasRight('mmimail', 'account', 'admin') || !empty($user->admin));
	foreach ($inconnus as $domaine => $def) {
		print '<tr class="oddeven">';
		print '<td><strong>'.dol_escape_htmltag($domaine).'</strong></td>';
		print '<td class="opacitymedium small">'
			.$langs->trans('MMIMailLiveUnknownCounts', count($def['adresses']), $def['messages']);
		print '<br>'.dol_escape_htmltag(implode(', ', array_slice($def['adresses'], 0, 4)));
		print (count($def['adresses']) > 4 ? ' …' : '').'</td>';
		print '<td class="right">';
		if ($peutGerer) {
			print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'" style="display:inline">';
			print '<input type="hidden" name="token" value="'.newToken().'">';
			print '<input type="hidden" name="action" value="adddomain">';
			print '<input type="hidden" name="fk_account" value="'.$accountId.'">';
			print '<input type="hidden" name="folder" value="'.dol_escape_htmltag($folder).'">';
			print '<input type="hidden" name="domain" value="'.dol_escape_htmltag($domaine).'">';
			print $form->select_company('', 'fk_soc', '', '1', 0, 0, array(), 0, 'minwidth200');
			print ' <input type="submit" class="button small" value="'
				.$langs->trans('MMIMailLiveDeclare').'">';
			print '</form>';
		}
		print '</td></tr>';
	}
	print '</table></div>';
}

llxFooter();
$db->close();
