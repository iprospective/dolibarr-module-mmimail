<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/admin/setup.php
 * \ingroup mmimail
 * \brief   Administration : liste des comptes de messagerie et réglages généraux.
 */

require_once dirname(__FILE__).'/../main_load.inc.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
dol_include_once('/mmimail/lib/mmimail_display.lib.php');
dol_include_once('/mmimail/lib/mmimail.lib.php');
dol_include_once('/mmimail/class/mmimailaccount.class.php');
dol_include_once('/mmimail/class/mmimailconnector.class.php');

global $conf, $db, $langs, $user;

$langs->loadLangs(array("admin", "mmimail@mmimail"));

if (!$user->admin && empty($user->rights->mmimail->account->admin)) {
	accessforbidden();
}

$action = GETPOST('action', 'aZ09');
$accountid = GETPOST('accountid', 'int');

/*
 * Actions
 */

if ($action == 'setconst' && !empty($user->admin)) {
	foreach (array('MMIMAIL_EXCLUDED_FOLDERS_DEFAULT', 'MMIMAIL_BODY_MAX_BYTES', 'MMIMAIL_FETCH_BATCH') as $const) {
		dolibarr_set_const($db, $const, GETPOST($const, 'alphanohtml'), 'chaine', 0, '', $conf->entity);
	}
	// Domaines de l'entreprise (RM4272) : normalisés un par un, le reste est ignoré.
	dol_include_once('/mmimail/class/mmimaildomain.class.php');
	$propres = array();
	foreach (preg_split('/[\s,;]+/', GETPOST('MMIMAIL_OWN_DOMAINS', 'alphanohtml'), -1, PREG_SPLIT_NO_EMPTY) as $raw) {
		$d = MmimailDomain::normalize($raw);
		if ($d !== '') {
			$propres[$d] = true;
		}
	}
	dolibarr_set_const($db, 'MMIMAIL_OWN_DOMAINS', implode(', ', array_keys($propres)), 'chaine', 0, '', $conf->entity);
	// Source d'affichage d'un message (RM4101) : seules les valeurs connues passent.
	$viewSource = GETPOST('MMIMAIL_VIEW_SOURCE', 'aZ09');
	if (in_array($viewSource, array('imap', 'indexed'), true)) {
		dolibarr_set_const($db, 'MMIMAIL_VIEW_SOURCE', $viewSource, 'chaine', 0, '', $conf->entity);
	}
	setEventMessages($langs->trans("RecordModifiedSuccessfully"), null, 'mesgs');
}

if (in_array($action, array('enablesync', 'disablesync')) && $accountid > 0) {
	$account = new MmimailAccount($db);
	if ($account->fetch($accountid) > 0) {
		$state = ($action == 'enablesync' ? MmimailAccount::STATE_ACTIVE : MmimailAccount::STATE_DISABLED);
		if ($account->setSyncState($state, '', $user) > 0) {
			setEventMessages($langs->trans("RecordModifiedSuccessfully"), null, 'mesgs');
		} else {
			setEventMessages($langs->trans($account->error), null, 'errors');
		}
	}
}

if ($action == 'test' && $accountid > 0) {
	$account = new MmimailAccount($db);
	if ($account->fetch($accountid) > 0) {
		$connector = new MmimailConnector($db, $account);
		$res = $connector->testConnection();
		$connector->disconnect();
		if ($res['imap'] != 'OK') {
			setEventMessages($langs->trans("MMIMailTestImapFailed", $res['imap']), null, 'errors');
		} elseif (!empty($res['smtp']) && $res['smtp'] != 'OK') {
			setEventMessages($langs->trans("MMIMailTestSmtpFailed", $res['smtp']), null, 'warnings');
		} else {
			// La détection des dossiers spéciaux est le produit utile du test :
			// on la conserve sur le compte.
			$account->update($user);
			setEventMessages($langs->trans("MMIMailTestOk", $res['folders']), null, 'mesgs');
		}
	}
}

/*
 * Affichage
 */

$form = new Form($db);

