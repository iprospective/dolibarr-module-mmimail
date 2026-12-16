<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/class/mmimailruleengine.class.php
 * \ingroup mmimail
 * \brief   Application des règles de tri à la collecte, simulation, journal (RM3337).
 *
 * Deux moments d'application, parce que deux sortes d'actions :
 *
 *   - AVANT l'indexation, « exclure » : le message n'entre pas dans l'index.
 *     Il faut décider avant d'écrire, sinon on indexe pour supprimer aussitôt ;
 *   - APRÈS l'indexation et le rattachement, tout le reste (déplacer, marquer
 *     lu, suivre, rattacher) : ces actions ont besoin de l'emplacement du
 *     message en base, et la condition « tiers rattaché » des rattachements.
 *
 * Les actions qui écrivent côté IMAP passent par MmimailActions — le même
 * chemin que le webmail —, donc par le réglage « lecture seule » du compte. Sur
 * un compte en lecture seule, elles ne sont pas exécutées : elles sont
 * JOURNALISÉES comme ignorées, avec le motif. Une règle qui ne fait rien en
 * silence serait pire qu'une règle absente.
 *
 * Un déplacement marque l'emplacement « déplacé » : la réconciliation le
 * relocalise ensuite au lieu de le déclarer supprimé.
 */

dol_include_once('/mmimail/class/mmimailrule.class.php');

/**
 * Moteur de règles.
 */
class MmimailRuleEngine
{
	/** @var DoliDB */
	public $db;
	/** @var string */
	public $error = '';
	/** @var User|null Utilisateur au nom duquel les actions IMAP sont faites */
	public $user;
	/**
	 * @var object|null Exécuteur des actions IMAP : move(User, $fk_location, $folder)
	 *                  et setFlag(User, $fk_location, $flag, $value). MmimailActions
	 *                  par défaut, remplaçable en test.
	 */
	public $executor;
	/** @var bool Ne rien écrire, ni en base ni sur le serveur (collecte à blanc) */
	public $dry_run = false;

	public $stats = array('excluded' => 0, 'applied' => 0, 'simulated' => 0, 'skipped' => 0, 'errors' => 0);

	/** @var array fk_account => MmimailRule[] */
	private $rulesCache = array();

	/**
	 * @param DoliDB    $db   Base
	 * @param User|null $user Utilisateur
	 */
	public function __construct(DoliDB $db, $user = null)
	{
		$this->db = $db;
		$this->user = $user;
	}

	/**
	 * Règles actives valant pour ce compte, dans l'ordre.
	 *
	 * @param  int           $fk_account Compte
	 * @return MmimailRule[]
	 */
	public function rulesFor($fk_account)
	{
		$key = (int) $fk_account;
		if (!isset($this->rulesCache[$key])) {
			$this->rulesCache[$key] = MmimailRule::fetchOrdered($this->db, true, $key);
		}

		return $this->rulesCache[$key];
	}

	/**
	 * Remplace les règles d'un compte (tests, simulation d'une règle non enregistrée).
	 *
	 * @param  int           $fk_account Compte
	 * @param  MmimailRule[] $rules      Règles
	 * @return void
	 */
	public function setRules($fk_account, array $rules)
	{
		$this->rulesCache[(int) $fk_account] = $rules;
	}

	// ── Avant l'indexation ───────────────────────────────────────────────────

	/**
	 * Une règle exclut-elle ce message de l'index ?
	 *
	 * Une règle d'exclusion EN SIMULATION n'exclut pas : elle journalise ce
	 * qu'elle aurait fait, et le message est indexé normalement.
	 *
	 * @param  MmimailAccount $account Compte
	 * @param  string         $folder  Dossier
	 * @param  array          $data    Données préparées par la collecte (headers…)
	 * @return MmimailRule|null        La règle qui exclut, ou null
	 */
	public function exclusionFor($account, $folder, array $data)
	{
		$rules = $this->rulesFor($account->id);
		if (empty($rules)) {
			return null;
		}
		$facts = $this->factsFromData($data, $folder);
		$headers = isset($data['headers']) ? (array) $data['headers'] : array();
		$messageId = isset($headers['message_id']) ? (string) $headers['message_id'] : '';
		$subject = isset($headers['subject']) ? (string) $headers['subject'] : '';

		foreach ($rules as $rule) {
			if (!$rule->matches($facts)) {
				continue;
			}
			if ($rule->excludes()) {
				if ($rule->simulate) {
					$this->stats['simulated']++;
					$this->log($rule, null, $account->id, $messageId, $subject, 'exclude', 'simulated', '');
				} else {
					$this->stats['excluded']++;
					$this->log($rule, null, $account->id, $messageId, $subject, 'exclude', 'done', '');

					return $rule;
				}
			}
			if ($rule->stop_processing) {
				break;
			}
		}

		return null;
	}

