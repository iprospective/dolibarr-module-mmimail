<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/admin/account_card.php
 * \ingroup mmimail
 * \brief   Création et édition d'un compte de messagerie.
 *
 * Les mots de passe ne sont JAMAIS renvoyés au formulaire : un champ laissé vide
 * conserve le secret enregistré.
 */

require_once dirname(__FILE__).'/../main_load.inc.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
dol_include_once('/mmimail/lib/mmimail.lib.php');
dol_include_once('/mmimail/class/mmimailaccount.class.php');
dol_include_once('/mmimail/class/mmimailconnector.class.php');
dol_include_once('/mmimail/class/mmimailacl.class.php');

global $conf, $db, $langs, $user;

$langs->loadLangs(array("admin", "mmimail@mmimail"));

if (!$user->admin && empty($user->rights->mmimail->account->admin)) {
	accessforbidden();
}

$id = GETPOST('id', 'int');
$action = GETPOST('action', 'aZ09');
$backurl = dol_buildpath('/mmimail/admin/setup.php', 1);

$account = new MmimailAccount($db);
if ($id > 0 && $account->fetch($id) <= 0) {
	setEventMessages($langs->trans("ErrorRecordNotFound"), null, 'errors');
	header("Location: ".$backurl);
	exit;
}

/*
 * Actions
 */

if ($action == 'add' || $action == 'update') {
	$account->label = GETPOST('label', 'alphanohtml');
	$account->email = GETPOST('email', 'alphanohtml');
	$account->imap_host = GETPOST('imap_host', 'alphanohtml');
	$account->imap_port = GETPOSTINT('imap_port') ?: 993;
	$account->imap_encryption = GETPOST('imap_encryption', 'alphanohtml') ?: 'ssl';
	$account->imap_login = GETPOST('imap_login', 'alphanohtml');
	$account->smtp_host = GETPOST('smtp_host', 'alphanohtml');
	$account->smtp_port = GETPOSTINT('smtp_port') ?: 465;
	$account->smtp_encryption = GETPOST('smtp_encryption', 'alphanohtml') ?: 'ssl';
	$account->smtp_login = GETPOST('smtp_login', 'alphanohtml');
	$account->from_name = GETPOST('from_name', 'alphanohtml');
	$account->fk_user_owner = GETPOSTINT('fk_user_owner');
	$account->folders_excluded = GETPOST('folders_excluded', 'alphanohtml');
	$account->folders_included = GETPOST('folders_included', 'alphanohtml');
	$account->folder_customers = GETPOST('folder_customers', 'alphanohtml');
	$account->folder_suppliers = GETPOST('folder_suppliers', 'alphanohtml');
	$account->collect_scope = (GETPOST('collect_scope', 'aZ09') === 'all' ? 'all' : 'linked');
	// L'écriture ne s'active que par une case explicitement cochée : rien dans
	// le formulaire ne doit pouvoir l'autoriser par inadvertance.
	$account->allow_write = GETPOST('allow_write', 'int') ? 1 : 0;
	$specials = array();
	foreach (array('sent', 'trash', 'drafts', 'junk') as $sp) {
		if (GETPOST('collect_'.$sp, 'int')) {
			$specials[] = $sp;
		}
	}
	$account->collect_specials = implode(',', $specials);
	// Un mot de passe vide ne remplace rien (cf. MmimailAccount::update).
	$account->imap_password = GETPOST('imap_password', 'password');
	$account->smtp_password = GETPOST('smtp_password', 'password');

	$res = ($action == 'add' ? $account->create($user) : $account->update($user));
	if ($res > 0) {
		setEventMessages($langs->trans("RecordSaved"), null, 'mesgs');
		header("Location: ".$_SERVER["PHP_SELF"]."?id=".($action == 'add' ? $account->id : $id));
		exit;
	}
	setEventMessages($langs->trans($account->error ?: 'ErrorFailedToSaveRecord'), null, 'errors');
	$action = ($action == 'add' ? 'create' : 'edit');
}

if ($action == 'grant' && $id > 0) {
	$acl = new MmimailAcl($db);
	$type = GETPOST('grantee_type', 'aZ09');
	$grantee = GETPOSTINT($type == 'group' ? 'fk_usergroup' : 'fk_user_grantee');
	if ($grantee > 0 && $acl->grant($id, $type, $grantee, $user) >= 0) {
		setEventMessages($langs->trans("RecordSaved"), null, 'mesgs');
	} else {
		setEventMessages($langs->trans($acl->error ?: 'ErrorFailedToSaveRecord'), null, 'errors');
	}
	$action = '';
}

