<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file    htdocs/custom/mmimail/class/mmimailaccount.class.php
 * \ingroup mmimail
 * \brief   Compte de messagerie collecté : identifiants IMAP/SMTP chiffrés,
 *          dossiers spéciaux, interrupteur de synchronisation (RM3325).
 */
require_once DOL_DOCUMENT_ROOT.'/core/class/commonobject.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/security.lib.php';

/**
 * Compte de messagerie.
 *
 * Trois états de synchronisation, et un seul chemin pour en changer :
 *  - 'active'    : la collecte traite ce compte ;
 *  - 'disabled'  : choix volontaire de l'administrateur ;
 *  - 'suspended' : incident (authentification, connexion) — motif conservé.
 * Un échec d'authentification suspend le compte au lieu de réessayer en boucle :
 * la plupart des serveurs bloquent le compte au bout de quelques tentatives.
 */
class MmimailAccount extends CommonObject
{
	/** @var string Identifiant du module */
	public $module = 'mmimail';
	/** @var string Element type */
	public $element = 'mmimailaccount';
	/** @var string Table (sans préfixe) */
	public $table_element = 'mmimail_account';
	/** @var string Picto */
	public $picto = 'email';

	const STATE_ACTIVE = 'active';
	const STATE_DISABLED = 'disabled';
	const STATE_SUSPENDED = 'suspended';

	/** @var int */
	public $id;
	/** @var int */
	public $entity;
	/** @var string */
	public $label;
	/** @var string */
	public $email;
	/** @var string */
	public $imap_host;
	/** @var int */
	public $imap_port = 993;
	/** @var string */
	public $imap_encryption = 'ssl';
	/** @var string */
	public $imap_login;
	/** @var string Mot de passe EN CLAIR en mémoire, chiffré en base */
	public $imap_password;
	/** @var string */
	public $smtp_host;
	/** @var int */
	public $smtp_port = 465;
	/** @var string */
	public $smtp_encryption = 'ssl';
	/** @var string */
	public $smtp_login;
	/** @var string */
	public $smtp_password;
	/** @var string */
	public $from_name;
	/** @var int */
	public $fk_user_owner;
	/** @var string Liste de dossiers exclus, séparés par des virgules */
	public $folders_excluded;
	/** @var string */
	public $folder_sent;
	/** @var string */
	public $folder_drafts;
	/** @var string */
	public $folder_trash;
	/** @var string */
	public $folder_junk;
	/** @var string */
	public $hierarchy_delimiter;
	/** @var string */
	public $sync_state = self::STATE_DISABLED;

	/**
	 * @var int Le module s'autorise-t-il à ÉCRIRE sur cette boîte ? 0 = non
	 */
	public $allow_write = 0;

	/**
	 * @var string Ce qu'on indexe : 'linked' (rattachés seulement) ou 'all'
	 */
	public $collect_scope = 'linked';

	/**
	 * @var string Dossiers formant la liste blanche, séparés par des virgules
	 */
	public $folders_included = '';

	/**
	 * @var string Dossiers spéciaux collectés : sent, trash, drafts, junk
	 */
	public $collect_specials = 'sent';

	/**
	 * @var string Dossier parent sous lequel sont rangés les clients
	 */
	public $folder_customers = '';

	/**
	 * @var string Dossier parent sous lequel sont rangés les fournisseurs
	 */
	public $folder_suppliers = '';
	/** @var string */
	public $sync_disabled_reason;
	/** @var int|string */
	public $date_last_sync;
	/** @var int */
	public $error_count = 0;
	/** @var string */
	public $last_error;
	/** @var string */
	public $note_private;
	/** @var int|string */
	public $date_creation;
	/** @var int */
	public $fk_user_creat;
	/** @var int */
	public $fk_user_modif;

	/** @var string[] Colonnes portant un secret : chiffrées à l'écriture */
	public static $secret_fields = array('imap_password', 'smtp_password');

	/**
	 * Constructeur
	 *
	 * @param DoliDB $db Database handler
	 */
	public function __construct(DoliDB $db)
	{
		$this->db = $db;
	}