	// ── Après l'indexation ───────────────────────────────────────────────────

	/**
	 * Applique les règles aux messages d'un lot, déjà indexés et rattachés.
	 *
	 * @param  MmimailAccount $account Compte
	 * @param  int[]          $ids     Messages
	 * @return int                     Nombre d'actions exécutées
	 */
	public function applyToMessages($account, array $ids)
	{
		$rules = $this->rulesFor($account->id);
		$done = 0;
		if (empty($rules) || empty($ids)) {
			return 0;
		}
		foreach ($ids as $id) {
			$facts = $this->factsFromMessage((int) $id, (int) $account->id);
			if ($facts === null) {
				continue;
			}
			// L'ordre décide : la PREMIÈRE règle qui déplace le message gagne. Après
			// un déplacement, le message a quitté le dossier, son emplacement est
			// périmé, et toute action IMAP suivante porterait sur du vide.
			$facts['moved'] = false;
			foreach ($rules as $rule) {
				if ($rule->excludes() || !$rule->matches($facts)) {
					continue;
				}
				foreach ((array) $rule->actions as $action) {
					if ($this->applyAction($rule, $account, (int) $id, $facts, $action) === 'done') {
						$done++;
					}
				}
				if ($rule->stop_processing) {
					break;
				}
			}
		}

		return $done;
	}

	/**
	 * Ce qu'une règle FERAIT sur les derniers messages indexés. Ne modifie rien,
	 * ne journalise rien.
	 *
	 * @param  MmimailRule $rule  Règle (enregistrée ou non)
	 * @param  int         $limit Nombre de messages examinés
	 * @return array              examined (int), matches (liste de id, subject, from, folder, actions)
	 */
	public function simulate(MmimailRule $rule, $limit = 50)
	{
		$limit = max(1, min(1000, (int) $limit));
		$sql = "SELECT m.rowid, l.fk_account FROM ".MAIN_DB_PREFIX."mmimail_message m";
		$sql .= " INNER JOIN ".MAIN_DB_PREFIX."mmimail_location l ON l.fk_message = m.rowid AND l.state = 'present'";
		if ($rule->fk_account) {
			$sql .= " AND l.fk_account = ".(int) $rule->fk_account;
		}
		$sql .= " GROUP BY m.rowid, l.fk_account ORDER BY m.date_msg DESC";
		$sql .= $this->db->plimit($limit, 0);

		$out = array('examined' => 0, 'matches' => array());
		$res = $this->db->query($sql);
		while ($res && ($obj = $this->db->fetch_object($res))) {
			$out['examined']++;
			$facts = $this->factsFromMessage((int) $obj->rowid, (int) $obj->fk_account);
			if ($facts === null || !$rule->matches($facts)) {
				continue;
			}
			$out['matches'][] = array(
				'id'      => (int) $obj->rowid,
				'subject' => $facts['subject'],
				'from'    => $facts['from'],
				'folder'  => $facts['folder'],
				'actions' => (array) $rule->actions,
			);
		}

		return $out;
	}

	// ── Exécution ────────────────────────────────────────────────────────────