llxHeader('', $langs->trans("MMIMailSetup"), '');

print load_fiche_titre($langs->trans("MMIMailSetup"), '', 'title_setup');

$head = mmimailAdminPrepareHead();
print dol_get_fiche_head($head, 'accounts', $langs->trans("ModuleMMIMailName"), -1, 'email');

// --- Comptes

print '<div class="tabsAction">';
print '<a class="butAction" href="'.dol_buildpath('/mmimail/admin/account_card.php', 1).'?action=create">'.$langs->trans("MMIMailNewAccount").'</a>';
print '</div>';

$accounts = (new MmimailAccount($db))->fetchAll();

print '<div class="div-table-responsive-no-min">';
print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<th>'.$langs->trans("Label").'</th>';
print '<th>'.$langs->trans("EMail").'</th>';
print '<th>'.$langs->trans("MMIMailImapHost").'</th>';
print '<th>'.$langs->trans("MMIMailOwner").'</th>';
print '<th class="center">'.$langs->trans("MMIMailSyncState").'</th>';
print '<th class="center">'.$langs->trans("MMIMailLastSync").'</th>';
print '<th class="right">'.$langs->trans("Action").'</th>';
print '</tr>';

if (!is_array($accounts) || count($accounts) == 0) {
	print '<tr class="oddeven"><td colspan="7" class="opacitymedium">'.$langs->trans("MMIMailNoAccount").'</td></tr>';
} else {
	foreach ($accounts as $account) {
		$cardurl = dol_buildpath('/mmimail/admin/account_card.php', 1).'?id='.$account->id;
		print '<tr class="oddeven">';
		print '<td><a href="'.$cardurl.'">'.dol_escape_htmltag($account->label).'</a></td>';
		print '<td>'.dol_escape_htmltag($account->email).'</td>';
		print '<td>'.dol_escape_htmltag($account->imap_host).':'.((int) $account->imap_port).'</td>';
		print '<td>';
		if ($account->fk_user_owner > 0) {
			$owner = new User($db);
			if ($owner->fetch($account->fk_user_owner) > 0) {
				print $owner->getNomUrl(1);
			}
		}
		print '</td>';
		print '<td class="center">'.mmimailSyncStateBadge($account).'</td>';
		print '<td class="center">'.($account->date_last_sync ? dol_print_date($account->date_last_sync, 'dayhour') : '<span class="opacitymedium">—</span>').'</td>';
		print '<td class="right nowraponall">';
		print '<a class="butAction small" href="?action=test&token='.newToken().'&accountid='.$account->id.'">'.$langs->trans("MMIMailTestConnection").'</a>';
		if ($account->sync_state == MmimailAccount::STATE_ACTIVE) {
			print '<a class="butActionDelete small" href="?action=disablesync&token='.newToken().'&accountid='.$account->id.'">'.$langs->trans("MMIMailSyncDisable").'</a>';
		} else {
			print '<a class="butAction small" href="?action=enablesync&token='.newToken().'&accountid='.$account->id.'">'.$langs->trans("MMIMailSyncEnable").'</a>';
		}
		print '</td>';
		print '</tr>';
	}
}
print '</table>';
print '</div>';

// --- Réglages généraux

print '<br>';
print '<form method="POST" action="'.$_SERVER["PHP_SELF"].'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="setconst">';

print '<table class="noborder centpercent">';
print '<tr class="liste_titre"><th>'.$langs->trans("Parameters").'</th><th>'.$langs->trans("Value").'</th></tr>';

print '<tr class="oddeven"><td>'.$langs->trans("MMIMailExcludedFoldersDefault");
print ' '.$form->textwithpicto('', $langs->trans("MMIMailFoldersExcludedHelp"));
print '</td><td><input type="text" class="minwidth300" name="MMIMAIL_EXCLUDED_FOLDERS_DEFAULT" value="'.dol_escape_htmltag(getDolGlobalString('MMIMAIL_EXCLUDED_FOLDERS_DEFAULT')).'"></td></tr>';

