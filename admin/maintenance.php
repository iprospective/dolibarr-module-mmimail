<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/admin/maintenance.php
 * \ingroup mmimail
 * \brief   Maintenance du module : rattacher, collecter, réconcilier, débloquer (RM4214).
 *
 * Tout ce qui demandait jusqu'ici un accès SSH au serveur. Chaque action annonce
 * ce qu'elle va faire AVANT (boîte de confirmation) et rend un compte rendu
 * chiffré APRÈS. Les opérations longues sont confiées au planificateur.
 */

// Les actions de cette page écrivent : le jeton CSRF est exigé sur toute
// requête portant une action. Déclaratif, AVANT le chargement du cœur.
if (!defined('CSRFCHECK_WITH_TOKEN')) {
	define('CSRFCHECK_WITH_TOKEN', '1');
}

require_once dirname(__FILE__).'/../main_load.inc.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
dol_include_once('/mmimail/lib/mmimail.lib.php');
dol_include_once('/mmimail/lib/mmimail_descriptor.lib.php');
dol_include_once('/mmimail/class/mmimailaccount.class.php');
dol_include_once('/mmimail/class/mmimailconnector.class.php');
dol_include_once('/mmimail/class/mmimailmaintenance.class.php');
dol_include_once('/mmimail/core/modules/modMMIMail.class.php');

global $db, $conf, $langs, $user;

$langs->loadLangs(array('admin', 'mmimail@mmimail'));

if (!$user->admin && empty($user->rights->mmimail->account->admin)) {
	accessforbidden();
}

$action = GETPOST('action', 'aZ09');
$confirm = GETPOST('confirm', 'alpha');
$jobId = GETPOSTINT('jobid');
$jobLabel = GETPOST('job', 'aZ09');
$accountId = GETPOSTINT('accountid');
$since = dol_mktime(0, 0, 0, GETPOSTINT('sincemonth'), GETPOSTINT('sinceday'), GETPOSTINT('sinceyear'));

$maintenance = new MmimailMaintenance($db);
$self = dol_buildpath('/mmimail/admin/maintenance.php', 1);

/**
 * Affiche un compte rendu d'opération en message de l'écran.
 *
 * @param  array  $report Compte rendu (ok, total, lines, error)
 * @param  string $title  Clé de traduction du titre
 * @return void
 */
function mmimailMaintReport($report, $title)
{
	global $langs;

	$details = array();
	foreach ((array) (isset($report['lines']) ? $report['lines'] : array()) as $line) {
		$details[] = $langs->trans($line[0]).' : '.(int) $line[1];
	}
	if (!empty($report['ok'])) {
		setEventMessages($langs->trans($title, (int) $report['total']), $details, 'mesgs');
	} else {
		$error = isset($report['error']) ? $report['error'] : '';
		$details[] = $langs->trans('Error').' : '.$langs->trans($error);
		setEventMessages($langs->trans('MMIMailMaintFailed'), $details, 'errors');
	}
}

/*
 * Actions — toujours après confirmation
 */

