<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/class/mmimailmessage.class.php
 * \ingroup mmimail
 * \brief   Enregistrement d'un message collecté et de ses emplacements (RM3326).
 */

require_once dirname(__FILE__).'/mmimailaddress.class.php';
require_once dirname(__FILE__).'/mmimailtrackid.class.php';

/**
 * Message indexé.
 */
class MmimailMessage
{
	/** @var DoliDB */
	public $db;
	/** @var string */
	public $error = '';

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
	 * Clé de repli quand le message ne porte pas de Message-ID : quelques
	 * clients n'en mettent pas, et deux messages différents ne doivent pas se
	 * confondre pour autant.
	 *
	 * @param  string $from    Adresse d'expéditeur
	 * @param  int    $date    Date du message
	 * @param  string $subject Sujet
	 * @return string          Identifiant de repli
	 */
	public static function fallbackMessageId($from, $date, $subject)
	{
		return 'mmimail-'.sha1($from.'|'.(int) $date.'|'.$subject).'@local';
	}

	/**
	 * Fenêtre de rapprochement, en secondes, pour deux exemplaires du même
	 * message. Les horloges du serveur d'envoi et du client de messagerie ne
	 * sont pas à la seconde près.
	 */
	const DEDUP_WINDOW = 300;

	/**
	 * Empreinte d'un message, indépendante de son Message-ID.
	 *
	 * Le même email peut exister en deux exemplaires avec des identifiants
	 * différents : celui déposé par l'ERP dans les Envoyés, et celui que le
	 * client de messagerie du commercial a gardé de son côté. Ils ont en commun
	 * l'expéditeur, les destinataires, le sujet et la minute d'envoi.
	 *
	 * Le sujet est normalisé (casse, espaces, préfixes Re:/Fwd:) pour résister
	 * aux réécritures des clients de messagerie.
	 *
	 * @param  string $from       Adresse d'expéditeur
	 * @param  array  $recipients Adresses de destinataires
	 * @param  string $subject    Sujet
	 * @param  int    $date       Date d'envoi
	 * @return string             Empreinte (40 caractères)
	 */
	public static function dedupKey($from, $recipients, $subject, $date)
	{
		$normalizedSubject = dol_strtolower(trim((string) $subject));
		$normalizedSubject = preg_replace('/^((re|ref|rép|rep|fwd|fw|tr)\s*:\s*)+/iu', '', $normalizedSubject);
		$normalizedSubject = preg_replace('/\s+/u', ' ', $normalizedSubject);

		$peers = array();
		foreach ((array) $recipients as $one) {
			$email = is_array($one) ? (isset($one['email']) ? $one['email'] : '') : $one;
			$email = MmimailAddress::normalize($email);
			if ($email !== '') {
				$peers[] = $email;
			}
		}
		sort($peers);

		return sha1(dol_strtolower(MmimailAddress::normalize($from)).'|'.implode(',', $peers).'|'.$normalizedSubject);
	}

	/**
	 * Cherche un message déjà enregistré qui serait le même exemplaire, à un
	 * autre identifiant près.
	 *
	 * @param  string $dedupKey Empreinte
	 * @param  int    $date     Date du message
	 * @return int              rowid, ou 0
	 */
	public function findDuplicate($dedupKey, $date)
	{
		if ($dedupKey === '') {
			return 0;
		}
		$sql = "SELECT rowid FROM ".MAIN_DB_PREFIX."mmimail_message";
		$sql .= " WHERE dedup_key = '".$this->db->escape($dedupKey)."'";
		$sql .= " AND date_msg BETWEEN '".$this->db->idate($date - self::DEDUP_WINDOW)."'";
		$sql .= " AND '".$this->db->idate($date + self::DEDUP_WINDOW)."'";
		$sql .= " ORDER BY rowid ASC LIMIT 1";
		$resql = $this->db->query($sql);
		if ($resql && ($obj = $this->db->fetch_object($resql))) {
			return (int) $obj->rowid;
		}

		return 0;
	}

