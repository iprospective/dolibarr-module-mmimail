<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/class/mmimailtrackid.class.php
 * \ingroup mmimail
 * \brief   Lecture du « trackid » de Dolibarr (RM3346).
 *
 * Quand Dolibarr envoie un email depuis un document, il pose un trackid du
 * genre `pro44283` — le type et l'identifiant de l'objet — et le glisse DANS le
 * Message-ID : `1768322878.phpmail-dolibarr-pro44283@<hôte>`.
 *
 * C'est une aubaine : le document d'origine est lisible sans rien deviner, y
 * compris sur les 74 000 emails déjà dans l'agenda (RM3347). Et c'est
 * indispensable quand le relais d'envoi réécrit les liens du message : la
 * référence n'est alors plus nulle part dans le corps.
 */

/**
 * Trackid Dolibarr.
 */
class MmimailTrackid
{
	/**
	 * Préfixes utilisés par Dolibarr, relevés dans le cœur 19.0.
	 *
	 * @return array préfixe => notre element_type
	 */
	public static function prefixes()
	{
		return array(
			'pro'  => 'propal',
			'ord'  => 'commande',
			'inv'  => 'facture',
			'sord' => 'order_supplier',
			'sinv' => 'invoice_supplier',
			'spro' => 'supplier_proposal',
			'shi'  => 'shipping',
			'tic'  => 'ticket',
			'proj' => 'projet',
			'thi'  => 'societe',
			'ctc'  => 'socpeople',
			'con'  => 'contrat',
			'use'  => 'user',
			'mem'  => 'adherent',
		);
	}

	/**
	 * Analyse un trackid.
	 *
	 * @param  string $trackid Trackid, par exemple « pro44283 »
	 * @return array|null      ['element_type' => …, 'fk_element' => …] ou null
	 */
	public static function parse($trackid)
	{
		$trackid = trim((string) $trackid);
		if ($trackid === '' || !preg_match('/^([a-z]+)(\d+)$/i', $trackid, $reg)) {
			return null;
		}
		$prefix = dol_strtolower($reg[1]);
		$map = self::prefixes();
		// Les préfixes de quatre lettres (sord, sinv…) doivent être essayés
		// AVANT ceux de trois, sinon « sord123 » serait lu comme « sor » + rien.
		if (!isset($map[$prefix])) {
			return null;
		}

		return array('element_type' => $map[$prefix], 'fk_element' => (int) $reg[2]);
	}

	/**
	 * Extrait le trackid d'un Message-ID généré par Dolibarr.
	 *
	 * Formats rencontrés : `<horodatage>.phpmail-dolibarr-<trackid>@<hôte>`,
	 * `.SMTPs-dolibarr-<trackid>@`, `.swiftmailer-dolibarr-<trackid>@`.
	 *
	 * @param  string $messageid Identifiant du message
	 * @return string            Trackid, ou chaîne vide
	 */
	public static function fromMessageId($messageid)
	{
		$messageid = trim((string) $messageid, " <>\t");
		if ($messageid === '' || strpos($messageid, '-dolibarr-') === false) {
			return '';
		}
		if (!preg_match('/-dolibarr-([A-Za-z]+\d+)@/', $messageid, $reg)) {
			return '';
		}

		return $reg[1];
	}

	/**
	 * Document désigné par un Message-ID de Dolibarr.
	 *
	 * @param  string $messageid Identifiant du message
	 * @return array|null        ['element_type' => …, 'fk_element' => …] ou null
	 */
	public static function objectFromMessageId($messageid)
	{
		$trackid = self::fromMessageId($messageid);

		return ($trackid === '') ? null : self::parse($trackid);
	}
}
