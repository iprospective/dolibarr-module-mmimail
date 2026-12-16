<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/admin/signatures.php
 * \ingroup mmimail
 * \brief   Signatures multiples par compte, avec aperçu rendu (RM3337).
 */

if (!defined('CSRFCHECK_WITH_TOKEN')) {
	define('CSRFCHECK_WITH_TOKEN', '1');
}

require_once dirname(__FILE__).'/../main_load.inc.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
dol_include_once('/mmimail/lib/mmimail.lib.php');
dol_include_once('/mmimail/class/mmimailaccount.class.php');
dol_include_once('/mmimail/class/mmimailsignature.class.php');

global $db, $conf, $langs, $user, $mysoc;

$langs->loadLangs(array('admin', 'mmimail@mmimail'));

if (!$user->admin && empty($user->rights->mmimail->account->admin)) {
	accessforbidden();
}

$action = GETPOST('action', 'aZ09');
$confirm = GETPOST('confirm', 'alpha');
$id = GETPOSTINT('id');
$accountId = GETPOSTINT('accountid');
$self = dol_buildpath('/mmimail/admin/signatures.php', 1);

$accounts = (array) (new MmimailAccount($db))->fetchAll();
if ($accountId <= 0 && !empty($accounts)) {
	$accountId = (int) reset($accounts)->id;
}
$back = $self.'?accountid='.$accountId;

/*
 * Actions
 */

if ($action === 'save' && $accountId > 0) {
	$sig = new MmimailSignature($db);
	if ($id > 0 && $sig->fetch($id) <= 0) {
		accessforbidden();
	}
	$sig->fk_account = $accountId;
	$sig->label = GETPOST('label', 'alphanohtml');
	// Le contenu est du texte : les balises sont retirées, les retours à la ligne gardés.
	$sig->content = GETPOST('content', 'nohtml');
	$sig->is_default = GETPOSTINT('is_default') ? 1 : 0;
	$res = $id > 0 ? $sig->update($user) : $sig->create($user);
	if ($res > 0 && $id > 0 && $sig->is_default) {
		$sig->makeDefault();
	}
	if ($res < 0) {
		setEventMessages($langs->trans($sig->error), null, 'errors');
		$action = $id > 0 ? 'edit' : 'create';
		$formSig = $sig;
	} else {
		setEventMessages($langs->trans('MMIMailSignatureSaved'), null, 'mesgs');
		header('Location: '.$back);
		exit;
	}
}
if ($action === 'setdefault' && $id > 0) {
	$sig = new MmimailSignature($db);
	if ($sig->fetch($id) > 0) {
		$sig->makeDefault();
	}
	header('Location: '.$back);
	exit;
}
if ($action === 'confirm_delete' && $confirm === 'yes' && $id > 0) {
	$sig = new MmimailSignature($db);
	if ($sig->fetch($id) > 0 && $sig->delete() > 0) {
		setEventMessages($langs->trans('MMIMailSignatureDeleted'), null, 'mesgs');
	}
	header('Location: '.$back);
	exit;
}

/*
 * Affichage
 */

$form = new Form($db);

llxHeader('', $langs->trans('MMIMailSignatures'), '');
print load_fiche_titre($langs->trans('MMIMailSetup'), '', 'title_setup');
print dol_get_fiche_head(mmimailAdminPrepareHead(), 'signatures', $langs->trans('ModuleMMIMailName'), -1, 'email');

if (empty($accounts)) {
	print '<p class="opacitymedium">'.$langs->trans('MMIMailNoAccount').'</p>';
	print dol_get_fiche_end();
	llxFooter();
	exit;
}

if ($action === 'delete' && $id > 0) {
	print $form->formconfirm($self.'?id='.$id.'&accountid='.$accountId, $langs->trans('MMIMailSignatureDelete'),
		$langs->trans('MMIMailSignatureDeleteQuestion'), 'confirm_delete', '', 'yes', 1);
}