	/**
	 * Champs stockés (hors secrets et hors colonnes techniques).
	 *
	 * @return string[]
	 */
	private static function plainFields()
	{
		return array('label', 'email', 'imap_host', 'imap_port', 'imap_encryption', 'imap_login',
			'smtp_host', 'smtp_port', 'smtp_encryption', 'smtp_login', 'from_name', 'fk_user_owner',
			'folders_excluded', 'folder_sent', 'folder_drafts', 'folder_trash', 'folder_junk',
			'hierarchy_delimiter', 'sync_state', 'sync_disabled_reason', 'note_private',
			'allow_write', 'collect_scope', 'folders_included', 'collect_specials',
			'folder_customers', 'folder_suppliers');
	}

	/**
	 * Contrôle de cohérence avant écriture.
	 *
	 * @return int 1 si OK, -1 sinon (message dans $this->error)
	 */
	public function validate()
	{
		if (empty(trim((string) $this->label))) {
			$this->error = 'MmimailAccountLabelRequired';
			return -1;
		}
		if (!isValidEmail((string) $this->email)) {
			$this->error = 'MmimailAccountEmailInvalid';
			return -1;
		}
		if (empty(trim((string) $this->imap_host)) || empty(trim((string) $this->imap_login))) {
			$this->error = 'MmimailAccountImapRequired';
			return -1;
		}
		if (!in_array($this->sync_state, array(self::STATE_ACTIVE, self::STATE_DISABLED, self::STATE_SUSPENDED), true)) {
			$this->error = 'MmimailAccountStateInvalid';
			return -1;
		}
		return 1;
	}

	/**
	 * Chiffre un secret pour stockage. Chaîne vide ⇒ chaîne vide (ne jamais
	 * chiffrer du vide : on ne saurait pas distinguer « pas de mot de passe »
	 * d'un mot de passe illisible).
	 *
	 * @param  string $clear Secret en clair
	 * @return string        Secret chiffré
	 */
	public static function encryptSecret($clear)
	{
		$clear = (string) $clear;
		if ($clear === '') {
			return '';
		}
		return dolEncrypt($clear);
	}

	/**
	 * Déchiffre un secret lu en base.
	 *
	 * @param  string $stored Secret chiffré
	 * @return string         Secret en clair
	 */
	public static function decryptSecret($stored)
	{
		$stored = (string) $stored;
		if ($stored === '') {
			return '';
		}
		return dolDecrypt($stored);
	}

	/**
	 * Crée le compte.
	 *
	 * @param  User $user      Utilisateur courant
	 * @param  bool $notrigger Ne pas déclencher les triggers
	 * @return int             Id > 0 si OK, < 0 sinon
	 */
	public function create(User $user, $notrigger = false)
	{
		global $conf;

		if ($this->validate() < 0) {
			return -1;
		}

		$now = dol_now();
		$this->db->begin();

		$cols = array('entity', 'date_creation', 'fk_user_creat');
		$vals = array((int) ($conf->entity ?: 1), "'".$this->db->idate($now)."'", (int) $user->id);
		foreach (self::plainFields() as $f) {
			$cols[] = $f;
			$vals[] = ($this->$f === null || $this->$f === '') ? 'NULL' : "'".$this->db->escape($this->$f)."'";
		}
		foreach (self::$secret_fields as $f) {
			$cols[] = $f;
			$vals[] = "'".$this->db->escape(self::encryptSecret($this->$f))."'";
		}

		$sql = "INSERT INTO ".MAIN_DB_PREFIX.$this->table_element." (".implode(', ', $cols).")";
		$sql .= " VALUES (".implode(', ', $vals).")";

		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			$this->db->rollback();
			return -1;
		}
		$this->id = $this->db->last_insert_id(MAIN_DB_PREFIX.$this->table_element);
		$this->date_creation = $now;
		$this->db->commit();

