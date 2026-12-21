<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/class/mmiexchanges.class.php
 * \ingroup mmimail
 * \brief   Socle des ÉCHANGES : la liste unifiée des communications avec un
 *          tiers, un contact ou un document (RM3332).
 *
 * Le socle ne connaît AUCUN canal. Il ne sait qu'une chose : demander leurs
 * lignes aux modules, les fusionner et les trier. Les emails y arrivent par le
 * même chemin que les SMS ou les appels téléphoniques à venir — mmimail est un
 * fournisseur parmi d'autres, y compris pour son propre canal.
 *
 * POINT D'EXTENSION — hook `addExchangeRows`, contexte `mmiexchangestab`.
 * Même convention que `mmi_payments::payment_rows()` (hook `addPaymentRows`).
 *
 * Un module remplit `$this->results['exchange_rows']` avec un tableau de lignes.
 * Chaque ligne est un tableau associatif :
 *
 *   'date'        (int, requis)    timestamp — sert au tri chronologique
 *   'channel'     (string, requis) 'email' | 'sms' | 'call' | 'whatsapp' | …
 *   'direction'   (string)         'in' | 'out'
 *   'peer'        (string)         HTML — le correspondant (nom, adresse, numéro)
 *   'subject'     (string)         HTML — sujet ou nature de l'échange
 *   'excerpt'     (string)         texte brut — extrait, échappé par le socle
 *   'url'         (string)         lien de consultation du détail
 *   'badges'      (string)         HTML — pastilles (pièce jointe, durée, état)
 *   'location'    (string)         texte — où l'échange est stocké
 *   'module'      (string)         module d'origine, pour le filtre par canal
 *
 * L'ordre d'exécution entre modules se règle par la propriété `priority` de leur
 * classe d'actions (défaut Dolibarr : 50 ; plus grand = plus tard).
 */

/**
 * Liste unifiée des échanges.
 */
class MmiExchanges
{
	/** @var string Contexte de hook du socle */
	const HOOK_CONTEXT = 'mmiexchangestab';

	/**
	 * Canaux connus, pour l'affichage et les filtres. Un module qui déclare un
	 * canal absent de cette liste reste affiché : on ne cache pas un échange
	 * parce qu'on ne sait pas le nommer.
	 *
	 * @return array canal => ['label' => clé de traduction, 'icon' => pictogramme]
	 */
	public static function channels()
	{
		return array(
			'email'    => array('label' => 'MMIExchangeChannelEmail', 'icon' => '✉'),
			'sms'      => array('label' => 'MMIExchangeChannelSms', 'icon' => '💬'),
			'call'     => array('label' => 'MMIExchangeChannelCall', 'icon' => '📞'),
			'whatsapp' => array('label' => 'MMIExchangeChannelWhatsapp', 'icon' => '🟢'),
		);
	}

	/**
	 * Lignes d'échange d'un objet, tous canaux confondus.
	 *
	 * @param  string      $objecttype  'societe' | 'socpeople' | 'projet' | 'propal' | 'commande' | 'facture'
	 * @param  int         $id          Identifiant de l'objet
	 * @param  HookManager $hookmanager Gestionnaire de hooks de la page (contexte déjà initialisé)
	 * @param  array       $filters     'channel', 'search', 'limit', 'offset'
	 * @return array                    Lignes triées de la plus récente à la plus ancienne
	 */
	public static function exchange_rows($objecttype, $id, $hookmanager = null, $filters = array())
	{
		$rows = array();

		if (is_object($hookmanager)) {
			$parameters = array(
				'objecttype' => $objecttype,
				'id'         => (int) $id,
				'filters'    => $filters,
			);
			$dummy = new stdClass();
			$action = '';
			$reshook = $hookmanager->executeHooks('addExchangeRows', $parameters, $dummy, $action);
			if ($reshook >= 0 && !empty($hookmanager->resArray['exchange_rows'])) {
				foreach ($hookmanager->resArray['exchange_rows'] as $row) {
					if (!isset($row['date'])) {
						continue; // sans date, une ligne ne peut pas se placer dans le fil
					}
					$rows[] = $row + array('channel' => 'other', 'direction' => 'in', 'peer' => '',
						'subject' => '', 'excerpt' => '', 'url' => '', 'badges' => '',
						'links' => '', 'location' => '', 'module' => '');
				}
			}
		}

		usort($rows, function ($a, $b) {
			return ((int) $b['date']) <=> ((int) $a['date']);
		});

		if (!empty($filters['limit'])) {
			$rows = array_slice($rows, (int) (isset($filters['offset']) ? $filters['offset'] : 0), (int) $filters['limit']);
		}

		return $rows;
	}

