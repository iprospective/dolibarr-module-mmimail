<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/admin/rules.php
 * \ingroup mmimail
 * \brief   Règles de tri : liste ordonnée, édition, simulation, journal (RM3337).
 */

if (!defined('CSRFCHECK_WITH_TOKEN')) {
	define('CSRFCHECK_WITH_TOKEN', '1');
}

require_once dirname(__FILE__).'/../main_load.inc.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
dol_include_once('/mmimail/lib/mmimail.lib.php');
dol_include_once('/mmimail/class/mmimailaccount.class.php');
dol_include_once('/mmimail/class/mmimailrule.class.php');
dol_include_once('/mmimail/class/mmimailruleengine.class.php');

global $db, $conf, $langs, $user;

$langs->loadLangs(array('admin', 'mmimail@mmimail'));

if (!$user->admin && empty($user->rights->mmimail->account->admin)) {
	accessforbidden();
}

$action = GETPOST('action', 'aZ09');
$confirm = GETPOST('confirm', 'alpha');
$id = GETPOSTINT('id');
$self = dol_buildpath('/mmimail/admin/rules.php', 1);

/** Lignes vides de conditions et d'actions proposées dans le formulaire. */
define('MMIMAIL_RULE_FORM_ROWS', 3);

/**
 * Construit une règle depuis le formulaire.
 *
 * @param  MmimailRule $rule Règle à remplir
 * @return void
 */
function mmimailRuleFromPost(MmimailRule $rule)
{
	$rule->label = GETPOST('label', 'alphanohtml');
	$rule->fk_account = GETPOSTINT('fk_account') ?: null;
	$rule->match_mode = GETPOST('match_mode', 'aZ09') === 'any' ? 'any' : 'all';
	$rule->active = GETPOSTINT('active') ? 1 : 0;
	$rule->simulate = GETPOSTINT('simulate') ? 1 : 0;
	$rule->stop_processing = GETPOSTINT('stop_processing') ? 1 : 0;

	$conditions = array();
	$fields = (array) GETPOST('cond_field', 'array');
	$ops = (array) GETPOST('cond_op', 'array');
	$values = (array) GETPOST('cond_value', 'array');
	foreach ($fields as $i => $field) {
		if ($field === '' || $field === null) {
			continue;
		}
		$conditions[] = array('field' => (string) $field, 'op' => (string) (isset($ops[$i]) ? $ops[$i] : ''),
			'value' => trim((string) (isset($values[$i]) ? $values[$i] : '')));
	}
	$rule->conditions = $conditions;

	$actions = array();
	$types = (array) GETPOST('act_type', 'array');
	$avalues = (array) GETPOST('act_value', 'array');
	foreach ($types as $i => $type) {
		if ($type === '' || $type === null) {
			continue;
		}
		$actions[] = array('type' => (string) $type, 'value' => trim((string) (isset($avalues[$i]) ? $avalues[$i] : '')));
	}
	$rule->actions = $actions;
}

/**
 * Résumé lisible d'une liste de conditions.
 *
 * @param  MmimailRule $rule Règle
 * @return string           HTML échappé
 */
function mmimailRuleConditionsText(MmimailRule $rule)
{
	global $langs;
	$parts = array();
	foreach ((array) $rule->conditions as $c) {
		$v = isset($c['value']) ? (string) $c['value'] : '';
		$parts[] = $langs->trans('MMIMailRuleField_'.$c['field']).' '.$langs->trans('MMIMailRuleOp_'.$c['op'])
			.($v !== '' && $c['op'] !== 'linked' && $c['op'] !== 'not_linked' ? ' « '.$v.' »' : '');
	}
	$glue = ' '.$langs->trans($rule->match_mode === 'any' ? 'MMIMailRuleOr' : 'MMIMailRuleAnd').' ';

	return dol_escape_htmltag(implode($glue, $parts));
}

/**
 * Résumé lisible d'une liste d'actions.
 *
 * @param  array  $actions Actions
 * @return string          HTML échappé
 */
function mmimailRuleActionsText($actions)
{
	global $langs;
	$parts = array();
	foreach ((array) $actions as $a) {
		$v = isset($a['value']) ? (string) $a['value'] : '';
		$parts[] = $langs->trans('MMIMailRuleAction_'.$a['type']).($v !== '' ? ' → '.$v : '');
	}

	return dol_escape_htmltag(implode(', ', $parts));
}

/*
 * Actions
 */