		return $this->id;
	}

	/**
	 * Charge un compte.
	 *
	 * @param  int $id Identifiant
	 * @return int     1 si trouvé, 0 si absent, -1 si erreur
	 */
	public function fetch($id)
	{
		$sql = "SELECT * FROM ".MAIN_DB_PREFIX.$this->table_element." WHERE rowid = ".(int) $id;
		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		$obj = $this->db->fetch_object($resql);
		if (!$obj) {
			return 0;
		}
		$this->id = (int) $obj->rowid;
		$this->entity = (int) $obj->entity;
		foreach (self::plainFields() as $f) {
			$this->$f = $obj->$f;
		}
		foreach (self::$secret_fields as $f) {
			$this->$f = self::decryptSecret($obj->$f);
		}
		$this->date_last_sync = $this->db->jdate($obj->date_last_sync);
		$this->date_creation = $this->db->jdate($obj->date_creation);
		$this->error_count = (int) $obj->error_count;
		$this->last_error = $obj->last_error;
		$this->fk_user_creat = (int) $obj->fk_user_creat;
		$this->fk_user_modif = (int) $obj->fk_user_modif;

		return 1;
	}

	/**
	 * Met à jour le compte. Un secret laissé vide n'écrase PAS celui en base :
	 * le formulaire n'affiche jamais le mot de passe existant.
	 *
	 * @param  User $user      Utilisateur courant
	 * @param  bool $notrigger Ne pas déclencher les triggers
	 * @return int             1 si OK, < 0 sinon
	 */
	public function update(User $user, $notrigger = false)
	{
		if ($this->validate() < 0) {
			return -1;
		}

		$set = array();
		foreach (self::plainFields() as $f) {
			$set[] = $f." = ".(($this->$f === null || $this->$f === '') ? 'NULL' : "'".$this->db->escape($this->$f)."'");
		}
		foreach (self::$secret_fields as $f) {
			if ((string) $this->$f !== '') {
				$set[] = $f." = '".$this->db->escape(self::encryptSecret($this->$f))."'";
			}
		}
		$set[] = "fk_user_modif = ".(int) $user->id;

		$sql = "UPDATE ".MAIN_DB_PREFIX.$this->table_element." SET ".implode(', ', $set);
		$sql .= " WHERE rowid = ".(int) $this->id;

		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			return -1;
		}

		return 1;
	}

	/**
	 * Supprime le compte. Les messages déjà indexés sont conservés : ils peuvent
	 * être présents dans d'autres boîtes, et leur texte reste utile.
	 *
	 * @param  User $user      Utilisateur courant
	 * @param  bool $notrigger Ne pas déclencher les triggers
	 * @return int             1 si OK, < 0 sinon
	 */
	public function delete(User $user, $notrigger = false)
	{
		$this->db->begin();
		foreach (array('mmimail_acl', 'mmimail_folderstate') as $table) {
			$sql = "DELETE FROM ".MAIN_DB_PREFIX.$table." WHERE fk_account = ".(int) $this->id;
			if (!$this->db->query($sql)) {
				$this->error = $this->db->lasterror();
				$this->db->rollback();
				return -1;
			}
		}
		$sql = "DELETE FROM ".MAIN_DB_PREFIX.$this->table_element." WHERE rowid = ".(int) $this->id;
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			$this->db->rollback();
			return -1;
		}
		$this->db->commit();

		return 1;
	}

	/**
	 * Liste les comptes.
	 *
	 * @param  string $state Filtre sur l'état de synchronisation ('' = tous)
	 * @return MmimailAccount[]|int  Tableau d'objets, ou -1 si erreur
	 */
	public function fetchAll($state = '')
	{
		global $conf;

		$sql = "SELECT rowid FROM ".MAIN_DB_PREFIX.$this->table_element;
		$sql .= " WHERE entity IN (".getEntity('mmimailaccount').")";
		if ($state !== '') {
			$sql .= " AND sync_state = '".$this->db->escape($state)."'";
		}
		$sql .= " ORDER BY label ASC";

		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		$res = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$account = new MmimailAccount($this->db);
			if ($account->fetch((int) $obj->rowid) > 0) {
				$res[$account->id] = $account;
			}
		}

		return $res;
	}

	/**
	 * Change l'état de synchronisation. Seul chemin autorisé pour y toucher :
	 * l'état et son motif doivent rester cohérents.
	 *
	 * @param  string $state  active | disabled | suspended
	 * @param  string $reason Motif (obligatoire pour 'suspended')
	 * @param  User   $user   Utilisateur à l'origine du changement
	 * @return int            1 si OK, -1 sinon
	 */
	public function setSyncState($state, $reason = '', User $user = null)
	{
		if (!in_array($state, array(self::STATE_ACTIVE, self::STATE_DISABLED, self::STATE_SUSPENDED), true)) {
			$this->error = 'MmimailAccountStateInvalid';
			return -1;
		}
		if ($state === self::STATE_SUSPENDED && trim((string) $reason) === '') {
			$this->error = 'MmimailAccountSuspendReasonRequired';
			return -1;
		}

		$sql = "UPDATE ".MAIN_DB_PREFIX.$this->table_element;
		$sql .= " SET sync_state = '".$this->db->escape($state)."'";
		$sql .= ", sync_disabled_reason = ".($reason === '' ? 'NULL' : "'".$this->db->escape($reason)."'");
		if ($state === self::STATE_ACTIVE) {
			$sql .= ", error_count = 0, last_error = NULL";
		}
		if ($user !== null) {
			$sql .= ", fk_user_modif = ".(int) $user->id;
		}
		$sql .= " WHERE rowid = ".(int) $this->id;

		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		$this->sync_state = $state;
		$this->sync_disabled_reason = ($reason === '' ? null : $reason);

		return 1;
	}

	/**
	 * Dossiers à ne jamais collecter, pour ce compte.
	 * Les valeurs sont comparées sans accent ni casse par le moteur de collecte.
	 *
	 * @return string[]
	 */
	public function getExcludedFolders()
	{
		$raw = (string) $this->folders_excluded;
		if (trim($raw) === '') {
			$raw = getDolGlobalString('MMIMAIL_EXCLUDED_FOLDERS_DEFAULT', 'personnel,privé,prive,personal,private');
		}
		$res = array();
		foreach (explode(',', $raw) as $one) {
			$one = trim($one);
			if ($one !== '') {
				$res[] = $one;
			}
		}

		return $res;
	}

	/**
	 * Un dossier IMAP est-il exclu de la collecte ?
	 * La comparaison porte sur CHAQUE niveau du chemin : « INBOX/Privé/2025 »
	 * est exclu dès lors que « privé » l'est.
	 *
	 * @param  string $folder    Nom complet du dossier
	 * @param  string $delimiter Séparateur de hiérarchie du serveur
	 * @return bool
	 */
	public function isFolderExcluded($folder, $delimiter = '')
	{
		$delimiter = ($delimiter !== '' ? $delimiter : ($this->hierarchy_delimiter ?: '/'));
		$excluded = array_map(array(__CLASS__, 'normalizeFolderName'), $this->getExcludedFolders());
		foreach (explode($delimiter, (string) $folder) as $part) {
			if (in_array(self::normalizeFolderName($part), $excluded, true)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Le module peut-il écrire sur cette boîte ?
	 *
	 * Tout ce qui MODIFIE la boîte — poser un drapeau, déplacer un message,
	 * déposer un envoi — doit passer par ici d'abord. La valeur par défaut est
	 * NON : un compte fraîchement configuré est en lecture seule, et on l'ouvre
	 * quand on a vu le module à l'œuvre.
	 *
	 * Ce n'est pas une précaution de principe. Brancher un module neuf sur sa
	 * propre messagerie et découvrir que des messages ont bougé est exactement
	 * ce qu'il faut rendre impossible.
	 *
	 * @return bool Vrai si l'écriture est autorisée sur cette boîte
	 */
	public function allowsWrite()
	{
		return !empty($this->allow_write);
	}

	/**
	 * Les dossiers spéciaux que ce compte collecte.
	 *
	 * @return array Noms courts : sent, trash, drafts, junk
	 */
	public function collectedSpecials()
	{
		$out = array();
		foreach (explode(',', (string) $this->collect_specials) as $s) {
			$s = strtolower(trim($s));
			if ($s !== '') {
				$out[] = $s;
			}
		}

		return $out;
	}

	/**
	 * Normalise un nom de dossier pour comparaison : minuscules, sans accent,
	 * sans espaces de bord. « Privé », « prive » et « PRIVE » sont le même dossier.
	 *
	 * @param  string $name Nom brut
	 * @return string       Nom normalisé
	 */
	public static function normalizeFolderName($name)
	{
		$name = trim((string) $name);
		if (function_exists('dol_string_unaccent')) {
			$name = dol_string_unaccent($name);
		}

		return dol_strtolower($name);
	}
}