	/**
	 * Les objets Dolibarr qui portent un onglet « Échanges » (RM3377).
	 *
	 * UNE table, et rien d'autre : `exchanges.php` la lit pour charger la fiche,
	 * bâtir son en-tête et vérifier les droits, et le descripteur la lit pour
	 * déclarer ses onglets. Avant, l'en-tête était un `if/elseif` sur trois
	 * types — avec seize, c'était seize branches à tenir d'accord, et la
	 * première divergence passait inaperçue.
	 *
	 * Les clés sont les `element_type` que le rattachement écrit dans
	 * `mmimail_message_link` (cf. MmimailTrackid::prefixes) : c'est ce qui fait
	 * que le fournisseur d'emails n'a AUCUNE liste à connaître.
	 *
	 * `feature`, `share`, `feature2` et `keyfield` sont les arguments de
	 * `restrictedArea()` du cœur, RELEVÉS DANS SES PROPRES CARTES — pas devinés.
	 * On délègue le contrôle d'accès plutôt que de recopier des noms de droits :
	 * le cœur vérifie aussi que l'objet appartient au périmètre de l'utilisateur
	 * (entité, tiers rattaché), ce qu'une lecture de `$user->rights->x->lire` ne
	 * fait pas. Le détail compte : la fiche utilisateur exige un SECOND niveau
	 * (`user`/`user`), la facture fournisseur passe par `fournisseur`/`facture`,
	 * et l'adhérent se rattache par `socid` et non `fk_soc`. Une approximation
	 * ici ouvre ou ferme l'accès au hasard.
	 *
	 * @return array element_type => description de l'objet
	 */
	public static function objectTypes()
	{
		return array(
			'societe' => array(
				'class' => 'Societe', 'file' => '/societe/class/societe.class.php',
				'lib' => '/core/lib/company.lib.php', 'head' => 'societe_prepare_head',
				'picto' => 'company', 'banner' => 'socid', 'label' => 'ThirdParty',
				'feature' => 'societe', 'share' => '&societe', 'feature2' => '', 'keyfield' => 'fk_soc',
				'tab' => 'thirdparty',
			),
			'socpeople' => array(
				'class' => 'Contact', 'file' => '/contact/class/contact.class.php',
				'lib' => '/core/lib/contact.lib.php', 'head' => 'contact_prepare_head',
				'picto' => 'contact', 'banner' => 'id', 'label' => 'Contact',
				'feature' => 'contact', 'share' => 'socpeople&societe', 'feature2' => '', 'keyfield' => '',
				'tab' => 'contact',
			),
			'projet' => array(
				'class' => 'Project', 'file' => '/projet/class/project.class.php',
				'lib' => '/core/lib/project.lib.php', 'head' => 'project_prepare_head',
				'picto' => 'project', 'banner' => 'ref', 'label' => 'Project',
				'feature' => 'projet', 'share' => 'projet&project', 'feature2' => '', 'keyfield' => 'fk_soc',
				'tab' => 'project',
			),
			'propal' => array(
				'class' => 'Propal', 'file' => '/comm/propal/class/propal.class.php',
				'lib' => '/core/lib/propal.lib.php', 'head' => 'propal_prepare_head',
				'picto' => 'propal', 'banner' => 'ref', 'label' => 'Proposal',
				'feature' => 'propal', 'share' => '', 'feature2' => '', 'keyfield' => 'fk_soc',
				'tab' => 'propal',
			),
			'commande' => array(
				'class' => 'Commande', 'file' => '/commande/class/commande.class.php',
				'lib' => '/core/lib/order.lib.php', 'head' => 'commande_prepare_head',
				'picto' => 'order', 'banner' => 'ref', 'label' => 'Order',
				'feature' => 'commande', 'share' => '', 'feature2' => '', 'keyfield' => 'fk_soc',
				'tab' => 'order',
			),
			'facture' => array(
				'class' => 'Facture', 'file' => '/compta/facture/class/facture.class.php',
				'lib' => '/core/lib/invoice.lib.php', 'head' => 'facture_prepare_head',
				'picto' => 'bill', 'banner' => 'ref', 'label' => 'Bill',
				'feature' => 'facture', 'share' => '', 'feature2' => '', 'keyfield' => 'fk_soc',
				'tab' => 'invoice',
			),
			'order_supplier' => array(
				'class' => 'CommandeFournisseur', 'file' => '/fourn/class/fournisseur.commande.class.php',
				'lib' => '/core/lib/fourn.lib.php', 'head' => 'ordersupplier_prepare_head',
				'picto' => 'order', 'banner' => 'ref', 'label' => 'SupplierOrder',
				'feature' => 'fournisseur', 'share' => 'commande_fournisseur', 'feature2' => 'commande', 'keyfield' => 'fk_soc',
				'tab' => 'supplier_order',
			),
			'invoice_supplier' => array(
				'class' => 'FactureFournisseur', 'file' => '/fourn/class/fournisseur.facture.class.php',
				'lib' => '/core/lib/fourn.lib.php', 'head' => 'facturefourn_prepare_head',
				'picto' => 'bill', 'banner' => 'ref', 'label' => 'SupplierInvoice',
				'feature' => 'fournisseur', 'share' => 'facture_fourn', 'feature2' => 'facture', 'keyfield' => 'fk_soc',
				'tab' => 'supplier_invoice',
			),
			'supplier_proposal' => array(
				'class' => 'SupplierProposal', 'file' => '/supplier_proposal/class/supplier_proposal.class.php',
				'lib' => '/core/lib/supplier_proposal.lib.php', 'head' => 'supplier_proposal_prepare_head',
				'picto' => 'supplier_proposal', 'banner' => 'ref', 'label' => 'SupplierProposal',
				'feature' => 'supplier_proposal', 'share' => '', 'feature2' => '', 'keyfield' => 'fk_soc',
				'tab' => 'supplier_proposal',
			),
			'shipping' => array(
				'class' => 'Expedition', 'file' => '/expedition/class/expedition.class.php',
				'lib' => '/core/lib/sendings.lib.php', 'head' => 'shipping_prepare_head',
				'picto' => 'shipment', 'banner' => 'ref', 'label' => 'Shipment',
				'feature' => 'expedition', 'share' => '', 'feature2' => '', 'keyfield' => 'fk_soc',
				'tab' => 'delivery',
			),
			'contrat' => array(
				'class' => 'Contrat', 'file' => '/contrat/class/contrat.class.php',
				'lib' => '/core/lib/contract.lib.php', 'head' => 'contract_prepare_head',
				'picto' => 'contract', 'banner' => 'ref', 'label' => 'Contract',
				'feature' => 'contrat', 'share' => '', 'feature2' => '', 'keyfield' => 'fk_soc',
				'tab' => 'contract',
			),
			'ticket' => array(
				'class' => 'Ticket', 'file' => '/ticket/class/ticket.class.php',
				'lib' => '/core/lib/ticket.lib.php', 'head' => 'ticket_prepare_head',
				'picto' => 'ticket', 'banner' => 'ref', 'label' => 'Ticket',
				'feature' => 'ticket', 'share' => '', 'feature2' => '', 'keyfield' => 'fk_soc',
				'tab' => 'ticket',
			),
			'fichinter' => array(
				'class' => 'Fichinter', 'file' => '/fichinter/class/fichinter.class.php',
				'lib' => '/core/lib/fichinter.lib.php', 'head' => 'fichinter_prepare_head',
				'picto' => 'intervention', 'banner' => 'ref', 'label' => 'Intervention',
				'feature' => 'ficheinter', 'share' => 'fichinter', 'feature2' => '', 'keyfield' => 'fk_soc',
				'tab' => 'intervention',
			),
			'adherent' => array(
				'class' => 'Adherent', 'file' => '/adherents/class/adherent.class.php',
				'lib' => '/core/lib/member.lib.php', 'head' => 'member_prepare_head',
				'picto' => 'member', 'banner' => 'ref', 'label' => 'Member',
				'feature' => 'adherent', 'share' => '', 'feature2' => '', 'keyfield' => 'socid',
				'tab' => 'member',
			),
			'user' => array(
				'class' => 'User', 'file' => '/user/class/user.class.php',
				'lib' => '/core/lib/usergroups.lib.php', 'head' => 'user_prepare_head',
				'picto' => 'user', 'banner' => 'login', 'label' => 'User',
				'feature' => 'user', 'share' => 'user', 'feature2' => 'user', 'keyfield' => 'fk_soc',
				'tab' => 'user',
			),
		);
	}