if ($action === 'confirm_relinkall' && $confirm === 'yes') {
	mmimailMaintReport($maintenance->relinkAll(), 'MMIMailMaintRelinkDone');
	header('Location: '.$self);
	exit;
}
if ($action === 'relinksince') {
	mmimailMaintReport($maintenance->relinkSince($since), 'MMIMailMaintRelinkDone');
	header('Location: '.$self);
	exit;
}
if ($action === 'confirm_linkdomains' && $confirm === 'yes') {
	mmimailMaintReport($maintenance->linkByDomains(), 'MMIMailMaintRelinkDone');
	header('Location: '.$self);
	exit;
}
if ($action === 'schedule') {
	$res = $maintenance->scheduleNow($jobLabel);
	if ($res['ok']) {
		setEventMessages($langs->trans('MMIMailMaintScheduled', $langs->trans('MMIMailMaintJob'.$jobLabel)), null, 'mesgs');
	} else {
		setEventMessages($langs->trans($res['error']), null, 'errors');
	}
	header('Location: '.$self);
	exit;
}
if ($action === 'confirm_unlock' && $confirm === 'yes') {
	$res = $maintenance->unlockJob($jobId);
	if ($res['ok']) {
		setEventMessages($langs->trans('MMIMailMaintUnlocked', (int) $res['pid']), null, 'mesgs');
	} else {
		setEventMessages($langs->trans($res['error'], isset($res['pid']) ? (int) $res['pid'] : 0), null, 'errors');
	}
	header('Location: '.$self);
	exit;
}
if ($action === 'test' && $accountId > 0) {
	$account = new MmimailAccount($db);
	if ($account->fetch($accountId) > 0) {
		$connector = new MmimailConnector($db, $account);
		$res = $connector->testConnection();
		$connector->disconnect();
		if ($res['imap'] != 'OK') {
			setEventMessages($langs->trans('MMIMailTestImapFailed', $res['imap']), null, 'errors');
		} else {
			setEventMessages($langs->trans('MMIMailTestOk', $res['folders']), null, 'mesgs');
		}
	}
	header('Location: '.$self);
	exit;
}
// Rattachements vers des fiches disparues (RM4276) : retirés sur confirmation.
if ($action === 'confirm_orphans' && $confirm === 'yes') {
	$res = $maintenance->orphanLinks(true);
	if ($res === -1) {
		setEventMessages($maintenance->error, null, 'errors');
	} else {
		setEventMessages($langs->trans('MMIMailMaintOrphansDone', array_sum($res)), null, 'mesgs');
	}
	header('Location: '.$self);
	exit;
}
if ($action === 'confirm_tables' && $confirm === 'yes') {
	$module = new modMMIMail($db);
	$before = array_merge($module->missingTables(), $module->missingIndexes());
	if ($module->loadTables() < 0) {
		setEventMessages($langs->trans('MMIMailMaintTablesFailed', $module->error), null, 'errors');
	} else {
		$after = array_merge($module->missingTables(), $module->missingIndexes());
		$created = array_diff($before, $after);
		if (empty($after)) {
			setEventMessages($langs->trans('MMIMailMaintTablesDone', count($created)), array_values($created), 'mesgs');
		} else {
			setEventMessages($langs->trans('MMIMailMaintTablesStillMissing'), array_values($after), 'errors');
		}
	}
	header('Location: '.$self);
	exit;
}
if ($action === 'confirm_descriptor' && $confirm === 'yes' && !empty($conf->global->MAIN_MODULE_MMIMAIL)) {
	$applied = mmimailDescriptorApply($db, new modMMIMail($db), (int) $conf->entity);
	if ($applied['errors'] || !empty($applied['after']['drift'])) {
		setEventMessages($langs->trans('MMIMailMaintDescriptorFailed', $applied['error']), null, 'errors');
	} else {
		setEventMessages($langs->trans('MMIMailMaintDescriptorDone'), null, 'mesgs');
	}
	header('Location: '.$self);
	exit;
}

/*
 * Affichage
 */

$form = new Form($db);
$counters = $maintenance->counters();
$jobs = $maintenance->jobs();
$descriptor = mmimailDescriptorDiff($db, new modMMIMail($db), (int) $conf->entity);
// Tables ET index plein texte manquants (RM4273) : un index ajouté à une table
// existante n'était créé qu'à la réactivation du module.
$rm4273Module = new modMMIMail($db);
$missingTables = array_merge($rm4273Module->missingTables(), $rm4273Module->missingIndexes());

llxHeader('', $langs->trans('MMIMailMaintenance'), '');
print load_fiche_titre($langs->trans('MMIMailSetup'), '', 'title_setup');
print dol_get_fiche_head(mmimailAdminPrepareHead(), 'maintenance', $langs->trans('ModuleMMIMailName'), -1, 'email');

// Confirmations : chacune dit ce qui va se passer, sur quoi, et combien.
if ($action === 'relinkall') {
	print $form->formconfirm($self, $langs->trans('MMIMailMaintRelinkAll'),
		$langs->trans('MMIMailMaintRelinkAllQuestion', $counters['messages']), 'confirm_relinkall', '', 'yes', 1);
}
if ($action === 'linkdomains') {
	print $form->formconfirm($self, $langs->trans('MMIMailMaintDomains'),
		$langs->trans('MMIMailMaintDomainsQuestion'), 'confirm_linkdomains', '', 'yes', 1);
}
if ($action === 'unlock' && $jobId > 0) {
	print $form->formconfirm($self.'?jobid='.$jobId, $langs->trans('MMIMailMaintUnlock'),
		$langs->trans('MMIMailMaintUnlockQuestion'), 'confirm_unlock', '', 'yes', 1);
}
if ($action === 'orphans') {
	print $form->formconfirm($self, $langs->trans('MMIMailMaintOrphans'),
		$langs->trans('MMIMailMaintOrphansQuestion'), 'confirm_orphans', '', 'yes', 1);
}
if ($action === 'tables') {
	print $form->formconfirm($self, $langs->trans('MMIMailMaintTables'),
		$langs->trans('MMIMailMaintTablesQuestion', implode(', ', $missingTables)), 'confirm_tables', '', 'yes', 1);
}
if ($action === 'descriptor') {
	print $form->formconfirm($self, $langs->trans('MMIMailMaintDescriptor'),
		$langs->trans('MMIMailMaintDescriptorQuestion'), 'confirm_descriptor', '', 'yes', 1);
}

