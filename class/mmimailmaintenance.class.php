<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/class/mmimailmaintenance.class.php
 * \ingroup mmimail
 * \brief   Opérations de maintenance du module, exposées dans l'administration (RM4214).
 *
 * Jusqu'ici, toute remise en route passait par la ligne de commande, sur le
 * serveur, en tant qu'utilisateur du site. Le 2026-12-16, l'onglet « Échanges »
 * était vide sur une instance réelle : il a fallu un `mmimail_rematch.php --all`
 * en SSH, hors de portée de la personne qui constatait le problème. Deux jours
 * plus tôt, la collecte était à l'arrêt depuis six jours parce que son travail
 * planifié restait marqué « en cours » sur un processus mort, et le débloquer
 * demandait un UPDATE en base.
 *
 * Chaque opération rend un COMPTE RENDU — ce qui a été fait, en chiffres —,
 * jamais un simple succès : « 6 123 rattachements posés » se vérifie, « OK » non.
 *
 * Les opérations longues (collecte, réconciliation) ne s'exécutent pas dans la
 * page : elles sont confiées au planificateur, qui les prendra à son prochain
 * passage. La page ne reste pas suspendue, et le verrou du planificateur garantit
 * qu'une même opération ne tourne jamais deux fois en parallèle.
 *
 * Aucune de ces opérations n'écrit côté IMAP : la collecte et la réconciliation
 * lisent le serveur et écrivent l'index. Le réglage « lecture seule » d'un compte
 * n'a donc pas à les bloquer ; il protège les actions du webmail et l'archivage.
 */

dol_include_once('/mmimail/class/mmimailmatcher.class.php');

/**
 * Opérations de maintenance.
 */
class MmimailMaintenance
{
	/** Travaux planifiés du module, par libellé. */
	const JOB_SYNC = 'MMIMailSyncJob';
	const JOB_RECONCILE = 'MMIMailReconcileJob';

	/**
	 * @var DoliDB
	 */
	public $db;

	/**
	 * @var string Dernière erreur
	 */
	public $error = '';

	/**
	 * @var string[] Travaux gérés par cette page. Surchargeable en test : on y
	 *               ajoute un travail factice plutôt que de manipuler les vrais.
	 */
	public $jobLabels = array(self::JOB_SYNC, self::JOB_RECONCILE);

	/**
	 * @var callable|null Sonde de processus, remplaçable en test : fn(int $pid): bool
	 */
	public $pidProbe = null;

	/**
	 * Constructeur.
	 *
	 * @param DoliDB $db Base
	 */
	public function __construct(DoliDB $db)
	{
		$this->db = $db;
	}

	// ── Rattachement ────────────────────────────────────────────────────────

	/**
	 * Reconstruit tous les rattachements : liens d'adresses, puis messages,
	 * puis documents (trackid, envois Dolibarr, références citées), puis fil.
	 *
	 * Même séquence que `mmimail_rematch.php --all`.
	 *
	 * @return array Compte rendu : ok, total, lines
	 */
	public function relinkAll()
	{
		$matcher = new MmimailMatcher($this->db);
		$lines = array();

		$n = $matcher->rebuildAll(0);
		if ($n < 0) {
			return $this->failed($matcher, $lines);
		}
		$lines[] = array('MMIMailMaintRelinkAddresses', $n);
		$total = $n;

		foreach (array(
			'MMIMailMaintRelinkTrackid'    => 'matchByTrackid',
			'MMIMailMaintRelinkActioncomm' => 'matchByActioncomm',
			'MMIMailMaintRelinkReference'  => 'matchByReference',
			'MMIMailMaintRelinkThread'     => 'matchByThread',
		) as $label => $rule) {
			$n = $matcher->$rule(0);
			if ($n < 0) {
				return $this->failed($matcher, $lines);
			}
			$lines[] = array($label, $n);
			$total += $n;
		}

		return array('ok' => true, 'total' => $total, 'lines' => $lines);
	}

