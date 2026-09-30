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

		$sql = "SELECT DISTINCT m.rowid, m.subject, m.date_msg, m.direction, m.has_attachments,";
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

		$rows = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$peer = (string) ($obj->sender_name ?: $obj->sender_email);
			$rows[] = array(
				'date'      => $this->db->jdate($obj->date_msg),
				'channel'   => 'email',
				'direction' => $obj->direction,
				'peer'      => mmimailPeerLink($this->db, (int) $obj->fk_sender_address, $peer),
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
