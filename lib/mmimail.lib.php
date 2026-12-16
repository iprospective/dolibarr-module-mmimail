<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/lib/mmimail.lib.php
 * \ingroup mmimail
 * \brief   Fonctions communes au module.
 */

/**
 * Onglets de la page d'administration.
 *
 * @return array Tableau d'onglets au format Dolibarr
 */
function mmimailAdminPrepareHead()
{
	global $langs, $conf;

	$langs->load("mmimail@mmimail");

	$h = 0;
	$head = array();

	$head[$h][0] = dol_buildpath("/mmimail/admin/setup.php", 1);
	$head[$h][1] = $langs->trans("MMIMailAccounts");
	$head[$h][2] = 'accounts';
	$h++;

	// Règles de tri et signatures (RM3337).
	$head[$h][0] = dol_buildpath("/mmimail/admin/rules.php", 1);
	$head[$h][1] = $langs->trans("MMIMailRules");
	$head[$h][2] = 'rules';
	$h++;

	$head[$h][0] = dol_buildpath("/mmimail/admin/signatures.php", 1);
	$head[$h][1] = $langs->trans("MMIMailSignatures");
	$head[$h][2] = 'signatures';
	$h++;

	// Maintenance (RM4214) : ce qui demandait un accès SSH au serveur.
	$head[$h][0] = dol_buildpath("/mmimail/admin/maintenance.php", 1);
	$head[$h][1] = $langs->trans("MMIMailMaintenance");
	$head[$h][2] = 'maintenance';
	$h++;

	complete_head_from_modules($conf, $langs, null, $head, $h, 'mmimail@mmimail');

	return $head;
}

/**
 * Pastille d'état de synchronisation d'un compte.
 *
 * @param  MmimailAccount $account Compte
 * @return string                  Code HTML
 */
function mmimailSyncStateBadge($account)
{
	global $langs;

	$langs->load("mmimail@mmimail");

	switch ($account->sync_state) {
		case MmimailAccount::STATE_ACTIVE:
			return '<span class="badge badge-status4 badge-status">'.$langs->trans("MMIMailSyncStateActive").'</span>';
		case MmimailAccount::STATE_SUSPENDED:
			$reason = $account->sync_disabled_reason ? ' '.dol_escape_htmltag($account->sync_disabled_reason) : '';
			return '<span class="badge badge-status8 badge-status" title="'.dol_escape_htmltag((string) $account->sync_disabled_reason).'">'.$langs->trans("MMIMailSyncStateSuspended").'</span>'.($reason ? '<br><span class="opacitymedium small">'.$reason.'</span>' : '');
		default:
			return '<span class="badge badge-status0 badge-status">'.$langs->trans("MMIMailSyncStateDisabled").'</span>';
	}
}