	/**
	 * Rattache les messages postérieurs à une date (adresses, documents, fil).
	 *
	 * @param  int   $since Horodatage
	 * @return array        Compte rendu
	 */
	public function relinkSince($since)
	{
		$since = (int) $since;
		if ($since <= 0) {
			$this->error = 'MMIMailMaintBadDate';
			return array('ok' => false, 'total' => 0, 'lines' => array(), 'error' => $this->error);
		}

		$matcher = new MmimailMatcher($this->db);
		$n = $matcher->rematchAll($since);
		if ($n < 0) {
			return $this->failed($matcher, array());
		}
		$lines = array(array('MMIMailMaintRelinkMessages', $n));
		$total = $n;

		// Les règles de documents n'ont pas de borne par date : elles sont
		// idempotentes et ne posent que ce qui manque.
		foreach (array(
			'MMIMailMaintRelinkTrackid'   => 'matchByTrackid',
			'MMIMailMaintRelinkReference' => 'matchByReference',
			'MMIMailMaintRelinkThread'    => 'matchByThread',
		) as $label => $rule) {
			$n = $matcher->$rule(0);
			if ($n < 0) {
				return $this->failed($matcher, $lines);
			}
			$lines[] = array($label, $n);
			$total += $n;
		}

		return array('ok' => true, 'total' => $total, 'lines' => $lines);
	}

	/**
	 * Rattache les adresses par domaine : domaines déclarés sur les tiers, puis
	 * domaines déduits des fiches (un seul tiers par domaine).
	 *
	 * @return array Compte rendu
	 */
	public function linkByDomains()
	{
		$matcher = new MmimailMatcher($this->db);
		$lines = array();
		$total = 0;
		foreach (array(
			'MMIMailMaintDomainDeclared' => 'matchByDeclaredDomains',
			'MMIMailMaintDomainGuessed'  => 'matchByDomain',
		) as $label => $rule) {
			$n = $matcher->$rule(0);
			if ($n < 0) {
				return $this->failed($matcher, $lines);
			}
			$lines[] = array($label, $n);
			$total += $n;
		}
		// Une adresse nouvellement rattachée n'est utile que si ses messages le
		// sont aussi : on enchaîne sur les messages déjà indexés.
		$n = $matcher->rematchAll(0);
		if ($n < 0) {
			return $this->failed($matcher, $lines);
		}
		$lines[] = array('MMIMailMaintRelinkMessages', $n);
		$total += $n;

		return array('ok' => true, 'total' => $total, 'lines' => $lines);
	}

	// ── Travaux planifiés ────────────────────────────────────────────────────

	/**
	 * L'état des travaux planifiés du module.
	 *
	 * @return array Liste : id, label, status, processing, pid, pid_alive, lastrun, nextrun, lastresult, lastoutput
	 */
	public function jobs()
	{
		$out = array();
		$sql = "SELECT rowid, label, status, processing, pid, datelastrun, datenextrun, lastresult, lastoutput";
		$sql .= " FROM ".MAIN_DB_PREFIX."cronjob";
		$quoted = array();
		foreach ($this->jobLabels as $label) {
			$quoted[] = "'".$this->db->escape($label)."'";
		}
		$sql .= " WHERE label IN (".implode(',', $quoted).")";
		$sql .= " ORDER BY label";
		$res = $this->db->query($sql);
		while ($res && ($obj = $this->db->fetch_object($res))) {
			$pid = (int) $obj->pid;
			$out[] = array(
				'id'         => (int) $obj->rowid,
				'label'      => (string) $obj->label,
				'status'     => (int) $obj->status,
				'processing' => (int) $obj->processing,
				'pid'        => $pid,
				'pid_alive'  => $pid > 0 ? $this->isPidAlive($pid) : false,
				'lastrun'    => $this->db->jdate($obj->datelastrun),
				'nextrun'    => $this->db->jdate($obj->datenextrun),
				'lastresult' => (string) $obj->lastresult,
				'lastoutput' => (string) $obj->lastoutput,
			);
		}

		return $out;
	}