	/**
	 * Une action, journalisée.
	 *
	 * @param  MmimailRule    $rule    Règle
	 * @param  MmimailAccount $account Compte
	 * @param  int            $id      Message
	 * @param  array          $facts   Faits (dont location, subject, message_id)
	 * @param  array          $action  {type, value}
	 * @return string                  done | simulated | skipped | error
	 */
	private function applyAction($rule, $account, $id, array &$facts, array $action)
	{
		$type = isset($action['type']) ? $action['type'] : '';
		$value = isset($action['value']) ? trim((string) $action['value']) : '';
		$mid = $facts['message_id'];
		$subject = $facts['subject'];

		if ($rule->simulate) {
			$this->stats['simulated']++;
			$this->log($rule, $id, $account->id, $mid, $subject, $type, 'simulated', $value);

			return 'simulated';
		}
		if ($this->dry_run) {
			return 'skipped';
		}

		if (in_array($type, MmimailRule::IMAP_ACTIONS, true)) {
			if (!$account->allowsWrite()) {
				$this->stats['skipped']++;
				$this->log($rule, $id, $account->id, $mid, $subject, $type, 'skipped', 'MMIMailRuleReadOnly');

				return 'skipped';
			}
			if (!empty($facts['moved'])) {
				$this->stats['skipped']++;
				$this->log($rule, $id, $account->id, $mid, $subject, $type, 'skipped', 'MMIMailRuleAlreadyMoved');

				return 'skipped';
			}
			if (empty($facts['location'])) {
				$this->stats['skipped']++;
				$this->log($rule, $id, $account->id, $mid, $subject, $type, 'skipped', 'MMIMailRuleNoLocation');

				return 'skipped';
			}
		}

		$ok = false;
		$detail = $value;
		switch ($type) {
			case 'move':
				if ($facts['folder'] === $value) {
					$this->stats['skipped']++;
					$this->log($rule, $id, $account->id, $mid, $subject, $type, 'skipped', 'MMIMailRuleAlreadyThere');

					return 'skipped';
				}
				$ok = $this->executor()->move($this->actor(), $facts['location'], $value) > 0;
				if ($ok) {
					$facts['moved'] = true;
				}
				break;
			case 'mark_read':
				$ok = $this->executor()->setFlag($this->actor(), $facts['location'], 'seen', 1) > 0;
				break;
			case 'flag':
				$ok = $this->executor()->setFlag($this->actor(), $facts['location'], 'flagged', 1) > 0;
				break;
			case 'link':
				$ok = $this->link($id, $value);
				break;
			default:
				$this->stats['skipped']++;
				$this->log($rule, $id, $account->id, $mid, $subject, $type, 'skipped', 'MMIMailRuleErrAction');

				return 'skipped';
		}

		if ($ok) {
			$this->stats['applied']++;
			$this->log($rule, $id, $account->id, $mid, $subject, $type, 'done', $detail);

			return 'done';
		}
		$this->stats['errors']++;
		$err = $this->executor && isset($this->executor->error) ? (string) $this->executor->error : $this->error;
		$this->log($rule, $id, $account->id, $mid, $subject, $type, 'error', dol_trunc($err, 250));

		return 'error';
	}

	/**
	 * Rattache un message à un objet, au titre d'une règle.
	 *
	 * @param  int    $id     Message
	 * @param  string $target « societe:12 »
	 * @return bool
	 */
	private function link($id, $target)
	{
		$parsed = MmimailRule::parseLinkTarget($target);
		if ($parsed === null) {
			$this->error = 'MMIMailRuleErrLinkTarget';
			return false;
		}
		$sql = "INSERT IGNORE INTO ".MAIN_DB_PREFIX."mmimail_message_link";
		$sql .= " (fk_message, element_type, fk_element, matched_by, date_creation) VALUES (";
		$sql .= (int) $id.", '".$this->db->escape($parsed[0])."', ".(int) $parsed[1].", 'rule', '".$this->db->idate(dol_now())."')";
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			return false;
		}

