<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/class/mmimailmatcher.class.php
 * \ingroup mmimail
 * \brief   Rattachement des emails aux fiches Dolibarr (RM3328).
 *
 * Deux étages, volontairement séparés :
 *
 *  1. `mmimail_address_link` relie une ADRESSE à des fiches (tiers, contact,
 *     utilisateur). Il se maintient depuis les fiches elles-mêmes : c'est la
 *     seule source de vérité, et la multiplicité y est admise dans les deux
 *     sens — une adresse partagée désigne plusieurs fiches, un contact porte
 *     plusieurs adresses.
 *
 *  2. `mmimail_message_link` relie un MESSAGE à ces fiches. C'est une table
 *     calculée : à un million de messages, refaire la jointure à chaque
 *     affichage serait impraticable.
 *
 * C'est ce découpage qui permet le rattachement RÉTROACTIF : quand un contact
 * est créé six mois après la collecte, on recalcule le second étage sans jamais
 * retourner sur le serveur IMAP.
 */

require_once dirname(__FILE__).'/mmimailaddress.class.php';
require_once dirname(__FILE__).'/mmimailtrackid.class.php';

/**
 * Moulinette de rattachement.
 */
class MmimailMatcher
{
	/** @var DoliDB */
	public $db;
	/** @var string */
	public $error = '';
	/** @var array Compteurs du dernier passage */
	public $stats = array('addresses' => 0, 'address_links' => 0, 'message_links' => 0);

	/**
	 * Domaines de messagerie grand public : deux personnes qui y ont une
	 * adresse n'ont rien à voir l'une avec l'autre. Rattacher par domaine y
	 * relierait la moitié du fichier client au même tiers.
	 *
	 * @var string[]
	 */
	public static $public_domains = array('gmail.com', 'googlemail.com', 'hotmail.com', 'hotmail.fr',
		'outlook.com', 'outlook.fr', 'live.fr', 'live.com', 'msn.com', 'yahoo.com', 'yahoo.fr',
		'orange.fr', 'wanadoo.fr', 'free.fr', 'sfr.fr', 'neuf.fr', 'laposte.net', 'bbox.fr',
		'numericable.fr', 'aol.com', 'icloud.com', 'me.com', 'mac.com', 'protonmail.com', 'proton.me',
		'gmx.fr', 'gmx.com', 'club-internet.fr', 'voila.fr', 'aliceadsl.fr', 'dbmail.com',
		// Complétés (RM4272) : variantes étrangères et fournisseurs d'accès historiques.
		'gmail.fr', 'hotmail.co.uk', 'hotmail.be', 'hotmail.it', 'hotmail.es', 'hotmail.de', 'outlook.be',
		'outlook.de', 'outlook.es', 'outlook.it', 'live.be', 'live.co.uk', 'windowslive.com', 'yahoo.co.uk',
		'yahoo.de', 'yahoo.es', 'yahoo.it', 'ymail.com', 'rocketmail.com', 'aol.fr', 'gmx.de', 'gmx.net',
		'web.de', 'mail.com', 'yandex.com', 'yandex.ru', 'zoho.com', 'tutanota.com', 'tuta.io', 'pm.me',
		'skynet.be', 'bluewin.ch', 'orange.be', 'tiscali.fr', 'libertysurf.fr', 'noos.fr', 'cegetel.net',
		'tele2.fr', '9online.fr', 'nordnet.fr', 'mailo.com', 'netcourrier.com');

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
	 * Le domaine est-il un service grand public ?
	 *
	 * @param  string $domain Domaine
	 * @return bool
	 */
	public static function isPublicDomain($domain)
	{
		$domain = dol_strtolower(trim((string) $domain));
		$extra = getDolGlobalString('MMIMAIL_PUBLIC_DOMAINS', '');
		// Le dictionnaire « Messageries grand public » fait foi (RM4272) ; la liste
		// intégrée n'est plus qu'un repli, tant que la table n'existe pas.
		$dico = self::publicDomainsFromDictionary();
		$list = ($dico === null) ? self::$public_domains : $dico;
		foreach (explode(',', $extra) as $one) {
			$one = dol_strtolower(trim($one));
			if ($one !== '') {
				$list[] = $one;
			}
		}

		return in_array($domain, $list, true);
	}

	/** Cache du dictionnaire, pour la durée de la requête. */
	private static $dictionaryCache = false;

	/**
	 * Les domaines ACTIFS du dictionnaire des messageries grand public (RM4272).
	 *
	 * @param  bool $reset Relire
	 * @return string[]|null Domaines, ou null si le dictionnaire n'existe pas encore
	 */
	public static function publicDomainsFromDictionary($reset = false)
	{
		global $db;
		if (!$reset && self::$dictionaryCache !== false) {
			return self::$dictionaryCache;
		}
		self::$dictionaryCache = null;
		if (!is_object($db)) {
			return null;
		}
		$res = $db->query("SELECT LOWER(code) AS d FROM ".MAIN_DB_PREFIX."c_mmimail_public_domain WHERE active = 1");
		if (!$res) {
			return null;
		}
		$out = array();
		while ($o = $db->fetch_object($res)) {
			$d = trim((string) $o->d);
			if ($d !== '') {
				$out[] = $d;
			}
		}

		return self::$dictionaryCache = $out;
	}

	// ------------------------------------------------------------------
	// Étage 1 : adresse ↔ fiche
	// ------------------------------------------------------------------