	/**
	 * Description d'un type d'objet, ou null s'il n'en porte pas d'onglet.
	 *
	 * @param  string     $objecttype element_type
	 * @return array|null             Description, ou null
	 */
	public static function objectType($objecttype)
	{
		$types = self::objectTypes();
		return isset($types[$objecttype]) ? $types[$objecttype] : null;
	}

	/**
	 * Colonnes du tableau des échanges, dans l'ordre.
	 *
	 * Une colonne = une clé, un titre et la façon d'en tirer une cellule. Les
	 * deux entrées (liste générale et onglet d'une fiche) choisissent leurs
	 * colonnes dans CETTE table au lieu de réécrire un tableau chacune.
	 *
	 * @return array clé => ['label' => clé de traduction, 'class' => classe CSS]
	 */
	public static function columns()
	{
		return array(
			'flag'     => array('label' => '', 'class' => 'center nowraponall'),
			'date'     => array('label' => 'Date', 'class' => 'nowraponall'),
			'channel'  => array('label' => 'MMIExchangeChannel', 'class' => 'nowraponall'),
			'way'      => array('label' => 'MMIExchangeWay', 'class' => 'center nowraponall'),
			'peer'     => array('label' => 'MMIExchangePeer', 'class' => 'tdoverflowmax200'),
			'staff'    => array('label' => 'MMIExchangeStaff', 'class' => 'tdoverflowmax150'),
			'subject'  => array('label' => 'Subject', 'class' => 'tdoverflowmax300'),
			'links'    => array('label' => 'MMIMailLinkedTo', 'class' => 'tdoverflowmax300'),
			'location' => array('label' => 'MMIMailLocation', 'class' => 'opacitymedium small tdoverflowmax200'),
			'size'     => array('label' => 'Size', 'class' => 'right opacitymedium small'),
		);
	}

