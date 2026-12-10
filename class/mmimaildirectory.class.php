<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/class/mmimaildirectory.class.php
 * \ingroup mmimail
 * \brief   Carnet d'adresses : chercher dans Dolibarr, créer un contact (RM3336).
 *
 * Le carnet d'adresses du webmail n'est pas une table de plus : c'est Dolibarr
 * lui-même. Chercher « dur » doit proposer le contact Durand, le tiers Durand
 * SARL et l'utilisateur Durand, chacun avec de quoi les distinguer — sans quoi
 * on choisit au hasard entre trois lignes homonymes.
 *
 * La création d'un contact depuis une adresse inconnue est l'autre moitié : on
 * voit un email dans la vue live, on crée la fiche, et le message entre dans
 * l'index à la collecte suivante.
 */

dol_include_once('/mmimail/class/mmimaildomain.class.php');

/**
 * Recherche et création dans le carnet Dolibarr.
 */
class MmimailDirectory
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
	 * Constructeur.
	 *
	 * @param DoliDB $db Base
	 */
	public function __construct(DoliDB $db)
	{
		$this->db = $db;
	}

	/**
	 * Cherche des destinataires dans Dolibarr.
	 *
	 * Trois sources, dans cet ordre de pertinence : les contacts (une personne,
	 * c'est à elle qu'on écrit), les tiers (une adresse générique de société) et
	 * les utilisateurs internes.
	 *
	 * Chaque résultat porte de quoi le DISTINGUER : un contact affiche le nom de
	 * son tiers, un tiers son code client. Trois lignes « Durand » sans
	 * qualificatif obligeraient à choisir au hasard.
	 *
	 * @param  string $terme  Ce que l'utilisateur tape
	 * @param  int    $limite Nombre maximal de résultats par source
	 * @return array          Lignes ['email' =>, 'label' =>, 'type' =>, 'id' =>, 'hint' =>]
	 */
	public function search($terme, $limite = 10)
	{
		$terme = trim((string) $terme);
		// Sous deux caractères, toute la base remonterait : on ne cherche pas.
		if (strlen($terme) < 2) {
			return array();
		}
		$like = "'%".$this->db->escape($terme)."%'";
		$limite = max(1, min(50, (int) $limite));
		$out = array();

		// 1. Les contacts — une personne, avec le tiers dont elle dépend.
		$sql = "SELECT c.rowid, c.lastname, c.firstname, c.email, c.poste, s.nom AS societe";
		$sql .= " FROM ".MAIN_DB_PREFIX."socpeople c";
		$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."societe s ON s.rowid = c.fk_soc";
		$sql .= " WHERE c.email IS NOT NULL AND c.email <> ''";
		$sql .= " AND (c.lastname LIKE ".$like." OR c.firstname LIKE ".$like." OR c.email LIKE ".$like.")";
		$sql .= " ORDER BY c.lastname";
		$sql .= $this->db->plimit($limite, 0);
		$resql = $this->db->query($sql);
		while ($resql && ($o = $this->db->fetch_object($resql))) {
			$nom = trim((string) $o->firstname.' '.(string) $o->lastname);
			$out[] = array(
				'email' => strtolower((string) $o->email),
				'label' => ($nom !== '' ? $nom : (string) $o->email),
				'type' => 'socpeople',
				'id' => (int) $o->rowid,
				// Ce qui permet de choisir : la société, et la fonction.
				'hint' => trim(((string) $o->societe !== '' ? (string) $o->societe : '')
					.((string) $o->poste !== '' ? ' — '.(string) $o->poste : '')),
			);
		}

		// 2. Les tiers — une adresse générique de société.
		$sql = "SELECT s.rowid, s.nom, s.email, s.code_client";
		$sql .= " FROM ".MAIN_DB_PREFIX."societe s";
		$sql .= " WHERE s.email IS NOT NULL AND s.email <> ''";
		$sql .= " AND (s.nom LIKE ".$like." OR s.email LIKE ".$like.")";
		$sql .= " ORDER BY s.nom";
		$sql .= $this->db->plimit($limite, 0);
		$resql = $this->db->query($sql);
		while ($resql && ($o = $this->db->fetch_object($resql))) {
			$out[] = array(
				'email' => strtolower((string) $o->email),
				'label' => (string) $o->nom,
				'type' => 'societe',
				'id' => (int) $o->rowid,
				'hint' => (string) $o->code_client,
			);
		}

		// 3. Les utilisateurs internes, pour écrire à un collègue.
		$sql = "SELECT u.rowid, u.lastname, u.firstname, u.email, u.job";
		$sql .= " FROM ".MAIN_DB_PREFIX."user u";
		$sql .= " WHERE u.email IS NOT NULL AND u.email <> '' AND u.statut = 1";
		$sql .= " AND (u.lastname LIKE ".$like." OR u.firstname LIKE ".$like." OR u.email LIKE ".$like.")";
		$sql .= " ORDER BY u.lastname";
		$sql .= $this->db->plimit($limite, 0);
		$resql = $this->db->query($sql);
		while ($resql && ($o = $this->db->fetch_object($resql))) {
			$nom = trim((string) $o->firstname.' '.(string) $o->lastname);
			$out[] = array(
				'email' => strtolower((string) $o->email),
				'label' => ($nom !== '' ? $nom : (string) $o->email),
				'type' => 'user',
				'id' => (int) $o->rowid,
				'hint' => (string) $o->job,
			);
		}

		return self::dedupe($out);
	}

	/**
	 * Retire les doublons d'adresse, en gardant le plus pertinent.
	 *
	 * Une même adresse peut être sur un contact ET sur son tiers. On garde le
	 * contact : écrire à une personne vaut mieux qu'écrire à une société.
	 *
	 * Fonction pure.
	 *
	 * @param  array $lignes Résultats
	 * @return array         Résultats sans doublon d'adresse
	 */
	public static function dedupe($lignes)
	{
		$rang = array('socpeople' => 0, 'user' => 1, 'societe' => 2);
		$parEmail = array();
		foreach ((array) $lignes as $l) {
			$email = isset($l['email']) ? strtolower(trim((string) $l['email'])) : '';
			if ($email === '') {
				continue;
			}
			$type = isset($l['type']) ? (string) $l['type'] : 'societe';
			$poids = isset($rang[$type]) ? $rang[$type] : 9;
			if (!isset($parEmail[$email]) || $poids < $parEmail[$email]['_poids']) {
				$l['_poids'] = $poids;
				$parEmail[$email] = $l;
			}
		}
		$out = array();
		foreach ($parEmail as $l) {
			unset($l['_poids']);
			$out[] = $l;
		}

		return $out;
	}

	/**
	 * À quel tiers rattacher un nouveau contact, d'après son adresse ?
	 *
	 * Le domaine déclaré (RM4098) donne la réponse quand il y en a une, ce qui
	 * évite de choisir le tiers à la main dans une liste de plusieurs centaines.
	 *
	 * @param  string $email Adresse
	 * @return int           Identifiant du tiers, ou 0
	 */
	public function guessThirdparty($email)
	{
		$dom = new MmimailDomain($this->db);

		return MmimailDomain::resolve($email, $dom->all(), false);
	}

	/**
	 * Le nom et le prénom déduits d'une adresse et de son libellé.
	 *
	 * Fonction pure. On préfère toujours le libellé de l'en-tête — « Jean
	 * Dupont » — à ce qu'on devine de la partie locale. Faute de libellé,
	 * « jean.dupont@x.fr » donne « Jean Dupont », ce qui est mieux que de
	 * laisser le champ vide et bien plus souvent juste que faux.
	 *
	 * @param  string $email   Adresse
	 * @param  string $libelle Libellé de l'en-tête, s'il y en a
	 * @return array           ['firstname' =>, 'lastname' =>]
	 */
	public static function nameFrom($email, $libelle = '')
	{
		$libelle = trim((string) $libelle);
		if ($libelle !== '' && strpos($libelle, '@') === false) {
			// « Dupont, Jean » : les clients écrivent aussi dans cet ordre.
			if (strpos($libelle, ',') !== false) {
				$parts = array_map('trim', explode(',', $libelle, 2));

				return array('firstname' => $parts[1], 'lastname' => $parts[0]);
			}
			$mots = preg_split('/\s+/', $libelle);
			if (count($mots) >= 2) {
				$nom = array_pop($mots);

				return array('firstname' => implode(' ', $mots), 'lastname' => $nom);
			}

			return array('firstname' => '', 'lastname' => $libelle);
		}

		// Pas de libellé : la partie locale de l'adresse.
		$local = (string) $email;
		if (strpos($local, '@') !== false) {
			$local = substr($local, 0, strpos($local, '@'));
		}
		$local = str_replace(array('.', '_', '-', '+'), ' ', $local);
		// Un chiffre ou une suite sans séparateur ne donne rien de lisible :
		// mieux vaut un champ vide qu'un nom inventé.
		if ($local === '' || preg_match('/^\d+$/', $local)) {
			return array('firstname' => '', 'lastname' => '');
		}
		$mots = array_values(array_filter(preg_split('/\s+/', $local)));
		$mots = array_map(function ($m) {
			return function_exists('mb_convert_case')
				? mb_convert_case($m, MB_CASE_TITLE, 'UTF-8') : ucfirst($m);
		}, $mots);
		if (count($mots) >= 2) {
			$nom = array_pop($mots);

			return array('firstname' => implode(' ', $mots), 'lastname' => $nom);
		}

		return array('firstname' => '', 'lastname' => isset($mots[0]) ? $mots[0] : '');
	}

	/**
	 * Crée un contact Dolibarr depuis une adresse.
	 *
	 * @param  User   $user    Utilisateur
	 * @param  string $email   Adresse
	 * @param  string $libelle Libellé de l'en-tête
	 * @param  int    $fk_soc  Tiers, 0 pour le deviner
	 * @return int             Identifiant créé, ou -1
	 */
	public function createContact(User $user, $email, $libelle = '', $fk_soc = 0)
	{
		$email = strtolower(trim((string) $email));
		if ($email === '' || strpos($email, '@') === false) {
			$this->error = 'Adresse inexploitable : '.$email;

			return -1;
		}

		// Un contact portant déjà cette adresse ? On ne duplique pas — c'est un
		// critère explicite du ticket, et des fiches en double sur la même
		// adresse rendent le rattachement arbitraire.
		$sql = "SELECT rowid FROM ".MAIN_DB_PREFIX."socpeople";
		$sql .= " WHERE LOWER(email) = '".$this->db->escape($email)."'";
		$resql = $this->db->query($sql);
		if ($resql && ($o = $this->db->fetch_object($resql))) {
			$this->error = 'Un contact porte déjà cette adresse (n° '.((int) $o->rowid).').';

			return -1;
		}

		if ((int) $fk_soc <= 0) {
			$fk_soc = $this->guessThirdparty($email);
		}

		require_once DOL_DOCUMENT_ROOT.'/contact/class/contact.class.php';
		$contact = new Contact($this->db);
		$noms = self::nameFrom($email, $libelle);
		$contact->lastname = $noms['lastname'] !== '' ? $noms['lastname'] : $email;
		$contact->firstname = $noms['firstname'];
		$contact->email = $email;
		if ((int) $fk_soc > 0) {
			$contact->socid = (int) $fk_soc;
		}
		$contact->statut = 1;

		$res = $contact->create($user);
		if ($res <= 0) {
			$this->error = $contact->error ?: implode(', ', (array) $contact->errors);

			return -1;
		}

		return (int) $res;
	}
}
