<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/core/triggers/interface_99_modMmimail_Mmimailaddresses.class.php
 * \ingroup mmimail
 * \brief   Tient à jour le lien entre les adresses email et les fiches (RM3328).
 *
 * C'est ce déclencheur qui rend le rattachement RÉTROACTIF : à la création d'un
 * contact, ses emails déjà collectés le rejoignent immédiatement, sans qu'on
 * retourne interroger le serveur de messagerie.
 */

require_once DOL_DOCUMENT_ROOT.'/core/triggers/dolibarrtriggers.class.php';

/**
 * Déclencheur des adresses.
 */
class InterfaceMmimailaddresses extends DolibarrTriggers
{
	/**
	 * Constructeur
	 *
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
		$this->name = preg_replace('/^Interface/i', '', get_class($this));
		$this->family = "crm";
		$this->description = "Maintient le lien entre les adresses email collectées et les fiches Dolibarr";
		$this->version = '0.1';
		$this->picto = 'email';
	}

	/**
	 * Exécution du déclencheur.
	 *
	 * @param  string       $action Code de l'action
	 * @param  CommonObject $object Objet concerné
	 * @param  User         $user   Utilisateur courant
	 * @param  Translate    $langs  Traductions
	 * @param  Conf         $conf   Configuration
	 * @return int                  0 si rien à faire, 1 si traité, < 0 si erreur
	 */
	public function runTrigger($action, $object, User $user, Translate $langs, $conf)
	{
		if (!isModEnabled('mmimail')) {
			return 0;
		}

		$map = array(
			'COMPANY_CREATE'  => 'societe',
			'COMPANY_MODIFY'  => 'societe',
			'CONTACT_CREATE'  => 'socpeople',
			'CONTACT_MODIFY'  => 'socpeople',
			'USER_CREATE'     => 'user',
			'USER_MODIFY'     => 'user',
		);
		$deletions = array(
			'COMPANY_DELETE' => 'societe',
			'CONTACT_DELETE' => 'socpeople',
			'USER_DELETE'    => 'user',
			// Documents (RM4276) : un devis ou une commande supprimés laissaient leurs
			// rattachements d'emails pointer dans le vide.
			'PROPAL_DELETE'         => 'propal',
			'ORDER_DELETE'          => 'commande',
			'BILL_DELETE'           => 'facture',
			'ORDER_SUPPLIER_DELETE' => 'order_supplier',
			'SHIPPING_DELETE'       => 'shipping',
			'TICKET_DELETE'         => 'ticket',
			'PROJECT_DELETE'        => 'projet',
		);

		dol_include_once('/mmimail/class/mmimailmatcher.class.php');
		$matcher = new MmimailMatcher($this->db);

		if (isset($deletions[$action])) {
			$this->removeLinks($deletions[$action], (int) $object->id);
			return 1;
		}

		// L'événement d'agenda d'un email envoyé est créé APRÈS l'envoi : c'est
		// ici qu'on peut le relier au message indexé et le débarrasser de son
		// contenu, qui vit désormais dans mmimail (RM3346).
		if ($action === 'ACTION_CREATE' && getDolGlobalInt('MMIMAIL_TAKEOVER_SENDING', 0)) {
			$this->attachSentEvent($object);
			return 1;
		}

		if (!isset($map[$action])) {
			return 0;
		}

		$emails = $this->collectEmails($object);
		if ($matcher->syncElementAddresses($map[$action], (int) $object->id, $emails) < 0) {
			// Une erreur de rattachement ne doit JAMAIS empêcher d'enregistrer
			// la fiche : on trace et on laisse passer.
			dol_syslog('InterfaceMmimailaddresses: '.$matcher->error, LOG_WARNING);
		}

		return 1;
	}

	/**
	 * Relie l'événement d'agenda d'un email envoyé au message indexé, puis vide
	 * son contenu : l'événement garde sa date, son sujet et son lien vers le
	 * document, mais plus le corps de l'email.
	 *
	 * @param  CommonObject $object Événement d'agenda
	 * @return void
	 */
	private function attachSentEvent($object)
	{
		if (empty($object->email_msgid)) {
			return;
		}

		dol_include_once('/mmimail/class/mmimailsender.class.php');

		$sql = "SELECT rowid FROM ".MAIN_DB_PREFIX."mmimail_message";
		$sql .= " WHERE message_id = '".$this->db->escape($object->email_msgid)."'";
		$resql = $this->db->query($sql);
		if (!$resql || !($row = $this->db->fetch_object($resql))) {
			// Le message n'a pas (encore) été indexé : on laisse l'événement
			// intact. Mieux vaut un contenu en double qu'un contenu perdu.
			return;
		}

		$sender = new MmimailSender($this->db);
		$sender->stripActioncommContent((int) $object->id, (int) $row->rowid);
	}

	/**
	 * Adresses portées par une fiche : l'adresse principale, et celles des
	 * champs complémentaires quand le projet en ajoute.
	 *
	 * @param  CommonObject $object Fiche
	 * @return string[]             Adresses
	 */
	private function collectEmails($object)
	{
		$emails = array();
		if (!empty($object->email)) {
			$emails[] = $object->email;
		}
		if (!empty($object->array_options) && is_array($object->array_options)) {
			foreach ($object->array_options as $key => $value) {
				if (is_string($value) && strpos($key, 'email') !== false && strpos($value, '@') !== false) {
					$emails[] = $value;
				}
			}
		}

		return $emails;
	}

	/**
	 * Retire les liens d'une fiche supprimée. Les messages, eux, restent : ils
	 * ont existé, et ils peuvent concerner d'autres fiches.
	 *
	 * @param  string $element_type Type d'élément
	 * @param  int    $fk_element   Identifiant
	 * @return void
	 */
	private function removeLinks($element_type, $fk_element)
	{
		foreach (array('mmimail_address_link', 'mmimail_message_link') as $table) {
			$sql = "DELETE FROM ".MAIN_DB_PREFIX.$table;
			$sql .= " WHERE element_type = '".$this->db->escape($element_type)."'";
			$sql .= " AND fk_element = ".(int) $fk_element;
			$this->db->query($sql);
		}
	}
}
