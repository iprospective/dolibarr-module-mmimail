<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/class/mmimaillive.class.php
 * \ingroup mmimail
 * \brief   Vue « live » : lire la boîte en IMAP, croiser avec l'index (RM4099).
 *
 * Le webmail ordinaire lit l'INDEX : il ne montre donc que ce qui a été
 * collecté. En mode « liés seulement », tout ce qui n'est pas rattaché à un
 * tiers reste invisible — y compris le prospect dont on voudrait justement
 * créer la fiche.
 *
 * Cette vue fait l'inverse : elle lit le DOSSIER, en direct, et marque ensuite
 * chaque message selon qu'il est dans l'index ou non. C'est elle qui répond à
 * la question « quels correspondants ne connais-je pas encore ? », et c'est
 * depuis elle qu'on déclare un domaine ou qu'on crée un tiers.
 *
 * Elle ne stocke RIEN. Aucun message n'entre dans l'index parce qu'on l'a
 * regardé ici, et aucun drapeau n'est posé — la lecture passe par `EXAMINE` et
 * `BODY.PEEK`.
 */

dol_include_once('/mmimail/class/mmimailaccount.class.php');
dol_include_once('/mmimail/class/mmimailsync.class.php');
dol_include_once('/mmimail/class/mmimailparser.class.php');
dol_include_once('/mmimail/class/mmimaildomain.class.php');

/**
 * Lecture directe d'un dossier IMAP, croisée avec l'index.
 */
dol_include_once('/mmimail/class/mmimailmatcher.class.php');

