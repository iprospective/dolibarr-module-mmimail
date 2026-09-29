<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/class/mmimailsync.class.php
 * \ingroup mmimail
 * \brief   Collecte incrémentale des comptes actifs (RM3326).
 *
 * Trois règles non négociables, posées au cahier des charges (RM3217) :
 *  - on ne DÉPLACE rien et on ne marque rien comme lu (tout est lu en PEEK) ;
 *  - on reprend là où l'on s'était arrêté, dossier par dossier ;
 *  - on ne rapatrie JAMAIS le message entier : en-têtes et structure, puis la
 *    seule partie texte (500 Ko de moyenne sur ce parc, l'essentiel en pièces
 *    jointes qui ne sont jamais copiées).
 */

require_once dirname(__FILE__).'/mmimailaccount.class.php';
require_once dirname(__FILE__).'/mmimailprotocol.class.php';
require_once dirname(__FILE__).'/mmimailparser.class.php';
require_once dirname(__FILE__).'/mmimailbodystructure.class.php';
require_once dirname(__FILE__).'/mmimailmessage.class.php';

/**
 * Moteur de collecte.
 */
class MmimailSync
{
	/** @var DoliDB */
	public $db;
	/** @var string */
	public $error = '';
	/** @var string Compte-rendu de la dernière passe */
	public $output = '';
	/** @var array Compteurs de la dernière passe */
	public $stats = array('folders' => 0, 'fetched' => 0, 'stored' => 0, 'skipped' => 0, 'errors' => 0);
	/** @var int Pause entre deux lots, en microsecondes (ménage le serveur) */
	public $sleep_between_batches = 0;
	/** @var bool Mode simulation : lit tout, n'écrit rien en base */
	public $dry_run = false;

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
	 * Point d'entrée de la tâche planifiée : tous les comptes actifs.
	 *
	 * @param  int $limitPerFolder Nombre maximal de messages par dossier (0 = sans limite)
	 * @return int                 0 si OK (convention cron Dolibarr), < 0 sinon
	 */
	public function run($limitPerFolder = 0)
	{
		global $conf;

		$accounts = (new MmimailAccount($this->db))->fetchAll(MmimailAccount::STATE_ACTIVE);
		if (!is_array($accounts)) {
			$this->error = 'Impossible de lister les comptes';
			return -1;
		}

		$error = 0;
		foreach ($accounts as $account) {
			if ($this->syncAccount($account, $limitPerFolder) < 0) {
				$error++;
			}
		}
		$this->output = sprintf('%d compte(s), %d dossier(s), %d message(s) lu(s), %d enregistré(s), %d ignoré(s), %d erreur(s)',
			count($accounts), $this->stats['folders'], $this->stats['fetched'], $this->stats['stored'],
			$this->stats['skipped'], $this->stats['errors']);

		return $error ? -1 : 0;
	}

	/**
	 * Collecte un compte.
	 *
	 * @param  MmimailAccount $account        Compte
	 * @param  int            $limitPerFolder Plafond par dossier
	 * @return int                            1 si OK, -1 sinon
	 */
	public function syncAccount(MmimailAccount $account, $limitPerFolder = 0)
	{
		$protocol = $this->openProtocol($account);
		if ($protocol === null) {
			// Un refus d'authentification suspend le compte : réessayer en
			// boucle ferait bloquer le compte par le serveur.
			if (!$this->dry_run) {
				$account->setSyncState(MmimailAccount::STATE_SUSPENDED, $this->error);
			}
			$this->stats['errors']++;
			return -1;
		}

		$folders = $protocol->folders('', '*');
		$delimiter = '';
		foreach ($folders as $path => $info) {
			if ($delimiter === '' && !empty($info['delimiter'])) {
				$delimiter = $info['delimiter'];
			}
		}
		if ($delimiter !== '' && $account->hierarchy_delimiter !== $delimiter) {
			$account->hierarchy_delimiter = $delimiter;
		}

		$error = 0;
		foreach ($folders as $path => $info) {
			$flags = isset($info['flags']) ? (array) $info['flags'] : array();
			if (in_array('\\Noselect', $flags, true) || in_array('\\NoSelect', $flags, true)) {
				continue;
			}
			if ($account->isFolderExcluded($path, $delimiter)) {
				dol_syslog('MmimailSync: dossier exclu '.$path, LOG_DEBUG);
				continue;
			}
			if ($this->syncFolder($protocol, $account, $path, $limitPerFolder) < 0) {
				$error++;
			}
		}

		$protocol->logout();

		if (!$this->dry_run) {
			$sql = "UPDATE ".MAIN_DB_PREFIX."mmimail_account SET date_last_sync = '".$this->db->idate(dol_now())."'";
			$sql .= " WHERE rowid = ".(int) $account->id;
			$this->db->query($sql);
		}

		return $error ? -1 : 1;
	}