if ($action == 'revoke' && $id > 0) {
	$acl = new MmimailAcl($db);
	if ($acl->revoke(GETPOSTINT('aclid')) > 0) {
		setEventMessages($langs->trans("RecordDeleted"), null, 'mesgs');
	}
	$action = '';
}

if ($action == 'confirm_delete' && GETPOST('confirm') == 'yes' && $id > 0) {
	if ($account->delete($user) > 0) {
		setEventMessages($langs->trans("RecordDeleted"), null, 'mesgs');
		header("Location: ".$backurl);
		exit;
	}
	setEventMessages($langs->trans($account->error ?: 'ErrorFailedToDeleteRecord'), null, 'errors');
}

/*
 * Affichage
 */

$form = new Form($db);
$encryptions = array('ssl' => 'SSL', 'tls' => 'TLS', 'notls' => 'Aucun');

llxHeader('', $langs->trans("MMIMailAccount"), '');

print load_fiche_titre($langs->trans("MMIMailAccount"), '<a href="'.$backurl.'">'.$langs->trans("BackToList").'</a>', 'title_setup');

$editing = in_array($action, array('create', 'edit'));

if ($action == 'delete') {
	print $form->formconfirm($_SERVER["PHP_SELF"]."?id=".$id, $langs->trans("Delete"), $langs->trans("ConfirmDelete"), 'confirm_delete', '', 0, 1);
}

if ($editing) {
	print '<form method="POST" action="'.$_SERVER["PHP_SELF"].'">';
	print '<input type="hidden" name="token" value="'.newToken().'">';
	print '<input type="hidden" name="action" value="'.($action == 'create' ? 'add' : 'update').'">';
	if ($id > 0) {
		print '<input type="hidden" name="id" value="'.$id.'">';
	}
}

print '<table class="border centpercent">';

print '<tr><td class="titlefield fieldrequired">'.$langs->trans("Label").'</td><td>';
print $editing ? '<input type="text" class="minwidth300" name="label" value="'.dol_escape_htmltag($account->label).'">' : dol_escape_htmltag($account->label);
print '</td></tr>';

print '<tr><td class="fieldrequired">'.$langs->trans("EMail").'</td><td>';
print $editing ? '<input type="text" class="minwidth300" name="email" value="'.dol_escape_htmltag($account->email).'">' : dol_escape_htmltag($account->email);
print '</td></tr>';

print '<tr><td>'.$langs->trans("MMIMailFromName").'</td><td>';
print $editing ? '<input type="text" class="minwidth300" name="from_name" value="'.dol_escape_htmltag((string) $account->from_name).'">' : dol_escape_htmltag((string) $account->from_name);
print '</td></tr>';

print '<tr><td>'.$langs->trans("MMIMailOwner").'</td><td>';
if ($editing) {
	print $form->select_dolusers($account->fk_user_owner, 'fk_user_owner', 1);
} elseif ($account->fk_user_owner > 0) {
	$owner = new User($db);
	if ($owner->fetch($account->fk_user_owner) > 0) {
		print $owner->getNomUrl(1);
	}
}
print '</td></tr>';

print '<tr class="liste_titre"><td colspan="2">'.$langs->trans("MMIMailImapSettings").'</td></tr>';

print '<tr><td class="fieldrequired">'.$langs->trans("MMIMailImapHost").'</td><td>';
print $editing ? '<input type="text" class="minwidth300" name="imap_host" value="'.dol_escape_htmltag((string) $account->imap_host).'"> '.$langs->trans("Port").' <input type="number" class="width75" name="imap_port" value="'.((int) $account->imap_port).'">' : dol_escape_htmltag($account->imap_host.':'.$account->imap_port);
print '</td></tr>';

print '<tr><td>'.$langs->trans("MMIMailImapEncryption").'</td><td>';
print $editing ? $form->selectarray('imap_encryption', $encryptions, $account->imap_encryption) : dol_escape_htmltag((string) $account->imap_encryption);
print '</td></tr>';

print '<tr><td class="fieldrequired">'.$langs->trans("MMIMailImapLogin").'</td><td>';
print $editing ? '<input type="text" class="minwidth300" name="imap_login" value="'.dol_escape_htmltag((string) $account->imap_login).'">' : dol_escape_htmltag((string) $account->imap_login);
print '</td></tr>';