	/** Colonnes de l'onglet d'une fiche : le canal compte, la taille non. */
	const COLUMNS_TAB = array('date', 'channel', 'way', 'peer', 'staff', 'subject', 'links', 'location');
	/** Colonnes de la liste générale : la taille compte, le canal est toujours « email ». */
	const COLUMNS_LIST = array('flag', 'date', 'way', 'peer', 'staff', 'subject', 'links', 'location', 'size');

	/**
	 * Une cellule. Pure : elle ne lit que la ligne qu'on lui donne.
	 *
	 * @param  string $column Clé de colonne
	 * @param  array  $row    Ligne d'échange
	 * @return string         Contenu HTML de la cellule
	 */
	public static function cell($column, $row)
	{
		global $langs;

		switch ($column) {
			case 'date':
				return empty($row['date']) ? '' : dol_print_date((int) $row['date'], 'dayhour');
			case 'channel':
				$channels = self::channels();
				$key = isset($row['channel']) ? $row['channel'] : '';
				return isset($channels[$key])
					? $channels[$key]['icon'].' '.$langs->trans($channels[$key]['label'])
					: dol_escape_htmltag((string) $key);
			case 'way':
				// Un « ↗ » seul ne se lit pas : on nomme le sens, et la colonne
				// porte un titre (RM3406).
				return (isset($row['direction']) && $row['direction'] === 'out')
					? '<span class="badge badge-status4 badge-status" title="'.$langs->trans("MMIMailSent").'">📤 '
						.$langs->trans("MMIExchangeOut").'</span>'
					: '<span class="badge badge-status1 badge-status" title="'.$langs->trans("MMIMailReceived").'">📥 '
						.$langs->trans("MMIExchangeIn").'</span>';
			case 'peer':
				return isset($row['peer']) ? (string) $row['peer'] : '';
			case 'staff':
				return isset($row['staff']) ? (string) $row['staff'] : '';
			case 'subject':
				$subject = (string) (isset($row['subject']) ? $row['subject'] : '');
				if ($subject === '') {
					$subject = $langs->trans("MMIMailNoSubject");
				}
				$url = (string) (isset($row['url']) ? $row['url'] : '');
				$out = ($url !== '') ? '<a href="'.$url.'">'.$subject.'</a>' : $subject;
				if (!empty($row['badges'])) {
					$out .= ' '.$row['badges'];
				}
				$excerpt = (string) (isset($row['excerpt']) ? $row['excerpt'] : '');
				if ($excerpt !== '') {
					// Un aperçu tient sur une ligne : on compacte les sauts de
					// ligne AVANT de tronquer, sinon l'extrait s'arrête sur un
					// blanc. Et l'échappement ne doit pas rendre les retours à
					// la ligne en « \n » littéraux (troisième paramètre à 1).
					$excerpt = trim(preg_replace('/\s+/u', ' ', $excerpt));
					$out .= '<br><span class="opacitymedium small">'
						.dol_escape_htmltag(dol_trunc($excerpt, 140), 0, 1).'</span>';
				}
				return $out;
			case 'links':
				return isset($row['links']) ? (string) $row['links'] : '';
			case 'location':
				return dol_escape_htmltag((string) (isset($row['location']) ? $row['location'] : ''));
			case 'size':
				return isset($row['size']) ? (string) $row['size'] : '';
			case 'flag':
				return isset($row['flag']) ? (string) $row['flag'] : '';
		}
		return '';
	}

