<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/test/cases/maintenance.test.php
 * \ingroup mmimail
 * \brief   Opérations de maintenance exposées dans l'administration (RM4214).
 *
 * Ce qui est protégé, dans l'ordre :
 *   1. on ne débloque JAMAIS un travail dont le processus vit encore — ce serait
 *      lancer une seconde exécution en parallèle ;
 *   2. un travail bloqué sur un processus mort se débloque, et seulement lui ;
 *   3. « lancer maintenant » refuse un travail bloqué au lieu de le programmer
 *      dans le vide, et refuse un travail inconnu ;
 *   4. un processus d'un AUTRE utilisateur n'est pas pris pour mort ;
 *   5. les opérations rendent un compte rendu chiffré, pas un simple succès ;
 *   6. la page exige le jeton CSRF et l'onglet existe.
 *
 * Les travaux testés sont FACTICES, créés pour l'occasion : on ne touche pas aux
 * vrais travaux planifiés de la base.
 */

global $db, $user;

$root = dirname(dirname(dirname(__FILE__)));
require_once $root.'/class/mmimailmaintenance.class.php';
require_once $root.'/lib/mmimail.lib.php';

$P = MAIN_DB_PREFIX;
$suffix = dol_print_date(dol_now(), '%Y%m%d%H%M%S').mt_rand(100, 999);
$label = 'TESTmaint'.$suffix;

/**
 * Crée un travail planifié factice et rend son identifiant.
 */
function mmimailMaintFakeJob($db, $label, $processing, $pid)
{
	$P = MAIN_DB_PREFIX;
	$db->query("INSERT INTO ".$P."cronjob (jobtype, label, status, processing, pid, entity, datenextrun)"
		." VALUES ('method', '".$db->escape($label)."', 1, ".(int) $processing.", "
		.($pid ? (int) $pid : 'NULL').", 1, '".$db->idate(dol_now() + 86400)."')");

	return (int) $db->last_insert_id($P.'cronjob');
}

function mmimailMaintJobRow($db, $id)
{
	$res = $db->query("SELECT processing, pid, datenextrun FROM ".MAIN_DB_PREFIX."cronjob WHERE rowid = ".(int) $id);

	return $res ? $db->fetch_object($res) : null;
}

$maint = new MmimailMaintenance($db);
$maint->jobLabels = array($label);
$alive = array();
$maint->pidProbe = function ($pid) use (&$alive) {
	return in_array($pid, $alive, true);
};

// ── 1 et 2. Déblocage ───────────────────────────────────────────────────────

MmimailTestRun::group('Débloquer un travail (RM4214)');

$jobId = mmimailMaintFakeJob($db, $label, 1, 424242);
MmimailTestRun::ok($jobId > 0, 'travail factice créé');

$alive = array(424242);
$res = $maint->unlockJob($jobId);
MmimailTestRun::ok(!$res['ok'], 'un travail dont le processus VIT encore n\'est pas débloqué');
MmimailTestRun::same('MMIMailMaintJobRunning', $res['error'], 'et le motif dit qu\'il tourne');
MmimailTestRun::same('1', (string) mmimailMaintJobRow($db, $jobId)->processing, 'le verrou est intact');

$alive = array();
$res = $maint->unlockJob($jobId);
MmimailTestRun::ok($res['ok'], 'un travail bloqué sur un processus MORT est débloqué');
MmimailTestRun::same(424242, $res['pid'], 'le compte rendu nomme le processus disparu');
$row = mmimailMaintJobRow($db, $jobId);
MmimailTestRun::same('0', (string) $row->processing, 'le verrou est levé');
MmimailTestRun::ok($row->pid === null, 'et le pid effacé');

$res = $maint->unlockJob($jobId);
MmimailTestRun::same('MMIMailMaintJobNotLocked', $res['error'], 'débloquer un travail libre ne fait rien, et le dit');
MmimailTestRun::same('MMIMailMaintJobMissing', $maint->unlockJob(999999999)['error'], 'un travail inconnu est refusé');

// ── 3. Lancer maintenant ────────────────────────────────────────────────────

MmimailTestRun::group('Lancer maintenant');

MmimailTestRun::same('MMIMailMaintUnknownJob', $maint->scheduleNow('UnAutreTravail')['error'],
	'un travail hors du module est refusé');

$before = dol_now();
$res = $maint->scheduleNow($label);
MmimailTestRun::ok($res['ok'], 'un travail libre est programmé');
MmimailTestRun::ok($res['job']['nextrun'] <= dol_now() && $res['job']['nextrun'] >= $before - 5,
	'son prochain passage est ramené à maintenant (il était à demain)');

