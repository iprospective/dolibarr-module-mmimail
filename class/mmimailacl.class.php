<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/class/mmimailacl.class.php
 * \ingroup mmimail
 * \brief   Qui a le droit de lire quelle boîte (RM3331).
 *
 * Une seule fonction de vérité, appelée par TOUS les écrans : onglets des
 * fiches, liste, recherche, visionneuse, téléchargement des pièces jointes et
 * webmail. Le filtre s'applique en SQL, jamais après coup en PHP — sinon les
 * compteurs et la pagination mentent.
 */

/**
 * Droits de lecture des boîtes.
 */
class MmimailAcl
{
	/** @var DoliDB */
	public $db;
	/** @var string */
	public $error = '';
	/** @var array Cache par identifiant d'utilisateur, le temps d'une requête */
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
	 * Boîtes qu'un utilisateur peut lire.
	 *
	 * Trois portes d'entrée : le droit « voir toutes les boîtes », la propriété
	 * de la boîte, et l'attribution explicite à l'utilisateur ou à l'un de ses
	 * groupes.
	 *
	 * @param  User $user Utilisateur
	 * @return int[]      Identifiants de comptes (tableau vide = aucun accès)
	 */
	public function allowedAccounts(User $user)
	{
		$key = (int) $user->id;
		if (isset(self::$cache[$key])) {
			return self::$cache[$key];
		}

		$ids = array();

		if (!empty($user->admin) || !empty($user->rights->mmimail->message->readall)) {
			$resql = $this->db->query("SELECT rowid FROM ".MAIN_DB_PREFIX."mmimail_account");
			while ($resql && ($obj = $this->db->fetch_object($resql))) {
				$ids[] = (int) $obj->rowid;
			}
			self::$cache[$key] = array_values(array_unique($ids));

			return self::$cache[$key];
		}

		// Sa propre boîte. Un utilisateur sans identifiant n'en a aucune : sans
		// cette garde, `fk_user_owner = 0` — qui veut dire « aucun propriétaire »,
		// le cas d'une boîte partagée — était compris comme « propriétaire n° 0 »
		// et rendait ces boîtes visibles à un utilisateur d'id 0. Aucun compte
		// réel ne porte l'id 0, donc rien n'était exposé en pratique ; mais le
		// filtre disait le contraire de ce qu'il voulait dire, et un test l'a
		// montré dès qu'une boîte sans propriétaire est apparue en base.
		if ((int) $user->id <= 0) {
			self::$cache[$key] = array();

			return self::$cache[$key];
		}

		$sql = "SELECT rowid FROM ".MAIN_DB_PREFIX."mmimail_account WHERE fk_user_owner = ".(int) $user->id;
		$resql = $this->db->query($sql);
		while ($resql && ($obj = $this->db->fetch_object($resql))) {
			$ids[] = (int) $obj->rowid;
		}

		// Boîtes accordées à l'utilisateur, ou à un groupe dont il fait partie.
		$sql = "SELECT a.fk_account FROM ".MAIN_DB_PREFIX."mmimail_acl a";
		$sql .= " WHERE (a.grantee_type = 'user' AND a.fk_grantee = ".(int) $user->id.")";
		$sql .= " OR (a.grantee_type = 'group' AND a.fk_grantee IN (";
		$sql .= "   SELECT gu.fk_usergroup FROM ".MAIN_DB_PREFIX."usergroup_user gu WHERE gu.fk_user = ".(int) $user->id;
		$sql .= " ))";
		$resql = $this->db->query($sql);
		while ($resql && ($obj = $this->db->fetch_object($resql))) {
			$ids[] = (int) $obj->fk_account;
		}

		self::$cache[$key] = array_values(array_unique($ids));

		return self::$cache[$key];
	}

	/**
	 * Fragment SQL à ajouter à toute requête qui lit des emplacements.
	 * Sans boîte autorisée, la condition est volontairement impossible : on ne
	 * renvoie rien, plutôt que tout.
	 *
	 * @param  User   $user  Utilisateur
	 * @param  string $alias Alias de la table des emplacements
	 * @return string        Condition SQL, préfixée de « AND »
	 */
	public function sqlFilter(User $user, $alias = 'l', $allowNoLocation = true)
	{
		// Un message SANS emplacement n'appartient à aucune boîte : ce sont les
		// envois de l'ERP repris de l'agenda (RM3347), qui n'ont jamais été
		// déposés dans un dossier IMAP. Les écarter, c'est les rendre
		// invisibles à TOUT LE MONDE — y compris à l'administrateur — alors
		// qu'ils étaient lisibles dans l'agenda par quiconque voyait la fiche.
		// Le cloisonnement par boîte garde tout son sens : il protège le
		// courrier des boîtes, pas les envois de l'entreprise.
		$sansEmplacement = $allowNoLocation ? ' OR '.$alias.'.rowid IS NULL' : '';

		$ids = $this->allowedAccounts($user);
		if (empty($ids)) {
			// Aucune boîte autorisée : il reste les messages sans emplacement,
			// si le droit de lecture du module est là.
			$peutLire = !empty($user->admin) || !empty($user->rights->mmimail->message->read);

			return ($peutLire && $allowNoLocation) ? ' AND ('.$alias.'.rowid IS NULL)' : ' AND 1 = 0';
		}

		return ' AND ('.$alias.'.fk_account IN ('.implode(',', array_map('intval', $ids)).')'
			.$sansEmplacement.')';
	}

