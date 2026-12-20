<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/class/actions_mmimail.class.php
 * \ingroup mmimail
 * \brief   mmimail en tant que FOURNISSEUR d'échanges (RM3332).
 *
 * Le module ne dessine pas la liste des échanges : il y dépose ses emails par
 * le hook `addExchangeRows`, exactement comme le feront les modules SMS et
 * téléphonie. C'est ce qui permet à l'onglet « Échanges » d'accueillir d'autres
 * canaux sans qu'aucune ligne de ce module ne bouge.
 */

/**
 * Gestionnaire de hooks du module.
 */
class ActionsMmimail
{
	/** @var DoliDB */
	public $db;
	/** @var array Résultats rendus au gestionnaire de hooks */
	public $results = array();
	/** @var string */
	public $resprints = '';
	/** @var int Ordre d'exécution entre modules (défaut Dolibarr) */
	public $priority = 50;
	/** @var string */
	public $error = '';

	/**
	 * Constructeur
	 *
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * Avant envoi : le message part du SMTP du compte de l'expéditeur.
	 *
	 * @param  array       $parameters  Paramètres du hook
	 * @param  object      $object      Objet CMailFile en cours d'envoi
	 * @param  string      $action      Action courante
	 * @param  HookManager $hookmanager Gestionnaire de hooks
	 * @return int                      0 si OK
	 */
	public function sendMail($parameters, &$object, &$action, $hookmanager)
	{
		global $user;

		if (!isModEnabled('mmimail') || !is_object($object) || get_class($object) !== 'CMailFile') {
			return 0;
		}
		if (!getDolGlobalInt('MMIMAIL_TAKEOVER_SENDING', 0)) {
			// Reprise des envois désactivée : on ne touche à rien. Cela permet de
			// livrer le module sans modifier le comportement du jour au lendemain.
			return 0;
		}

		dol_include_once('/mmimail/class/mmimailsender.class.php');
		$sender = new MmimailSender($this->db);
		$account = $sender->accountFor($user);
		if ($account === null) {
			dol_syslog('ActionsMmimail::sendMail aucun compte d\'expédition pour cet envoi : configuration Dolibarr conservée', LOG_WARNING);
			return 0;
		}
		$sender->applySmtp($account, $object);

		return 0;
	}

	/**
	 * Après envoi : dépôt dans les Envoyés du compte, indexation, rattachement.
	 *
	 * @param  array       $parameters  Paramètres du hook
	 * @param  object      $object      Objet CMailFile après envoi
	 * @param  string      $action      Action courante
	 * @param  HookManager $hookmanager Gestionnaire de hooks
	 * @return int                      0 si OK
	 */
	public function sendMailAfter($parameters, &$object, &$action, $hookmanager)
	{
		global $user;

		if (!isModEnabled('mmimail') || !is_object($object) || get_class($object) !== 'CMailFile') {
			return 0;
		}
		if (!getDolGlobalInt('MMIMAIL_TAKEOVER_SENDING', 0)) {
			return 0;
		}
		// Un envoi en échec n'a rien à archiver.
		if (!empty($object->error)) {
			return 0;
		}

		dol_include_once('/mmimail/class/mmimailsender.class.php');
		$sender = new MmimailSender($this->db);
		$account = $sender->accountFor($user);
		if ($account === null) {
			return 0;
		}

		// Si multismtp dépose déjà, nous NE déposons PAS : deux APPEND pour un
		// seul envoi donneraient deux exemplaires dans Envoyés. Le message n'est
		// pas perdu — la collecte le trouvera au prochain passage et le
		// rattachera par son Message-ID, qui est le même.
		if (MmimailSender::multismtpDepositActive()) {
			dol_syslog('ActionsMmimail::sendMailAfter dépôt ignoré : multismtp dépose déjà'
				.' (MULTISMTP_IMAP_ENABLED=1). Reprendre sa configuration puis le désactiver'
				.' — scripts/mmimail_import_multismtp.php', LOG_WARNING);

			return 0;
		}

		$id = $sender->archiveSentMessage($account, $object);
		if ($id < 0) {
			// Un dépôt raté ne doit jamais faire échouer un envoi déjà parti :
			// on trace, et la collecte rattrapera le message au prochain passage.
			dol_syslog('ActionsMmimail::sendMailAfter '.$sender->error, LOG_WARNING);
		} else {
			// Mémorisé pour le déclencheur qui videra l'événement d'agenda, créé
			// juste après l'envoi par le cœur de Dolibarr.
			$_SESSION['mmimail_last_sent'] = array('fk_message' => (int) $id,
				'message_id' => '', 'time' => dol_now());
		}

		return 0;
	}