		return true;
	}

	/**
	 * @return object Exécuteur des actions IMAP
	 */
	private function executor()
	{
		if ($this->executor === null) {
			dol_include_once('/mmimail/class/mmimailactions.class.php');
			$this->executor = new MmimailActions($this->db);
		}

		return $this->executor;
	}

	/**
	 * @return User Utilisateur au nom duquel agir
	 */
	private function actor()
	{
		global $user;

		return $this->user instanceof User ? $this->user : $user;
	}

	// ── Faits ────────────────────────────────────────────────────────────────

	/**
	 * Faits d'un message en cours de collecte (pas encore indexé).
	 *
	 * @param  array  $data   Données préparées
	 * @param  string $folder Dossier
	 * @return array
	 */
	public function factsFromData(array $data, $folder)
	{
		$h = isset($data['headers']) ? (array) $data['headers'] : array();
		$to = array();
		foreach (array('to', 'cc', 'bcc') as $k) {
			foreach ((array) (isset($h[$k]) ? $h[$k] : array()) as $r) {
				$to[] = is_array($r) ? (string) (isset($r['email']) ? $r['email'] : '') : (string) $r;
			}
		}
		$from = isset($h['from']) ? (string) $h['from'] : '';
		$emails = array_filter(array_merge(array($from), $to));

		return array(
			'from'         => $from,
			'to'           => array_values(array_filter($to)),
			'subject'      => isset($h['subject']) ? (string) $h['subject'] : '',
			'folder'       => (string) $folder,
			'thirdparties' => $this->thirdpartiesOfEmails($emails),
		);
	}

	/**
	 * Faits d'un message indexé, avec son emplacement dans ce compte.
	 *
	 * @param  int        $id         Message
	 * @param  int        $fk_account Compte
	 * @return array|null
	 */
	public function factsFromMessage($id, $fk_account)
	{
		$P = MAIN_DB_PREFIX;
		$sql = "SELECT m.subject, m.message_id, a.email as sender, l.rowid as location, l.folder";
		$sql .= " FROM ".$P."mmimail_message m";
		$sql .= " LEFT JOIN ".$P."mmimail_address a ON a.rowid = m.fk_sender_address";
		$sql .= " LEFT JOIN ".$P."mmimail_location l ON l.fk_message = m.rowid AND l.fk_account = ".(int) $fk_account;
		$sql .= "   AND l.state = 'present'";
		$sql .= " WHERE m.rowid = ".(int) $id;
		$sql .= " ORDER BY l.rowid DESC";
		$res = $this->db->query($sql);
		$obj = $res ? $this->db->fetch_object($res) : null;
		if (!$obj) {
			return null;
		}

		$to = array();
		$res = $this->db->query("SELECT a.email FROM ".$P."mmimail_recipient r INNER JOIN ".$P."mmimail_address a ON a.rowid = r.fk_address WHERE r.fk_message = ".(int) $id);
		while ($res && ($o = $this->db->fetch_object($res))) {
			$to[] = (string) $o->email;
		}

		// Tiers rattachés : directement, ou par un contact rattaché.
		$soc = array();
		$sql = "SELECT ml.fk_element as soc FROM ".$P."mmimail_message_link ml WHERE ml.fk_message = ".(int) $id." AND ml.element_type = 'societe'";
		$sql .= " UNION SELECT sp.fk_soc FROM ".$P."mmimail_message_link ml INNER JOIN ".$P."socpeople sp ON sp.rowid = ml.fk_element";
		$sql .= " WHERE ml.fk_message = ".(int) $id." AND ml.element_type = 'socpeople' AND sp.fk_soc > 0";
		$res = $this->db->query($sql);
		while ($res && ($o = $this->db->fetch_object($res))) {
			$soc[] = (int) $o->soc;
		}

		return array(
			'from'         => (string) $obj->sender,
			'to'           => $to,
			'subject'      => (string) $obj->subject,
			'folder'       => (string) $obj->folder,
			'thirdparties' => array_values(array_unique(array_filter($soc))),
			'location'     => $obj->location ? (int) $obj->location : 0,
			'message_id'   => (string) $obj->message_id,
		);
	}

	/**
	 * Tiers auxquels ces adresses sont rattachées (directement ou par un contact).
	 *
	 * @param  string[] $emails Adresses
	 * @return int[]
	 */
	private function thirdpartiesOfEmails(array $emails)
	{
		$quoted = array();
		foreach ($emails as $e) {
			$e = strtolower(trim((string) $e));
			if ($e !== '') {
				$quoted[] = "'".$this->db->escape($e)."'";
			}
		}
		if (empty($quoted)) {
			return array();
		}
		$P = MAIN_DB_PREFIX;
		$in = implode(',', array_unique($quoted));
		$sql = "SELECT al.fk_element as soc FROM ".$P."mmimail_address_link al INNER JOIN ".$P."mmimail_address a ON a.rowid = al.fk_address";
		$sql .= " WHERE al.element_type = 'societe' AND a.email IN (".$in.")";
		$sql .= " UNION SELECT sp.fk_soc FROM ".$P."mmimail_address_link al INNER JOIN ".$P."mmimail_address a ON a.rowid = al.fk_address";
		$sql .= " INNER JOIN ".$P."socpeople sp ON sp.rowid = al.fk_element";
		$sql .= " WHERE al.element_type = 'socpeople' AND sp.fk_soc > 0 AND a.email IN (".$in.")";
		$out = array();
		$res = $this->db->query($sql);
		while ($res && ($o = $this->db->fetch_object($res))) {
			$out[] = (int) $o->soc;
		}

		return array_values(array_unique(array_filter($out)));
	}

	// ── Journal ──────────────────────────────────────────────────────────────

	/**
	 * @return void
	 */
	private function log($rule, $fk_message, $fk_account, $messageId, $subject, $action, $result, $detail)
	{
		if ($this->dry_run) {
			return;
		}
		$sql = "INSERT INTO ".MAIN_DB_PREFIX."mmimail_rule_log";
		$sql .= " (entity, fk_rule, fk_message, fk_account, message_id, subject, action, result, detail, date_creation) VALUES (";
		$sql .= (int) $rule->entity.", ".(int) $rule->id.", ".($fk_message ? (int) $fk_message : 'NULL').", ".(int) $fk_account.", ";
		$sql .= "'".$this->db->escape(dol_trunc((string) $messageId, 250, 'right', 'UTF-8', 1))."', ";
		$sql .= "'".$this->db->escape(dol_trunc((string) $subject, 250, 'right', 'UTF-8', 1))."', ";
		$sql .= "'".$this->db->escape($action)."', '".$this->db->escape($result)."', ";
		$sql .= "'".$this->db->escape(dol_trunc((string) $detail, 250, 'right', 'UTF-8', 1))."', '".$this->db->idate(dol_now())."')";
		if (!$this->db->query($sql)) {
			dol_syslog('MmimailRuleEngine::log '.$this->db->lasterror(), LOG_WARNING);
		}
	}
}
