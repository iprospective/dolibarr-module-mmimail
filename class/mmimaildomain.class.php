<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/class/mmimaildomain.class.php
 * \ingroup mmimail
 * \brief   Domaines déclarés par tiers (RM4098).
 *
 * Une entreprise peut avoir plusieurs domaines : `example.com` et
 * `example.net` sont la même société. Le rattachement automatique ne savait
 * deviner qu'un seul domaine — celui de l'adresse portée par la fiche — et
 * seulement quand aucun autre tiers ne la partageait.
 *
 * Déclarer les domaines sert à deux choses, et c'est volontaire qu'elles soient
 * séparées par un drapeau : **rattacher** les emails à la bonne fiche, et
 * **décider de l'indexation** quand le compte est en mode « liés seulement ».
 * On veut parfois rattacher sans ouvrir les vannes de l'indexation.
 */

/**
 * Un domaine appartenant à un tiers.
 */
class MmimailDomain
{
	/**
	 * @var DoliDB Base
	 */
	public $db;

	/**
	 * @var string Dernière erreur
	 */
	public $error = '';

	/**
	 * @var array Cache des domaines, par entité
	 */
	private static $cache = array();

	/**
	 * Constructeur.
	 *
	 * @param DoliDB $db Base
	 */
	public function __construct(DoliDB $db)
	{
		$this->db = $db;
	}

	/**
	 * Vide le cache. À appeler après toute écriture, et dans les tests.
	 *
	 * @return void
	 */
	public static function resetCache()
	{
		self::$cache = array();
	}

	/**
	 * Normalise un domaine pour comparaison et stockage.
	 *
	 * Accepte ce qu'un humain tape vraiment : une adresse complète, un domaine
	 * avec « @ » devant, une URL, des majuscules, un « www. » de trop. Tout cela
	 * désigne le même domaine, et refuser la saisie plutôt que la comprendre
	 * n'apporte rien.
	 *
	 * Fonction pure.
	 *
	 * @param  string $raw Saisie brute
	 * @return string      Domaine normalisé, ou '' si rien d'exploitable
	 */
	public static function normalize($raw)
	{
		$v = strtolower(trim((string) $raw));
		if ($v === '') {
			return '';
		}
		// Une URL : on ne garde que l'hôte.
		if (strpos($v, '://') !== false) {
			$hote = parse_url($v, PHP_URL_HOST);
			$v = ($hote !== false && $hote !== null) ? $hote : $v;
		}
		// Une adresse email, ou un domaine précédé de « @ ».
		if (strpos($v, '@') !== false) {
			$v = substr($v, strrpos($v, '@') + 1);
		}
		// Un chemin résiduel, et les bords parasites.
		$v = explode('/', $v)[0];
		$v = trim($v, " \t.\u{00A0}");
		if (strpos($v, 'www.') === 0) {
			$v = substr($v, 4);
		}
		// Un domaine contient au moins un point et pas d'espace. On ne valide
		// pas plus finement : les TLD changent, et une liste serait périmée.
		if ($v === '' || strpos($v, ' ') !== false || strpos($v, '.') === false) {
			return '';
		}

		return $v;
	}

	/**
	 * Le domaine d'une adresse email.
	 *
	 * @param  string $email Adresse
	 * @return string        Domaine normalisé, ou ''
	 */
	public static function domainOf($email)
	{
		$email = trim((string) $email);
		if ($email === '' || strpos($email, '@') === false) {
			return '';
		}

		return self::normalize(substr($email, strrpos($email, '@') + 1));
	}

	/**
	 * Tous les domaines déclarés, indexés par domaine.
	 *
	 * @param  int  $entity Entité
	 * @param  bool $force  Ignorer le cache
	 * @return array        domaine => ['fk_soc' =>, 'with_subdomains' =>, 'collect' =>]
	 */
	public function all($entity = 0, $force = false)
	{
		$entity = (int) ($entity > 0 ? $entity : (isset($GLOBALS['conf']->entity) ? $GLOBALS['conf']->entity : 1));
		if (!$force && isset(self::$cache[$entity])) {
			return self::$cache[$entity];
		}

		$out = array();
		$sql = "SELECT domain, fk_soc, with_subdomains, collect";
		$sql .= " FROM ".MAIN_DB_PREFIX."mmimail_domain";
		$sql .= " WHERE entity = ".$entity;
		$resql = $this->db->query($sql);
		while ($resql && ($o = $this->db->fetch_object($resql))) {
			$out[(string) $o->domain] = array(
				'fk_soc' => (int) $o->fk_soc,
				'with_subdomains' => !empty($o->with_subdomains),
				'collect' => !empty($o->collect),
			);
		}
		self::$cache[$entity] = $out;

		return $out;
	}