if ($action === 'save') {
	$rule = new MmimailRule($db);
	if ($id > 0 && $rule->fetch($id) <= 0) {
		accessforbidden();
	}
	mmimailRuleFromPost($rule);
	$res = $id > 0 ? $rule->update($user) : $rule->create($user);
	if ($res < 0) {
		$msgs = array();
		foreach ((array) $rule->errors as $e) {
			$msgs[] = $langs->trans($e);
		}
		setEventMessages($langs->trans('MMIMailRuleNotSaved'), $msgs ?: array($rule->error), 'errors');
		$action = $id > 0 ? 'edit' : 'create';
		$formRule = $rule;
	} else {
		setEventMessages($langs->trans('MMIMailRuleSaved'), null, 'mesgs');
		header('Location: '.$self);
		exit;
	}
}
if (in_array($action, array('up', 'down'), true) && $id > 0) {
	$rule = new MmimailRule($db);
	if ($rule->fetch($id) > 0) {
		$rule->shift($action === 'up' ? -1 : 1);
	}
	header('Location: '.$self);
	exit;
}
if ($action === 'confirm_delete' && $confirm === 'yes' && $id > 0) {
	$rule = new MmimailRule($db);
	if ($rule->fetch($id) > 0 && $rule->delete($user) > 0) {
		setEventMessages($langs->trans('MMIMailRuleDeleted'), null, 'mesgs');
	}
	header('Location: '.$self);
	exit;
}

/*
 * Affichage
 */

$form = new Form($db);
$accounts = (new MmimailAccount($db))->fetchAll();
$accountNames = array(0 => $langs->trans('MMIMailRuleAllAccounts'));
foreach ((array) $accounts as $acc) {
	$accountNames[(int) $acc->id] = $acc->label.' ('.$acc->email.')';
}

llxHeader('', $langs->trans('MMIMailRules'), '');
print load_fiche_titre($langs->trans('MMIMailSetup'), '', 'title_setup');
print dol_get_fiche_head(mmimailAdminPrepareHead(), 'rules', $langs->trans('ModuleMMIMailName'), -1, 'email');

if ($action === 'delete' && $id > 0) {
	print $form->formconfirm($self.'?id='.$id, $langs->trans('MMIMailRuleDelete'), $langs->trans('MMIMailRuleDeleteQuestion'),
		'confirm_delete', '', 'yes', 1);
}

// ── Formulaire de création / édition ───────────────────────────────────────

if (in_array($action, array('create', 'edit'), true)) {
	if (!isset($formRule)) {
		$formRule = new MmimailRule($db);
		if ($action === 'edit' && $id > 0) {
			$formRule->fetch($id);
		}
	}
	$fieldOptions = array('' => '');
	foreach (MmimailRule::FIELDS as $f) {
		$fieldOptions[$f] = $langs->trans('MMIMailRuleField_'.$f);
	}
	$opOptions = array();
	foreach (array_merge(MmimailRule::TEXT_OPERATORS, MmimailRule::THIRDPARTY_OPERATORS) as $o) {
		$opOptions[$o] = $langs->trans('MMIMailRuleOp_'.$o);
	}
	$actOptions = array('' => '');
	foreach (MmimailRule::ACTIONS as $a) {
		$actOptions[$a] = $langs->trans('MMIMailRuleAction_'.$a);
	}

	print '<form method="POST" action="'.$self.'">';
	print '<input type="hidden" name="token" value="'.newToken().'">';
	print '<input type="hidden" name="action" value="save">';
	print '<input type="hidden" name="id" value="'.(int) $formRule->id.'">';
	print '<table class="border centpercent">';
	print '<tr><td class="titlefield fieldrequired">'.$langs->trans('Label').'</td><td><input class="minwidth300" name="label" value="'.dol_escape_htmltag($formRule->label).'"></td></tr>';
	print '<tr><td>'.$langs->trans('MMIMailRuleAccount').'</td><td>'.$form->selectarray('fk_account', $accountNames, (int) $formRule->fk_account).'</td></tr>';
	print '<tr><td>'.$langs->trans('MMIMailRuleMatchMode').'</td><td>'
		.$form->selectarray('match_mode', array('all' => $langs->trans('MMIMailRuleMatchAll'), 'any' => $langs->trans('MMIMailRuleMatchAny')), $formRule->match_mode).'</td></tr>';

	print '<tr><td class="tdtop fieldrequired">'.$langs->trans('MMIMailRuleConditions').'</td><td>';
	$conds = array_values((array) $formRule->conditions);
	for ($i = 0; $i < count($conds) + MMIMAIL_RULE_FORM_ROWS; $i++) {
		$c = isset($conds[$i]) ? $conds[$i] : array('field' => '', 'op' => 'contains', 'value' => '');
		print '<div class="paddingbottom">'.$form->selectarray('cond_field['.$i.']', $fieldOptions, $c['field'])
			.' '.$form->selectarray('cond_op['.$i.']', $opOptions, $c['op'])
			.' <input class="minwidth200" name="cond_value['.$i.']" value="'.dol_escape_htmltag(isset($c['value']) ? $c['value'] : '').'"></div>';
	}
	print '<span class="opacitymedium small">'.$langs->trans('MMIMailRuleConditionsHelp').'</span></td></tr>';

	print '<tr><td class="tdtop fieldrequired">'.$langs->trans('MMIMailRuleActions').'</td><td>';
	$acts = array_values((array) $formRule->actions);
	for ($i = 0; $i < count($acts) + MMIMAIL_RULE_FORM_ROWS; $i++) {
		$a = isset($acts[$i]) ? $acts[$i] : array('type' => '', 'value' => '');
		print '<div class="paddingbottom">'.$form->selectarray('act_type['.$i.']', $actOptions, $a['type'])
			.' <input class="minwidth200" name="act_value['.$i.']" value="'.dol_escape_htmltag(isset($a['value']) ? $a['value'] : '').'"></div>';
	}
	print '<span class="opacitymedium small">'.$langs->trans('MMIMailRuleActionsHelp').'</span></td></tr>';

	foreach (array('active' => 'MMIMailRuleActive', 'simulate' => 'MMIMailRuleSimulate', 'stop_processing' => 'MMIMailRuleStop') as $k => $label) {
		$checked = ($action === 'create' && $k === 'active') ? true : !empty($formRule->$k);
		print '<tr><td>'.$langs->trans($label).'</td><td><input type="checkbox" name="'.$k.'" value="1"'.($checked ? ' checked' : '').'>'
			.' <span class="opacitymedium small">'.$langs->trans($label.'Help').'</span></td></tr>';
	}
	print '</table>';
	print '<div class="center"><input type="submit" class="button" value="'.dol_escape_htmltag($langs->trans('Save')).'">';
	print ' <a class="button button-cancel" href="'.$self.'">'.$langs->trans('Cancel').'</a></div>';
	print '</form>';
}