// ── État ────────────────────────────────────────────────────────────────────

print load_fiche_titre($langs->trans('MMIMailMaintState'), '', '');
print '<table class="noborder centpercent">';
print '<tr class="liste_titre"><th>'.$langs->trans('MMIMailMaintIndicator').'</th><th class="right">'.$langs->trans('Value').'</th></tr>';
foreach (array('messages', 'linked_messages', 'message_links', 'address_links') as $key) {
	print '<tr class="oddeven"><td>'.$langs->trans('MMIMailMaintCount_'.$key).'</td>';
	print '<td class="right">'.dol_escape_htmltag((string) $counters[$key]).'</td></tr>';
}
print '</table>';

// Le symptôme de RM4199 : des messages indexés que rien ne rattache.
if ($counters['messages'] > 0 && $counters['linked_messages'] === 0 && $counters['address_links'] > 0) {
	print info_admin($langs->trans('MMIMailMaintNoLinkWarning'), 0, 0, 'warning');
}

// ── Rattachement ───────────────────────────────────────────────────────────

print load_fiche_titre($langs->trans('MMIMailMaintRelinkSection'), '', '');
print '<p class="opacitymedium">'.$langs->trans('MMIMailMaintRelinkHelp').'</p>';
print '<div class="tabsAction">';
print '<a class="butAction" href="'.$self.'?action=relinkall&token='.newToken().'">'.$langs->trans('MMIMailMaintRelinkAll').'</a>';
print '<a class="butAction" href="'.$self.'?action=linkdomains&token='.newToken().'">'.$langs->trans('MMIMailMaintDomains').'</a>';
print '</div>';
print '<form method="POST" action="'.$self.'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="relinksince">';
print $langs->trans('MMIMailMaintRelinkSinceLabel').' ';
print $form->selectDate(dol_time_plus_duree(dol_now(), -7, 'd'), 'since', 0, 0, 0, '', 1, 0);
print ' <input type="submit" class="button small" value="'.dol_escape_htmltag($langs->trans('MMIMailMaintRelinkSince')).'">';
print '</form>';

// ── Travaux planifiés ──────────────────────────────────────────────────────

print load_fiche_titre($langs->trans('MMIMailMaintJobsSection'), '', '');
print '<p class="opacitymedium">'.$langs->trans('MMIMailMaintJobsHelp').'</p>';
print '<table class="noborder centpercent">';
print '<tr class="liste_titre"><th>'.$langs->trans('MMIMailMaintJobCol').'</th>';
print '<th class="center">'.$langs->trans('MMIMailMaintLastRun').'</th>';
print '<th class="center">'.$langs->trans('MMIMailMaintNextRun').'</th>';
print '<th>'.$langs->trans('MMIMailMaintLastOutput').'</th>';
print '<th class="right">'.$langs->trans('Action').'</th></tr>';
if (empty($jobs)) {
	print '<tr class="oddeven"><td colspan="5" class="opacitymedium">'.$langs->trans('MMIMailMaintNoJob').'</td></tr>';
}
foreach ($jobs as $job) {
	print '<tr class="oddeven">';
	print '<td>'.$langs->trans('MMIMailMaintJob'.$job['label']);
	if (!$job['status']) {
		print ' <span class="badge badge-status0 badge-status">'.$langs->trans('Disabled').'</span>';
	} elseif ($job['processing'] && $job['pid_alive']) {
		print ' <span class="badge badge-status4 badge-status">'.$langs->trans('MMIMailMaintRunning', $job['pid']).'</span>';
	} elseif ($job['processing']) {
		print ' <span class="badge badge-status8 badge-status">'.$langs->trans('MMIMailMaintStale', $job['pid']).'</span>';
	}
	print '</td>';
	print '<td class="center nowraponall">'.($job['lastrun'] ? dol_print_date($job['lastrun'], 'dayhour') : '—').'</td>';
	print '<td class="center nowraponall">'.($job['nextrun'] ? dol_print_date($job['nextrun'], 'dayhour') : '—').'</td>';
	print '<td class="small">'.dol_escape_htmltag(dol_trunc($job['lastoutput'], 160)).'</td>';
	print '<td class="right nowraponall">';
	if ($job['processing'] && !$job['pid_alive']) {
		print '<a class="butActionDelete" href="'.$self.'?action=unlock&jobid='.$job['id'].'&token='.newToken().'">'.$langs->trans('MMIMailMaintUnlock').'</a>';
	} elseif ($job['status'] && !$job['processing']) {
		print '<form method="POST" action="'.$self.'" class="inline-block">';
		print '<input type="hidden" name="token" value="'.newToken().'">';
		print '<input type="hidden" name="action" value="schedule">';
		print '<input type="hidden" name="job" value="'.dol_escape_htmltag($job['label']).'">';
		print '<input type="submit" class="button small" value="'.dol_escape_htmltag($langs->trans('MMIMailMaintScheduleNow')).'">';
		print '</form>';
	}
	print '</td></tr>';
}
print '</table>';