	/**
	 * Les domaines de l'entreprise qui utilise l'ERP (RM4272), réglage
	 * MMIMAIL_OWN_DOMAINS : jamais déclarés pour un tiers, et toute adresse de ces
	 * domaines — sous-domaines compris — est « nous ».
	 *
	 * @return string[] Domaines normalisés
	 */
	public static function ownDomains()
	{
		$out = array();
		foreach (preg_split('/[\s,;]+/', getDolGlobalString('MMIMAIL_OWN_DOMAINS', ''), -1, PREG_SPLIT_NO_EMPTY) as $raw) {
			$d = self::normalize($raw);
			if ($d !== '') {
				$out[$d] = true;
			}
		}

		return array_keys($out);
	}

	/**
	 * Ce domaine, ou le domaine de cette adresse, est-il à l'entreprise ?
	 * « mail.exemple.fr » l'est si « exemple.fr » est déclaré.
	 *
	 * @param  string   $domainOrEmail Domaine ou adresse
	 * @param  string[] $own           Domaines de l'entreprise (défaut : le réglage)
	 * @return bool
	 */
	public static function isOwn($domainOrEmail, $own = null)
	{
		$v = (string) $domainOrEmail;
		$d = strpos($v, '@') !== false ? self::domainOf($v) : self::normalize($v);
		if ($d === '') {
			return false;
		}
		foreach (($own === null ? self::ownDomains() : (array) $own) as $o) {
			if ($d === $o || substr($d, -strlen('.'.$o)) === '.'.$o) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Domaines à PROPOSER comme domaines de l'entreprise : ceux des boîtes
	 * collectées et des utilisateurs, hors messageries publiques et hors ceux déjà
	 * déclarés. Une proposition, jamais posée seule.
	 *
	 * @return array domaine => nombre d'adresses
	 */
	public function suggestOwnDomains()
	{
		dol_include_once('/mmimail/class/mmimailmatcher.class.php');
		$own = self::ownDomains();
		$out = array();
		foreach (array("SELECT email AS e FROM ".MAIN_DB_PREFIX."mmimail_account", "SELECT imap_login AS e FROM ".MAIN_DB_PREFIX."mmimail_account",
			"SELECT email AS e FROM ".MAIN_DB_PREFIX."user WHERE statut = 1 AND email IS NOT NULL AND email <> ''") as $sql) {
			$res = $this->db->query($sql);
			while ($res && ($o = $this->db->fetch_object($res))) {
				$d = self::domainOf((string) $o->e);
				if ($d === '' || MmimailMatcher::isPublicDomain($d) || self::isOwn($d, $own)) {
					continue;
				}
				$out[$d] = (isset($out[$d]) ? $out[$d] : 0) + 1;
			}
		}
		arsort($out);

		return $out;
	}

	/**
	 * À quel tiers appartient cette adresse, d'après les domaines déclarés ?
	 *
	 * La correspondance exacte l'emporte toujours sur un sous-domaine : si
	 * `mail.exemple.fr` est déclaré pour un tiers et `exemple.fr` pour un autre,
	 * une adresse `x@mail.exemple.fr` va au premier. C'est la règle la plus
	 * spécifique qui gagne, comme partout ailleurs.
	 *
	 * @param  string $email       Adresse
	 * @param  array  $declares    Domaines déclarés (sortie de all())
	 * @param  bool   $pourCollecte N'accepter que les domaines marqués « collect »
	 * @return int                 Identifiant du tiers, ou 0
	 */
	public static function resolve($email, $declares, $pourCollecte = false)
	{
		$domaine = self::domainOf($email);
		if ($domaine === '' || empty($declares)) {
			return 0;
		}
		// Un domaine de l'entreprise ne désigne jamais un tiers (RM4272), même
		// déclaré avant que le réglage existe.
		if (self::isOwn($domaine)) {
			return 0;
		}

		$retenu = function ($def) use ($pourCollecte) {
			return !$pourCollecte || !empty($def['collect']);
		};

		// 1. Correspondance exacte.
		if (isset($declares[$domaine]) && $retenu($declares[$domaine])) {
			return (int) $declares[$domaine]['fk_soc'];
		}

		// 2. Sous-domaine, du plus spécifique au plus général : pour
		// « a.b.exemple.fr » on essaie « b.exemple.fr » puis « exemple.fr ».
		$parts = explode('.', $domaine);
		while (count($parts) > 2) {
			array_shift($parts);
			$candidat = implode('.', $parts);
			if (isset($declares[$candidat]) && !empty($declares[$candidat]['with_subdomains'])
				&& $retenu($declares[$candidat])) {
				return (int) $declares[$candidat]['fk_soc'];
			}
		}
		// Le domaine de base lui-même, quand on est parti d'un sous-domaine.
		if (count($parts) === 2) {
			$base = implode('.', $parts);
			if ($base !== $domaine && isset($declares[$base])
				&& !empty($declares[$base]['with_subdomains']) && $retenu($declares[$base])) {
				return (int) $declares[$base]['fk_soc'];
			}
		}

		return 0;
	}

	/**
	 * Déclare un domaine pour un tiers.
	 *
	 * @param  User   $user           Utilisateur
	 * @param  string $raw            Domaine (ou email, ou URL)
	 * @param  int    $fk_soc         Tiers
	 * @param  bool   $withSubdomains Inclure les sous-domaines
	 * @param  bool   $collect        Autoriser l'indexation de ce domaine
	 * @return int                    Identifiant créé, ou -1
	 */
	public function add(User $user, $raw, $fk_soc, $withSubdomains = true, $collect = true)
	{
		$domaine = self::normalize($raw);
		if ($domaine === '') {
			$this->error = 'Domaine non exploitable : '.$raw;

			return -1;
		}
		if ((int) $fk_soc <= 0) {
			$this->error = 'Tiers manquant';

			return -1;
		}

		// Un domaine de l'entreprise n'appartient à aucun tiers (RM4272).
		if (self::isOwn($domaine)) {
			$this->error = 'Ce domaine est celui de l\'entreprise ('.$domaine.') :'
				.' il ne peut pas être déclaré pour un tiers (Configuration du module, « Domaines de l\'entreprise »).';

			return -1;
		}

		// Un domaine public ne doit pas être déclaré : le rattacher à un tiers
		// ferait entrer tout gmail.com dans sa fiche.
		dol_include_once('/mmimail/class/mmimailmatcher.class.php');
		$matcher = new MmimailMatcher($this->db);
		if ($matcher->isPublicDomain($domaine)) {
			$this->error = 'Ce domaine est une messagerie publique ('.$domaine.') :'
				.' le rattacher à un tiers lui attribuerait tous les messages de ce fournisseur.';

			return -1;
		}

		$entity = (int) (isset($GLOBALS['conf']->entity) ? $GLOBALS['conf']->entity : 1);
		$sql = "INSERT INTO ".MAIN_DB_PREFIX."mmimail_domain";
		$sql .= " (entity, domain, fk_soc, with_subdomains, collect, date_creation, fk_user_creat)";
		$sql .= " VALUES (".$entity.", '".$this->db->escape($domaine)."', ".((int) $fk_soc);
		$sql .= ", ".($withSubdomains ? 1 : 0).", ".($collect ? 1 : 0);
		$sql .= ", '".$this->db->idate(dol_now())."', ".((int) $user->id).")";
		if (!$this->db->query($sql)) {
			// Le plus probable : le domaine est déjà déclaré pour un autre tiers.
			$this->error = $this->db->lasterror();

			return -1;
		}
		self::resetCache();

		return (int) $this->db->last_insert_id(MAIN_DB_PREFIX.'mmimail_domain');
	}

	/**
	 * Retire un domaine déclaré.
	 *
	 * @param  int $rowid Identifiant
	 * @return int        1 si fait, -1 sinon
	 */
	public function remove($rowid)
	{
		$sql = "DELETE FROM ".MAIN_DB_PREFIX."mmimail_domain WHERE rowid = ".((int) $rowid);
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();

			return -1;
		}
		self::resetCache();

		return 1;
	}

	/**
	 * Les domaines déclarés d'un tiers.
	 *
	 * @param  int $fk_soc Tiers
	 * @return array       Lignes
	 */
	public function forThirdparty($fk_soc)
	{
		$out = array();
		$sql = "SELECT rowid, domain, with_subdomains, collect, note_private";
		$sql .= " FROM ".MAIN_DB_PREFIX."mmimail_domain";
		$sql .= " WHERE fk_soc = ".((int) $fk_soc);
		$sql .= " ORDER BY domain";
		$resql = $this->db->query($sql);
		while ($resql && ($o = $this->db->fetch_object($resql))) {
			$out[] = $o;
		}

		return $out;
	}
}