	/**
	 * Dépose les emails dans la liste des échanges.
	 *
	 * @param  array       $parameters  objecttype, id, filters
	 * @param  object      $object      Objet courant (inutilisé ici)
	 * @param  string      $action      Action courante
	 * @param  HookManager $hookmanager Gestionnaire de hooks
	 * @return int                      0 si OK
	 */
	public function addExchangeRows($parameters, &$object, &$action, $hookmanager)
	{
		global $conf, $langs, $user;

		if (!isModEnabled('mmimail')) {
			return 0;
		}
		if (empty($user->rights->mmimail->message->read) && empty($user->admin)) {
			return 0;
		}

		$langs->load('mmimail@mmimail');
		dol_include_once('/mmimail/lib/mmimail_display.lib.php');

		$objecttype = isset($parameters['objecttype']) ? $parameters['objecttype'] : '';
		$id = (int) (isset($parameters['id']) ? $parameters['id'] : 0);
		$filters = isset($parameters['filters']) ? (array) $parameters['filters'] : array();

		// Un filtre par canal qui ne nous concerne pas : on ne répond rien.
		if (!empty($filters['channel']) && $filters['channel'] !== 'email') {
			return 0;
		}
		if ($objecttype === '' || $id <= 0) {
			return 0;
		}

		$listFilters = array('element_type' => $objecttype, 'fk_element' => $id,
			'search' => isset($filters['search']) ? $filters['search'] : '');
		$fromWhere = mmimailListSql($this->db, $user, $listFilters);

		// Plus de DISTINCT : la sélection passe par EXISTS, un message ne sort
		// donc qu'une fois (RM3333). Le DISTINCT forçait un tri inutile.
		$sql = "SELECT m.rowid, m.subject, m.date_msg, m.direction, m.has_attachments,";
		$sql .= " m.fk_sender_address, a.email as sender_email, a.display_name_last as sender_name, b.body_text";
		$sql .= $fromWhere;
		$sql .= " ORDER BY m.date_msg DESC";
		// Le socle retrie et pagine l'ensemble des canaux : on lui remonte une
		// tranche large, pas la page finale.
		$sql .= $this->db->plimit((int) (!empty($filters['limit']) ? ($filters['limit'] * 3) : 200), 0);

		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			return 0;
		}

		$lignesPage = array();
		while ($o = $this->db->fetch_object($resql)) {
			$lignesPage[] = $o;
		}
		// Rattachements de la page préchargés (RM4274).
		mmimailPreloadLinks($this->db, array_map(function ($o) {
			return (int) $o->rowid;
		}, $lignesPage));
		$rows = array();
		foreach ($lignesPage as $obj) {
			// Le correspondant n'est pas l'expéditeur : sur un envoi, c'est le
			// destinataire. Afficher l'expéditeur montrait le nom du commercial
			// sur tous les emails sortants (RM3406).
			$sides = mmimailSidesOf($this->db, (int) $obj->rowid);
			$peerAddr = $sides['peer'];
			$peer = $peerAddr
				? mmimailPeerLink($this->db, (int) $peerAddr['id'],
					(string) ($peerAddr['name'] !== '' ? $peerAddr['name'] : $peerAddr['email']))
				: mmimailPeerLink($this->db, (int) $obj->fk_sender_address,
					(string) ($obj->sender_name ?: $obj->sender_email));
			$rows[] = array(
				'date'      => $this->db->jdate($obj->date_msg),
				'channel'   => 'email',
				'direction' => $obj->direction,
				'peer'      => $peer,
				'staff'     => mmimailStaffLink($this->db, $sides['staff']),
				'subject'   => dol_escape_htmltag((string) $obj->subject),
				'excerpt'   => (string) $obj->body_text,
				'url'       => dol_buildpath('/mmimail/mmimail_view.php', 1).'?id='.(int) $obj->rowid,
				'badges'    => (!empty($obj->has_attachments) ? '<span title="'.$langs->trans("MMIMailHasAttachment").'">📎</span>' : ''),
				'links'     => mmimailLinksToHtml($this->db, (int) $obj->rowid, 3),
				'location'  => mmimailLocationLabel($this->db, (int) $obj->rowid, $user),
				'module'    => 'mmimail',
			);
		}

		if (!isset($this->results['exchange_rows'])) {
			$this->results['exchange_rows'] = array();
		}
		$this->results['exchange_rows'] = array_merge($this->results['exchange_rows'], $rows);

		return 0;
	}
}