	/**
	 * Rend le tableau des échanges. LE rendu — il n'y en a pas d'autre.
	 *
	 * @param  array $rows    Lignes produites par exchange_rows() ou équivalent
	 * @param  array $options 'columns' => liste de colonnes, 'empty' => texte si vide
	 * @return string         Code HTML
	 */
	public static function render($rows, $options = array())
	{
		global $langs;

		$defs = self::columns();
		$columns = array();
		foreach ((array) (!empty($options['columns']) ? $options['columns'] : self::COLUMNS_TAB) as $c) {
			if (isset($defs[$c])) {
				$columns[$c] = $defs[$c];
			}
		}
		if (empty($columns)) {
			$columns = array_intersect_key($defs, array_flip(self::COLUMNS_TAB));
		}

		$out = '<div class="div-table-responsive"><table class="tagtable liste">';
		$out .= '<tr class="liste_titre">';
		foreach ($columns as $def) {
			$out .= '<th'.($def['class'] === 'right opacitymedium small' ? ' class="right"' : '').'>'
				.($def['label'] !== '' ? $langs->trans($def['label']) : '').'</th>';
		}
		$out .= '</tr>';

		// Ligne de filtres sous les en-têtes (RM4100) : un contenu HTML par clé de
		// colonne, fourni par la page. Sans l'option, le rendu est inchangé.
		if (!empty($options['filters']) && is_array($options['filters'])) {
			$out .= '<tr class="liste_titre_filter">';
			foreach ($columns as $key => $def) {
				$out .= '<td class="liste_titre">'.(isset($options['filters'][$key]) ? $options['filters'][$key] : '').'</td>';
			}
			$out .= '</tr>';
		}

		if (empty($rows)) {
			$vide = !empty($options['empty']) ? $options['empty'] : $langs->trans("MMIExchangeNone");
			$out .= '<tr class="oddeven"><td colspan="'.count($columns).'" class="opacitymedium center">'
				.$vide.'</td></tr>';
		}

		foreach ((array) $rows as $row) {
			// Un message non lu ressort en gras, comme dans toute messagerie (RM4307).
			$out .= '<tr class="oddeven'.(!empty($row['unread']) ? ' mmimail-unread" style="font-weight:bold' : '').'">';
			foreach ($columns as $key => $def) {
				$out .= '<td class="'.$def['class'].'">'.self::cell($key, $row).'</td>';
			}
			$out .= '</tr>';
		}

		$out .= '</table></div>';

		return $out;
	}
}
