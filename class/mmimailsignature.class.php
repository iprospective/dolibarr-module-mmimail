<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/class/mmimailsignature.class.php
 * \ingroup mmimail
 * \brief   Signatures multiples par compte, avec variables (RM3337).
 *
 * Une signature s'écrit une fois pour toute une équipe qui partage un compte :
 * ses variables sont remplacées à l'envoi depuis la fiche de l'utilisateur et de
 * la société. Une seule signature par défaut par compte.
 *
 * Une ligne dont toutes les variables sont vides disparaît : « Mobile : {MOBILE} »
 * pour un utilisateur sans mobile ne doit pas laisser « Mobile : » orphelin dans
 * le message. Une variable inconnue, elle, est laissée telle quelle : elle se
 * voit, et se corrige.
 */

/**
 * Signature d'un compte.
 */
class MmimailSignature
{
	/** Variables reconnues. */
	const VARIABLES = array('FULLNAME', 'FIRSTNAME', 'LASTNAME', 'JOB', 'PHONE', 'MOBILE', 'EMAIL', 'COMPANY');

	/** @var DoliDB */
	public $db;
	public $error = '';

	public $id;
	public $entity = 1;
	public $fk_account;
	public $label = '';
	public $content = '';
	public $is_default = 0;
	public $position = 0;

	/**
	 * @param DoliDB $db Base
	 */
	public function __construct(DoliDB $db)
	{
		$this->db = $db;
	}

	// ── Rendu ────────────────────────────────────────────────────────────────

	/**
	 * Valeurs des variables pour un utilisateur.
	 *
	 * @param  User         $user  Utilisateur qui envoie
	 * @param  Societe|null $mysoc Société émettrice
	 * @return array               VARIABLE => valeur
	 */
	public static function variablesFor($user, $mysoc = null)
	{
		$first = trim((string) (isset($user->firstname) ? $user->firstname : ''));
		$last = trim((string) (isset($user->lastname) ? $user->lastname : ''));

		return array(
			'FULLNAME'  => trim($first.' '.$last),
			'FIRSTNAME' => $first,
			'LASTNAME'  => $last,
			'JOB'       => trim((string) (isset($user->job) ? $user->job : '')),
			'PHONE'     => trim((string) (isset($user->office_phone) ? $user->office_phone : '')),
			'MOBILE'    => trim((string) (isset($user->user_mobile) ? $user->user_mobile : '')),
			'EMAIL'     => trim((string) (isset($user->email) ? $user->email : '')),
			'COMPANY'   => trim((string) (is_object($mysoc) && isset($mysoc->name) ? $mysoc->name : '')),
		);
	}

	/**
	 * Remplace les variables d'un contenu.
	 *
	 * @param  string $content Contenu avec {VARIABLES}
	 * @param  array  $vars    VARIABLE => valeur
	 * @return string
	 */
	public static function renderVariables($content, array $vars)
	{
		$lines = preg_split('/\r\n|\r|\n/', (string) $content);
		$out = array();
		foreach ($lines as $line) {
			$known = 0;
			$filled = 0;
			$rendered = preg_replace_callback('/\{([A-Z_]+)\}/', function ($m) use ($vars, &$known, &$filled) {
				if (!array_key_exists($m[1], $vars)) {
					return $m[0];
				}
				$known++;
				$value = (string) $vars[$m[1]];
				if ($value !== '') {
					$filled++;
				}

				return $value;
			}, $line);
			// Une ligne qui ne tenait qu'à des variables, toutes vides, disparaît.
			if ($known > 0 && $filled === 0) {
				continue;
			}
			$out[] = $rendered;
		}

		return implode("\n", $out);
	}

	/**
	 * La signature rendue pour un utilisateur.
	 *
	 * @param  User         $user  Utilisateur
	 * @param  Societe|null $mysoc Société
	 * @return string
	 */
	public function render($user, $mysoc = null)
	{
		return self::renderVariables($this->content, self::variablesFor($user, $mysoc));
	}

	// ── Persistance ──────────────────────────────────────────────────────────

	/**
	 * Signatures d'un compte, par défaut en tête.
	 *
	 * @param  DoliDB             $db         Base
	 * @param  int                $fk_account Compte
	 * @return MmimailSignature[]
	 */
	public static function fetchForAccount(DoliDB $db, $fk_account)
	{
		$out = array();
		$sql = "SELECT * FROM ".MAIN_DB_PREFIX."mmimail_signature WHERE fk_account = ".(int) $fk_account;
		$sql .= " ORDER BY is_default DESC, position ASC, rowid ASC";
		$res = $db->query($sql);
		while ($res && ($obj = $db->fetch_object($res))) {
			$sig = new self($db);
			$sig->hydrate($obj);
			$out[] = $sig;
		}

		return $out;
	}

