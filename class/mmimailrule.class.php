<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/class/mmimailrule.class.php
 * \ingroup mmimail
 * \brief   Règle de tri : conditions, actions, ordre (RM3337).
 *
 * Une règle s'évalue sur des FAITS (expéditeur, destinataires, sujet, dossier,
 * tiers rattachés) et non sur un message : l'évaluation est donc une fonction
 * pure, testable sans base ni serveur IMAP, et la même pour la collecte comme
 * pour la simulation.
 *
 * Deux garde-fous de conception :
 *   - une règle SANS condition ne correspond à rien. Une règle vide qui
 *     déplacerait tout serait catastrophique, et elle s'écrit d'un clic ;
 *   - « exclure de l'index » est une action EXCLUSIVE : un message exclu n'a
 *     pas d'emplacement en base, on ne peut donc ni le déplacer ni le marquer.
 */

/**
 * Règle de tri.
 */
class MmimailRule
{
	/** Champs sur lesquels porte une condition, et les opérateurs qu'ils admettent. */
	const TEXT_OPERATORS = array('contains', 'not_contains', 'equals', 'startswith', 'endswith');
	const THIRDPARTY_OPERATORS = array('linked', 'not_linked', 'is');
	const FIELDS = array('from', 'to', 'subject', 'folder', 'thirdparty');

	/** Actions, et celles qui écrivent côté IMAP (soumises à `allow_write`). */
	const ACTIONS = array('move', 'mark_read', 'flag', 'link', 'exclude');
	const IMAP_ACTIONS = array('move', 'mark_read', 'flag');

	/** Objets auxquels une règle peut rattacher un message. */
	const LINK_TYPES = array('societe', 'socpeople', 'projet');

	/** @var DoliDB */
	public $db;
	/** @var string */
	public $error = '';
	/** @var string[] */
	public $errors = array();

	public $id;
	public $entity = 1;
	public $fk_account;
	public $label = '';
	public $position = 0;
	public $active = 1;
	public $simulate = 0;
	public $match_mode = 'all';
	public $stop_processing = 0;
	/** @var array Liste de {field, op, value} */
	public $conditions = array();
	/** @var array Liste de {type, value} */
	public $actions = array();
	public $date_creation;

	/**
	 * @param DoliDB $db Base
	 */
	public function __construct(DoliDB $db)
	{
		$this->db = $db;
	}

	// ── Validation ───────────────────────────────────────────────────────────

	/**
	 * Vérifie la règle. Les erreurs sont des clés de traduction, dans $this->errors.
	 *
	 * @return bool
	 */
	public function validate()
	{
		$this->errors = array();

		if (trim((string) $this->label) === '') {
			$this->errors[] = 'MMIMailRuleErrLabel';
		}
		if (!in_array($this->match_mode, array('all', 'any'), true)) {
			$this->errors[] = 'MMIMailRuleErrMatchMode';
		}

		$conditions = (array) $this->conditions;
		if (empty($conditions)) {
			$this->errors[] = 'MMIMailRuleErrNoCondition';
		}
		foreach ($conditions as $c) {
			$field = isset($c['field']) ? $c['field'] : '';
			$op = isset($c['op']) ? $c['op'] : '';
			$value = isset($c['value']) ? trim((string) $c['value']) : '';
			if (!in_array($field, self::FIELDS, true)) {
				$this->errors[] = 'MMIMailRuleErrField';
				continue;
			}
			if ($field === 'thirdparty') {
				if (!in_array($op, self::THIRDPARTY_OPERATORS, true)) {
					$this->errors[] = 'MMIMailRuleErrOperator';
				} elseif ($op === 'is' && (int) $value <= 0) {
					$this->errors[] = 'MMIMailRuleErrThirdparty';
				}
				continue;
			}
			if (!in_array($op, self::TEXT_OPERATORS, true)) {
				$this->errors[] = 'MMIMailRuleErrOperator';
			} elseif ($value === '') {
				// « Contient la chaîne vide » est vrai pour tout : c'est une règle
				// sans condition déguisée.
				$this->errors[] = 'MMIMailRuleErrEmptyValue';
			}
		}

		$actions = (array) $this->actions;
		if (empty($actions)) {
			$this->errors[] = 'MMIMailRuleErrNoAction';
		}
		$types = array();
		foreach ($actions as $a) {
			$type = isset($a['type']) ? $a['type'] : '';
			$value = isset($a['value']) ? trim((string) $a['value']) : '';
			if (!in_array($type, self::ACTIONS, true)) {
				$this->errors[] = 'MMIMailRuleErrAction';
				continue;
			}
			$types[] = $type;
			if ($type === 'move' && $value === '') {
				$this->errors[] = 'MMIMailRuleErrMoveTarget';
			}
			if ($type === 'link' && self::parseLinkTarget($value) === null) {
				$this->errors[] = 'MMIMailRuleErrLinkTarget';
			}
		}
		if (in_array('exclude', $types, true) && count($types) > 1) {
			$this->errors[] = 'MMIMailRuleErrExcludeAlone';
		}
		if (count(array_keys($types, 'move', true)) > 1) {
			$this->errors[] = 'MMIMailRuleErrMoveTwice';
		}

		$this->errors = array_values(array_unique($this->errors));

		return empty($this->errors);
	}