class MmimailLive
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
	 * @var int Nombre total de messages dans le dossier, côté serveur
	 */
	public $total = 0;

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
	 * Les UID à afficher pour une page donnée, les plus récents d'abord.
	 *
	 * Fonction pure, pour qu'elle se teste sans serveur. On pagine sur la
	 * POSITION dans le dossier et non sur l'UID : les UID ont des trous (les
	 * messages effacés en laissent), donc « UID 100 à 150 » ne donne pas
	 * cinquante messages, alors que « les cinquante derniers » en donne
	 * toujours cinquante.
	 *
	 * @param  int $exists Nombre de messages dans le dossier
	 * @param  int $page   Page, à partir de 0
	 * @param  int $limit  Taille de page
	 * @return array       ['from' => int, 'to' => int] positions, ou vide
	 */
	public static function windowFor($exists, $page = 0, $limit = 50)
	{
		$exists = max(0, (int) $exists);
		$limit = max(1, (int) $limit);
		$page = max(0, (int) $page);
		if ($exists === 0) {
			return array();
		}

		// Les plus récents d'abord : la page 0 est la FIN du dossier.
		$haut = $exists - ($page * $limit);
		if ($haut <= 0) {
			return array();
		}
		$bas = max(1, $haut - $limit + 1);

		return array('from' => $bas, 'to' => $haut);
	}

	/**
	 * Lit une page d'un dossier, en direct, et la croise avec l'index.
	 *
	 * @param  MmimailAccount $account Compte
	 * @param  string         $folder  Dossier
	 * @param  int            $page    Page, à partir de 0
	 * @param  int            $limit   Taille de page
	 * @return array|null              Lignes, ou null si le dossier est illisible
	 */
	public function page(MmimailAccount $account, $folder, $page = 0, $limit = 50)
	{
		$sync = new MmimailSync($this->db);
		$protocol = $sync->openProtocol($account);
		if ($protocol === null) {
			$this->error = 'Connexion impossible : '.$sync->error;

			return null;
		}

		// EXAMINE et non SELECT : le dossier est ouvert en lecture seule, le
		// serveur ne peut pas retirer le drapeau \Recent.
		$info = $protocol->examineFolder($folder);
		if ($info === false) {
			$this->error = 'Dossier inaccessible : '.$folder;

			return null;
		}
		$this->total = isset($info['exists']) ? (int) $info['exists'] : 0;
		$uidvalidity = isset($info['uidvalidity']) ? (int) $info['uidvalidity'] : 0;

		$fenetre = self::windowFor($this->total, $page, $limit);
		if (empty($fenetre)) {
			return array();
		}

		// BODY.PEEK : les en-têtes seuls, et sans marquer le message comme lu.
		$champs = array('UID', 'FLAGS', 'INTERNALDATE', 'RFC822.SIZE', 'BODY.PEEK[HEADER]');
		try {
			$items = $protocol->fetchItems($champs, $fenetre['from'], $fenetre['to'], false);
		} catch (Exception $e) {
			$this->error = $e->getMessage();

			return null;
		}
		if (!is_array($items)) {
			return array();
		}

		// Ce que l'index sait déjà de ce dossier, en UNE requête : interroger
		// message par message ferait cinquante allers-retours par page.
		$uids = array();
		foreach ($items as $ligne) {
			$u = (int) MmimailSync::fieldValue(is_array($ligne) ? $ligne : array(), array('UID'));
			if ($u > 0) {
				$uids[] = $u;
			}
		}
		$connus = $this->indexedUids($account, $folder, $uidvalidity, $uids);

		$dom = new MmimailDomain($this->db);
		$declares = $dom->all();

		$out = array();
		foreach ($items as $ligne) {
			$champsLigne = is_array($ligne) ? $ligne : array();
			$uid = (int) MmimailSync::fieldValue($champsLigne, array('UID'));
			if ($uid <= 0) {
				continue;
			}
			$brut = (string) MmimailSync::fieldValue($champsLigne,
				array('BODY[HEADER]', 'BODY.PEEK[HEADER]', 'RFC822.HEADER'));
			$entetes = MmimailParser::foldHeaders($brut);

			$expediteur = MmimailParser::parseAddress(
				(string) MmimailParser::headerValue($entetes, 'from'));
			$email = isset($expediteur['email']) ? strtolower((string) $expediteur['email']) : '';

			$out[] = array(
				'uid'       => $uid,
				'date'      => MmimailParser::parseDate((string) MmimailSync::fieldValue($champsLigne, array('INTERNALDATE'))),
				'subject'   => MmimailParser::decodeMimeHeader((string) MmimailParser::headerValue($entetes, 'subject')),
				'from_name' => isset($expediteur['name']) ? (string) $expediteur['name'] : '',
				'from'      => $email,
				'size'      => (int) MmimailSync::fieldValue($champsLigne, array('RFC822.SIZE')),
				'seen'      => in_array('\\Seen', (array) MmimailSync::fieldValue($champsLigne, array('FLAGS')), true),
				'indexed'   => isset($connus[$uid]) ? (int) $connus[$uid] : 0,
				// À quoi cette adresse est-elle rattachée, s'il y a lieu ?
				'linked'    => $email !== '' ? $this->linkOf($email) : array(),
				// Un domaine déclaré couvre-t-il déjà cette adresse ?
				'domain_soc' => $email !== '' ? MmimailDomain::resolve($email, $declares, false) : 0,
			);
		}

		// Les plus récents d'abord, comme dans n'importe quel client.
		usort($out, function ($a, $b) {
			return $b['uid'] - $a['uid'];
		});

		return $out;
	}

	/**
	 * Les UID de ce dossier déjà présents dans l'index.
	 *
	 * @param  MmimailAccount $account     Compte
	 * @param  string         $folder      Dossier
	 * @param  int            $uidvalidity UIDVALIDITY
	 * @param  array          $uids        UID à chercher
	 * @return array                        uid => fk_message
	 */
	private function indexedUids(MmimailAccount $account, $folder, $uidvalidity, $uids)
	{
		$out = array();
		$propres = array();
		foreach ((array) $uids as $u) {
			if ((int) $u > 0) {
				$propres[] = (int) $u;
			}
		}
		if (empty($propres)) {
			return $out;
		}

		$sql = "SELECT uid, fk_message FROM ".MAIN_DB_PREFIX."mmimail_location";
		$sql .= " WHERE fk_account = ".((int) $account->id);
		$sql .= " AND folder = '".$this->db->escape($folder)."'";
		if ((int) $uidvalidity > 0) {
			$sql .= " AND uidvalidity = ".((int) $uidvalidity);
		}
		$sql .= " AND uid IN (".implode(',', $propres).")";
		$resql = $this->db->query($sql);
		while ($resql && ($o = $this->db->fetch_object($resql))) {
			$out[(int) $o->uid] = (int) $o->fk_message;
		}

		return $out;
	}

	/**
	 * À quelles fiches Dolibarr cette adresse est-elle rattachée ?
	 *
	 * @param  string $email Adresse
	 * @return array         Lignes ['element_type' =>, 'fk_element' =>]
	 */
	private function linkOf($email)
	{
		$out = array();
		$sql = "SELECT l.element_type, l.fk_element FROM ".MAIN_DB_PREFIX."mmimail_address_link l";
		$sql .= " INNER JOIN ".MAIN_DB_PREFIX."mmimail_address a ON a.rowid = l.fk_address";
		$sql .= " WHERE a.email = '".$this->db->escape(strtolower($email))."'";
		$sql .= " AND l.element_type IN ('societe', 'socpeople')";
		$resql = $this->db->query($sql);
		while ($resql && ($o = $this->db->fetch_object($resql))) {
			$out[] = array('element_type' => (string) $o->element_type, 'fk_element' => (int) $o->fk_element);
		}

		return $out;
	}

	/**
	 * Les correspondants inconnus d'une page, regroupés par domaine.
	 *
	 * C'est la réponse à « qui ne connais-je pas encore ». Le tri se fait par
	 * nombre d'adresses DISTINCTES du domaine et non par nombre de messages :
	 * une entreprise se reconnaît à ce que plusieurs personnes y écrivent,
	 * tandis qu'une plateforme envoie mille messages depuis une seule adresse.
	 *
	 * Fonction pure.
	 *
	 * @param  array $lignes Sortie de page()
	 * @return array         domaine => ['adresses' => [...], 'messages' => int]
	 */
	public static function unknownByDomain($lignes)
	{
		$out = array();
		foreach ((array) $lignes as $l) {
			if (!empty($l['linked']) || !empty($l['domain_soc'])) {
				continue;
			}
			$email = isset($l['from']) ? (string) $l['from'] : '';
			$domaine = MmimailDomain::domainOf($email);
			// Ni les domaines de l'entreprise, ni les grandes messageries (gmail.com,
			// orange.fr…) ne sont « à déclarer » : aucun n'appartient à un tiers (RM4272).
			if ($domaine === '' || MmimailDomain::isOwn($domaine) || MmimailMatcher::isPublicDomain($domaine)) {
				continue;
			}
			if (!isset($out[$domaine])) {
				$out[$domaine] = array('adresses' => array(), 'messages' => 0);
			}
			$out[$domaine]['adresses'][$email] = true;
			$out[$domaine]['messages']++;
		}
		foreach ($out as $d => $v) {
			$out[$d]['adresses'] = array_keys($v['adresses']);
		}
		uasort($out, function ($a, $b) {
			$diff = count($b['adresses']) - count($a['adresses']);

			return $diff !== 0 ? $diff : ($b['messages'] - $a['messages']);
		});

		return $out;
	}
}
