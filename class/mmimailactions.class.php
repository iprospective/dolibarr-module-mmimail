<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/class/mmimailactions.class.php
 * \ingroup mmimail
 * \brief   Actions du webmail : drapeaux, déplacement, corbeille (RM3334).
 *
 * Jusqu'ici le module ne faisait que LIRE les boîtes. Ces actions écrivent,
 * donc elles engagent le courrier de quelqu'un. Trois règles les gouvernent.
 *
 * **Rien n'est jamais effacé définitivement.** `expunge()` existe dans la
 * bibliothèque ; il n'est pas appelé, et `\Deleted` n'est jamais posé seul.
 * Supprimer, ici, veut dire déplacer vers la Corbeille — où l'utilisateur
 * retrouvera son message depuis n'importe quel client.
 *
 * **Le serveur fait foi, et on écrit la base après lui.** Si l'IMAP refuse, la
 * base n'est pas touchée : mieux vaut un index en retard qu'un index qui
 * affirme un état que la boîte n'a pas.
 *
 * **Un drapeau appartient à l'EMPLACEMENT, pas au message.** Un message reçu
 * par deux collègues existe dans deux boîtes ; que l'un l'ait lu ne dit rien de
 * l'autre. Toutes les méthodes prennent donc un emplacement, jamais un message.
 */

dol_include_once('/mmimail/class/mmimailacl.class.php');
dol_include_once('/mmimail/class/mmimailaccount.class.php');
dol_include_once('/mmimail/class/mmimailsync.class.php');

/**
 * Actions d'écriture sur les boîtes.
 */