	/**
	 * Confie un travail au planificateur pour son prochain passage.
	 *
	 * Rien n'est exécuté dans la page : le travail peut durer des minutes, et le
	 * verrou du planificateur empêche deux exécutions simultanées.
	 *
	 * @param  string $label MMIMailSyncJob ou MMIMailReconcileJob
	 * @return array         Compte rendu : ok, error|null, job
	 */
	public function scheduleNow($label)
	{
		if (!in_array($label, $this->jobLabels, true)) {
			return array('ok' => false, 'error' => 'MMIMailMaintUnknownJob');
		}
		$job = $this->job($label);
		if ($job === null) {
			return array('ok' => false, 'error' => 'MMIMailMaintJobMissing');
		}
		if ($job['status'] != 1) {
			return array('ok' => false, 'error' => 'MMIMailMaintJobDisabled', 'job' => $job);
		}
		if ($job['processing'] && $job['pid_alive']) {
			return array('ok' => false, 'error' => 'MMIMailMaintJobRunning', 'job' => $job);
		}
		if ($job['processing']) {
			// Verrou orphelin : programmer ne servirait à rien, le planificateur
			// sauterait encore le travail. On le dit, sans débloquer en douce.
			return array('ok' => false, 'error' => 'MMIMailMaintJobStale', 'job' => $job);
		}

		$sql = "UPDATE ".MAIN_DB_PREFIX."cronjob SET datenextrun = '".$this->db->idate(dol_now())."'";
		$sql .= " WHERE rowid = ".(int) $job['id'];
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			return array('ok' => false, 'error' => $this->error);
		}