if ($editing) {
	print '<tr><td>'.$langs->trans("MMIMailImapPassword").'</td><td>';
	print '<input type="password" class="minwidth300" name="imap_password" value="" autocomplete="new-password">';
	print ' <span class="opacitymedium small">'.$langs->trans("MMIMailPasswordKeepEmpty").'</span>';
	print '</td></tr>';
}

print '<tr class="liste_titre"><td colspan="2">'.$langs->trans("MMIMailSmtpSettings").'</td></tr>';

print '<tr><td>'.$langs->trans("MMIMailSmtpHost").'</td><td>';
print $editing ? '<input type="text" class="minwidth300" name="smtp_host" value="'.dol_escape_htmltag((string) $account->smtp_host).'"> '.$langs->trans("Port").' <input type="number" class="width75" name="smtp_port" value="'.((int) $account->smtp_port).'">' : dol_escape_htmltag((string) $account->smtp_host.':'.$account->smtp_port);
print '</td></tr>';

print '<tr><td>'.$langs->trans("MMIMailSmtpEncryption").'</td><td>';
print $editing ? $form->selectarray('smtp_encryption', $encryptions, $account->smtp_encryption) : dol_escape_htmltag((string) $account->smtp_encryption);
print '</td></tr>';

print '<tr><td>'.$langs->trans("MMIMailSmtpLogin").'</td><td>';
print $editing ? '<input type="text" class="minwidth300" name="smtp_login" value="'.dol_escape_htmltag((string) $account->smtp_login).'">' : dol_escape_htmltag((string) $account->smtp_login);
print '</td></tr>';

if ($editing) {
	print '<tr><td>'.$langs->trans("MMIMailSmtpPassword").'</td><td>';
	print '<input type="password" class="minwidth300" name="smtp_password" value="" autocomplete="new-password">';
	print ' <span class="opacitymedium small">'.$langs->trans("MMIMailPasswordKeepEmpty").'</span>';
	print '</td></tr>';
}

print '<tr class="liste_titre"><td colspan="2">'.$langs->trans("MMIMailSyncState").'</td></tr>';

print '<tr><td>'.$langs->trans("MMIMailFoldersExcluded").'</td><td>';
print $editing ? '<input type="text" class="minwidth300" name="folders_excluded" value="'.dol_escape_htmltag((string) $account->folders_excluded).'"> '.$form->textwithpicto('', $langs->trans("MMIMailFoldersExcludedHelp")) : dol_escape_htmltag(implode(', ', $account->getExcludedFolders()));
print '</td></tr>';

// ───────────────────── Périmètre de collecte (RM4091) ──────────────────────
print '<tr><td colspan="2" class="liste_titre"><strong>'
	.$langs->trans("MMIMailScopeSection").'</strong></td></tr>';

print '<tr><td class="titlefield">'.$langs->trans("MMIMailCollectScope").'</td><td>';
if ($editing) {
	print '<select name="collect_scope" class="minwidth300">';
	foreach (array('linked' => 'MMIMailScopeLinked', 'all' => 'MMIMailScopeAll') as $v => $lib) {
		print '<option value="'.$v.'"'.($account->collect_scope === $v ? ' selected' : '').'>'
			.$langs->trans($lib).'</option>';
	}
	print '</select> '.$form->textwithpicto('', $langs->trans("MMIMailCollectScopeHelp"));
} else {
	print $langs->trans($account->collect_scope === 'all' ? 'MMIMailScopeAll' : 'MMIMailScopeLinked');
}
print '</td></tr>';

print '<tr><td>'.$langs->trans("MMIMailFoldersIncluded").'</td><td>';
print $editing
	? '<input type="text" class="minwidth300" name="folders_included" value="'
		.dol_escape_htmltag((string) $account->folders_included).'"> '
		.$form->textwithpicto('', $langs->trans("MMIMailFoldersIncludedHelp"))
	: ((string) $account->folders_included !== ''
		? dol_escape_htmltag((string) $account->folders_included)
		: '<span class="opacitymedium">'.$langs->trans("MMIMailFoldersIncludedNone").'</span>');
print '</td></tr>';