	/**
	 * Le même filtre, en EXISTS sur la table des messages (RM3333).
	 *
	 * La version à jointure impose `LEFT JOIN location` + `DISTINCT` : un
	 * message présent dans deux dossiers sort deux fois, et le DISTINCT force
	 * un tri de tout l'ensemble. Mesuré sur 77 324 messages : **197 ms** pour
	 * une page de 50, contre **8 ms** avec EXISTS — et 24 ms à la page 1400.
	 * Le webmail en a besoin page après page ; la liste générale en profite.
	 *
	 * @param  User   $user            Utilisateur
	 * @param  string $alias           Alias de la table mmimail_message
	 * @param  bool   $allowNoLocation Laisser passer les messages sans emplacement
	 * @return string                  Fragment SQL commençant par ' AND '
	 */
	public function sqlFilterExists(User $user, $alias = 'm', $allowNoLocation = true)
	{
		$P = MAIN_DB_PREFIX;
		$sans = '';
		if ($allowNoLocation) {
			// Les envois repris de l'agenda n'ont aucun emplacement (RM3347) et
			// doivent rester lisibles par qui a le droit de lecture (RM3470).
			$peutLire = !empty($user->admin) || !empty($user->rights->mmimail->message->read);
			if ($peutLire) {
				$sans = " OR NOT EXISTS (SELECT 1 FROM ".$P."mmimail_location lx"
					." WHERE lx.fk_message = ".$alias.".rowid)";
			}
		}

		$ids = $this->allowedAccounts($user);
		if (empty($ids)) {
			return $sans === '' ? ' AND 1 = 0' : ' AND ('.substr($sans, 4).')';
		}

		return ' AND (EXISTS (SELECT 1 FROM '.$P.'mmimail_location le'
			.' WHERE le.fk_message = '.$alias.'.rowid'
			.' AND le.fk_account IN ('.implode(',', array_map('intval', $ids)).'))'
			.$sans.')';
	}

	/**
	 * L'utilisateur peut-il lire cette boîte ?
	 *
	 * @param  User $user       Utilisateur
	 * @param  int  $fk_account Compte
	 * @return bool
	 */
	public function canReadAccount(User $user, $fk_account)
	{
		return in_array((int) $fk_account, $this->allowedAccounts($user), true);
	}

	/**
	 * L'utilisateur peut-il lire ce message ? Oui dès qu'UNE de ses boîtes le
	 * contient : un message reçu par deux commerciaux reste lisible par celui
	 * qui a le droit, même si l'autre boîte lui est fermée.
	 *
	 * @param  User $user       Utilisateur
	 * @param  int  $fk_message Message
	 * @return bool
	 */
	public function canReadMessage(User $user, $fk_message)
	{
		if ((int) $fk_message <= 0) {
			return false;
		}
		$peutLire = !empty($user->admin) || !empty($user->rights->mmimail->message->read);

		// Un message SANS emplacement n'appartient à aucune boîte : ce sont les
		// envois repris de l'agenda (RM3347), jamais déposés en IMAP. Exiger un
		// emplacement les rendait INOUVRABLES pour tout le monde, administrateur
		// compris — ils s'affichaient dans la liste et la page répondait « accès
		// refusé » (RM3407). Le filtre de la liste avait été corrigé, celui-ci
		// non : deux contrôles pour une même règle, l'un a été oublié.
		$sql = "SELECT COUNT(*) n FROM ".MAIN_DB_PREFIX."mmimail_location";
		$sql .= " WHERE fk_message = ".(int) $fk_message;
		$resql = $this->db->query($sql);
		$nbEmplacements = ($resql && ($obj = $this->db->fetch_object($resql))) ? (int) $obj->n : 0;
		if ($nbEmplacements === 0) {
			return $peutLire;
		}

		// Le message est dans au moins une boîte : il faut en avoir une.
		$ids = $this->allowedAccounts($user);
		if (empty($ids)) {
			return false;
		}
		$sql = "SELECT rowid FROM ".MAIN_DB_PREFIX."mmimail_location";
		$sql .= " WHERE fk_message = ".(int) $fk_message;
		$sql .= " AND fk_account IN (".implode(',', array_map('intval', $ids)).")";
		$sql .= " LIMIT 1";
		$resql = $this->db->query($sql);

		return (bool) ($resql && $this->db->fetch_object($resql));
	}