	/**
	 * Ouvre une connexion protocolaire authentifiée.
	 *
	 * @param  MmimailAccount $account Compte
	 * @return MmimailProtocol|null    Protocole connecté, ou null (erreur dans $this->error)
	 */
	public function openProtocol(MmimailAccount $account)
	{
		require_once DOL_DOCUMENT_ROOT.'/includes/webklex/php-imap/vendor/autoload.php';

		$encryption = ($account->imap_encryption && $account->imap_encryption != 'notls') ? $account->imap_encryption : false;
		$protocol = new MmimailProtocol(true, $encryption);
		try {
			$protocol->connect($account->imap_host, (int) $account->imap_port);
			// La librairie retourne false au lieu de lever une exception quand
			// les identifiants sont refusés : sans ce test, la collecte croirait
			// être connectée et ne suspendrait jamais le compte.
			if ($protocol->login($account->imap_login, $account->imap_password) === false) {
				$this->error = 'Identifiants IMAP refusés par '.$account->imap_host;
				dol_syslog('MmimailSync::openProtocol '.$this->error, LOG_ERR);
				return null;
			}
		} catch (Exception $e) {
			$this->error = MmimailConnector::scrubSecret($e->getMessage(), $account->imap_password);
			dol_syslog('MmimailSync::openProtocol '.$this->error, LOG_ERR);
			return null;
		}

		return $protocol;
	}