		return array('ok' => true, 'error' => null, 'job' => $this->job($label));
	}

	/**
	 * Libère le verrou d'un travail resté « en cours » sur un processus mort.
	 *
	 * Le 2026-12-14, la collecte était arrêtée depuis six jours : son travail
	 * restait marqué en cours sur un pid disparu, et Dolibarr le sautait à chaque
	 * passage sans rien signaler. On ne libère QUE si le processus est mort :
	 * libérer un travail vivant en lancerait un second en parallèle.
	 *
	 * @param  int   $jobId Identifiant du travail
	 * @return array        Compte rendu : ok, error|null, pid
	 */
	public function unlockJob($jobId)
	{
		$job = null;
		foreach ($this->jobs() as $j) {
			if ($j['id'] === (int) $jobId) {
				$job = $j;
			}
		}
		if ($job === null) {
			return array('ok' => false, 'error' => 'MMIMailMaintJobMissing');
		}
		if (!$job['processing']) {
			return array('ok' => false, 'error' => 'MMIMailMaintJobNotLocked', 'pid' => $job['pid']);
		}
		if ($job['pid_alive']) {
			return array('ok' => false, 'error' => 'MMIMailMaintJobRunning', 'pid' => $job['pid']);
		}

		$sql = "UPDATE ".MAIN_DB_PREFIX."cronjob SET processing = 0, pid = NULL";
		$sql .= " WHERE rowid = ".(int) $job['id']." AND processing = 1";
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			return array('ok' => false, 'error' => $this->error, 'pid' => $job['pid']);
		}

		return array('ok' => true, 'error' => null, 'pid' => $job['pid']);
	}

	/**
	 * Le processus existe-t-il ?
	 *
	 * `/proc` d'abord : la page tourne rarement sous le même utilisateur que le
	 * planificateur, et `posix_kill($pid, 0)` répond alors « refusé », ce qui
	 * ferait passer un processus vivant pour mort — et déverrouiller un travail
	 * en cours.
	 *
	 * @param  int  $pid Identifiant de processus
	 * @return bool
	 */
	public function isPidAlive($pid)
	{
		$pid = (int) $pid;
		if ($pid <= 0) {
			return false;
		}
		if (is_callable($this->pidProbe)) {
			return (bool) call_user_func($this->pidProbe, $pid);
		}
		if (is_dir('/proc/1')) {
			return is_dir('/proc/'.$pid);
		}
		if (function_exists('posix_kill')) {
			if (@posix_kill($pid, 0)) {
				return true;
			}
			// EPERM (1) : le processus existe, il appartient à un autre utilisateur.
			return function_exists('posix_get_last_error') && posix_get_last_error() === 1;
		}

		// Impossible de savoir : on le suppose vivant, pour ne jamais libérer à tort.
		return true;
	}

	// ── Indicateurs ──────────────────────────────────────────────────────────

	/** Table Dolibarr de chaque type de fiche rattachable (RM4276). */
	const ELEMENT_TABLES = array(
		'societe' => array('societe', 'rowid'), 'socpeople' => array('socpeople', 'rowid'), 'user' => array('user', 'rowid'),
		'projet' => array('projet', 'rowid'), 'propal' => array('propal', 'rowid'), 'commande' => array('commande', 'rowid'),
		'facture' => array('facture', 'rowid'), 'order_supplier' => array('commande_fournisseur', 'rowid'),
		'shipping' => array('expedition', 'rowid'), 'ticket' => array('ticket', 'rowid'),
	);

	/**
	 * Les rattachements (messages et adresses) vers une fiche Dolibarr qui n'existe
	 * plus (RM4276) : supprimée avant que les triggers ne la suivent, ou hors
	 * Dolibarr. Aucune clé étrangère ne peut les empêcher — un rattachement vise
	 * n'importe quel type de fiche.
	 *
	 * @param  bool  $purge      Les retirer (sinon : compter seulement)
	 * @param  int[] $onlyMessages Restreindre aux rattachements de ces messages (tests)
	 * @return array              "table:type" => nombre ; -1 si erreur
	 */
	public function orphanLinks($purge = false, $onlyMessages = null)
	{
		$restreint = ($onlyMessages === null) ? '' : " AND x.fk_message IN (".implode(',', array_map('intval', (array) $onlyMessages) ?: array(0)).")";
		$out = array();
		foreach (($onlyMessages === null ? array('mmimail_message_link', 'mmimail_address_link') : array('mmimail_message_link')) as $table) {
			foreach (self::ELEMENT_TABLES as $type => $def) {
				$where = " FROM ".MAIN_DB_PREFIX.$table." x WHERE x.element_type = '".$this->db->escape($type)."'"
					." AND NOT EXISTS (SELECT 1 FROM ".MAIN_DB_PREFIX.$def[0]." f WHERE f.".$def[1]." = x.fk_element)".$restreint;
				$res = $this->db->query("SELECT COUNT(*) n".$where);
				if (!$res) {
					$this->error = $this->db->lasterror();
					return -1;
				}
				$n = (int) $this->db->fetch_object($res)->n;
				if ($n === 0) {
					continue;
				}
				$out[$table.':'.$type] = $n;
				if ($purge && !$this->db->query("DELETE x".$where)) {
					$this->error = $this->db->lasterror();
					return -1;
				}
			}
		}

		return $out;
	}

	/**
	 * Quelques chiffres pour juger de l'état d'un coup d'œil.
	 *
	 * @return array messages, linked_messages, message_links, address_links
	 */
	public function counters()
	{
		$P = MAIN_DB_PREFIX;
		$queries = array(
			'messages'        => "SELECT COUNT(*) c FROM ".$P."mmimail_message",
			'linked_messages' => "SELECT COUNT(DISTINCT fk_message) c FROM ".$P."mmimail_message_link",
			'message_links'   => "SELECT COUNT(*) c FROM ".$P."mmimail_message_link",
			'address_links'   => "SELECT COUNT(*) c FROM ".$P."mmimail_address_link",
		);
		$out = array();
		foreach ($queries as $key => $sql) {
			$res = $this->db->query($sql);
			$obj = $res ? $this->db->fetch_object($res) : null;
			$out[$key] = $obj ? (int) $obj->c : 0;
		}

		return $out;
	}

	// ── Interne ──────────────────────────────────────────────────────────────

	/**
	 * Un travail par libellé.
	 *
	 * @param  string     $label Libellé
	 * @return array|null
	 */
	private function job($label)
	{
		foreach ($this->jobs() as $j) {
			if ($j['label'] === $label) {
				return $j;
			}
		}

		return null;
	}

	/**
	 * Compte rendu d'échec, en gardant ce qui a été fait avant.
	 *
	 * @param  MmimailMatcher $matcher Matcher en erreur
	 * @param  array          $lines   Étapes réussies
	 * @return array
	 */
	private function failed($matcher, $lines)
	{
		$this->error = (string) $matcher->error;

		return array('ok' => false, 'total' => 0, 'lines' => $lines, 'error' => $this->error);
	}
}