	/**
	 * Enregistre un message et son emplacement.
	 *
	 * Le même message peut arriver par plusieurs boîtes : il n'est stocké
	 * qu'UNE fois, avec autant d'emplacements que de boîtes où on le trouve.
	 *
	 * @param  array $data    Données produites par la collecte : headers,
	 *                        body(text/truncated), attachments[], direction, size
	 * @param  array $location fk_account, folder, uidvalidity, uid, flags[]
	 * @return int            rowid du message (> 0), ou -1 si erreur
	 */
	public function store($data, $location = null)
	{
		$headers = $data['headers'];
		$messageid = $headers['message_id'];
		if ($messageid === '') {
			$messageid = self::fallbackMessageId($headers['from'], $headers['date'], $headers['subject']);
		}

		$this->db->begin();

		$id = $this->fetchIdByMessageId($messageid);
		if ($id < 0) {
			$this->db->rollback();
			return -1;
		}

		if ($id === 0) {
			// Pas le même identifiant, mais peut-être le même message : c'est le
			// cas de l'exemplaire déposé par l'ERP et de celui gardé par le
			// client de messagerie. On rattache alors l'emplacement à la fiche
			// existante au lieu d'en créer une seconde.
			$date = $headers['date'] > 0 ? $headers['date'] : (isset($data['internal_date']) ? (int) $data['internal_date'] : dol_now());
			$dedupKey = self::dedupKey($headers['from'],
				array_merge((array) $headers['to'], (array) $headers['cc']), $headers['subject'], $date);
			$id = $this->findDuplicate($dedupKey, $date);
			if ($id > 0) {
				dol_syslog('MmimailMessage::store exemplaire supplémentaire du message '.$id.' (empreinte '.$dedupKey.')', LOG_DEBUG);
			}
		}

		if ($id === 0) {
			$id = $this->insertMessage($messageid, $headers, $data);
			if ($id <= 0) {
				$this->db->rollback();
				return -1;
			}
		}

		// `$location` à null : le message existe sans exemplaire dans une boîte
		// collectée. C'est le cas des envois repris de l'agenda (RM3347), qui
		// n'ont jamais été déposés en IMAP — mesuré : aucun des 74 051
		// Message-ID de l'agenda ne se retrouve dans les boîtes. L'absence
		// d'emplacement est un état légitime, déjà géré à l'affichage.
		if ($location !== null && $this->upsertLocation($id, $location) < 0) {
			$this->db->rollback();
			return -1;
		}

		$this->db->commit();

		return $id;
	}

	/**
	 * Cherche un message par son Message-ID.
	 *
	 * @param  string $messageid Identifiant
	 * @return int               rowid, 0 si absent, -1 si erreur
	 */
	public function fetchIdByMessageId($messageid)
	{
		$sql = "SELECT rowid FROM ".MAIN_DB_PREFIX."mmimail_message";
		$sql .= " WHERE message_id = '".$this->db->escape($messageid)."'";
		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		$obj = $this->db->fetch_object($resql);

		return $obj ? (int) $obj->rowid : 0;
	}

