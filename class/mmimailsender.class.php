<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/class/mmimailsender.class.php
 * \ingroup mmimail
 * \brief   Envois Dolibarr : SMTP du compte de l'expéditeur, dépôt dans ses
 *          Envoyés (sous-dossier de l'année), indexation et rattachement (RM3346).
 *
 * Ce que ce lot change dans le fonctionnement de Dolibarr :
 *  - le message part du serveur SMTP DU COMPTE de l'expéditeur, avec son
 *    adresse, et non d'un relais générique ;
 *  - une copie est déposée dans SES Envoyés, dans le sous-dossier de l'année,
 *    comme le veut le rangement des boîtes du parc ;
 *  - le message est indexé et rattaché à son document d'origine grâce au
 *    trackid — ce qui fonctionne même quand le relais réécrit tous les liens ;
 *  - le contenu ne va plus dans l'agenda : l'événement reste, sans le corps.
 */

require_once dirname(__FILE__).'/mmimailaccount.class.php';
require_once dirname(__FILE__).'/mmimailprotocol.class.php';
require_once dirname(__FILE__).'/mmimailparser.class.php';
require_once dirname(__FILE__).'/mmimailmessage.class.php';
require_once dirname(__FILE__).'/mmimailsync.class.php';
require_once dirname(__FILE__).'/mmimailtrackid.class.php';
require_once dirname(__FILE__).'/mmimailmatcher.class.php';

/**
 * Envoi et archivage d'un email sortant.
 */
class MmimailSender
{
	/** @var DoliDB */
	public $db;
	/** @var string */
	public $error = '';
	/** @var string Dernier dossier de dépôt utilisé */
	public $last_folder = '';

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
	 * Compte de messagerie à utiliser pour un utilisateur.
	 *
	 * Sans compte à son nom, on retombe sur le compte d'expédition désigné
	 * (constante `MMIMAIL_DEFAULT_SEND_ACCOUNT`) : c'est le cas des envois
	 * automatiques, qui n'ont pas d'utilisateur connecté.
	 *
	 * @param  User|null $user Utilisateur, ou null pour un envoi automatique
	 * @return MmimailAccount|null
	 */
	public function accountFor($user)
	{
		$account = new MmimailAccount($this->db);

		if (is_object($user) && $user->id > 0) {
			$sql = "SELECT rowid FROM ".MAIN_DB_PREFIX."mmimail_account";
			$sql .= " WHERE fk_user_owner = ".(int) $user->id;
			$sql .= " AND sync_state <> 'disabled'";
			$sql .= " ORDER BY rowid ASC LIMIT 1";
			$resql = $this->db->query($sql);
			if ($resql && ($obj = $this->db->fetch_object($resql))) {
				return ($account->fetch((int) $obj->rowid) > 0) ? $account : null;
			}
		}

		$fallback = (int) getDolGlobalInt('MMIMAIL_DEFAULT_SEND_ACCOUNT', 0);
		if ($fallback > 0 && $account->fetch($fallback) > 0) {
			return $account;
		}

		return null;
	}

	/**
	 * multismtp dépose-t-il déjà les envois dans les Envoyés ?
	 *
	 * multismtp n'est pas une dépendance de ce module, mais il est souvent
	 * présent et se branche sur le MÊME hook `sendMailAfter`, en lisant la même
	 * table `llx_user2smtp`. Quand son dépôt IMAP est actif et que nous
	 * reprenons les envois, chaque message arrive DEUX FOIS dans Envoyés — et le
	 * second exemplaire porte un autre UID, donc la collecte le prend pour un
	 * message distinct.
	 *
	 * Le défaut serait silencieux : l'envoi part, rien n'échoue, et l'utilisateur
	 * découvre les doublons dans son client. D'où cette détection explicite,
	 * qui vaut mieux qu'une consigne dans une documentation.
	 *
	 * @return bool Vrai si multismtp est actif ET configuré pour déposer
	 */
	public static function multismtpDepositActive()
	{
		return (isModEnabled('multismtp') && getDolGlobalInt('MULTISMTP_IMAP_ENABLED', 0)) ? true : false;
	}

	/**
	 * Applique les paramètres SMTP du compte, le temps de cet envoi.
	 *
	 * On écrit dans la configuration EN MÉMOIRE, jamais en base : deux
	 * utilisateurs peuvent envoyer en même temps, et la configuration globale
	 * n'appartient à personne.
	 *
	 * @param  MmimailAccount $account  Compte
	 * @param  object         $mailfile Objet CMailFile en cours d'envoi
	 * @return int                      1 si appliqué, 0 si le compte n'a pas de SMTP
	 */
	public function applySmtp(MmimailAccount $account, $mailfile = null)
	{
		global $conf;

		if (empty($account->smtp_host)) {
			return 0;
		}

		$conf->global->MAIN_MAIL_SENDMODE = 'smtps';
		$conf->global->MAIN_MAIL_SMTP_SERVER = $account->smtp_host;
		$conf->global->MAIN_MAIL_SMTP_PORT = (int) ($account->smtp_port ?: 465);
		$conf->global->MAIN_MAIL_SMTPS_ID = $account->smtp_login ?: $account->imap_login;
		$conf->global->MAIN_MAIL_SMTPS_PW = $account->smtp_password ?: $account->imap_password;
		$conf->global->MAIN_MAIL_EMAIL_TLS = ($account->smtp_encryption === 'tls') ? 1 : 0;
		$conf->global->MAIN_MAIL_EMAIL_STARTTLS = ($account->smtp_encryption === 'tls') ? 1 : 0;
		$conf->global->MAIN_MAIL_EMAIL_SMTPS_TLS = ($account->smtp_encryption === 'ssl') ? 1 : 0;
		$conf->global->MAIN_MAIL_EMAIL_FROM = $account->email;

		// L'en-tête From est déjà écrit quand ce point est atteint : on le
		// réécrit, sinon le message partirait avec l'adresse générique alors
		// qu'il s'authentifie avec le compte du commercial — et beaucoup de
		// serveurs refusent cette contradiction.
		if (is_object($mailfile) && property_exists($mailfile, 'addr_from')) {
			$label = trim((string) ($account->from_name ?: $account->label));
			$mailfile->addr_from = ($label !== '' ? $label.' <'.$account->email.'>' : '<'.$account->email.'>');
		}

		return 1;
	}

	/**
	 * Reconstitue le message brut tel qu'il a été envoyé, selon le mode d'envoi.
	 *
	 * @param  object $mailfile Objet CMailFile après envoi
	 * @return string           Message RFC 5322 complet, ou chaîne vide
	 */
	public function buildRawMessage($mailfile)
	{
		// Mode SMTP authentifié : la librairie interne sait rendre le message.
		if (!empty($mailfile->smtps) && is_object($mailfile->smtps)
			&& method_exists($mailfile->smtps, 'getHeader') && method_exists($mailfile->smtps, 'getBodyContent')) {
			$header = $mailfile->smtps->getHeader();
			$body = $mailfile->smtps->getBodyContent();
			if (is_string($header) && is_string($body) && trim($header) !== '') {
				return rtrim($header, "\r\n")."\r\n\r\n".$body;
			}
		}

		// Mode swiftmailer : l'objet message sait se sérialiser.
		if (!empty($mailfile->message) && is_object($mailfile->message) && method_exists($mailfile->message, 'toString')) {
			return $mailfile->message->toString();
		}

		// Mode mail() : en-têtes et corps sont deux chaînes.
		if (!empty($mailfile->headers) && is_string($mailfile->headers) && is_string($mailfile->message)) {
			return rtrim($mailfile->headers, "\r\n")."\r\n\r\n".$mailfile->message;
		}

		$this->error = "impossible de reconstituer le message envoyé (mode d'envoi inattendu)";

		return '';
	}

	/**
	 * Dossier de dépôt : les Envoyés du compte, sous-dossier de l'année.
	 *
	 * @param  MmimailProtocol $protocol  Connexion
	 * @param  MmimailAccount  $account   Compte
	 * @param  int             $timestamp Date d'envoi
	 * @return string                     Chemin du dossier, ou chaîne vide
	 */
	public function resolveSentFolder(MmimailProtocol $protocol, MmimailAccount $account, $timestamp)
	{
		$sent = (string) $account->folder_sent;
		if ($sent === '') {
			// Le dossier spécial n'a pas encore été détecté : on le cherche,
			// plutôt que de deviner un nom (« Sent », « Éléments envoyés »…).
			foreach ($protocol->folders('', '*') as $path => $info) {
				$flags = isset($info['flags']) ? (array) $info['flags'] : array();
				foreach ($flags as $flag) {
					if (dol_strtolower($flag) === '\\sent') {
						$sent = $path;
						break 2;
					}
				}
			}
		}
		if ($sent === '') {
			$this->error = "dossier « Envoyés » introuvable sur ce compte";
			return '';
		}

		$delimiter = $account->hierarchy_delimiter ?: '/';
		$target = $sent.$delimiter.dol_print_date($timestamp, '%Y');

		$existing = $protocol->folders('', '*');
		if (!isset($existing[$target])) {
			// Le sous-dossier de l'année n'existe pas encore : janvier arrive
			// une fois par an, et il ne faut pas que l'envoi échoue ce jour-là.
			$protocol->createFolder($target);
			$existing = $protocol->folders('', '*');
			if (!isset($existing[$target])) {
				dol_syslog('MmimailSender: création de '.$target.' impossible, dépôt dans '.$sent, LOG_WARNING);
				$target = $sent;
			}
		}

		return $target;
	}

	/**
	 * Dépose le message envoyé dans les Envoyés du compte, puis l'indexe et le
	 * rattache à son document.
	 *
	 * @param  MmimailAccount $account  Compte de l'expéditeur
	 * @param  object         $mailfile Objet CMailFile après envoi
	 * @return int                      rowid du message indexé, 0 si rien fait, -1 si erreur
	 */
	public function archiveSentMessage(MmimailAccount $account, $mailfile)
	{
		// Même règle que pour les actions : une boîte en lecture seule ne reçoit
		// pas de dépôt. L'envoi part quand même — ce n'est pas au module de
		// décider qu'un email ne doit pas sortir — mais il n'écrit pas dans les
		// Envoyés de quelqu'un qui ne l'a pas autorisé.
		if (!$account->allowsWrite()) {
			$this->error = 'Boîte en lecture seule : aucun dépôt dans les Envoyés.';

			return -1;
		}
		$raw = $this->buildRawMessage($mailfile);
		if ($raw === '') {
			return -1;
		}

		$sync = new MmimailSync($this->db);
		$protocol = $sync->openProtocol($account);
		if ($protocol === null) {
			$this->error = $sync->error;
			return -1;
		}

		$now = dol_now();
		$folder = $this->resolveSentFolder($protocol, $account, $now);
		if ($folder === '') {
			$protocol->logout();
			return -1;
		}
		$this->last_folder = $folder;

		// Un message qu'on vient d'envoyer n'est pas « non lu ».
		$appended = $protocol->appendMessage($folder, $raw, array('\\Seen'));
		if ($appended === false) {
			$this->error = "dépôt dans « ".$folder." » refusé par le serveur";
			$protocol->logout();
			return -1;
		}

		// Indexation immédiate : l'utilisateur doit voir son envoi tout de suite,
		// sans attendre le prochain passage de la collecte.
		$parser = new MmimailParser();
		$split = preg_split("/\r?\n\r?\n/", $raw, 2);
		$headers = $parser->parseHeaders($split[0]);
		$bodyRaw = isset($split[1]) ? $split[1] : '';

		$info = $protocol->examineFolder($folder);
		$uidvalidity = (int) (isset($info['uidvalidity']) ? $info['uidvalidity'] : 0);
		$uid = 0;
		if ($headers['message_id'] !== '') {
			$search = $protocol->search(array('HEADER Message-ID "'.$headers['message_id'].'"'), true);
			if (is_array($search) && !empty($search)) {
				$uid = (int) end($search);
			}
		}
		$protocol->logout();

		$data = array(
			'headers'     => $headers,
			'body'        => $parser->buildBody(strip_tags($bodyRaw) === $bodyRaw ? $bodyRaw : '', $bodyRaw),
			'attachments' => array(),
			'direction'   => 'out',
			'size'        => strlen($raw),
		);

		$message = new MmimailMessage($this->db);
		$id = $message->store($data, array('fk_account' => $account->id, 'folder' => $folder,
			'uidvalidity' => $uidvalidity, 'uid' => $uid, 'flags' => array('\\Seen')));
		if ($id < 0) {
			$this->error = $message->error;
			return -1;
		}

		$this->linkToObject($id, $mailfile, $headers);

		return $id;
	}

	/**
	 * Rattache le message indexé à son document et à ses correspondants.
	 *
	 * @param  int    $fk_message Message indexé
	 * @param  object $mailfile   Objet CMailFile
	 * @param  array  $headers    En-têtes analysés
	 * @return void
	 */
	public function linkToObject($fk_message, $mailfile, $headers)
	{
		$matcher = new MmimailMatcher($this->db);

		// Le document, d'abord : c'est le trackid qui le dit, et lui ne dépend
		// ni du sujet ni du corps — donc il survit à la réécriture des liens.
		$trackid = !empty($mailfile->trackid) ? $mailfile->trackid : MmimailTrackid::fromMessageId($headers['message_id']);
		$target = MmimailTrackid::parse($trackid);
		if ($target !== null && in_array($target['element_type'], array('propal', 'commande', 'facture',
			'order_supplier', 'invoice_supplier', 'supplier_proposal', 'shipping', 'ticket', 'projet'), true)) {
			$sql = "INSERT IGNORE INTO ".MAIN_DB_PREFIX."mmimail_message_link";
			$sql .= " (fk_message, element_type, fk_element, matched_by, date_creation) VALUES (";
			$sql .= (int) $fk_message.", '".$this->db->escape($target['element_type'])."'";
			$sql .= ", ".(int) $target['fk_element'].", 'trackid', '".$this->db->idate(dol_now())."')";
			$this->db->query($sql);
		}
		if ($trackid !== '' && $target !== null) {
			$sql = "UPDATE ".MAIN_DB_PREFIX."mmimail_message SET trackid = '".$this->db->escape($trackid)."'";
			$sql .= " WHERE rowid = ".(int) $fk_message." AND (trackid IS NULL OR trackid = '')";
			$this->db->query($sql);
		}

		// Puis les correspondants, par les adresses déjà reliées aux fiches.
		$matcher->rematchAll(dol_now() - 86400);
	}

	/**
	 * Vide le contenu de l'événement d'agenda créé pour cet email.
	 *
	 * L'événement reste — c'est lui qui porte le lien vers le devis ou la
	 * facture dans les écrans de Dolibarr — mais son corps n'a plus de raison
	 * d'être en base : il vit désormais dans mmimail, et ses pièces jointes sur
	 * le serveur de messagerie.
	 *
	 * @param  int    $fk_actioncomm Événement
	 * @param  int    $fk_message    Message indexé correspondant
	 * @return int                   1 si vidé, 0 si rien à faire, -1 si erreur
	 */
	public function stripActioncommContent($fk_actioncomm, $fk_message)
	{
		if ($fk_actioncomm <= 0 || $fk_message <= 0) {
			return 0;
		}

		$sql = "UPDATE ".MAIN_DB_PREFIX."actioncomm SET note = NULL";
		$sql .= " WHERE id = ".(int) $fk_actioncomm;
		$sql .= " AND email_msgid IS NOT NULL";
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			return -1;
		}

		$sql = "UPDATE ".MAIN_DB_PREFIX."mmimail_message SET fk_actioncomm = ".(int) $fk_actioncomm;
		$sql .= " WHERE rowid = ".(int) $fk_message;
		$this->db->query($sql);

		return 1;
	}
}