	/**
	 * « societe:12 » → array('societe', 12), ou null.
	 *
	 * @param  string     $value Cible
	 * @return array|null
	 */
	public static function parseLinkTarget($value)
	{
		if (!preg_match('/^([a-z]+):(\d+)$/', trim((string) $value), $m)) {
			return null;
		}
		if (!in_array($m[1], self::LINK_TYPES, true) || (int) $m[2] <= 0) {
			return null;
		}

		return array($m[1], (int) $m[2]);
	}

	// ── Évaluation ───────────────────────────────────────────────────────────

	/**
	 * La règle correspond-elle à ces faits ?
	 *
	 * @param  array $facts from (string), to (string[]), subject, folder, thirdparties (int[])
	 * @return bool
	 */
	public function matches(array $facts)
	{
		$conditions = (array) $this->conditions;
		if (empty($conditions)) {
			return false;
		}
		$any = ($this->match_mode === 'any');
		foreach ($conditions as $c) {
			$ok = self::conditionMatches($c, $facts);
			if ($any && $ok) {
				return true;
			}
			if (!$any && !$ok) {
				return false;
			}
		}

		return !$any;
	}

	/**
	 * Une condition.
	 *
	 * @param  array $c     {field, op, value}
	 * @param  array $facts Faits
	 * @return bool
	 */
	public static function conditionMatches(array $c, array $facts)
	{
		$field = isset($c['field']) ? $c['field'] : '';
		$op = isset($c['op']) ? $c['op'] : '';
		$value = isset($c['value']) ? (string) $c['value'] : '';

		if ($field === 'thirdparty') {
			$ids = array_map('intval', isset($facts['thirdparties']) ? (array) $facts['thirdparties'] : array());
			if ($op === 'linked') {
				return !empty($ids);
			}
			if ($op === 'not_linked') {
				return empty($ids);
			}
			if ($op === 'is') {
				return in_array((int) $value, $ids, true);
			}

			return false;
		}

		// Un champ multiple (les destinataires) correspond si UNE valeur correspond,
		// sauf pour « ne contient pas », qui doit être vrai de TOUTES.
		$haystacks = isset($facts[$field]) ? (array) $facts[$field] : array('');
		if (empty($haystacks)) {
			$haystacks = array('');
		}
		if ($op === 'not_contains') {
			foreach ($haystacks as $h) {
				if (self::textMatches('contains', (string) $h, $value)) {
					return false;
				}
			}

			return true;
		}
		foreach ($haystacks as $h) {
			if (self::textMatches($op, (string) $h, $value)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Comparaison de texte, insensible à la casse et aux espaces de bord.
	 *
	 * @param  string $op       Opérateur
	 * @param  string $haystack Valeur du message
	 * @param  string $needle   Valeur de la règle
	 * @return bool
	 */
	public static function textMatches($op, $haystack, $needle)
	{
		$h = mb_strtolower(trim($haystack), 'UTF-8');
		$n = mb_strtolower(trim($needle), 'UTF-8');
		if ($n === '') {
			return false;
		}
		switch ($op) {
			case 'contains':
				return mb_strpos($h, $n, 0, 'UTF-8') !== false;
			case 'equals':
				return $h === $n;
			case 'startswith':
				return mb_substr($h, 0, mb_strlen($n, 'UTF-8'), 'UTF-8') === $n;
			case 'endswith':
				return mb_substr($h, -mb_strlen($n, 'UTF-8'), null, 'UTF-8') === $n;
		}

		return false;
	}

	/**
	 * La règle exclut-elle de l'index ?
	 *
	 * @return bool
	 */
	public function excludes()
	{
		foreach ((array) $this->actions as $a) {
			if (isset($a['type']) && $a['type'] === 'exclude') {
				return true;
			}
		}

		return false;
	}

	// ── Persistance ──────────────────────────────────────────────────────────

	/**
	 * @param  User $user Auteur
	 * @return int        Identifiant, ou -1
	 */
	public function create(User $user)
	{
		if (!$this->validate()) {
			$this->error = implode(', ', $this->errors);
			return -1;
		}
		if ((int) $this->position <= 0) {
			$this->position = $this->nextPosition();
		}
		$sql = "INSERT INTO ".MAIN_DB_PREFIX."mmimail_rule";
		$sql .= " (entity, fk_account, label, position, active, simulate, match_mode, stop_processing, conditions, actions, date_creation, fk_user_creat)";
		$sql .= " VALUES (".(int) $this->entity.", ".($this->fk_account ? (int) $this->fk_account : 'NULL').",";
		$sql .= " '".$this->db->escape($this->label)."', ".(int) $this->position.", ".(int) $this->active.",";
		$sql .= " ".(int) $this->simulate.", '".$this->db->escape($this->match_mode)."', ".(int) $this->stop_processing.",";
		$sql .= " '".$this->db->escape(json_encode(array_values((array) $this->conditions)))."',";
		$sql .= " '".$this->db->escape(json_encode(array_values((array) $this->actions)))."',";
		$sql .= " '".$this->db->idate(dol_now())."', ".(int) $user->id.")";
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		$this->id = (int) $this->db->last_insert_id(MAIN_DB_PREFIX.'mmimail_rule');

		return $this->id;
	}

	/**
	 * @param  User $user Auteur
	 * @return int        1, ou -1
	 */
	public function update(User $user)
	{
		if (!$this->validate()) {
			$this->error = implode(', ', $this->errors);
			return -1;
		}
		$sql = "UPDATE ".MAIN_DB_PREFIX."mmimail_rule SET";
		$sql .= " fk_account = ".($this->fk_account ? (int) $this->fk_account : 'NULL').",";
		$sql .= " label = '".$this->db->escape($this->label)."', active = ".(int) $this->active.",";
		$sql .= " simulate = ".(int) $this->simulate.", match_mode = '".$this->db->escape($this->match_mode)."',";
		$sql .= " stop_processing = ".(int) $this->stop_processing.",";
		$sql .= " conditions = '".$this->db->escape(json_encode(array_values((array) $this->conditions)))."',";
		$sql .= " actions = '".$this->db->escape(json_encode(array_values((array) $this->actions)))."',";
		$sql .= " fk_user_modif = ".(int) $user->id;
		$sql .= " WHERE rowid = ".(int) $this->id;
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			return -1;
		}

		return 1;
	}

	/**
	 * @param  int $id Identifiant
	 * @return int     1, 0 si absente, -1 si erreur
	 */
	public function fetch($id)
	{
		$res = $this->db->query("SELECT * FROM ".MAIN_DB_PREFIX."mmimail_rule WHERE rowid = ".(int) $id);
		if (!$res) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		$obj = $this->db->fetch_object($res);
		if (!$obj) {
			return 0;
		}
		$this->hydrate($obj);

		return 1;
	}

	/**
	 * Règles, dans l'ordre d'application.
	 *
	 * @param  DoliDB   $db         Base
	 * @param  bool     $activeOnly Seulement les actives
	 * @param  int|null $fk_account Seulement celles qui valent pour ce compte (les générales incluses)
	 * @return MmimailRule[]
	 */
	public static function fetchOrdered(DoliDB $db, $activeOnly = true, $fk_account = null)
	{
		$sql = "SELECT * FROM ".MAIN_DB_PREFIX."mmimail_rule WHERE entity IN (".getEntity('mmimail_rule').")";
		if ($activeOnly) {
			$sql .= " AND active = 1";
		}
		if ($fk_account !== null) {
			$sql .= " AND (fk_account IS NULL OR fk_account = ".(int) $fk_account.")";
		}
		$sql .= " ORDER BY position ASC, rowid ASC";
		$out = array();
		$res = $db->query($sql);
		while ($res && ($obj = $db->fetch_object($res))) {
			$rule = new self($db);
			$rule->hydrate($obj);
			$out[] = $rule;
		}

		return $out;
	}

	/**
	 * @param  User $user Auteur
	 * @return int        1, ou -1
	 */
	public function delete(User $user)
	{
		if (!$this->db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_rule WHERE rowid = ".(int) $this->id)) {
			$this->error = $this->db->lasterror();
			return -1;
		}

		return 1;
	}

	/**
	 * Échange la position avec la règle voisine.
	 *
	 * @param  int $direction -1 pour monter, +1 pour descendre
	 * @return int            1 si déplacée, 0 si déjà en bout, -1 si erreur
	 */
	public function shift($direction)
	{
		$rules = self::fetchOrdered($this->db, false);
		$ids = array();
		foreach ($rules as $r) {
			$ids[] = (int) $r->id;
		}
		$i = array_search((int) $this->id, $ids, true);
		$j = ($i === false) ? false : $i + ($direction < 0 ? -1 : 1);
		if ($i === false || $j < 0 || $j >= count($ids)) {
			return 0;
		}
		// Les positions sont renumérotées à chaque déplacement : des positions
		// égales (règles créées dans la même seconde, import…) rendaient l'ordre
		// indéterminé et l'échange sans effet.
		$tmp = $ids[$i];
		$ids[$i] = $ids[$j];
		$ids[$j] = $tmp;
		foreach ($ids as $pos => $id) {
			if (!$this->db->query("UPDATE ".MAIN_DB_PREFIX."mmimail_rule SET position = ".(($pos + 1) * 10)." WHERE rowid = ".(int) $id)) {
				$this->error = $this->db->lasterror();
				return -1;
			}
		}

		return 1;
	}

	/**
	 * @return int Position après la dernière règle
	 */
	private function nextPosition()
	{
		$res = $this->db->query("SELECT MAX(position) m FROM ".MAIN_DB_PREFIX."mmimail_rule");
		$obj = $res ? $this->db->fetch_object($res) : null;

		return ((int) ($obj ? $obj->m : 0)) + 10;
	}

	/**
	 * @param  object $obj Ligne
	 * @return void
	 */
	private function hydrate($obj)
	{
		$this->id = (int) $obj->rowid;
		$this->entity = (int) $obj->entity;
		$this->fk_account = $obj->fk_account !== null ? (int) $obj->fk_account : null;
		$this->label = (string) $obj->label;
		$this->position = (int) $obj->position;
		$this->active = (int) $obj->active;
		$this->simulate = (int) $obj->simulate;
		$this->match_mode = (string) $obj->match_mode;
		$this->stop_processing = (int) $obj->stop_processing;
		$this->conditions = (array) json_decode((string) $obj->conditions, true);
		$this->actions = (array) json_decode((string) $obj->actions, true);
		$this->date_creation = $this->db->jdate($obj->date_creation);
	}
}