	/**
	 * Collecte un dossier, en repartant du dernier UID traité.
	 *
	 * @param  MmimailProtocol $protocol Connexion
	 * @param  MmimailAccount  $account  Compte
	 * @param  string          $folder   Dossier
	 * @param  int             $limit    Plafond de messages (0 = sans limite)
	 * @return int                       Nombre de messages enregistrés, ou -1 si erreur
	 */
	public function syncFolder(MmimailProtocol $protocol, MmimailAccount $account, $folder, $limit = 0)
	{
		$this->stats['folders']++;

		// EXAMINE et non SELECT : le dossier est ouvert en lecture seule, le
		// serveur ne peut pas retirer le drapeau \Recent ni marquer quoi que ce soit.
		$info = $protocol->examineFolder($folder);
		if ($info === false) {
			$this->error = 'EXAMINE refusé sur '.$folder;
			$this->stats['errors']++;
			return -1;
		}
		$uidvalidity = (int) (isset($info['uidvalidity']) ? $info['uidvalidity'] : 0);
		$exists = (int) (isset($info['exists']) ? $info['exists'] : 0);

		$state = $this->fetchFolderState($account->id, $folder);
		$lastUid = (int) $state['last_uid'];
		if ($state['uidvalidity'] !== null && (int) $state['uidvalidity'] !== $uidvalidity) {
			// Le serveur a renuméroté le dossier : les UID connus ne valent plus
			// rien, on reprend le dossier depuis le début.
			dol_syslog('MmimailSync: UIDVALIDITY changé sur '.$folder.', resynchronisation complète', LOG_WARNING);
			$lastUid = 0;
		}

		if ($exists === 0) {
			$this->saveFolderState($account->id, $folder, $uidvalidity, $lastUid, $exists, '');
			return 0;
		}

		$batch = (int) getDolGlobalInt('MMIMAIL_FETCH_BATCH', 200);
		if ($batch < 1) {
			$batch = 200;
		}

		// On demande d'abord la LISTE des UID à traiter, puis on va les chercher
		// par lots bornés. Un « FETCH <uid>:* » ouvert ramènerait le dossier
		// entier d'un coup : mémoire imprévisible, et rien n'est enregistré
		// tant que le serveur n'a pas fini de parler.
		try {
			$found = $protocol->search(array('UID '.($lastUid + 1).':*'), true);
		} catch (Exception $e) {
			$this->error = $e->getMessage();
			$this->stats['errors']++;
			$this->saveFolderState($account->id, $folder, $uidvalidity, $lastUid, $exists, $this->error);
			return -1;
		}

		$uids = array();
		foreach ((array) $found as $one) {
			$one = (int) $one;
			// « x:* » renvoie toujours le plus grand UID, même s'il est
			// inférieur à x : c'est au client de filtrer.
			if ($one > $lastUid) {
				$uids[] = $one;
			}
		}
		sort($uids, SORT_NUMERIC);
		if ($limit > 0) {
			$uids = array_slice($uids, 0, $limit);
		}
		if (empty($uids)) {
			$this->saveFolderState($account->id, $folder, $uidvalidity, $lastUid, $exists, '');
			return 0;
		}

		$stored = 0;
		$maxUidSeen = $lastUid;
		// Deux FETCH par lot, et non un seul : demander BODYSTRUCTURE en même
		// temps qu'un autre item derrière lui décale l'analyse des réponses de
		// la librairie dès que la structure est imbriquée (constaté en réel :
		// l'en-tête revenait vide et un morceau de structure servait de clé).
		// Et la structure elle-même se lit BRUTE, puis s'analyse ici : celui de
		// la librairie ne referme pas les listes imbriquées.
		$fields = array('UID', 'FLAGS', 'INTERNALDATE', 'RFC822.SIZE', 'BODY.PEEK[HEADER]');

		foreach (array_chunk($uids, $batch) as $chunk) {
			try {
				$items = $protocol->fetchItems($fields, $chunk, null, true);
				$structures = $protocol->fetchStructureRaw($chunk);
			} catch (Exception $e) {
				$this->error = $e->getMessage();
				$this->stats['errors']++;
				$this->saveFolderState($account->id, $folder, $uidvalidity, $maxUidSeen, $exists, $this->error);
				return -1;
			}
			if (!is_array($items)) {
				break;
			}
			ksort($items, SORT_NUMERIC);

			foreach ($items as $uid => $fieldsOfMessage) {
				$uid = (int) $uid;
				$this->stats['fetched']++;
				if (is_array($structures) && isset($structures[$uid])) {
					$fieldsOfMessage['BODYSTRUCTURE'] = MmimailBodystructure::parseRaw($structures[$uid]);
				}
				$res = $this->storeOne($protocol, $account, $folder, $uidvalidity, $uid, $fieldsOfMessage);
				if ($res > 0) {
					$stored++;
				} elseif ($res < 0) {
					$this->stats['errors']++;
				}
				if ($uid > $maxUidSeen) {
					$maxUidSeen = $uid;
				}
			}

			// L'avancement est enregistré à CHAQUE lot : une interruption ne
			// coûte qu'un lot, jamais tout le dossier.
			$this->saveFolderState($account->id, $folder, $uidvalidity, $maxUidSeen, $exists, '');

			if ($this->sleep_between_batches > 0) {
				usleep($this->sleep_between_batches);
			}
		}

		return $stored;
	}