print '<tr><td>'.$langs->trans("MMIMailCollectSpecials").'</td><td>';
$dejaCollectes = $account->collectedSpecials();
foreach (array('sent' => 'MMIMailFolderSent', 'trash' => 'MMIMailFolderTrash',
	'drafts' => 'MMIMailFolderDrafts', 'junk' => 'MMIMailFolderJunk') as $sp => $lib) {
	$coche = in_array($sp, $dejaCollectes, true);
	if ($editing) {
		print '<label class="paddingright"><input type="checkbox" name="collect_'.$sp.'" value="1"'
			.($coche ? ' checked' : '').'> '.$langs->trans($lib).'</label>';
	} elseif ($coche) {
		print '<span class="badge badge-status4 badge-status marginrightonly">'.$langs->trans($lib).'</span>';
	}
}
if (!$editing && empty($dejaCollectes)) {
	print '<span class="opacitymedium">'.$langs->trans("MMIMailCollectSpecialsNone").'</span>';
}
print $editing ? ' '.$form->textwithpicto('', $langs->trans("MMIMailCollectSpecialsHelp")) : '';
print '</td></tr>';

print '<tr><td>'.$langs->trans("MMIMailFolderCustomers").'</td><td>';
print $editing
	? '<input type="text" class="minwidth200" name="folder_customers" value="'
		.dol_escape_htmltag((string) $account->folder_customers).'"> '
		.$form->textwithpicto('', $langs->trans("MMIMailFolderPartiesHelp"))
	: dol_escape_htmltag((string) $account->folder_customers);
print '</td></tr>';
print '<tr><td>'.$langs->trans("MMIMailFolderSuppliers").'</td><td>';
print $editing
	? '<input type="text" class="minwidth200" name="folder_suppliers" value="'
		.dol_escape_htmltag((string) $account->folder_suppliers).'">'
	: dol_escape_htmltag((string) $account->folder_suppliers);
print '</td></tr>';

// ──────────────────── Écriture sur la boîte (RM4091) ───────────────────────
// Séparé du reste et annoncé comme tel : c'est le seul réglage de cette page
// qui autorise le module à MODIFIER la messagerie de quelqu'un.
print '<tr><td colspan="2" class="liste_titre"><strong>'
	.$langs->trans("MMIMailWriteSection").'</strong></td></tr>';
print '<tr><td class="titlefield">'.$langs->trans("MMIMailAllowWrite").'</td><td>';
if ($editing) {
	print '<label><input type="checkbox" name="allow_write" value="1"'
		.(!empty($account->allow_write) ? ' checked' : '').'> '
		.$langs->trans("MMIMailAllowWriteLabel").'</label>';
	print '<br><span class="opacitymedium small">'.$langs->trans("MMIMailAllowWriteHelp").'</span>';
} else {
	print !empty($account->allow_write)
		? '<span class="badge badge-status8 badge-status">'.$langs->trans("MMIMailWriteAllowed").'</span>'
		: '<span class="badge badge-status4 badge-status">'.$langs->trans("MMIMailReadOnly").'</span>';
}
print '</td></tr>';

if (!$editing && $id > 0) {
	print '<tr><td>'.$langs->trans("MMIMailSyncState").'</td><td>'.mmimailSyncStateBadge($account).'</td></tr>';
	print '<tr><td>'.$langs->trans("MMIMailSpecialFolders").'</td><td>';
	// Un couple « nature → nom du dossier sur le serveur ». Les deux coïncident
	// souvent (le dossier des envois s'appelle « Sent »), ce qui donnait une
	// impression de doublon quand cette ligne affichait le tableau brut en JSON.
	// On nomme donc la nature en français et on dit, surtout, si le dossier est
	// COLLECTÉ — c'est l'information utile depuis RM4091.
	$natures = array(
		'sent' => array('MMIMailFolderSent', $account->folder_sent),
		'drafts' => array('MMIMailFolderDrafts', $account->folder_drafts),
		'trash' => array('MMIMailFolderTrash', $account->folder_trash),
		'junk' => array('MMIMailFolderJunk', $account->folder_junk),
	);
	$collectes = $account->collectedSpecials();
	$lignes = array();
	foreach ($natures as $cle => $def) {
		list($libelle, $dossier) = $def;
		if ((string) $dossier === '') {
			continue;
		}
		$ligne = '<strong>'.$langs->trans($libelle).'</strong> → '.dol_escape_htmltag((string) $dossier);
		$ligne .= in_array($cle, $collectes, true)
			? ' <span class="badge badge-status4 badge-status">'.$langs->trans("MMIMailCollected").'</span>'
			: ' <span class="opacitymedium small">('.$langs->trans("MMIMailNotCollected").')</span>';
		$lignes[] = $ligne;
	}
	print !empty($lignes)
		? implode('<br>', $lignes)
		: '<span class="opacitymedium">'.$langs->trans("MMIMailSpecialFoldersNone").'</span>';
	print '</td></tr>';
	print '<tr><td>'.$langs->trans("MMIMailLastSync").'</td><td>'.($account->date_last_sync ? dol_print_date($account->date_last_sync, 'dayhour') : '—').'</td></tr>';
}

