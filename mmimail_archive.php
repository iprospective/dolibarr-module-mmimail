<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/mmimail_archive.php
 * \ingroup mmimail
 * \brief   Archivage annuel : propositions, confirmation, exécution (RM3338).
 *
 * Trois écrans en un, et l'ordre est le propos de cette page :
 *
 *   1. ce qu'il y a à archiver, **déduit de la boîte** — pas un champ « année »
 *      à remplir en devinant ;
 *   2. une **confirmation** qui dit exactement ce qui va bouger, d'où vers où,
 *      et combien de messages ;
 *   3. l'exécution, puis son compte rendu.
 *
 * On ne peut pas arriver à l'étape 3 sans avoir lu l'étape 2.
 */

define('CSRFCHECK_WITH_TOKEN', 1);

require_once dirname(__FILE__).'/main_load.inc.php';
dol_include_once('/mmimail/class/mmimailacl.class.php');
dol_include_once('/mmimail/class/mmimailaccount.class.php');
dol_include_once('/mmimail/class/mmimailarchive.class.php');
dol_include_once('/mmimail/class/mmimailfolders.class.php');

global $conf, $db, $langs, $user;

$langs->loadLangs(array('mmimail@mmimail', 'mails'));

// L'archivage réorganise une messagerie : le droit dédié, pas la lecture.
if (!$user->hasRight('mmimail', 'archive', 'run') && empty($user->admin)) {
	accessforbidden();
}

$acl = new MmimailAcl($db);
$allowed = $acl->allowedAccounts($user);
$accountId = GETPOSTINT('fk_account');
$year = GETPOSTINT('year');
$action = GETPOST('action', 'aZ09');

if ($accountId > 0 && !in_array($accountId, $allowed, true) && empty($user->admin)) {
	accessforbidden();
}

$form = new Form($db);
llxHeader('', $langs->trans('MMIMailArchiveTitle'), '');
print load_fiche_titre($langs->trans('MMIMailArchiveTitle'), '', 'email');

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

$compte = new MmimailAccount($db);
$compte->fetch($accountId);
$archive = new MmimailArchive($db);

print '<form method="GET" action="'.$_SERVER['PHP_SELF'].'">';
print '<select name="fk_account" class="minwidth200">';
foreach ($comptes as $one) {
	print '<option value="'.((int) $one->id).'"'.($accountId == $one->id ? ' selected' : '').'>'
		.dol_escape_htmltag($one->label).'</option>';
}
print '</select> <input type="submit" class="button small" value="'.$langs->trans('Refresh').'">';
print '</form><br>';

// L'état de la boîte, dit avant toute chose : une boîte en lecture seule ne
// pourra pas être archivée, et le découvrir après avoir choisi une année serait
// désagréable.
if (!$compte->allowsWrite()) {
	print '<div class="warning">'.$langs->trans('MMIMailArchiveReadOnly').'</div>';
}

// ─────────────────────────── exécution confirmée ────────────────────────────
if ($action === 'confirm_archive' && $year > 0) {
	$res = $archive->run($user, $compte, $year, false);
	if ($res < 0) {
		print '<div class="error">'.dol_escape_htmltag($archive->error).'</div>';
	} else {
		print '<div class="info"><strong>'
			.$langs->trans('MMIMailArchiveDone', $res, $year).'</strong><br>';
		print $langs->trans('MMIMailArchiveStats', $archive->stats['created'],
			$archive->stats['errors']).'<br>';
		print $langs->trans('MMIMailArchiveNext').'</div>';
	}
}