	/**
	 * Traite un message : en-têtes, partie texte, pièces jointes, écriture.
	 *
	 * @param  MmimailProtocol $protocol    Connexion
	 * @param  MmimailAccount  $account     Compte
	 * @param  string          $folder      Dossier
	 * @param  int             $uidvalidity UIDVALIDITY du dossier
	 * @param  int             $uid         UID du message
	 * @param  array           $fields      Champs renvoyés par le FETCH
	 * @return int                          1 si enregistré, 0 si ignoré, -1 si erreur
	 */
	public function storeOne(MmimailProtocol $protocol, MmimailAccount $account, $folder, $uidvalidity, $uid, $fields)
	{
		$parser = new MmimailParser();

		$rawHeader = self::fieldValue($fields, array('BODY[HEADER]', 'BODY.PEEK[HEADER]', 'RFC822.HEADER'));
		if (!is_string($rawHeader) || trim($rawHeader) === '') {
			$this->stats['skipped']++;
			return 0;
		}
		$headers = $parser->parseHeaders($rawHeader);

		$structure = self::fieldValue($fields, array('BODYSTRUCTURE', 'BODY'));
		$parts = is_array($structure) ? MmimailBodystructure::flatten($structure) : array();
		$bodyPart = MmimailBodystructure::pickBodyPart($parts);
		$attachments = $parser->attachmentsMeta(MmimailBodystructure::attachments($parts, $bodyPart));

		$plain = '';
		$html = '';
		if ($bodyPart !== null) {
			$raw = $this->fetchPart($protocol, $uid, $bodyPart['part_id']);
			$decoded = MmimailBodystructure::decodePart($raw, $bodyPart['encoding']);
			$charset = isset($bodyPart['params']['charset']) ? $bodyPart['params']['charset'] : '';
			$decoded = MmimailParser::toUtf8($decoded, $charset);
			if ($bodyPart['subtype'] === 'html') {
				$html = $decoded;
			} else {
				$plain = $decoded;
			}
		}

		$data = array(
			'headers'       => $headers,
			'body'          => $parser->buildBody($plain, $html),
			'attachments'   => $attachments,
			'direction'     => $this->guessDirection($account, $folder, $headers),
			'size'          => (int) self::fieldValue($fields, array('RFC822.SIZE')),
			'internal_date' => MmimailParser::parseDate((string) self::fieldValue($fields, array('INTERNALDATE'))),
		);

		if ($this->dry_run) {
			return 1;
		}

		$message = new MmimailMessage($this->db);
		$res = $message->store($data, array(
			'fk_account'  => $account->id,
			'folder'      => $folder,
			'uidvalidity' => $uidvalidity,
			'uid'         => $uid,
			'flags'       => (array) self::fieldValue($fields, array('FLAGS')),
		));
		if ($res < 0) {
			$this->error = $message->error;
			dol_syslog('MmimailSync::storeOne '.$this->error, LOG_ERR);
			return -1;
		}
		$this->stats['stored']++;

		return 1;
	}

	/**
	 * Rapatrie UNE partie du message, sans marquer le message comme lu.
	 *
	 * @param  MmimailProtocol $protocol Connexion
	 * @param  int             $uid      UID du message
	 * @param  string          $partId   Numéro de partie (ex. « 1.2 »)
	 * @return string                    Contenu brut, encore encodé
	 */
	public function fetchPart(MmimailProtocol $protocol, $uid, $partId)
	{
		try {
			// Deux précautions, apprises en réel sur Dovecot :
			//  - l'UID est passé en LISTE, jamais en scalaire : avec un seul
			//    message, Webklex attend une ligne qui ne viendra plus et rend
			//    la main au bout du délai du socket (30 s par message) ;
			//  - deux items sont demandés, car le serveur répond « BODY[…] » à
			//    une demande « BODY.PEEK[…] », que Webklex ne rapproche que
			//    dans son mode multi-items.
			$res = $protocol->fetchItems(array('UID', 'BODY.PEEK['.$partId.']'), array((int) $uid), null, true);
		} catch (Exception $e) {
			dol_syslog('MmimailSync::fetchPart '.$e->getMessage(), LOG_WARNING);
			return '';
		}
		if (!is_array($res)) {
			return is_string($res) ? $res : '';
		}
		$fields = isset($res[(int) $uid]) ? $res[(int) $uid] : reset($res);
		if (is_string($fields)) {
			return $fields;
		}
		$value = self::fieldValue((array) $fields, array('BODY['.$partId.']', 'BODY.PEEK['.$partId.']'));

		return is_string($value) ? $value : '';
	}

	/**
	 * Sens du message. Le dossier « Envoyés » tranche ; à défaut, on regarde si
	 * l'expéditeur est l'adresse de la boîte.
	 *
	 * @param  MmimailAccount $account Compte
	 * @param  string         $folder  Dossier
	 * @param  array          $headers En-têtes analysés
	 * @return string                  'in' ou 'out'
	 */
	public function guessDirection(MmimailAccount $account, $folder, $headers)
	{
		$sent = (string) $account->folder_sent;
		if ($sent !== '' && (dol_strtolower($folder) === dol_strtolower($sent)
			|| strpos(dol_strtolower($folder), dol_strtolower($sent).($account->hierarchy_delimiter ?: '/')) === 0)) {
			return 'out';
		}
		if ($headers['from'] !== '' && dol_strtolower($headers['from']) === dol_strtolower((string) $account->email)) {
			return 'out';
		}

		return 'in';
	}

