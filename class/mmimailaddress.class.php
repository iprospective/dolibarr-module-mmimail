<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/class/mmimailaddress.class.php
 * \ingroup mmimail
 * \brief   Adresses email : normalisation et enregistrement unique (RM3326).
 *
 * Le rattachement des adresses aux fiches Dolibarr et la moulinette rétroactive
 * appartiennent à RM3328 ; la collecte a seulement besoin de savoir enregistrer
 * une adresse une fois pour toutes.
 */

/**
 * Adresse email indexée.
 */
class MmimailAddress
{
	/** @var DoliDB */
	public $db;
	/** @var string */
	public $error = '';

	/**
	 * Parties locales considérées comme génériques : elles désignent un service,
	 * pas une personne. Les rattacher à un contact ferait n'importe quoi.
	 *
	 * @var string[]
	 */
	public static $generic_local_parts = array('contact', 'info', 'infos', 'commercial', 'commerce',
		'sav', 'support', 'service', 'accueil', 'administration', 'admin', 'compta', 'comptabilite',
		'facturation', 'devis', 'achats', 'achat', 'vente', 'ventes', 'direction', 'secretariat',
		'noreply', 'no-reply', 'nepasrepondre', 'ne-pas-repondre', 'mailer-daemon', 'postmaster',
		'webmaster', 'newsletter', 'marketing', 'rh', 'recrutement', 'hello', 'bonjour');

	/** @var int[] Cache adresse normalisée => rowid, pour une passe de collecte */
	private static $cache = array();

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
	 * Normalise une adresse : espaces retirés, minuscules, chevrons enlevés.
	 * La casse de la partie locale est théoriquement significative (RFC 5321),
	 * mais aucun serveur du parc ne la distingue : la traiter comme
	 * significative créerait des doublons de fiches pour rien.
	 *
	 * @param  string $email Adresse brute
	 * @return string        Adresse normalisée, ou chaîne vide si inexploitable
	 */
	public static function normalize($email)
	{
		$email = trim((string) $email, " \t\r\n<>\"'");
		if ($email === '' || strpos($email, '@') === false) {
			return '';
		}
		$email = dol_strtolower($email);
		// Une adresse mal formée (deux arobases, espace au milieu) est refusée
		// plutôt que stockée : elle polluerait la table et les rattachements.
		if (!preg_match('/^[^@\s]+@[^@\s]+\.[^@\s]+$/', $email)) {
			return '';
		}

		return $email;
	}

	/**
	 * Domaine d'une adresse normalisée.
	 *
	 * @param  string $email Adresse normalisée
	 * @return string        Domaine, ou chaîne vide
	 */
	public static function domainOf($email)
	{
		$pos = strrpos((string) $email, '@');

		return ($pos === false) ? '' : substr($email, $pos + 1);
	}

	/**
	 * L'adresse désigne-t-elle un service plutôt qu'une personne ?
	 *
	 * @param  string $email Adresse normalisée
	 * @return bool
	 */
	public static function isGeneric($email)
	{
		$pos = strpos((string) $email, '@');
		if ($pos === false) {
			return false;
		}
		$local = substr($email, 0, $pos);
		// On ignore le suffixe « +étiquette » et les séparateurs.
		$local = preg_replace('/\+.*$/', '', $local);
		$local = str_replace(array('.', '_', '-'), '', $local);
		$plain = str_replace(array('.', '_', '-'), '', self::$generic_local_parts);

		return in_array($local, $plain, true);
	}