// Choix du compte
$names = array();
foreach ($accounts as $acc) {
	$names[(int) $acc->id] = $acc->label.' ('.$acc->email.')';
}
print '<form method="GET" action="'.$self.'">'.$langs->trans('MMIMailSignatureAccount').' '
	.$form->selectarray('accountid', $names, $accountId, 0, 0, 0, 'onchange="this.form.submit()"').'</form><br>';

// Formulaire
if (in_array($action, array('create', 'edit'), true)) {
	if (!isset($formSig)) {
		$formSig = new MmimailSignature($db);
		if ($action === 'edit' && $id > 0) {
			$formSig->fetch($id);
		}
	}
	print '<form method="POST" action="'.$self.'">';
	print '<input type="hidden" name="token" value="'.newToken().'">';
	print '<input type="hidden" name="action" value="save">';
	print '<input type="hidden" name="id" value="'.(int) $formSig->id.'">';
	print '<input type="hidden" name="accountid" value="'.(int) $accountId.'">';
	print '<table class="border centpercent">';
	print '<tr><td class="titlefield fieldrequired">'.$langs->trans('Label').'</td><td><input class="minwidth300" name="label" value="'.dol_escape_htmltag($formSig->label).'"></td></tr>';
	print '<tr><td class="tdtop fieldrequired">'.$langs->trans('MMIMailSignatureContent').'</td><td>';
	print '<textarea name="content" rows="7" class="centpercent">'.dol_escape_htmltag($formSig->content).'</textarea>';
	print '<br><span class="opacitymedium small">'.$langs->trans('MMIMailSignatureVariablesHelp', '{'.implode('}, {', MmimailSignature::VARIABLES).'}').'</span></td></tr>';
	print '<tr><td>'.$langs->trans('MMIMailSignatureDefault').'</td><td><input type="checkbox" name="is_default" value="1"'.($formSig->is_default ? ' checked' : '').'></td></tr>';
	print '</table>';
	print '<div class="center"><input type="submit" class="button" value="'.dol_escape_htmltag($langs->trans('Save')).'">';
	print ' <a class="button button-cancel" href="'.$back.'">'.$langs->trans('Cancel').'</a></div>';
	print '</form><br>';
}

// Liste
print '<div class="tabsAction"><a class="butAction" href="'.$back.'&action=create">'.$langs->trans('MMIMailSignatureNew').'</a></div>';
$signatures = MmimailSignature::fetchForAccount($db, $accountId);
print '<table class="noborder centpercent"><tr class="liste_titre"><th>'.$langs->trans('Label').'</th>';
print '<th>'.$langs->trans('MMIMailSignaturePreview', dol_escape_htmltag($user->getFullName($langs))).'</th>';
print '<th class="center">'.$langs->trans('MMIMailSignatureDefault').'</th><th class="right">'.$langs->trans('Action').'</th></tr>';
if (empty($signatures)) {
	print '<tr class="oddeven"><td colspan="4" class="opacitymedium">'.$langs->trans('MMIMailSignatureNone').'</td></tr>';
}
foreach ($signatures as $sig) {
	print '<tr class="oddeven"><td class="tdtop">'.dol_escape_htmltag($sig->label).'</td>';
	print '<td class="small">'.nl2br(dol_escape_htmltag($sig->render($user, $mysoc))).'</td>';
	print '<td class="center tdtop">';
	if ($sig->is_default) {
		print img_picto($langs->trans('MMIMailSignatureDefault'), 'on');
	} else {
		print '<a href="'.$back.'&action=setdefault&id='.$sig->id.'&token='.newToken().'" title="'.dol_escape_htmltag($langs->trans('MMIMailSignatureMakeDefault')).'">'.img_picto('', 'off').'</a>';
	}
	print '</td><td class="right tdtop nowraponall">';
	print '<a class="paddingright" href="'.$back.'&action=edit&id='.$sig->id.'">'.img_edit().'</a>';
	print '<a href="'.$back.'&action=delete&id='.$sig->id.'&token='.newToken().'">'.img_delete().'</a>';
	print '</td></tr>';
}
print '</table>';

print dol_get_fiche_end();
llxFooter();
$db->close();