$db->query("UPDATE ".$P."cronjob SET processing = 1, pid = 515151 WHERE rowid = ".$jobId);
$alive = array();
$res = $maint->scheduleNow($label);
MmimailTestRun::same('MMIMailMaintJobStale', $res['error'],
	'un travail bloqué n\'est PAS programmé dans le vide : le planificateur le sauterait encore');
$alive = array(515151);
MmimailTestRun::same('MMIMailMaintJobRunning', $maint->scheduleNow($label)['error'],
	'un travail en cours n\'est pas reprogrammé');

$db->query("UPDATE ".$P."cronjob SET processing = 0, pid = NULL, status = 0 WHERE rowid = ".$jobId);
MmimailTestRun::same('MMIMailMaintJobDisabled', $maint->scheduleNow($label)['error'],
	'un travail désactivé est refusé, avec le motif');

// ── 4. Sonde de processus réelle ────────────────────────────────────────────

MmimailTestRun::group('Sonde de processus');

$real = new MmimailMaintenance($db);
MmimailTestRun::ok($real->isPidAlive(getmypid()), 'le processus courant est vu vivant');
MmimailTestRun::ok(!$real->isPidAlive(0), 'un pid nul n\'est pas un processus');
MmimailTestRun::ok(!$real->isPidAlive(-3), 'un pid négatif non plus');
if (is_dir('/proc/1')) {
	MmimailTestRun::ok($real->isPidAlive(1),
		'le processus 1 (un AUTRE utilisateur) est vu vivant : un refus de permission n\'est pas une mort');
	MmimailTestRun::ok(!$real->isPidAlive(4194303), 'un pid hors d\'usage est vu mort');
}

// ── 5. Comptes rendus ───────────────────────────────────────────────────────

MmimailTestRun::group('Comptes rendus');

$counters = $maint->counters();
foreach (array('messages', 'linked_messages', 'message_links', 'address_links') as $key) {
	MmimailTestRun::ok(isset($counters[$key]) && is_int($counters[$key]), 'indicateur « '.$key.' » chiffré');
}
MmimailTestRun::ok($counters['linked_messages'] <= $counters['messages'],
	'jamais plus de messages rattachés que de messages indexés');

$bad = $maint->relinkSince(0);
MmimailTestRun::ok(!$bad['ok'], 'une date invalide est refusée');
MmimailTestRun::same('MMIMailMaintBadDate', $bad['error'], 'avec le motif');

// Une date future : la mécanique complète, sans rien à rattacher.
$report = $maint->relinkSince(dol_now() + 365 * 86400);
MmimailTestRun::ok($report['ok'], 'un rattachement sans rien à faire réussit');
MmimailTestRun::same(4, count($report['lines']), 'le compte rendu détaille ses quatre étapes');
MmimailTestRun::ok(is_int($report['total']) && $report['total'] >= 0, 'et donne un total chiffré');
foreach ($report['lines'] as $line) {
	MmimailTestRun::ok(strpos($line[0], 'MMIMailMaint') === 0 && is_int($line[1]),
		'étape « '.$line[0].' » : libellé traduisible et nombre');
}

// ── 6. La page ──────────────────────────────────────────────────────────────

MmimailTestRun::group('La page de maintenance');

$page = file_get_contents($root.'/admin/maintenance.php');
$csrf = strpos($page, "define('CSRFCHECK_WITH_TOKEN'");
$load = strpos($page, 'main_load.inc.php');
MmimailTestRun::ok($csrf !== false && $load !== false && $csrf < $load,
	'le jeton CSRF est déclaré AVANT le chargement du cœur');
MmimailTestRun::ok(strpos($page, 'accessforbidden()') !== false, 'la page refuse l\'accès sans le droit d\'administration');
MmimailTestRun::ok(strpos($page, "confirm_unlock' && \$confirm === 'yes'") !== false,
	'le déblocage passe par une confirmation');

$head = mmimailAdminPrepareHead();
$tabs = array();
foreach ($head as $h) {
	$tabs[] = $h[2];
}
MmimailTestRun::ok(in_array('maintenance', $tabs, true), 'l\'onglet « Maintenance » est dans l\'administration du module');

// ── Nettoyage ───────────────────────────────────────────────────────────────

$db->query("DELETE FROM ".$P."cronjob WHERE label = '".$db->escape($label)."'");