	/**
	 * Retourne l'identifiant de l'adresse, en la créant au besoin.
	 *
	 * @param  string $email       Adresse brute
	 * @param  string $displayName Nom affiché associé (facultatif)
	 * @return int                 rowid > 0, ou 0 si l'adresse est inexploitable, -1 si erreur
	 */
	public function getOrCreate($email, $displayName = '')
	{
		$normalized = self::normalize($email);
		if ($normalized === '') {
			return 0;
		}
		if (isset(self::$cache[$normalized])) {
			return self::$cache[$normalized];
		}

		$sql = "SELECT rowid FROM ".MAIN_DB_PREFIX."mmimail_address";
		$sql .= " WHERE email = '".$this->db->escape($normalized)."'";
		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		if ($obj = $this->db->fetch_object($resql)) {
			self::$cache[$normalized] = (int) $obj->rowid;
			return (int) $obj->rowid;
		}

		$sql = "INSERT INTO ".MAIN_DB_PREFIX."mmimail_address (email, domain, display_name_last, is_generic, date_creation)";
		$sql .= " VALUES ('".$this->db->escape($normalized)."'";
		$sql .= ", '".$this->db->escape(self::domainOf($normalized))."'";
		$sql .= ", ".($displayName === '' ? 'NULL' : "'".$this->db->escape(dol_trunc($displayName, 191, 'right', 'UTF-8', 1))."'");
		$sql .= ", ".(self::isGeneric($normalized) ? 1 : 0);
		$sql .= ", '".$this->db->idate(dol_now())."')";

		if (!$this->db->query($sql)) {
			// Course entre deux passes : l'adresse vient peut-être d'être créée.
			$resql = $this->db->query("SELECT rowid FROM ".MAIN_DB_PREFIX."mmimail_address WHERE email = '".$this->db->escape($normalized)."'");
			if ($resql && ($obj = $this->db->fetch_object($resql))) {
				self::$cache[$normalized] = (int) $obj->rowid;
				return (int) $obj->rowid;
			}
			$this->error = $this->db->lasterror();
			return -1;
		}
		$id = (int) $this->db->last_insert_id(MAIN_DB_PREFIX.'mmimail_address');
		self::$cache[$normalized] = $id;

		return $id;
	}

	/**
	 * Vide le cache mémoire (tests, passes longues).
	 *
	 * @return void
	 */
	/**
	 * Les adresses qui sont les NÔTRES : celles d'un utilisateur Dolibarr.
	 *
	 * Sert à ne pas traiter un collègue comme un client. Sur ce parc, huit
	 * adresses internes figuraient aussi sur des fiches tiers et contacts —
	 * `david@exemple-interne.fr` sur quatre contacts et un tiers, dont un au nom de
	 * quelqu'un d'autre. Les laisser rattacher produisait, pour un simple email
	 * interne, sept liens désignant la même personne (RM3406).
	 *
	 * Le critère est la liaison à un `user`, pas le domaine : un domaine ne dit
	 * rien de fiable (un client peut écrire depuis un domaine qu'on partage, un
	 * salarié depuis une adresse personnelle), alors que la liaison à un
	 * utilisateur est une affirmation explicite de la base.
	 *
	 * @param  DoliDB $db    Base
	 * @param  bool   $force Recharger
	 * @return array         Identifiants d'adresses, en clés
	 */
	public static function internalIds(DoliDB $db, $force = false)
	{
		if (!$force && self::$internalCache !== null) {
			return self::$internalCache;
		}
		$out = array();
		$sql = "SELECT DISTINCT fk_address FROM ".MAIN_DB_PREFIX."mmimail_address_link";
		$sql .= " WHERE element_type = 'user'";
		$resql = $db->query($sql);
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$out[(int) $obj->fk_address] = true;
		}
		// Toute adresse d'un domaine de l'entreprise est des nôtres (RM4272),
		// rattachée ou non à un utilisateur : un collègue sans fiche n'est pas un client.
		dol_include_once('/mmimail/class/mmimaildomain.class.php');
		foreach (MmimailDomain::ownDomains() as $d) {
			$e = $db->escape($db->escapeforlike($d));
			$res = $db->query("SELECT rowid FROM ".MAIN_DB_PREFIX."mmimail_address WHERE email LIKE '%@".$e."' OR email LIKE '%.".$e."'");
			while ($res && ($o = $db->fetch_object($res))) {
				$out[(int) $o->rowid] = true;
			}
		}
		self::$internalCache = $out;

		return $out;
	}

	/**
	 * Cette adresse est-elle l'une des nôtres ?
	 *
	 * @param  DoliDB $db         Base
	 * @param  int    $fk_address Adresse
	 * @return bool
	 */
	public static function isInternal(DoliDB $db, $fk_address)
	{
		if ((int) $fk_address <= 0) {
			return false;
		}
		$ids = self::internalIds($db);

		return isset($ids[(int) $fk_address]);
	}

	/** @var array|null Mémoire des adresses internes, pour la durée de la requête */
	private static $internalCache = null;

	public static function resetCache()
	{
		self::$cache = array();
		self::$internalCache = null;
	}
}