	/**
	 * La signature par défaut d'un compte, ou null.
	 *
	 * @param  DoliDB                $db         Base
	 * @param  int                   $fk_account Compte
	 * @return MmimailSignature|null
	 */
	public static function defaultFor(DoliDB $db, $fk_account)
	{
		// Triées « par défaut » en tête : la première EST la signature par défaut.
		$all = self::fetchForAccount($db, $fk_account);

		return empty($all) ? null : $all[0];
	}

	/**
	 * @param  int $id Identifiant
	 * @return int     1, 0, -1
	 */
	public function fetch($id)
	{
		$res = $this->db->query("SELECT * FROM ".MAIN_DB_PREFIX."mmimail_signature WHERE rowid = ".(int) $id);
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
	 * @param  User $user Auteur
	 * @return int        Identifiant, ou -1
	 */
	public function create(User $user)
	{
		if (!$this->check()) {
			return -1;
		}
		// La première signature d'un compte est sa signature par défaut. La
		// demande explicite est lue AVANT d'être écrasée par ce calcul.
		$wantDefault = !empty($this->is_default);
		$first = empty(self::fetchForAccount($this->db, $this->fk_account));
		$sql = "INSERT INTO ".MAIN_DB_PREFIX."mmimail_signature";
		$sql .= " (entity, fk_account, label, content, is_default, position, date_creation, fk_user_creat) VALUES (";
		$sql .= (int) $this->entity.", ".(int) $this->fk_account.", '".$this->db->escape($this->label)."',";
		$sql .= " '".$this->db->escape($this->content)."', ".($first ? 1 : 0).", ".(int) $this->position.",";
		$sql .= " '".$this->db->idate(dol_now())."', ".(int) $user->id.")";
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		$this->id = (int) $this->db->last_insert_id(MAIN_DB_PREFIX.'mmimail_signature');
		$this->is_default = $first ? 1 : 0;
		if (!$first && $wantDefault) {
			$this->makeDefault();
		}

		return $this->id;
	}

	/**
	 * @param  User $user Auteur
	 * @return int        1, ou -1
	 */
	public function update(User $user)
	{
		if (!$this->check()) {
			return -1;
		}
		$sql = "UPDATE ".MAIN_DB_PREFIX."mmimail_signature SET label = '".$this->db->escape($this->label)."',";
		$sql .= " content = '".$this->db->escape($this->content)."', fk_user_modif = ".(int) $user->id;
		$sql .= " WHERE rowid = ".(int) $this->id;
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			return -1;
		}

		return 1;
	}

	/**
	 * En fait la signature par défaut du compte, et retire ce rang aux autres.
	 *
	 * @return int 1, ou -1
	 */
	public function makeDefault()
	{
		$this->db->begin();
		$ok = $this->db->query("UPDATE ".MAIN_DB_PREFIX."mmimail_signature SET is_default = 0 WHERE fk_account = ".(int) $this->fk_account)
			&& $this->db->query("UPDATE ".MAIN_DB_PREFIX."mmimail_signature SET is_default = 1 WHERE rowid = ".(int) $this->id);
		if (!$ok) {
			$this->error = $this->db->lasterror();
			$this->db->rollback();
			return -1;
		}
		$this->db->commit();
		$this->is_default = 1;

		return 1;
	}

	/**
	 * Supprime la signature. Si c'était celle par défaut, la suivante le devient :
	 * un compte qui a des signatures en a toujours une par défaut.
	 *
	 * @return int 1, ou -1
	 */
	public function delete()
	{
		if (!$this->db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_signature WHERE rowid = ".(int) $this->id)) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		if ($this->is_default) {
			$rest = self::fetchForAccount($this->db, $this->fk_account);
			if (!empty($rest)) {
				return $rest[0]->makeDefault();
			}
		}

		return 1;
	}

	/**
	 * @return bool
	 */
	private function check()
	{
		if ((int) $this->fk_account <= 0) {
			$this->error = 'MMIMailSignatureErrAccount';
			return false;
		}
		if (trim((string) $this->label) === '') {
			$this->error = 'MMIMailSignatureErrLabel';
			return false;
		}
		if (trim((string) $this->content) === '') {
			$this->error = 'MMIMailSignatureErrContent';
			return false;
		}

		return true;
	}

	/**
	 * @param  object $obj Ligne
	 * @return void
	 */
	private function hydrate($obj)
	{
		$this->id = (int) $obj->rowid;
		$this->entity = (int) $obj->entity;
		$this->fk_account = (int) $obj->fk_account;
		$this->label = (string) $obj->label;
		$this->content = (string) $obj->content;
		$this->is_default = (int) $obj->is_default;
		$this->position = (int) $obj->position;
	}
}