// ── Simulation ─────────────────────────────────────────────────────────────

if ($action === 'simulate' && $id > 0) {
	$rule = new MmimailRule($db);
	if ($rule->fetch($id) > 0) {
		$engine = new MmimailRuleEngine($db, $user);
		$sim = $engine->simulate($rule, 50);
		print load_fiche_titre($langs->trans('MMIMailRuleSimulation', dol_escape_htmltag($rule->label)), '', '');
		print '<p>'.$langs->trans('MMIMailRuleSimulationSummary', $sim['examined'], count($sim['matches'])).'</p>';
		print '<table class="noborder centpercent"><tr class="liste_titre"><th>'.$langs->trans('MMIMailRuleField_subject').'</th>';
		print '<th>'.$langs->trans('MMIMailRuleField_from').'</th><th>'.$langs->trans('MMIMailRuleField_folder').'</th>';
		print '<th>'.$langs->trans('MMIMailRuleWouldDo').'</th></tr>';
		foreach ($sim['matches'] as $m) {
			print '<tr class="oddeven"><td><a href="'.dol_buildpath('/mmimail/mmimail_view.php', 1).'?id='.(int) $m['id'].'">'
				.dol_escape_htmltag(dol_trunc($m['subject'], 80)).'</a></td>';
			print '<td>'.dol_escape_htmltag($m['from']).'</td><td>'.dol_escape_htmltag($m['folder']).'</td>';
			print '<td>'.mmimailRuleActionsText($m['actions']).'</td></tr>';
		}
		if (empty($sim['matches'])) {
			print '<tr class="oddeven"><td colspan="4" class="opacitymedium">'.$langs->trans('MMIMailRuleSimulationNone').'</td></tr>';
		}
		print '</table><br>';
	}
}

// ── Liste ──────────────────────────────────────────────────────────────────