// ── Comptes ────────────────────────────────────────────────────────────────

print load_fiche_titre($langs->trans('MMIMailAccounts'), '', '');
print '<table class="noborder centpercent">';
print '<tr class="liste_titre"><th>'.$langs->trans('Label').'</th><th>'.$langs->trans('EMail').'</th>';
print '<th class="center">'.$langs->trans('MMIMailLastSync').'</th><th class="right">'.$langs->trans('Action').'</th></tr>';
$accounts = (new MmimailAccount($db))->fetchAll();
foreach ((array) $accounts as $account) {
	print '<tr class="oddeven"><td>'.dol_escape_htmltag($account->label).'</td>';
	print '<td>'.dol_escape_htmltag($account->email).'</td>';
	print '<td class="center nowraponall">'.($account->date_last_sync ? dol_print_date($account->date_last_sync, 'dayhour') : '—').'</td>';
	print '<td class="right"><form method="POST" action="'.$self.'" class="inline-block">';
	print '<input type="hidden" name="token" value="'.newToken().'">';
	print '<input type="hidden" name="action" value="test">';
	print '<input type="hidden" name="accountid" value="'.(int) $account->id.'">';
	print '<input type="submit" class="button small" value="'.dol_escape_htmltag($langs->trans('MMIMailTestConnection')).'">';
	print '</form></td></tr>';
}
print '</table>';

// ── Tables ─────────────────────────────────────────────────────────────────

print load_fiche_titre($langs->trans('MMIMailMaintTables'), '', '');
if (empty($missingTables)) {
	print '<p>'.img_picto('', 'tick').' '.$langs->trans('MMIMailMaintTablesOk').'</p>';
} else {
	print info_admin($langs->trans('MMIMailMaintTablesMissing', implode(', ', $missingTables)), 0, 0, 'warning');
	print '<div class="tabsAction"><a class="butAction" href="'.$self.'?action=tables&token='.newToken().'">'
		.$langs->trans('MMIMailMaintTablesApply').'</a></div>';
}

// ── Rattachements orphelins (RM4276) ───────────────────────────────────────

print load_fiche_titre($langs->trans('MMIMailMaintOrphans'), '', '');
$orphelins = $maintenance->orphanLinks(false);
if ($orphelins === -1) {
	print info_admin(dol_escape_htmltag($maintenance->error), 0, 0, 'error');
} elseif (empty($orphelins)) {
	print '<p>'.img_picto('', 'tick').' '.$langs->trans('MMIMailMaintOrphansNone').'</p>';
} else {
	$detail = array();
	foreach ($orphelins as $k => $n) {
		list($table, $type) = explode(':', $k);
		$detail[] = $type.' ('.($table === 'mmimail_message_link' ? $langs->trans('MMIMailMaintOrphansMessages') : $langs->trans('MMIMailMaintOrphansAddresses')).') : '.(int) $n;
	}
	print info_admin($langs->trans('MMIMailMaintOrphansFound', array_sum($orphelins)).'<br>'.dol_escape_htmltag(implode(' · ', $detail)), 0, 0, 'warning');
	print '<div class="tabsAction"><a class="butAction" href="'.$self.'?action=orphans&token='.newToken().'">'
		.$langs->trans('MMIMailMaintOrphansApply').'</a></div>';
}

// ── Descripteur ────────────────────────────────────────────────────────────

print load_fiche_titre($langs->trans('MMIMailMaintDescriptor'), '', '');
if (empty($descriptor['drift'])) {
	print '<p>'.img_picto('', 'tick').' '.$langs->trans('MMIMailMaintDescriptorOk').'</p>';
} else {
	print info_admin($langs->trans('MMIMailMaintDescriptorDrift'), 0, 0, 'warning');
	print '<div class="tabsAction"><a class="butAction" href="'.$self.'?action=descriptor&token='.newToken().'">'
		.$langs->trans('MMIMailMaintDescriptorApply').'</a></div>';
}

print dol_get_fiche_end();
llxFooter();
$db->close();