	/**
	 * Relie une adresse aux fiches qui la portent. Idempotent.
	 *
	 * @param  int $fk_address Adresse
	 * @return int             Nombre de liens posés, ou -1 si erreur
	 */
	public function linkAddress($fk_address)
	{
		$sql = "SELECT email FROM ".MAIN_DB_PREFIX."mmimail_address WHERE rowid = ".(int) $fk_address;
		$resql = $this->db->query($sql);
		if (!$resql || !($obj = $this->db->fetch_object($resql))) {
			$this->error = 'Adresse introuvable';
			return -1;
		}
		$email = $obj->email;

		$found = 0;
		$sources = array(
			'societe'   => "SELECT rowid FROM ".MAIN_DB_PREFIX."societe WHERE LOWER(email) = '".$this->db->escape($email)."'",
			'socpeople' => "SELECT rowid FROM ".MAIN_DB_PREFIX."socpeople WHERE LOWER(email) = '".$this->db->escape($email)."'",
			'user'      => "SELECT rowid FROM ".MAIN_DB_PREFIX."user WHERE LOWER(email) = '".$this->db->escape($email)."'",
		);
		foreach ($sources as $elementType => $sqlSource) {
			$res = $this->db->query($sqlSource);
			if (!$res) {
				$this->error = $this->db->lasterror();
				return -1;
			}
			while ($row = $this->db->fetch_object($res)) {
				if ($this->addAddressLink($fk_address, $elementType, (int) $row->rowid, 'fiche') > 0) {
					$found++;
				}
			}
		}
		$this->stats['address_links'] += $found;

		return $found;
	}

	/**
	 * Pose un lien adresse ↔ fiche s'il n'existe pas déjà.
	 *
	 * @param  int    $fk_address   Adresse
	 * @param  string $element_type societe | socpeople | user
	 * @param  int    $fk_element   Identifiant de la fiche
	 * @param  string $source       fiche | manuel
	 * @return int                  1 si créé, 0 s'il existait, -1 si erreur
	 */
	public function addAddressLink($fk_address, $element_type, $fk_element, $source = 'fiche')
	{
		// Une adresse INTERNE ne rattache pas à un tiers ni à un contact
		// (RM3406). Nos propres adresses figurent sur d'anciennes fiches —
		// `david@exemple-interne.fr` sur quatre contacts et un tiers, dont un au nom
		// de quelqu'un d'autre : un email de collègue à collègue se retrouvait
		// rattaché à sept fiches désignant la même personne. Le lien vers le
		// `user`, lui, reste : c'est justement ce qui dit « c'est nous ».
		if (in_array($element_type, array('societe', 'socpeople'), true)
			&& MmimailAddress::isInternal($this->db, $fk_address)) {
			return 0;
		}

		$sql = "SELECT rowid FROM ".MAIN_DB_PREFIX."mmimail_address_link";
		$sql .= " WHERE fk_address = ".(int) $fk_address;
		$sql .= " AND element_type = '".$this->db->escape($element_type)."'";
		$sql .= " AND fk_element = ".(int) $fk_element;
		$resql = $this->db->query($sql);
		if ($resql && $this->db->fetch_object($resql)) {
			return 0;
		}

		$sql = "INSERT INTO ".MAIN_DB_PREFIX."mmimail_address_link (fk_address, element_type, fk_element, source, date_creation)";
		$sql .= " VALUES (".(int) $fk_address.", '".$this->db->escape($element_type)."', ".(int) $fk_element;
		$sql .= ", '".$this->db->escape($source)."', '".$this->db->idate(dol_now())."')";
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			return -1;
		}