if (!in_array($action, array('create', 'edit'), true)) {
	print '<p class="opacitymedium">'.$langs->trans('MMIMailRulesHelp').'</p>';
	print '<div class="tabsAction"><a class="butAction" href="'.$self.'?action=create">'.$langs->trans('MMIMailRuleNew').'</a></div>';

	$rules = MmimailRule::fetchOrdered($db, false);
	print '<table class="noborder centpercent"><tr class="liste_titre">';
	print '<th>'.$langs->trans('Label').'</th><th>'.$langs->trans('MMIMailRuleAccount').'</th>';
	print '<th>'.$langs->trans('MMIMailRuleConditions').'</th><th>'.$langs->trans('MMIMailRuleActions').'</th>';
	print '<th class="center">'.$langs->trans('Status').'</th><th class="right">'.$langs->trans('Action').'</th></tr>';
	if (empty($rules)) {
		print '<tr class="oddeven"><td colspan="6" class="opacitymedium">'.$langs->trans('MMIMailRuleNone').'</td></tr>';
	}
	$n = count($rules);
	foreach ($rules as $i => $rule) {
		print '<tr class="oddeven"><td>'.dol_escape_htmltag($rule->label);
		if ($rule->stop_processing) {
			print ' <span class="badge badge-status1 badge-status" title="'.dol_escape_htmltag($langs->trans('MMIMailRuleStopHelp')).'">'.$langs->trans('MMIMailRuleStopShort').'</span>';
		}
		print '</td><td>'.dol_escape_htmltag($accountNames[(int) $rule->fk_account] ?? '').'</td>';
		print '<td class="small">'.mmimailRuleConditionsText($rule).'</td>';
		print '<td class="small">'.mmimailRuleActionsText($rule->actions).'</td>';
		print '<td class="center">';
		if (!$rule->active) {
			print '<span class="badge badge-status0 badge-status">'.$langs->trans('Disabled').'</span>';
		} elseif ($rule->simulate) {
			print '<span class="badge badge-status1 badge-status">'.$langs->trans('MMIMailRuleSimulateShort').'</span>';
		} else {
			print '<span class="badge badge-status4 badge-status">'.$langs->trans('Enabled').'</span>';
		}
		print '</td><td class="right nowraponall">';
		if ($i > 0) {
			print '<a class="paddingright" href="'.$self.'?action=up&id='.$rule->id.'&token='.newToken().'">'.img_up().'</a>';
		}
		if ($i < $n - 1) {
			print '<a class="paddingright" href="'.$self.'?action=down&id='.$rule->id.'&token='.newToken().'">'.img_down().'</a>';
		}
		print '<a class="paddingright" href="'.$self.'?action=simulate&id='.$rule->id.'&token='.newToken().'">'.$langs->trans('MMIMailRuleSimulateNow').'</a>';
		print '<a class="paddingright" href="'.$self.'?action=edit&id='.$rule->id.'">'.img_edit().'</a>';
		print '<a href="'.$self.'?action=delete&id='.$rule->id.'&token='.newToken().'">'.img_delete().'</a>';
		print '</td></tr>';
	}
	print '</table>';

	// ── Journal ────────────────────────────────────────────────────────────
	print load_fiche_titre($langs->trans('MMIMailRuleLog'), '', '');
	$sql = "SELECT l.date_creation, l.action, l.result, l.detail, l.subject, l.fk_message, r.label";
	$sql .= " FROM ".MAIN_DB_PREFIX."mmimail_rule_log l LEFT JOIN ".MAIN_DB_PREFIX."mmimail_rule r ON r.rowid = l.fk_rule";
	$sql .= " ORDER BY l.rowid DESC".$db->plimit(100, 0);
	$res = $db->query($sql);
	print '<table class="noborder centpercent"><tr class="liste_titre"><th>'.$langs->trans('Date').'</th>';
	print '<th>'.$langs->trans('MMIMailRule').'</th><th>'.$langs->trans('MMIMailRuleField_subject').'</th>';
	print '<th>'.$langs->trans('Action').'</th><th>'.$langs->trans('MMIMailRuleResult').'</th></tr>';
	$any = false;
	while ($res && ($o = $db->fetch_object($res))) {
		$any = true;
		$badge = array('done' => 4, 'simulated' => 1, 'skipped' => 0, 'error' => 8);
		$detail = (string) $o->detail;
		$detailText = ($detail !== '' && strpos($detail, 'MMIMail') === 0) ? $langs->trans($detail) : $detail;
		print '<tr class="oddeven"><td class="nowraponall">'.dol_print_date($db->jdate($o->date_creation), 'dayhour').'</td>';
		print '<td>'.dol_escape_htmltag((string) $o->label).'</td>';
		print '<td>'.($o->fk_message ? '<a href="'.dol_buildpath('/mmimail/mmimail_view.php', 1).'?id='.(int) $o->fk_message.'">' : '')
			.dol_escape_htmltag(dol_trunc((string) $o->subject, 60)).($o->fk_message ? '</a>' : '').'</td>';
		print '<td>'.$langs->trans('MMIMailRuleAction_'.$o->action).'</td>';
		print '<td><span class="badge badge-status'.(isset($badge[$o->result]) ? $badge[$o->result] : 0).' badge-status">'
			.$langs->trans('MMIMailRuleResult_'.$o->result).'</span> <span class="small opacitymedium">'.dol_escape_htmltag($detailText).'</span></td></tr>';
	}
	if (!$any) {
		print '<tr class="oddeven"><td colspan="5" class="opacitymedium">'.$langs->trans('MMIMailRuleLogEmpty').'</td></tr>';
	}
	print '</table>';
}

print dol_get_fiche_end();
llxFooter();
$db->close();