	/**
	 * Emplacement à utiliser pour ouvrir un message : le premier que
	 * l'utilisateur a le droit de lire, et qui est encore présent sur le serveur.
	 *
	 * @param  User $user       Utilisateur
	 * @param  int  $fk_message Message
	 * @return object|null      Ligne d'emplacement, ou null
	 */
	public function readableLocation(User $user, $fk_message)
	{
		$ids = $this->allowedAccounts($user);
		if (empty($ids)) {
			return null;
		}

		// Les drapeaux font partie de l'emplacement : le webmail en a besoin
		// pour dire « marquer lu » ou « marquer non lu » (RM3334). Sans eux,
		// le bouton affichait toujours le même libellé.
		$sql = "SELECT rowid, fk_account, folder, uidvalidity, uid, state,";
		$sql .= " flag_seen, flag_flagged, flag_answered, flag_draft";
		$sql .= " FROM ".MAIN_DB_PREFIX."mmimail_location";
		$sql .= " WHERE fk_message = ".(int) $fk_message;
		$sql .= " AND fk_account IN (".implode(',', array_map('intval', $ids)).")";
		// Un emplacement présent passe avant un emplacement douteux, et un
		// emplacement effacé ne sert qu'en dernier recours (le texte reste
		// lisible, mais l'original ne sera pas retrouvé).
		$sql .= " ORDER BY CASE state WHEN 'present' THEN 0 WHEN 'moved' THEN 1 WHEN 'unknown' THEN 2 ELSE 3 END";
		$sql .= " LIMIT 1";
		$resql = $this->db->query($sql);

		return ($resql && ($obj = $this->db->fetch_object($resql))) ? $obj : null;
	}

	/**
	 * Accorde la lecture d'une boîte à un utilisateur ou à un groupe.
	 *
	 * @param  int    $fk_account Compte
	 * @param  string $type       user | group
	 * @param  int    $fk_grantee Identifiant de l'utilisateur ou du groupe
	 * @param  User   $user       Auteur de l'attribution
	 * @return int                1 si posé, 0 s'il existait, -1 si erreur
	 */
	public function grant($fk_account, $type, $fk_grantee, User $user)
	{
		if (!in_array($type, array('user', 'group'), true)) {
			$this->error = 'Type de bénéficiaire inconnu';
			return -1;
		}

		$sql = "SELECT rowid FROM ".MAIN_DB_PREFIX."mmimail_acl WHERE fk_account = ".(int) $fk_account;
		$sql .= " AND grantee_type = '".$this->db->escape($type)."' AND fk_grantee = ".(int) $fk_grantee;
		$resql = $this->db->query($sql);
		if ($resql && $this->db->fetch_object($resql)) {
			return 0;
		}

		$sql = "INSERT INTO ".MAIN_DB_PREFIX."mmimail_acl (fk_account, grantee_type, fk_grantee, date_creation, fk_user_creat)";
		$sql .= " VALUES (".(int) $fk_account.", '".$this->db->escape($type)."', ".(int) $fk_grantee;
		$sql .= ", '".$this->db->idate(dol_now())."', ".(int) $user->id.")";
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		self::resetCache();

		return 1;
	}

	/**
	 * Retire un droit.
	 *
	 * @param  int $rowid Identifiant de la ligne de droit
	 * @return int        1 si OK, -1 si erreur
	 */
	public function revoke($rowid)
	{
		$sql = "DELETE FROM ".MAIN_DB_PREFIX."mmimail_acl WHERE rowid = ".(int) $rowid;
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		self::resetCache();

		return 1;
	}

	/**
	 * Droits attribués sur une boîte.
	 *
	 * @param  int $fk_account Compte
	 * @return array           Lignes : rowid, grantee_type, fk_grantee, label
	 */
	public function listGrants($fk_account)
	{
		$res = array();
		$sql = "SELECT rowid, grantee_type, fk_grantee FROM ".MAIN_DB_PREFIX."mmimail_acl";
		$sql .= " WHERE fk_account = ".(int) $fk_account." ORDER BY grantee_type, fk_grantee";
		$resql = $this->db->query($sql);
		while ($resql && ($obj = $this->db->fetch_object($resql))) {
			$res[] = array('rowid' => (int) $obj->rowid, 'grantee_type' => $obj->grantee_type,
				'fk_grantee' => (int) $obj->fk_grantee);
		}

		return $res;
	}

	/**
	 * Vide le cache (tests, changement de droits en cours de requête).
	 *
	 * @return void
	 */
	public static function resetCache()
	{
		self::$cache = array();
	}
}