		return 1;
	}

	/**
	 * Retire les rattachements posés par une adresse INTERNE (RM3406).
	 *
	 * Deux niveaux, dans cet ordre : les liens adresse → tiers/contact, puis
	 * les rattachements de messages qui n'en découlaient que par là. Un
	 * rattachement obtenu autrement — trackid, référence lue dans le corps,
	 * agenda, correction humaine — est CONSERVÉ : il ne vient pas du bruit
	 * qu'on nettoie.
	 *
	 * @param  bool $dryRun Ne rien écrire
	 * @return array        {address_links, message_links}
	 */
	public function purgeInternalLinks($dryRun = false)
	{
		$P = MAIN_DB_PREFIX;
		$out = array('address_links' => 0, 'message_links' => 0);
		$ids = array_keys(MmimailAddress::internalIds($this->db, true));
		if (empty($ids)) {
			return $out;
		}
		$liste = implode(',', array_map('intval', $ids));

		// 1. Les liens d'adresse vers un tiers ou un contact.
		$sql = "SELECT COUNT(*) n FROM ".$P."mmimail_address_link";
		$sql .= " WHERE fk_address IN (".$liste.")";
		$sql .= " AND element_type IN ('societe','socpeople')";
		if ($o = $this->firstRow($sql)) {
			$out['address_links'] = (int) $o->n;
		}

		// 2. Les rattachements de messages qui venaient de ces adresses. On ne
		//    touche QUE les sources calculées depuis l'adresse (`sender`,
		//    `recipient`) : le reste a une autre justification.
		$sql = "SELECT COUNT(*) n FROM ".$P."mmimail_message_link ml";
		$sql .= " WHERE ml.element_type IN ('societe','socpeople')";
		$sql .= " AND ml.matched_by IN ('sender','recipient')";
		$sql .= " AND EXISTS (SELECT 1 FROM ".$P."mmimail_address_link al";
		$sql .= "   WHERE al.element_type = ml.element_type AND al.fk_element = ml.fk_element";
		$sql .= "   AND al.fk_address IN (".$liste."))";
		if ($o = $this->firstRow($sql)) {
			$out['message_links'] = (int) $o->n;
		}

		if ($dryRun) {
			return $out;
		}

		$sql = "DELETE ml FROM ".$P."mmimail_message_link ml";
		$sql .= " WHERE ml.element_type IN ('societe','socpeople')";
		$sql .= " AND ml.matched_by IN ('sender','recipient')";
		$sql .= " AND EXISTS (SELECT 1 FROM (SELECT element_type, fk_element FROM ".$P."mmimail_address_link";
		$sql .= "   WHERE fk_address IN (".$liste.")) al";
		$sql .= "   WHERE al.element_type = ml.element_type AND al.fk_element = ml.fk_element)";
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			return $out;
		}

		$sql = "DELETE FROM ".$P."mmimail_address_link";
		$sql .= " WHERE fk_address IN (".$liste.")";
		$sql .= " AND element_type IN ('societe','socpeople')";
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
		}

		return $out;
	}

	/**
	 * Première ligne d'une requête, ou null.
	 *
	 * @param  string $sql Requête
	 * @return object|null
	 */
	private function firstRow($sql)
	{
		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			return null;
		}

		return $this->db->fetch_object($resql) ?: null;
	}

	/**
	 * Met à jour les liens d'une fiche dont l'adresse vient de changer :
	 * les liens automatiques obsolètes sont retirés, les nouveaux posés. Les
	 * liens POSÉS À LA MAIN ne sont jamais touchés — c'est une correction
	 * humaine, elle prime sur le calcul.
	 *
	 * @param  string $element_type societe | socpeople | user
	 * @param  int    $fk_element   Identifiant de la fiche
	 * @param  array  $emails       Adresses portées par la fiche
	 * @return int                  1 si OK, -1 si erreur
	 */
	public function syncElementAddresses($element_type, $fk_element, $emails)
	{
		$addressTool = new MmimailAddress($this->db);
		$keep = array();
		foreach ((array) $emails as $email) {
			$normalized = MmimailAddress::normalize($email);
			if ($normalized === '') {
				continue;
			}
			$id = $addressTool->getOrCreate($normalized);
			if ($id > 0) {
				$keep[] = $id;
				$this->addAddressLink($id, $element_type, $fk_element, 'fiche');
			}
		}

		$sql = "DELETE FROM ".MAIN_DB_PREFIX."mmimail_address_link";
		$sql .= " WHERE element_type = '".$this->db->escape($element_type)."'";
		$sql .= " AND fk_element = ".(int) $fk_element;
		$sql .= " AND source = 'fiche'";
		if (!empty($keep)) {
			$sql .= " AND fk_address NOT IN (".implode(',', array_map('intval', $keep)).")";
		}
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			return -1;
		}

		// Les rattachements de messages qui découlaient des anciens liens
		// doivent disparaître avec eux, sinon un email resterait sur une fiche
		// qui n'a plus cette adresse.
		$this->purgeMessageLinks($element_type, $fk_element);

		return $this->rematchElement($element_type, $fk_element);
	}

	// ------------------------------------------------------------------
	// Étage 2 : message ↔ fiche
	// ------------------------------------------------------------------

	/**
	 * Recalcule les rattachements de messages pour UNE fiche.
	 * C'est le chemin utilisé quand un contact ou un tiers est créé ou modifié :
	 * ses emails déjà collectés le rejoignent, sans relire IMAP.
	 *
	 * @param  string $element_type societe | socpeople | user
	 * @param  int    $fk_element   Identifiant de la fiche
	 * @return int                  Nombre de rattachements posés, ou -1 si erreur
	 */
	/**
	 * Rattache des messages qui viennent d'être collectés (RM4199).
	 *
	 * La collecte enregistrait les messages sans jamais poser leurs liens : la
	 * table `mmimail_message_link` restait vide, et l'onglet « Échanges » — qui
	 * ne lit qu'elle — n'affichait rien, sans erreur. Il fallait rejouer
	 * `mmimail_rematch.php` à la main. Constaté le 2026-12-16 : 0 lien pour
	 * 2 194 messages indexés.
	 *
	 * Mêmes règles que le rattrapage, restreintes aux messages donnés : elles
	 * sont idempotentes (NOT EXISTS / INSERT IGNORE), un message déjà rattaché
	 * ne crée donc aucun doublon.
	 *
	 * @param  int[] $ids Identifiants de messages
	 * @return int        Nombre de rattachements posés, ou -1 si erreur
	 */
	public function linkMessages(array $ids)
	{
		$ids = self::cleanIds($ids);
		if (empty($ids)) {
			return 0;
		}

		$total = 0;
		foreach (array_chunk($ids, 500) as $chunk) {
			$n = $this->runMatchQueries(' AND m.rowid IN ('.implode(',', $chunk).')');
			if ($n < 0) {
				return -1;
			}
			$total += $n;
		}
		foreach (array('matchByTrackid', 'matchByReference', 'matchByThread') as $rule) {
			$n = $this->$rule(0, $ids);
			if ($n < 0) {
				return -1;
			}
			$total += $n;
		}

		return $total;
	}

	/**
	 * Identifiants entiers, positifs, sans doublon.
	 *
	 * @param  array $ids Valeurs brutes
	 * @return int[]
	 */
	public static function cleanIds(array $ids)
	{
		$out = array();
		foreach ($ids as $id) {
			$id = (int) $id;
			if ($id > 0) {
				$out[$id] = $id;
			}
		}

		return array_values($out);
	}

	public function rematchElement($element_type, $fk_element)
	{
		$where = " AND al.element_type = '".$this->db->escape($element_type)."' AND al.fk_element = ".(int) $fk_element;

		return $this->runMatchQueries($where);
	}

	/**
	 * Recalcule les rattachements de TOUS les messages.
	 *
	 * @param  int $sinceTimestamp Ne traiter que les messages postérieurs (0 = tous)
	 * @return int                 Nombre de rattachements posés, ou -1 si erreur
	 */
	public function rematchAll($sinceTimestamp = 0)
	{
		$where = '';
		if ($sinceTimestamp > 0) {
			$where = " AND m.date_msg >= '".$this->db->idate($sinceTimestamp)."'";
		}

		return $this->runMatchQueries($where);
	}

	/**
	 * Exécute les trois règles de rattachement.
	 *
	 * Tout se fait en SQL ensembliste : à 400 000 messages, une boucle PHP
	 * mettrait des heures là où le serveur met quelques secondes.
	 *
	 * @param  string $extraWhere Condition supplémentaire (déjà échappée)
	 * @return int                Nombre de rattachements posés, ou -1 si erreur
	 */
	private function runMatchQueries($extraWhere)
	{
		$now = "'".$this->db->idate(dol_now())."'";
		$total = 0;

		// 1. L'expéditeur du message porte une adresse reliée à une fiche.
		$sql = "INSERT INTO ".MAIN_DB_PREFIX."mmimail_message_link (fk_message, element_type, fk_element, matched_by, date_creation)";
		$sql .= " SELECT m.rowid, al.element_type, al.fk_element, 'sender', ".$now;
		$sql .= " FROM ".MAIN_DB_PREFIX."mmimail_message m";
		$sql .= " INNER JOIN ".MAIN_DB_PREFIX."mmimail_address_link al ON al.fk_address = m.fk_sender_address";
		$sql .= " WHERE NOT EXISTS (SELECT 1 FROM ".MAIN_DB_PREFIX."mmimail_message_link ml";
		$sql .= "   WHERE ml.fk_message = m.rowid AND ml.element_type = al.element_type";
		$sql .= "   AND ml.fk_element = al.fk_element AND ml.matched_by = 'sender')";
		$sql .= $extraWhere;
		$res = $this->db->query($sql);
		if (!$res) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		$total += $this->db->affected_rows($res);

		// 2. Un destinataire (À, copie, copie cachée) porte une telle adresse.
		$sql = "INSERT INTO ".MAIN_DB_PREFIX."mmimail_message_link (fk_message, element_type, fk_element, matched_by, date_creation)";
		$sql .= " SELECT DISTINCT m.rowid, al.element_type, al.fk_element, 'recipient', ".$now;
		$sql .= " FROM ".MAIN_DB_PREFIX."mmimail_message m";
		$sql .= " INNER JOIN ".MAIN_DB_PREFIX."mmimail_recipient r ON r.fk_message = m.rowid";
		$sql .= " INNER JOIN ".MAIN_DB_PREFIX."mmimail_address_link al ON al.fk_address = r.fk_address";
		$sql .= " WHERE NOT EXISTS (SELECT 1 FROM ".MAIN_DB_PREFIX."mmimail_message_link ml";
		$sql .= "   WHERE ml.fk_message = m.rowid AND ml.element_type = al.element_type";
		$sql .= "   AND ml.fk_element = al.fk_element AND ml.matched_by = 'recipient')";
		$sql .= $extraWhere;
		$res = $this->db->query($sql);
		if (!$res) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		$total += $this->db->affected_rows($res);

		$this->stats['message_links'] += $total;

		return $total;
	}

	/**
	 * Rattache les adresses dont le DOMAINE est déclaré pour un tiers.
	 *
	 * Séparé de `matchByDomain()`, qui devine un domaine depuis l'adresse d'une
	 * fiche et n'accepte que les domaines appartenant à un seul tiers. Ici rien
	 * n'est devin : la déclaration est explicite, et une entreprise peut en
	 * avoir plusieurs.
	 *
	 * @param  int $limit Nombre maximal d'adresses traitées, 0 = sans limite
	 * @return int        Nombre de rattachements posés
	 */
	public function matchByDeclaredDomains($limit = 0)
	{
		dol_include_once('/mmimail/class/mmimaildomain.class.php');
		$dom = new MmimailDomain($this->db);
		$declares = $dom->all();
		if (empty($declares)) {
			return 0;
		}

		// Seules les adresses SANS rattachement : on ne défait pas un lien
		// existant, qui peut avoir été posé à la main.
		$sql = "SELECT a.rowid, a.email FROM ".MAIN_DB_PREFIX."mmimail_address a";
		$sql .= " WHERE a.email LIKE '%@%'";
		$sql .= " AND NOT EXISTS (SELECT 1 FROM ".MAIN_DB_PREFIX."mmimail_address_link l";
		$sql .= " WHERE l.fk_address = a.rowid AND l.element_type IN ('societe', 'socpeople'))";
		if ((int) $limit > 0) {
			$sql .= $this->db->plimit((int) $limit, 0);
		}
		$resql = $this->db->query($sql);
		$poses = 0;
		while ($resql && ($o = $this->db->fetch_object($resql))) {
			$fk_soc = MmimailDomain::resolve((string) $o->email, $declares, false);
			if ($fk_soc > 0 && $this->addAddressLink((int) $o->rowid, 'societe', $fk_soc, 'domaine') > 0) {
				$poses++;
			}
		}
		if ($poses > 0) {
			dol_syslog('MmimailMatcher::matchByDeclaredDomains '.$poses.' rattachement(s)', LOG_DEBUG);
		}

		return $poses;
	}

	/**
	 * Rattachement par DOMAINE : une adresse inconnue chez un domaine qui
	 * n'appartient qu'à un seul tiers désigne très probablement ce tiers.
	 *
	 * Trois garde-fous, chacun pour une erreur déjà vue ailleurs :
	 *  - les domaines grand public sont exclus (sinon la moitié du fichier
	 *    client se retrouve sur le même tiers) ;
	 *  - un domaine partagé par plusieurs tiers ne rattache rien : on préfère
	 *    l'absence de lien à un lien faux ;
	 *  - le lien est marqué « domain », donc distinguable et révocable.
	 *
	 * @param  int $limit Nombre maximal d'adresses traitées (0 = toutes)
	 * @return int        Nombre de rattachements posés, ou -1 si erreur
	 */
	public function matchByDomain($limit = 0)
	{
		// D'abord les domaines DÉCLARÉS (RM4098) : ils sont explicites, donc
		// plus sûrs que ce qu'on devine depuis l'adresse d'une fiche. Et ils
		// couvrent le cas qu'on ne savait pas traiter — plusieurs domaines pour
		// une même entreprise.
		$this->matchByDeclaredDomains($limit);
		$publicList = array();
		foreach (self::$public_domains as $one) {
			$publicList[] = "'".$this->db->escape($one)."'";
		}
		foreach (explode(',', getDolGlobalString('MMIMAIL_PUBLIC_DOMAINS', '')) as $one) {
			$one = dol_strtolower(trim($one));
			if ($one !== '') {
				$publicList[] = "'".$this->db->escape($one)."'";
			}
		}

		// Domaines qui n'appartiennent qu'à UN seul tiers.
		$sql = "SELECT SUBSTRING_INDEX(LOWER(s.email), '@', -1) as domain, MIN(s.rowid) as fk_soc, COUNT(DISTINCT s.rowid) as nb";
		$sql .= " FROM ".MAIN_DB_PREFIX."societe s";
		$sql .= " WHERE s.email IS NOT NULL AND s.email <> '' AND s.email LIKE '%@%'";
		$sql .= " GROUP BY domain HAVING nb = 1";
		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			return -1;
		}

		$total = 0;
		$now = "'".$this->db->idate(dol_now())."'";
		$count = 0;
		while ($obj = $this->db->fetch_object($resql)) {
			$domain = dol_strtolower((string) $obj->domain);
			if ($domain === '' || self::isPublicDomain($domain)) {
				continue;
			}
			$count++;
			if ($limit > 0 && $count > $limit) {
				break;
			}

			$sql2 = "INSERT INTO ".MAIN_DB_PREFIX."mmimail_message_link (fk_message, element_type, fk_element, matched_by, date_creation)";
			$sql2 .= " SELECT DISTINCT m.rowid, 'societe', ".(int) $obj->fk_soc.", 'domain', ".$now;
			$sql2 .= " FROM ".MAIN_DB_PREFIX."mmimail_message m";
			$sql2 .= " INNER JOIN ".MAIN_DB_PREFIX."mmimail_address a ON a.rowid = m.fk_sender_address";
			$sql2 .= " WHERE a.domain = '".$this->db->escape($domain)."'";
			$sql2 .= " AND NOT EXISTS (SELECT 1 FROM ".MAIN_DB_PREFIX."mmimail_message_link ml";
			$sql2 .= "   WHERE ml.fk_message = m.rowid AND ml.element_type = 'societe'";
			$sql2 .= "   AND ml.fk_element = ".(int) $obj->fk_soc.")";
			$res2 = $this->db->query($sql2);
			if (!$res2) {
				$this->error = $this->db->lasterror();
				return -1;
			}
			$total += $this->db->affected_rows($res2);
		}
		$this->stats['message_links'] += $total;

		return $total;
	}

	// ------------------------------------------------------------------
	// Étage 3 : message ↔ documents (devis, commandes, factures)
	// ------------------------------------------------------------------

	/**
	 * Correspondance entre les types d'élément de l'agenda Dolibarr et les
	 * nôtres. Ce qui n'est pas dans cette table n'est pas rattaché : mieux vaut
	 * pas de lien qu'un lien vers un objet qu'on ne saura pas afficher.
	 *
	 * @return array elementtype de l'agenda => notre element_type
	 */
	public static function objectTypeMap()
	{
		return array(
			'propal'         => 'propal',
			'order'          => 'commande',
			'commande'       => 'commande',
			'invoice'        => 'facture',
			'facture'        => 'facture',
			'order_supplier' => 'order_supplier',
			'shipping'       => 'shipping',
			'project'        => 'projet',
			'ticket'         => 'ticket',
		);
	}

	/**
	 * Rattache les messages aux documents en s'appuyant sur les emails DÉJÀ
	 * envoyés depuis Dolibarr : l'agenda sait à quel devis ou à quelle facture
	 * ils se rapportaient. C'est la source la plus sûre — aucune devinette.
	 *
	 * @param  int $sinceTimestamp Ne traiter que les messages postérieurs (0 = tous)
	 * @return int                 Nombre de rattachements posés, ou -1 si erreur
	 */
	public function matchByActioncomm($sinceTimestamp = 0)
	{
		$now = "'".$this->db->idate(dol_now())."'";
		$total = 0;

		foreach (self::objectTypeMap() as $dolibarrType => $ourType) {
			$sql = "INSERT INTO ".MAIN_DB_PREFIX."mmimail_message_link (fk_message, element_type, fk_element, matched_by, date_creation)";
			$sql .= " SELECT DISTINCT m.rowid, '".$this->db->escape($ourType)."', ac.fk_element, 'actioncomm', ".$now;
			$sql .= " FROM ".MAIN_DB_PREFIX."mmimail_message m";
			$sql .= " INNER JOIN ".MAIN_DB_PREFIX."actioncomm ac ON ac.email_msgid = m.message_id";
			$sql .= " WHERE ac.elementtype = '".$this->db->escape($dolibarrType)."'";
			$sql .= " AND ac.fk_element > 0";
			if ($sinceTimestamp > 0) {
				$sql .= " AND m.date_msg >= '".$this->db->idate($sinceTimestamp)."'";
			}
			$sql .= " AND NOT EXISTS (SELECT 1 FROM ".MAIN_DB_PREFIX."mmimail_message_link ml";
			$sql .= "   WHERE ml.fk_message = m.rowid AND ml.element_type = '".$this->db->escape($ourType)."'";
			$sql .= "   AND ml.fk_element = ac.fk_element)";
			$res = $this->db->query($sql);
			if (!$res) {
				$this->error = $this->db->lasterror();
				return -1;
			}
			$total += $this->db->affected_rows($res);
		}

		// Le lien inverse : le message sait de quel événement d'agenda il vient.
		// C'est lui qui évitera d'afficher deux fois le même envoi sur la fiche.
		$sql = "UPDATE ".MAIN_DB_PREFIX."mmimail_message m";
		$sql .= " INNER JOIN ".MAIN_DB_PREFIX."actioncomm ac ON ac.email_msgid = m.message_id";
		$sql .= " SET m.fk_actioncomm = ac.id";
		$sql .= " WHERE m.fk_actioncomm IS NULL";
		$this->db->query($sql);

		$this->stats['message_links'] += $total;

		return $total;
	}

	/**
	 * Tables où chercher une référence de document, par préfixe de numérotation.
	 *
	 * @return array table => notre element_type
	 */
	public static function referenceTables()
	{
		return array(
			'propal'              => 'propal',
			'commande'            => 'commande',
			'facture'             => 'facture',
			'commande_fournisseur' => 'order_supplier',
		);
	}

	/**
	 * Rattache les messages aux documents dont la RÉFÉRENCE apparaît dans leur
	 * sujet ou dans le nom d'une pièce jointe — le cas des réponses du client,
	 * qui ne passent pas par Dolibarr mais gardent « Re: Devis PR2408-025911 ».
	 *
	 * Les références provisoires (PROV…) sont ignorées : elles changent à la
	 * validation et ne désignent rien de stable.
	 *
	 * @param  int $limit Nombre maximal de messages examinés (0 = tous)
	 * @return int        Nombre de rattachements posés, ou -1 si erreur
	 */
	public function matchByReference($limit = 0, array $onlyIds = array())
	{
		// Motif commun aux numérotations du parc : deux lettres, l'année et le
		// mois, un tiret, un compteur (PR2408-025911, CO2506-008697, FA2604-000007).
		$pattern = '[A-Z]{2}[0-9]{4}-[0-9]{3,}';

		$sql = "SELECT m.rowid, m.subject, GROUP_CONCAT(att.filename SEPARATOR ' ') as filenames";
		$sql .= " FROM ".MAIN_DB_PREFIX."mmimail_message m";
		$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."mmimail_attachment att ON att.fk_message = m.rowid";
		$sql .= " WHERE (m.subject REGEXP '".$this->db->escape($pattern)."'";
		$sql .= " OR att.filename REGEXP '".$this->db->escape($pattern)."')";
		$onlyIds = self::cleanIds($onlyIds);
		if (!empty($onlyIds)) {
			$sql .= " AND m.rowid IN (".implode(',', $onlyIds).")";
		}
		$sql .= " GROUP BY m.rowid";
		if ($limit > 0) {
			$sql .= $this->db->plimit($limit, 0);
		}

		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			return -1;
		}

		$found = array(); // ref => [message ids]
		while ($obj = $this->db->fetch_object($resql)) {
			$haystack = (string) $obj->subject.' '.(string) $obj->filenames;
			if (!preg_match_all('/\b('.$pattern.')\b/', dol_strtoupper($haystack), $matches)) {
				continue;
			}
			foreach (array_unique($matches[1]) as $ref) {
				if (strpos($ref, 'PROV') === 0) {
					continue;
				}
				$found[$ref][] = (int) $obj->rowid;
			}
		}
		if (empty($found)) {
			return 0;
		}

		// Résolution des références en une requête par table, plutôt qu'une par
		// référence : il peut y en avoir des dizaines de milliers.
		$quoted = array();
		foreach (array_keys($found) as $ref) {
			$quoted[] = "'".$this->db->escape($ref)."'";
		}
		$inRefs = implode(',', $quoted);

		$resolved = array(); // ref => [element_type, fk_element]
		foreach (self::referenceTables() as $table => $elementType) {
			$sql = "SELECT rowid, ref FROM ".MAIN_DB_PREFIX.$table." WHERE ref IN (".$inRefs.")";
			$res = $this->db->query($sql);
			if (!$res) {
				$this->error = $this->db->lasterror();
				return -1;
			}
			while ($obj = $this->db->fetch_object($res)) {
				$ref = dol_strtoupper($obj->ref);
				// Une référence qui existerait dans deux tables serait ambiguë :
				// on garde la première et on ne devine pas.
				if (!isset($resolved[$ref])) {
					$resolved[$ref] = array($elementType, (int) $obj->rowid);
				}
			}
		}

		$now = "'".$this->db->idate(dol_now())."'";
		$total = 0;
		$values = array();
		foreach ($found as $ref => $messageIds) {
			if (!isset($resolved[$ref])) {
				continue; // référence citée mais inconnue en base : on ne rattache rien
			}
			list($elementType, $fkElement) = $resolved[$ref];
			foreach (array_unique($messageIds) as $messageId) {
				$values[] = "(".(int) $messageId.", '".$this->db->escape($elementType)."', ".(int) $fkElement.", 'ref', ".$now.")";
			}
		}

		foreach (array_chunk($values, 500) as $chunk) {
			$sql = "INSERT IGNORE INTO ".MAIN_DB_PREFIX."mmimail_message_link";
			$sql .= " (fk_message, element_type, fk_element, matched_by, date_creation) VALUES ";
			$sql .= implode(', ', $chunk);
			$res = $this->db->query($sql);
			if (!$res) {
				$this->error = $this->db->lasterror();
				return -1;
			}
			$total += $this->db->affected_rows($res);
		}
		$this->stats['message_links'] += $total;

		return $total;
	}

	/**
	 * Rattache les messages au document que leur TRACKID désigne.
	 *
	 * Dolibarr glisse le type et l'identifiant de l'objet dans le Message-ID
	 * (`…-dolibarr-pro44283@…`). C'est la source la plus fiable qui existe : pas
	 * de référence à reconnaître dans un sujet, et cela résiste au relais
	 * d'envoi qui réécrit tout le corps du message.
	 *
	 * @param  int $limit Nombre maximal de messages traités (0 = tous)
	 * @return int        Nombre de rattachements posés, ou -1 si erreur
	 */
	public function matchByTrackid($limit = 0, array $onlyIds = array())
	{
		// Renseigne d'abord la colonne pour les messages déjà collectés.
		$sql = "UPDATE ".MAIN_DB_PREFIX."mmimail_message";
		$sql .= " SET trackid = REGEXP_REPLACE(message_id, '^.*-dolibarr-([A-Za-z]+[0-9]+)@.*$', '\\\\1')";
		$sql .= " WHERE trackid IS NULL AND message_id LIKE '%-dolibarr-%'";
		$onlyIds = self::cleanIds($onlyIds);
		$restrict = empty($onlyIds) ? '' : " AND rowid IN (".implode(',', $onlyIds).")";
		$sql .= $restrict;
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			return -1;
		}

		$sql = "SELECT rowid, trackid FROM ".MAIN_DB_PREFIX."mmimail_message";
		$sql .= " WHERE trackid IS NOT NULL AND trackid <> ''";
		$sql .= $restrict;
		if ($limit > 0) {
			$sql .= $this->db->plimit($limit, 0);
		}
		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			return -1;
		}

		$now = "'".$this->db->idate(dol_now())."'";
		$values = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$target = MmimailTrackid::parse($obj->trackid);
			if ($target === null) {
				continue;
			}
			// Un trackid vers un tiers ou un contact n'apporte rien de plus que
			// le rattachement par adresse : on ne garde que les documents.
			if (!in_array($target['element_type'], array('propal', 'commande', 'facture', 'order_supplier',
				'invoice_supplier', 'supplier_proposal', 'shipping', 'ticket', 'projet'), true)) {
				continue;
			}
			$values[] = "(".(int) $obj->rowid.", '".$this->db->escape($target['element_type'])."', "
				.(int) $target['fk_element'].", 'trackid', ".$now.")";
		}

		$total = 0;
		foreach (array_chunk($values, 500) as $chunk) {
			$sql = "INSERT IGNORE INTO ".MAIN_DB_PREFIX."mmimail_message_link";
			$sql .= " (fk_message, element_type, fk_element, matched_by, date_creation) VALUES ";
			$sql .= implode(', ', $chunk);
			$res = $this->db->query($sql);
			if (!$res) {
				$this->error = $this->db->lasterror();
				return -1;
			}
			$total += $this->db->affected_rows($res);
		}
		$this->stats['message_links'] += $total;

		return $total;
	}

	/**
	 * Propage le rattachement d'un document à TOUT LE FIL de discussion.
	 *
	 * Le cas qui l'impose : un devis part de Dolibarr via le relais d'envoi, qui
	 * réécrit tous les liens du message pour son suivi statistique. Le client
	 * répond ; sa réponse ne contient plus ni la référence dans le sujet, ni
	 * l'URL d'origine — le jeton de suivi est binaire et opaque, il n'y a rien à
	 * en extraire. La réponse n'était donc rattachée à rien.
	 *
	 * Mais elle appartient au même fil que le message d'envoi (In-Reply-To /
	 * References), et celui-là connaît son document. On propage : la référence
	 * n'a pas besoin d'être citée dans chaque message d'une conversation.
	 *
	 * @param  int $limit Nombre maximal de fils traités (0 = tous)
	 * @return int        Nombre de rattachements posés, ou -1 si erreur
	 */
	public function matchByThread($limit = 0, array $onlyIds = array())
	{
		$documents = array("'propal'", "'commande'", "'facture'", "'order_supplier'", "'shipping'", "'ticket'");
		$now = "'".$this->db->idate(dol_now())."'";

		$sql = "INSERT INTO ".MAIN_DB_PREFIX."mmimail_message_link (fk_message, element_type, fk_element, matched_by, date_creation)";
		$sql .= " SELECT DISTINCT m2.rowid, ml.element_type, ml.fk_element, 'thread', ".$now;
		$sql .= " FROM ".MAIN_DB_PREFIX."mmimail_message m1";
		$sql .= " INNER JOIN ".MAIN_DB_PREFIX."mmimail_message_link ml ON ml.fk_message = m1.rowid";
		$sql .= "   AND ml.element_type IN (".implode(',', $documents).")";
		$sql .= " INNER JOIN ".MAIN_DB_PREFIX."mmimail_message m2 ON m2.thread_key = m1.thread_key";
		$sql .= "   AND m2.rowid <> m1.rowid";
		$sql .= " WHERE m1.thread_key IS NOT NULL AND m1.thread_key <> ''";
		$sql .= " AND NOT EXISTS (SELECT 1 FROM ".MAIN_DB_PREFIX."mmimail_message_link ml2";
		$sql .= "   WHERE ml2.fk_message = m2.rowid AND ml2.element_type = ml.element_type";
		$sql .= "   AND ml2.fk_element = ml.fk_element)";
		$onlyIds = self::cleanIds($onlyIds);
		if (!empty($onlyIds)) {
			// Le message neuf peut être l'envoi rattaché (m1) comme la réponse (m2).
			$in = implode(',', $onlyIds);
			$sql .= " AND (m1.rowid IN (".$in.") OR m2.rowid IN (".$in."))";
		}
		if ($limit > 0) {
			$sql .= " LIMIT ".(int) $limit;
		}

		$res = $this->db->query($sql);
		if (!$res) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		$posed = $this->db->affected_rows($res);
		$this->stats['message_links'] += $posed;

		return $posed;
	}

	/**
	 * Retire les rattachements automatiques d'une fiche (les liens manuels
	 * restent).
	 *
	 * @param  string $element_type Type d'élément
	 * @param  int    $fk_element   Identifiant
	 * @return int                  1 si OK, -1 si erreur
	 */
	public function purgeMessageLinks($element_type, $fk_element)
	{
		$sql = "DELETE FROM ".MAIN_DB_PREFIX."mmimail_message_link";
		$sql .= " WHERE element_type = '".$this->db->escape($element_type)."'";
		$sql .= " AND fk_element = ".(int) $fk_element;
		$sql .= " AND matched_by <> 'manuel'";
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			return -1;
		}

		return 1;
	}

	/**
	 * Relie toutes les adresses collectées aux fiches existantes, puis
	 * recalcule les rattachements. C'est le passage complet, à jouer après une
	 * reprise d'historique ou un import de contacts.
	 *
	 * @param  int $limit Nombre maximal d'adresses traitées (0 = toutes)
	 * @return int        Nombre de rattachements posés, ou -1 si erreur
	 */
	public function rebuildAll($limit = 0)
	{
		// Une seule requête par source, plutôt qu'une par adresse : la table
		// des adresses compte des dizaines de milliers de lignes.
		$now = "'".$this->db->idate(dol_now())."'";
		foreach (array('societe' => 'societe', 'socpeople' => 'socpeople', 'user' => 'user') as $elementType => $table) {
			$sql = "INSERT INTO ".MAIN_DB_PREFIX."mmimail_address_link (fk_address, element_type, fk_element, source, date_creation)";
			$sql .= " SELECT a.rowid, '".$this->db->escape($elementType)."', t.rowid, 'fiche', ".$now;
			$sql .= " FROM ".MAIN_DB_PREFIX."mmimail_address a";
			$sql .= " INNER JOIN ".MAIN_DB_PREFIX.$table." t ON LOWER(t.email) = a.email";
			$sql .= " WHERE t.email IS NOT NULL AND t.email <> ''";
			$sql .= " AND NOT EXISTS (SELECT 1 FROM ".MAIN_DB_PREFIX."mmimail_address_link al";
			$sql .= "   WHERE al.fk_address = a.rowid AND al.element_type = '".$this->db->escape($elementType)."'";
			$sql .= "   AND al.fk_element = t.rowid)";
			$res = $this->db->query($sql);
			if (!$res) {
				$this->error = $this->db->lasterror();
				return -1;
			}
			$this->stats['address_links'] += $this->db->affected_rows($res);
		}

		return $this->rematchAll(0);
	}
}
