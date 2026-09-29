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
	 * Rend le tableau des échanges.
	 *
	 * @param  array $rows Lignes produites par exchange_rows()
	 * @return string      Code HTML
	 */
	public static function render($rows)
	{
		global $langs;

		$channels = self::channels();

		$out = '<div class="div-table-responsive"><table class="tagtable liste">';
		$out .= '<tr class="liste_titre">';
		$out .= '<th>'.$langs->trans("Date").'</th>';
		$out .= '<th>'.$langs->trans("MMIExchangeChannel").'</th>';
		$out .= '<th></th>';
		$out .= '<th>'.$langs->trans("MMIExchangePeer").'</th>';
		$out .= '<th>'.$langs->trans("Subject").'</th>';
		$out .= '<th>'.$langs->trans("MMIMailLinkedTo").'</th>';
		$out .= '<th>'.$langs->trans("MMIMailLocation").'</th>';
		$out .= '</tr>';

		if (empty($rows)) {
			$out .= '<tr class="oddeven"><td colspan="7" class="opacitymedium center">'.$langs->trans("MMIExchangeNone").'</td></tr>';
		}

		foreach ($rows as $row) {
			$channel = isset($channels[$row['channel']]) ? $channels[$row['channel']] : null;
			$out .= '<tr class="oddeven">';
			$out .= '<td class="nowraponall">'.dol_print_date((int) $row['date'], 'dayhour').'</td>';
			$out .= '<td class="nowraponall">'.($channel ? $channel['icon'].' '.$langs->trans($channel['label']) : dol_escape_htmltag($row['channel'])).'</td>';
			$out .= '<td class="center">'.($row['direction'] === 'out'
				? '<span class="badge badge-status4 badge-status" title="'.$langs->trans("MMIMailSent").'">↗</span>'
				: '<span class="badge badge-status1 badge-status" title="'.$langs->trans("MMIMailReceived").'">↘</span>').'</td>';
			$out .= '<td class="tdoverflowmax200">'.$row['peer'].'</td>';
			$out .= '<td class="tdoverflowmax300">';
			if ($row['url'] !== '') {
				$out .= '<a href="'.$row['url'].'">'.($row['subject'] !== '' ? $row['subject'] : $langs->trans("MMIMailNoSubject")).'</a>';
			} else {
				$out .= ($row['subject'] !== '' ? $row['subject'] : $langs->trans("MMIMailNoSubject"));
			}
			$out .= ' '.$row['badges'];
			if ($row['excerpt'] !== '') {
				// Un aperçu tient sur une ligne : on compacte les sauts de ligne
				// AVANT de tronquer, sinon l'extrait s'arrête sur un blanc. Et on
				// interdit à l'échappement de rendre les retours à la ligne en
				// « \n » littéraux (troisième paramètre à 1).
				$excerpt = trim(preg_replace('/\s+/u', ' ', $row['excerpt']));
				$out .= '<br><span class="opacitymedium small">'.dol_escape_htmltag(dol_trunc($excerpt, 140), 0, 1).'</span>';
			}
			$out .= '</td>';
			$out .= '<td class="tdoverflowmax300">'.$row['links'].'</td>';
			$out .= '<td class="opacitymedium small tdoverflowmax200">'.dol_escape_htmltag($row['location']).'</td>';
			$out .= '</tr>';
		}

		$out .= '</table></div>';

		return $out;
	}
}