// ──────────────────────────────── confirmation ──────────────────────────────
if ($action === 'archive' && $year > 0) {
	$propositions = $archive->survey($compte, 0);
	$cible = null;
	foreach ($propositions as $p) {
		if ((int) $p['year'] === $year) {
			$cible = $p;
			break;
		}
	}
	if ($cible === null) {
		print '<div class="warning">'.$langs->trans('MMIMailArchiveNothing', $year).'</div>';
	} else {
		print '<div class="tabBar">';
		print '<div class="titre">'.$langs->trans('MMIMailArchiveConfirmTitle', $year).'</div>';
		print '<p>'.$langs->trans('MMIMailArchiveConfirmIntro', $cible['messages'], $year).'</p>';

		// Le détail des mouvements : d'où vers où. C'est ce qui permet de dire
		// « non » en connaissance de cause.
		print '<div class="div-table-responsive-no-min"><table class="noborder centpercent">';
		print '<tr class="liste_titre"><td>'.$langs->trans('MMIMailArchiveFrom').'</td>';
		print '<td>'.$langs->trans('MMIMailArchiveTo').'</td>';
		print '<td class="right">'.$langs->trans('MMIMailArchiveCount').'</td></tr>';
		foreach ($cible['folders'] as $m) {
			print '<tr class="oddeven">';
			print '<td>'.dol_escape_htmltag(MmimailFolders::displayName($m['from'])).'</td>';
			print '<td><strong>'.dol_escape_htmltag(MmimailFolders::displayName($m['to'])).'</strong>';
			print !empty($m['is_sent'])
				? ' <span class="opacitymedium small">('.$langs->trans('MMIMailArchiveSent').')</span>' : '';
			print '</td>';
			print '<td class="right">'.((int) $m['messages']).'</td>';
			print '</tr>';
		}
		print '</table></div>';

		print '<p class="opacitymedium">'.$langs->trans('MMIMailArchiveReassure').'</p>';

		if ($compte->allowsWrite()) {
			print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'">';
			print '<input type="hidden" name="token" value="'.newToken().'">';
			print '<input type="hidden" name="action" value="confirm_archive">';
			print '<input type="hidden" name="fk_account" value="'.$accountId.'">';
			print '<input type="hidden" name="year" value="'.$year.'">';
			print '<input type="submit" class="button" value="'
				.$langs->trans('MMIMailArchiveConfirmButton', $cible['messages']).'"> ';
			print '<a class="button button-cancel" href="'.$_SERVER['PHP_SELF']
				.'?fk_account='.$accountId.'">'.$langs->trans('Cancel').'</a>';
			print '</form>';
		}
		print '</div><br>';
	}
}

// ─────────────────── les propositions, déduites de la boîte ─────────────────
if ($action === '' || $action === 'refresh') {
	$propositions = $archive->survey($compte, 2);

	print '<div class="div-table-responsive-no-min"><table class="noborder centpercent">';
	print '<tr class="liste_titre"><td colspan="4">'.$langs->trans('MMIMailArchiveSuggestTitle');
	print ' '.$form->textwithpicto('', $langs->trans('MMIMailArchiveSuggestHelp')).'</td></tr>';

	if (empty($propositions)) {
		print '<tr class="oddeven"><td colspan="4" class="opacitymedium">'
			.$langs->trans('MMIMailArchiveSuggestNone').'</td></tr>';
	}
	foreach ($propositions as $p) {
		print '<tr class="oddeven">';
		print '<td><strong>'.((int) $p['year']).'</strong></td>';
		print '<td>'.$langs->trans('MMIMailArchiveMessages', (int) $p['messages']).'</td>';
		print '<td class="opacitymedium small">';
		$cibles = array();
		foreach ($p['folders'] as $m) {
			$cibles[MmimailFolders::displayName($m['to'])] = true;
		}
		print dol_escape_htmltag(implode(', ', array_slice(array_keys($cibles), 0, 3)));
		print (count($cibles) > 3 ? ' …' : '');
		print '</td>';
		print '<td class="right"><a class="button small" href="'.$_SERVER['PHP_SELF']
			.'?fk_account='.$accountId.'&year='.((int) $p['year']).'&action=archive&token='.newToken().'">';
		print $langs->trans('MMIMailArchiveExamine').'</a></td>';
		print '</tr>';
	}
	print '</table></div>';
}

llxFooter();
$db->close();