	/**
	 * Insère le message, son corps, ses destinataires et ses pièces jointes.
	 *
	 * @param  string $messageid Identifiant du message
	 * @param  array  $headers   En-têtes analysés
	 * @param  array  $data      Corps, pièces jointes, sens, taille
	 * @return int               rowid, ou -1 si erreur
	 */
	private function insertMessage($messageid, $headers, $data)
	{
		$addressTool = new MmimailAddress($this->db);
		$senderId = $addressTool->getOrCreate($headers['from'], $headers['from_name']);
		if ($senderId < 0) {
			$this->error = $addressTool->error;
			return -1;
		}

		$date = $headers['date'] > 0 ? $headers['date'] : (isset($data['internal_date']) ? (int) $data['internal_date'] : dol_now());

		$dedupKey = self::dedupKey($headers['from'],
			array_merge((array) $headers['to'], (array) $headers['cc']), $headers['subject'], $date);
		// Le trackid, quand Dolibarr a envoyé le message, dit de quel document
		// il s'agit — même si le relais d'envoi a réécrit tout le corps. Il vient
		// de l'en-tête dédié quand il y est, du Message-ID sinon.
		$trackid = !empty($headers['trackid']) ? $headers['trackid'] : MmimailTrackid::fromMessageId($messageid);

		$sql = "INSERT INTO ".MAIN_DB_PREFIX."mmimail_message";
		$sql .= " (message_id, date_msg, direction, subject, fk_sender_address, in_reply_to, thread_key,";
		$sql .= " dedup_key, trackid, has_attachments, size_bytes, fk_actioncomm, date_creation) VALUES (";
		$sql .= "'".$this->db->escape($messageid)."'";
		$sql .= ", '".$this->db->idate($date)."'";
		$sql .= ", '".$this->db->escape(isset($data['direction']) ? $data['direction'] : 'in')."'";
		$sql .= ", ".($headers['subject'] === '' ? 'NULL' : "'".$this->db->escape(dol_trunc($headers['subject'], 512, 'right', 'UTF-8', 1))."'");
		$sql .= ", ".($senderId > 0 ? (int) $senderId : 'NULL');
		$sql .= ", ".($headers['in_reply_to'] === '' ? 'NULL' : "'".$this->db->escape($headers['in_reply_to'])."'");
		$sql .= ", ".($headers['thread_key'] === '' ? 'NULL' : "'".$this->db->escape($headers['thread_key'])."'");
		$sql .= ", '".$this->db->escape($dedupKey)."'";
		$sql .= ", ".($trackid === '' ? 'NULL' : "'".$this->db->escape($trackid)."'");
		$sql .= ", ".(empty($data['attachments']) ? 0 : 1);
		$sql .= ", ".(int) (isset($data['size']) ? $data['size'] : 0);
		$sql .= ", ".$this->resolveActioncomm($messageid);
		$sql .= ", '".$this->db->idate(dol_now())."')";

		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		$id = (int) $this->db->last_insert_id(MAIN_DB_PREFIX.'mmimail_message');

		// Corps
		$body = isset($data['body']) ? $data['body'] : array('text' => '', 'truncated' => false);
		$sql = "INSERT INTO ".MAIN_DB_PREFIX."mmimail_body (fk_message, body_text, is_truncated) VALUES (";
		$sql .= (int) $id.", '".$this->db->escape($body['text'])."', ".(!empty($body['truncated']) ? 1 : 0).")";
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			return -1;
		}

		// Destinataires
		foreach (array('to' => 'to', 'cc' => 'cc', 'bcc' => 'bcc') as $field => $kind) {
			foreach ((array) $headers[$field] as $one) {
				$addressId = $addressTool->getOrCreate($one['email'], $one['name']);
				if ($addressId <= 0) {
					continue;
				}
				$sql = "INSERT INTO ".MAIN_DB_PREFIX."mmimail_recipient (fk_message, fk_address, kind)";
				$sql .= " VALUES (".(int) $id.", ".(int) $addressId.", '".$this->db->escape($kind)."')";
				// Un même correspondant peut figurer deux fois dans l'en-tête :
				// la clé unique le rejette, ce n'est pas une erreur.
				$this->db->query($sql);
			}
		}

		// Pièces jointes : métadonnées seulement
		foreach ((array) (isset($data['attachments']) ? $data['attachments'] : array()) as $att) {
			$sql = "INSERT INTO ".MAIN_DB_PREFIX."mmimail_attachment (fk_message, filename, mimetype, filesize, part_id) VALUES (";
			$sql .= (int) $id;
			$sql .= ", '".$this->db->escape($att['filename'])."'";
			$sql .= ", '".$this->db->escape($att['mimetype'])."'";
			$sql .= ", ".(int) $att['filesize'];
			$sql .= ", '".$this->db->escape($att['part_id'])."')";
			if (!$this->db->query($sql)) {
				$this->error = $this->db->lasterror();
				return -1;
			}
		}