print '<tr class="oddeven"><td>'.$langs->trans("MMIMailBodyMaxBytes").'</td>';
print '<td><input type="number" name="MMIMAIL_BODY_MAX_BYTES" value="'.dol_escape_htmltag(getDolGlobalString('MMIMAIL_BODY_MAX_BYTES', '65536')).'"></td></tr>';

print '<tr class="oddeven"><td>'.$langs->trans("MMIMailFetchBatch").'</td>';
print '<td><input type="number" name="MMIMAIL_FETCH_BATCH" value="'.dol_escape_htmltag(getDolGlobalString('MMIMAIL_FETCH_BATCH', '200')).'"></td></tr>';
// Domaines de l'entreprise (RM4272), avec ceux qu'on propose d'y ajouter.
dol_include_once('/mmimail/class/mmimaildomain.class.php');
$rm4272Suggest = (new MmimailDomain($db))->suggestOwnDomains();
print '<tr class="oddeven"><td>'.$langs->trans("MMIMailOwnDomains").'<br><span class="opacitymedium small">'.$langs->trans("MMIMailOwnDomainsHelp").'</span></td>';
print '<td><input type="text" class="minwidth400" id="MMIMAIL_OWN_DOMAINS" name="MMIMAIL_OWN_DOMAINS" value="'.dol_escape_htmltag(getDolGlobalString('MMIMAIL_OWN_DOMAINS')).'">';
if (!empty($rm4272Suggest)) {
	$liste = array();
	foreach ($rm4272Suggest as $d => $n) {
		$liste[] = dol_escape_htmltag($d).' <span class="opacitymedium">('.((int) $n).')</span>';
	}
	print '<br><span class="small">'.$langs->trans("MMIMailOwnDomainsSuggested").' '.implode(', ', $liste).'</span>';
	print ' <a href="#" class="small" onclick="'.dol_escape_htmltag('var i = document.getElementById("MMIMAIL_OWN_DOMAINS"); i.value = (i.value ? i.value + ", " : "") + '
		.json_encode(implode(', ', array_keys($rm4272Suggest))).'; return false;').'">'.$langs->trans("MMIMailOwnDomainsAddSuggested").'</a>';
}
print '</td></tr>';
// Grandes messageries (RM4272) : gérées dans un dictionnaire Dolibarr.
dol_include_once('/mmimail/class/mmimailmatcher.class.php');
$rm4272Dico = MmimailMatcher::publicDomainsFromDictionary(true);
print '<tr class="oddeven"><td>'.$langs->trans("MMIMailDictPublicDomains").'<br><span class="opacitymedium small">'.$langs->trans("MMIMailPublicDomainsHelp").'</span></td>';
print '<td>'.($rm4272Dico === null ? '<span class="warning">'.$langs->trans("MMIMailDictPublicDomainsMissing").'</span>'
	: $langs->trans("MMIMailDictPublicDomainsCount", count($rm4272Dico)))
	.' — <a href="'.DOL_URL_ROOT.'/admin/dict.php">'.$langs->trans("MMIMailDictPublicDomainsManage").'</a></td></tr>';
print '<tr class="oddeven"><td>'.$langs->trans("MMIMailViewSource").'<br><span class="opacitymedium small">'.$langs->trans("MMIMailViewSourceHelp").'</span></td>';
$current = mmimailViewSource(getDolGlobalString('MMIMAIL_VIEW_SOURCE', 'imap'));
print '<td><select name="MMIMAIL_VIEW_SOURCE">';
foreach (array('imap' => 'MMIMailViewSourceImap', 'indexed' => 'MMIMailViewSourceIndexed') as $value => $label) {
	print '<option value="'.$value.'"'.($current === $value ? ' selected' : '').'>'.$langs->trans($label).'</option>';
}
print '</select></td></tr>';

print '</table>';
print '<div class="center"><input type="submit" class="button" value="'.$langs->trans("Save").'"></div>';
print '</form>';

print dol_get_fiche_end();

llxFooter();
$db->close();