	/**
	 * Valeur d'un champ de FETCH, en essayant plusieurs noms : les serveurs
	 * répondent « BODY[HEADER] » à une demande « BODY.PEEK[HEADER] ».
	 *
	 * @param  array $fields Champs renvoyés
	 * @param  array $names  Noms possibles, par ordre de préférence
	 * @return mixed         Valeur, ou chaîne vide
	 */
	public static function fieldValue($fields, $names)
	{
		if (!is_array($fields)) {
			return '';
		}
		foreach ($names as $name) {
			if (array_key_exists($name, $fields)) {
				return $fields[$name];
			}
		}
		foreach ($names as $name) {
			foreach ($fields as $key => $value) {
				if (dol_strtolower((string) $key) === dol_strtolower($name)) {
					return $value;
				}
			}
		}

		return '';
	}

	/**
	 * État de synchronisation d'un dossier.
	 *
	 * @param  int    $fk_account Compte
	 * @param  string $folder     Dossier
	 * @return array              uidvalidity (null si inconnu), last_uid
	 */
	public function fetchFolderState($fk_account, $folder)
	{
		$sql = "SELECT uidvalidity, last_uid FROM ".MAIN_DB_PREFIX."mmimail_folderstate";
		$sql .= " WHERE fk_account = ".(int) $fk_account." AND folder = '".$this->db->escape($folder)."'";
		$resql = $this->db->query($sql);
		if ($resql && ($obj = $this->db->fetch_object($resql))) {
			return array('uidvalidity' => ($obj->uidvalidity === null ? null : (int) $obj->uidvalidity), 'last_uid' => (int) $obj->last_uid);
		}

		return array('uidvalidity' => null, 'last_uid' => 0);
	}

	/**
	 * Enregistre l'avancement d'un dossier.
	 *
	 * @param  int    $fk_account  Compte
	 * @param  string $folder      Dossier
	 * @param  int    $uidvalidity UIDVALIDITY courant
	 * @param  int    $lastUid     Dernier UID traité
	 * @param  int    $nbMessages  Nombre de messages dans le dossier
	 * @param  string $error       Dernière erreur (chaîne vide si aucune)
	 * @return int                 1 si OK, -1 sinon
	 */
	public function saveFolderState($fk_account, $folder, $uidvalidity, $lastUid, $nbMessages, $error)
	{
		if ($this->dry_run) {
			return 1;
		}

		$state = $this->fetchFolderState($fk_account, $folder);
		$now = "'".$this->db->idate(dol_now())."'";
		if ($state['uidvalidity'] === null && $state['last_uid'] === 0) {
			$sql = "SELECT rowid FROM ".MAIN_DB_PREFIX."mmimail_folderstate WHERE fk_account = ".(int) $fk_account;
			$sql .= " AND folder = '".$this->db->escape($folder)."'";
			$resql = $this->db->query($sql);
			$exists = ($resql && $this->db->fetch_object($resql));
		} else {
			$exists = true;
		}

		if ($exists) {
			$sql = "UPDATE ".MAIN_DB_PREFIX."mmimail_folderstate SET uidvalidity = ".(int) $uidvalidity;
			$sql .= ", last_uid = ".(int) $lastUid.", nb_messages = ".(int) $nbMessages;
			$sql .= ", date_last_sync = ".$now;
			$sql .= ", last_error = ".($error === '' ? 'NULL' : "'".$this->db->escape($error)."'");
			$sql .= " WHERE fk_account = ".(int) $fk_account." AND folder = '".$this->db->escape($folder)."'";
		} else {
			$sql = "INSERT INTO ".MAIN_DB_PREFIX."mmimail_folderstate";
			$sql .= " (fk_account, folder, uidvalidity, last_uid, nb_messages, date_last_sync, last_error) VALUES (";
			$sql .= (int) $fk_account.", '".$this->db->escape($folder)."', ".(int) $uidvalidity;
			$sql .= ", ".(int) $lastUid.", ".(int) $nbMessages.", ".$now;
			$sql .= ", ".($error === '' ? 'NULL' : "'".$this->db->escape($error)."'").")";
		}

		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			return -1;
		}

		return 1;
	}
}