		return $id;
	}

	/**
	 * Relie le message à l'événement Dolibarr qui l'a envoyé, s'il existe.
	 * Sans cela, un devis envoyé depuis Dolibarr apparaîtrait deux fois sur la
	 * fiche du tiers : une fois en événement, une fois en email collecté.
	 *
	 * @param  string $messageid Identifiant du message
	 * @return string            Identifiant d'événement, ou 'NULL' pour le SQL
	 */
	private function resolveActioncomm($messageid)
	{
		$sql = "SELECT id FROM ".MAIN_DB_PREFIX."actioncomm";
		$sql .= " WHERE email_msgid = '".$this->db->escape($messageid)."'";
		$sql .= " LIMIT 1";
		$resql = $this->db->query($sql);
		if ($resql && ($obj = $this->db->fetch_object($resql))) {
			return (string) (int) $obj->id;
		}

		return 'NULL';
	}

	/**
	 * Crée ou met à jour l'emplacement d'un message dans une boîte.
	 *
	 * @param  int   $fk_message Message
	 * @param  array $location   fk_account, folder, uidvalidity, uid, flags
	 * @return int               1 si OK, -1 si erreur
	 */
	public function upsertLocation($fk_message, $location)
	{
		$flags = isset($location['flags']) ? (array) $location['flags'] : array();
		$lower = array_map('dol_strtolower', $flags);
		$seen = in_array('\\seen', $lower, true) ? 1 : 0;
		$flagged = in_array('\\flagged', $lower, true) ? 1 : 0;
		$answered = in_array('\\answered', $lower, true) ? 1 : 0;
		$draft = in_array('\\draft', $lower, true) ? 1 : 0;

		$sql = "SELECT rowid FROM ".MAIN_DB_PREFIX."mmimail_location";
		$sql .= " WHERE fk_account = ".(int) $location['fk_account'];
		$sql .= " AND folder = '".$this->db->escape($location['folder'])."'";
		$sql .= " AND uidvalidity = ".(int) $location['uidvalidity'];
		$sql .= " AND uid = ".(int) $location['uid'];
		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			return -1;
		}

		$now = "'".$this->db->idate(dol_now())."'";
		if ($obj = $this->db->fetch_object($resql)) {
			$sql = "UPDATE ".MAIN_DB_PREFIX."mmimail_location SET state = 'present'";
			$sql .= ", flag_seen = ".$seen.", flag_flagged = ".$flagged;
			$sql .= ", flag_answered = ".$answered.", flag_draft = ".$draft;
			$sql .= ", date_checked = ".$now;
			$sql .= " WHERE rowid = ".(int) $obj->rowid;
		} else {
			$sql = "INSERT INTO ".MAIN_DB_PREFIX."mmimail_location";
			$sql .= " (fk_message, fk_account, folder, uidvalidity, uid, state, flag_seen, flag_flagged,";
			$sql .= " flag_answered, flag_draft, modseq, date_checked, date_creation) VALUES (";
			$sql .= (int) $fk_message.", ".(int) $location['fk_account'];
			$sql .= ", '".$this->db->escape($location['folder'])."'";
			$sql .= ", ".(int) $location['uidvalidity'].", ".(int) $location['uid'];
			$sql .= ", 'present', ".$seen.", ".$flagged.", ".$answered.", ".$draft;
			$sql .= ", ".(empty($location['modseq']) ? 'NULL' : (int) $location['modseq']);
			$sql .= ", ".$now.", ".$now.")";
		}

		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			return -1;
		}

		return 1;
	}
}
