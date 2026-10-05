<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/scripts/mmimail_import_agenda.php
 * \ingroup mmimail
 * \brief   Reprend les emails stockés dans l'agenda Dolibarr (RM3347).
 *
 * L'agenda doit redevenir un agenda : il garde l'événement — date, sujet, lien
 * vers le devis ou la facture — et le contenu des emails part dans mmimail.
 *
 * Trois temps, dans cet ordre :
 *
 *   php8.3 scripts/mmimail_import_agenda.php --survey
 *       ne touche à rien : combien d'emails, combien déjà repris, combien de Mo
 *
 *   php8.3 scripts/mmimail_import_agenda.php --import [--limit=500] [--all]
 *       importe. Sans --write, c'est une SIMULATION.
 *
 *   php8.3 scripts/mmimail_import_agenda.php --purge-notes [--limit=500] [--all]
 *       vide les notes DÉJÀ reprises. Sans --write, simulation. Chaque note est
 *       vérifiée une par une : message présent et corps non vide. Une note dont
 *       l'email n'est pas retrouvé n'est jamais touchée.
 *
 * L'import est reprenable : il ne sélectionne que ce qui n'a pas encore
 * d'équivalent, donc on peut l'interrompre et le relancer sans compter les
 * lots. Rien n'est effacé avant d'avoir été importé et vérifié.
 */

if (PHP_SAPI !== 'cli') {
	die("Ce script ne s'exécute qu'en ligne de commande.\n");
}

define('NOREQUIRESOC', '1');
define('NOREQUIRETRAN', '1');
define('NOLOGIN', '1');
define('NOREQUIREMENU', '1');
define('NOREQUIREHTML', '1');
define('NOREQUIREAJAX', '1');
define('NOSESSION', '1');

$script_dir = dirname(__FILE__);
require_once $script_dir.'/../../../master.inc.php';
require_once $script_dir.'/../class/mmimailagenda.class.php';

global $db;

$opts = getopt('', array('survey', 'import', 'purge-notes', 'write', 'limit::', 'all', 'quiet'));
if (empty($opts) || (!isset($opts['survey']) && !isset($opts['import']) && !isset($opts['purge-notes']))) {
	die("Préciser --survey, --import ou --purge-notes (voir l'en-tête du script).\n");
}

$write = isset($opts['write']);
$all = isset($opts['all']);
$quiet = isset($opts['quiet']);
$limit = isset($opts['limit']) && (int) $opts['limit'] > 0 ? (int) $opts['limit'] : 500;

$agenda = new MmimailAgenda($db);

/**
 * Affiche un nombre d'octets lisiblement.
 *
 * @param  int $b Octets
 * @return string
 */
function mmimailAgendaSize($b)
{
	$b = (int) $b;
	if ($b >= 1073741824) {
		return round($b / 1073741824, 1).' Go';
	}
	if ($b >= 1048576) {
		return round($b / 1048576, 1).' Mo';
	}
	if ($b >= 1024) {
		return round($b / 1024).' Ko';
	}

	return $b.' o';
}

// ───────────────────────────── état du stock ────────────────────────────────

$s = $agenda->survey();
if (!$quiet) {
	print "== Emails dans l'agenda ==\n";
	print '  total                 : '.$s['total']."\n";
	print '  notes                 : '.mmimailAgendaSize($s['notes_bytes'])."\n";
	print '  déjà dans mmimail     : '.$s['matched'].' (dont '.$s['imported']." repris par cet outil)\n";
	if (!empty($s['merged'])) {
		print '  exemplaires fusionnés : '.$s['merged']
			." (même envoi répété à quelques minutes — contenu repris sous un autre Message-ID)\n";
	}
	print '  reste à importer      : '.$s['to_import']."\n";
}

if (isset($opts['survey'])) {
	exit(0);
}

if (!$write && !$quiet) {
	print "\n(SIMULATION — rien ne sera écrit. Ajouter --write pour agir.)\n";
}

// ─────────────────────────────── import ─────────────────────────────────────

if (isset($opts['import'])) {
	print "\n== Import ==\n";
	$tot = array('read' => 0, 'matched' => 0, 'imported' => 0, 'failed' => 0);
	$passe = 0;
	// Le curseur avance avec les lots : actioncomm est lu une seule fois de bout
	// en bout, au lieu d'être re-scanné à chaque passe.
	$after = 0;
	$debut = microtime(true);
	do {
		$passe++;
		$r = $agenda->importBatch($limit, !$write, $after);
		$after = $r['last_id'];
		$tot['read'] += $r['read'];
		$tot['matched'] += $r['matched'];
		$tot['imported'] += $r['imported'];
		$tot['failed'] += $r['failed'];
		if (!$quiet && $r['read'] > 0 && ($passe % 10 === 1 || !$all)) {
			$ecoule = max(0.001, microtime(true) - $debut);
			print '  '.$tot['read'].' lu(s), '.$tot['imported'].' importé(s), '
				.$tot['matched'].' apparié(s)'
				.($tot['failed'] ? ', '.$tot['failed'].' en échec' : '')
				.' — '.round($tot['read'] / $ecoule).'/s'
				.' (id agenda '.$r['last_id'].")\n";
		}
		// En simulation on ne veut qu'un aperçu : une passe suffit.
		if (!$write) {
			break;
		}
	} while ($all && $r['read'] >= $limit);

	print '  → '.$tot['imported'].' message(s) '.($write ? 'importé(s)' : 'à importer')
		.($tot['matched'] ? ', '.$tot['matched'].' déjà présent(s) (rattachements reportés)' : '')
		.($tot['failed'] ? ', '.$tot['failed'].' en échec' : '')."\n";
	if ($tot['failed'] && $agenda->error !== '') {
		print '  dernière erreur : '.$agenda->error."\n";
	}
	if (!$all && $write && $tot['read'] >= $limit) {
		print "  (lot plein : relancer, ou --all pour tout traiter)\n";
	}
}

// ──────────────────────────── purge des notes ───────────────────────────────

if (isset($opts['purge-notes'])) {
	print "\n== Purge des notes d'agenda ==\n";
	if ($write && $s['to_import'] > 0) {
		// Garde : purger alors qu'il reste des emails non importés, c'est perdre
		// le seul exemplaire de ceux-là. Le refus est volontairement sec.
		print '✗ REFUSÉ : '.$s['to_import']." email(s) ne sont pas encore dans mmimail.\n";
		print "  Lancer d'abord --import --all --write, puis revenir ici.\n";
		exit(2);
	}
	$tot = array('read' => 0, 'purged' => 0, 'skipped' => 0, 'freed_bytes' => 0);
	$passe = 0;
	do {
		$passe++;
		$r = $agenda->purgeBatch($limit, !$write);
		foreach (array('read', 'purged', 'skipped', 'freed_bytes') as $k) {
			$tot[$k] += $r[$k];
		}
		if (!$quiet && $r['read'] > 0) {
			print '  lot '.$passe.' : '.$r['purged'].' vidée(s), '.$r['skipped']." gardée(s)\n";
		}
		if (!$write) {
			break;
		}
	} while ($all && $r['read'] >= $limit);

	print '  → '.$tot['purged'].' note(s) '.($write ? 'vidée(s)' : 'à vider')
		.', '.mmimailAgendaSize($tot['freed_bytes']).' '.($write ? 'libérés' : 'à libérer')."\n";
	if ($tot['skipped']) {
		print '  '.$tot['skipped']." note(s) GARDÉE(S) : email non retrouvé ou corps vide — rien n'a été perdu\n";
	}
}

exit(0);