class MmimailActions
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
	 * Drapeaux que le webmail sait poser, et leur nom IMAP.
	 *
	 * `\Deleted` n'y est PAS, volontairement : le poser sans expunge laisse un
	 * message fantôme que les clients masquent, et avec expunge il est perdu.
	 * Supprimer passe par la Corbeille (`trash()`).
	 */
	const FLAGS = array(
		'seen'     => '\\Seen',
		'flagged'  => '\\Flagged',
		'answered' => '\\Answered',
		'draft'    => '\\Draft',
	);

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
	 * Le nom IMAP d'un drapeau, ou '' si nous ne le gérons pas.
	 *
	 * Fonction pure. La liste blanche est le garde-fou : sans elle, un paramètre
	 * d'URL pourrait faire poser `\Deleted` — exactement ce qu'on veut éviter.
	 *
	 * @param  string $name Nom court (seen, flagged, …)
	 * @return string       Nom IMAP, ou ''
	 */
	public static function flagToImap($name)
	{
		$name = strtolower(trim((string) $name));

		return isset(self::FLAGS[$name]) ? self::FLAGS[$name] : '';
	}

	/**
	 * La colonne de `mmimail_location` qui porte un drapeau.
	 *
	 * @param  string $name Nom court
	 * @return string       Nom de colonne, ou ''
	 */
	public static function flagToColumn($name)
	{
		$imap = self::flagToImap($name);

		return $imap === '' ? '' : 'flag_'.strtolower(trim((string) $name));
	}

	/**
	 * Un emplacement, avec son compte, si l'utilisateur a le droit de le voir.
	 *
	 * Le contrôle d'accès est fait ICI et non dans la page : une action qui ne
	 * vérifie qu'à l'affichage s'exécute quand même quand on lui passe l'URL.
	 *
	 * @param  User $user        Utilisateur
	 * @param  int  $fk_location Emplacement
	 * @return object|null       Ligne, ou null si absent ou interdit
	 */
	public function location(User $user, $fk_location)
	{
		$acl = new MmimailAcl($this->db);
		$autorises = $acl->allowedAccounts($user);
		if (empty($autorises)) {
			$this->error = 'Aucune boîte autorisée';

			return null;
		}

		$sql = "SELECT l.rowid, l.fk_message, l.fk_account, l.folder, l.uidvalidity, l.uid,";
		$sql .= " l.state, l.flag_seen, l.flag_flagged, l.flag_answered, l.flag_draft";
		$sql .= " FROM ".MAIN_DB_PREFIX."mmimail_location l";
		$sql .= " WHERE l.rowid = ".(int) $fk_location;
		$sql .= " AND l.fk_account IN (".implode(',', array_map('intval', $autorises)).")";
		$resql = $this->db->query($sql);
		$row = ($resql ? $this->db->fetch_object($resql) : null);
		if (!$row) {
			$this->error = 'Emplacement introuvable ou non autorisé';

			return null;
		}

		return $row;
	}

	/**
	 * Ouvre le dossier d'un emplacement, en vérifiant que l'UID a le même sens.
	 *
	 * L'UIDVALIDITY est la garantie du serveur que les UID d'un dossier gardent
	 * leur sens. Quand elle change, l'UID 42 ne désigne plus le même message :
	 * agir dessus toucherait un AUTRE courrier. On refuse, et la réconciliation
	 * (RM3330) remettra les emplacements d'aplomb.
	 *
	 * @param  object $location Emplacement
	 * @return array|null       ['protocol' => …, 'account' => …], ou null
	 */
	private function openFor($location)
	{
		$account = new MmimailAccount($this->db);
		if ($account->fetch((int) $location->fk_account) <= 0) {
			$this->error = 'Compte introuvable';

			return null;
		}

		// LE garde-fou. Il est ici et pas dans chaque méthode, parce que toutes
		// passent par openFor() avant de toucher au serveur : en ajouter une
		// nouvelle sans ce contrôle est donc impossible par construction.
		//
		// Une boîte en lecture seule ne se fait ni marquer, ni déplacer, ni
		// vider. C'est le réglage par défaut, et celui qu'on garde tant qu'on
		// n'a pas regardé le module travailler.
		if (!$account->allowsWrite()) {
			$this->error = 'Cette boîte est en LECTURE SEULE : le module n\'y modifie rien.'
				.' Pour autoriser les actions (drapeaux, déplacement, corbeille),'
				.' cocher « autoriser l\'écriture » sur la fiche du compte.';

			return null;
		}

		$sync = new MmimailSync($this->db);
		$protocol = $sync->openProtocol($account);
		if ($protocol === null) {
			$this->error = 'Connexion impossible : '.$sync->error;

			return null;
		}

		$info = $protocol->selectFolder((string) $location->folder);
		if ($info === false) {
			$this->error = 'Dossier inaccessible : '.$location->folder;

			return null;
		}
		$uidvalidity = isset($info['uidvalidity']) ? (int) $info['uidvalidity'] : 0;
		if ($uidvalidity > 0 && (int) $location->uidvalidity > 0
			&& $uidvalidity !== (int) $location->uidvalidity) {
			$this->error = 'Les identifiants du dossier ont changé côté serveur :'
				.' action refusée pour ne pas toucher au mauvais message.'
				.' La réconciliation remettra l\'index d\'aplomb.';

			return null;
		}

		return array('protocol' => $protocol, 'account' => $account);
	}

	/**
	 * Pose ou retire un drapeau sur un emplacement.
	 *
	 * @param  User   $user        Utilisateur
	 * @param  int    $fk_location Emplacement
	 * @param  string $flag        Nom court (seen, flagged, …)
	 * @param  bool   $value       Poser (true) ou retirer (false)
	 * @return int                 1 si fait, -1 sinon
	 */
	public function setFlag(User $user, $fk_location, $flag, $value)
	{
		$imap = self::flagToImap($flag);
		$colonne = self::flagToColumn($flag);
		if ($imap === '' || $colonne === '') {
			$this->error = 'Drapeau non géré : '.$flag;

			return -1;
		}

		$location = $this->location($user, $fk_location);
		if ($location === null) {
			return -1;
		}

		$ouvert = $this->openFor($location);
		if ($ouvert === null) {
			return -1;
		}

		// Le serveur d'abord. S'il refuse, la base reste telle quelle.
		$res = $ouvert['protocol']->store(
			array($imap),
			(int) $location->uid,
			(int) $location->uid,
			$value ? '+' : '-',
			true,
			true
		);
		if ($res === false) {
			$this->error = 'Le serveur a refusé le changement de drapeau';

			return -1;
		}

		$sql = "UPDATE ".MAIN_DB_PREFIX."mmimail_location";
		$sql .= " SET ".$colonne." = ".($value ? 1 : 0).", date_checked = '".$this->db->idate(dol_now())."'";
		$sql .= " WHERE rowid = ".(int) $location->rowid;
		if (!$this->db->query($sql)) {
			// Le serveur a pris le changement : le signaler plutôt que de le
			// taire, la prochaine collecte corrigera l'index.
			$this->error = 'Drapeau posé sur le serveur mais index non mis à jour : '.$this->db->lasterror();

			return -1;
		}

		return 1;
	}

	/**
	 * Déplace un emplacement vers un autre dossier de la même boîte.
	 *
	 * @param  User   $user        Utilisateur
	 * @param  int    $fk_location Emplacement
	 * @param  string $destination Dossier de destination
	 * @return int                 1 si fait, -1 sinon
	 */
	public function move(User $user, $fk_location, $destination)
	{
		$destination = trim((string) $destination);
		if ($destination === '') {
			$this->error = 'Destination vide';

			return -1;
		}

		$location = $this->location($user, $fk_location);
		if ($location === null) {
			return -1;
		}
		if ((string) $location->folder === $destination) {
			// Rien à faire, et surtout pas une erreur : l'utilisateur a peut-être
			// cliqué deux fois.
			return 1;
		}

		$ouvert = $this->openFor($location);
		if ($ouvert === null) {
			return -1;
		}

		$res = $ouvert['protocol']->moveMessage(
			$destination,
			(int) $location->uid,
			(int) $location->uid,
			true
		);
		if ($res === false) {
			$this->error = 'Le serveur a refusé le déplacement vers '.$destination;

			return -1;
		}

		// L'UID change en changeant de dossier, et nous ne le connaissons pas :
		// UIDPLUS le renvoie, mais tous les serveurs ne le font pas. On marque
		// donc l'emplacement comme déplacé, et la prochaine collecte du dossier
		// de destination créera le nouvel emplacement avec le bon UID.
		$sql = "UPDATE ".MAIN_DB_PREFIX."mmimail_location";
		$sql .= " SET state = 'moved', date_checked = '".$this->db->idate(dol_now())."'";
		$sql .= " WHERE rowid = ".(int) $location->rowid;
		if (!$this->db->query($sql)) {
			$this->error = 'Message déplacé sur le serveur mais index non mis à jour : '.$this->db->lasterror();

			return -1;
		}

		return 1;
	}

	/**
	 * Met un emplacement à la Corbeille.
	 *
	 * Un déplacement, pas une suppression : le message reste récupérable depuis
	 * n'importe quel client. Si la boîte n'a pas de corbeille connue, on refuse
	 * plutôt que de deviner un nom de dossier.
	 *
	 * @param  User $user        Utilisateur
	 * @param  int  $fk_location Emplacement
	 * @return int               1 si fait, -1 sinon
	 */
	public function trash(User $user, $fk_location)
	{
		$location = $this->location($user, $fk_location);
		if ($location === null) {
			return -1;
		}

		$account = new MmimailAccount($this->db);
		if ($account->fetch((int) $location->fk_account) <= 0) {
			$this->error = 'Compte introuvable';

			return -1;
		}
		$corbeille = trim((string) $account->folder_trash);
		if ($corbeille === '') {
			$this->error = 'Cette boîte n\'a pas de Corbeille identifiée :'
				.' la détecter dans la configuration du compte avant de supprimer.';

			return -1;
		}
		if ((string) $location->folder === $corbeille) {
			// Déjà à la corbeille. On ne va pas plus loin : l'étape suivante
			// serait l'effacement définitif, qui n'est pas de notre ressort.
			$this->error = 'Ce message est déjà dans la Corbeille.'
				.' L\'effacement définitif se fait depuis le client de messagerie.';

			return -1;
		}

		return $this->move($user, $fk_location, $corbeille);
	}
}