print '</table>';

if (!$editing && $id > 0) {
	// --- Droits de lecture (RM3331)
	print '<br>';
	print load_fiche_titre($langs->trans("MMIMailAclTitle"), '', '');
	print '<div class="info opacitymedium">'.$langs->trans("MMIMailAclHelp").'</div>';

	$acl = new MmimailAcl($db);
	$grants = $acl->listGrants($id);

	print '<table class="noborder centpercent">';
	print '<tr class="liste_titre"><th>'.$langs->trans("Type").'</th><th>'.$langs->trans("Name").'</th>';
	print '<th class="right">'.$langs->trans("Action").'</th></tr>';

	if ($account->fk_user_owner > 0) {
		$owner = new User($db);
		if ($owner->fetch($account->fk_user_owner) > 0) {
			print '<tr class="oddeven"><td>'.$langs->trans("MMIMailOwner").'</td><td>'.$owner->getNomUrl(1).'</td>';
			print '<td class="right opacitymedium">'.$langs->trans("MMIMailAclImplicit").'</td></tr>';
		}
	}
	if (empty($grants)) {
		print '<tr class="oddeven"><td colspan="3" class="opacitymedium">'.$langs->trans("MMIMailAclNone").'</td></tr>';
	} else {
		foreach ($grants as $grant) {
			print '<tr class="oddeven"><td>'.$langs->trans($grant['grantee_type'] == 'group' ? "Group" : "User").'</td><td>';
			if ($grant['grantee_type'] == 'group') {
				require_once DOL_DOCUMENT_ROOT.'/user/class/usergroup.class.php';
				$group = new UserGroup($db);
				print ($group->fetch($grant['fk_grantee']) > 0) ? $group->getNomUrl(1) : '#'.$grant['fk_grantee'];
			} else {
				$member = new User($db);
				print ($member->fetch($grant['fk_grantee']) > 0) ? $member->getNomUrl(1) : '#'.$grant['fk_grantee'];
			}
			print '</td><td class="right"><a class="butActionDelete small" href="?id='.$id.'&action=revoke&token='.newToken().'&aclid='.$grant['rowid'].'">'.$langs->trans("Delete").'</a></td></tr>';
		}
	}
	print '</table>';

	print '<form method="POST" action="'.$_SERVER["PHP_SELF"].'?id='.$id.'">';
	print '<input type="hidden" name="token" value="'.newToken().'">';
	print '<input type="hidden" name="action" value="grant">';
	print '<div class="center"><br>';
	print $langs->trans("MMIMailAclAddUser").' '.$form->select_dolusers(0, 'fk_user_grantee', 1);
	print ' <input type="submit" class="button small" name="adduser" value="'.$langs->trans("Add").'" onclick="document.getElementsByName(\'grantee_type\')[0].value=\'user\';">';
	print '<br><br>';
	print $langs->trans("MMIMailAclAddGroup").' '.$form->select_dolgroups(0, 'fk_usergroup', 1);
	print ' <input type="submit" class="button small" name="addgroup" value="'.$langs->trans("Add").'" onclick="document.getElementsByName(\'grantee_type\')[0].value=\'group\';">';
	print '<input type="hidden" name="grantee_type" value="user">';
	print '</div></form>';
}

if ($editing) {
	print '<div class="center"><input type="submit" class="button" value="'.$langs->trans("Save").'">';
	print ' <a class="button button-cancel" href="'.$backurl.'">'.$langs->trans("Cancel").'</a></div>';
	print '</form>';
} elseif ($id > 0) {
	print '<div class="tabsAction">';
	print '<a class="butAction" href="?id='.$id.'&action=edit">'.$langs->trans("Modify").'</a>';
	print '<a class="butAction" href="'.$backurl.'?action=test&token='.newToken().'&accountid='.$id.'">'.$langs->trans("MMIMailTestConnection").'</a>';
	print '<a class="butActionDelete" href="?id='.$id.'&action=delete">'.$langs->trans("Delete").'</a>';
	print '</div>';
}

llxFooter();
$db->close();
