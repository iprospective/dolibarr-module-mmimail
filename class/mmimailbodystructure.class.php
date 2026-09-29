<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/class/mmimailbodystructure.class.php
 * \ingroup mmimail
 * \brief   Lecture de la structure MIME renvoyée par BODYSTRUCTURE (RM3326).
 *
 * C'est la pièce qui permet de ne PAS télécharger les messages entiers : la
 * structure dit où se trouve le texte et ce que pèsent les pièces jointes, sans
 * rien rapatrier. On ne va ensuite chercher que la partie utile.
 */

/**
 * Analyse d'une structure MIME.
 */
class MmimailBodystructure
{
	/**
	 * Analyse une BODYSTRUCTURE brute (texte renvoyé par le serveur).
	 *
	 * On n'utilise pas l'analyseur de la librairie : il ne referme pas les
	 * listes imbriquées et rend une structure à plat (vu en réel : un PDF
	 * enregistré en text/plain, et plus aucun corps retrouvé).
	 *
	 * Gère : listes parenthésées, chaînes entre guillemets avec échappements,
	 * NIL (rendu par null), nombres et atomes.
	 *
	 * @param  string $raw Texte de la structure, parenthèses comprises
	 * @return array       Structure imbriquée, ou tableau vide si illisible
	 */
	public static function parseRaw($raw)
	{
		$raw = trim((string) $raw);
		if ($raw === '' || $raw[0] !== '(') {
			return array();
		}
		$pos = 0;
		$parsed = self::parseList($raw, $pos);

		return is_array($parsed) ? $parsed : array();
	}

	/**
	 * Analyse une liste à partir de la position courante.
	 *
	 * @param  string $raw Texte complet
	 * @param  int    $pos Position courante (sur « ( »), avancée en sortie
	 * @return array       Éléments de la liste
	 */
	private static function parseList($raw, &$pos)
	{
		$items = array();
		$len = strlen($raw);
		$pos++; // passe la parenthèse ouvrante

		while ($pos < $len) {
			$c = $raw[$pos];
			if ($c === ' ') {
				$pos++;
				continue;
			}
			if ($c === ')') {
				$pos++;
				return $items;
			}
			if ($c === '(') {
				$items[] = self::parseList($raw, $pos);
				continue;
			}
			if ($c === '"') {
				$items[] = self::parseQuoted($raw, $pos);
				continue;
			}
			$items[] = self::parseAtom($raw, $pos);
		}

		return $items;
	}

	/**
	 * Analyse une chaîne entre guillemets.
	 *
	 * @param  string $raw Texte complet
	 * @param  int    $pos Position courante (sur le guillemet ouvrant)
	 * @return string      Contenu, échappements résolus
	 */
	private static function parseQuoted($raw, &$pos)
	{
		$pos++; // guillemet ouvrant
		$out = '';
		$len = strlen($raw);
		while ($pos < $len) {
			$c = $raw[$pos];
			if ($c === '\\' && $pos + 1 < $len) {
				$out .= $raw[$pos + 1];
				$pos += 2;
				continue;
			}
			if ($c === '"') {
				$pos++;
				return $out;
			}
			$out .= $c;
			$pos++;
		}

		return $out;
	}

	/**
	 * Analyse un atome (nombre, NIL, mot-clé).
	 *
	 * @param  string $raw Texte complet
	 * @param  int    $pos Position courante
	 * @return mixed       null pour NIL, chaîne sinon
	 */
	private static function parseAtom($raw, &$pos)
	{
		$len = strlen($raw);
		$start = $pos;
		while ($pos < $len && $raw[$pos] !== ' ' && $raw[$pos] !== ')' && $raw[$pos] !== '(') {
			$pos++;
		}
		$atom = substr($raw, $start, $pos - $start);

		return (dol_strtoupper($atom) === 'NIL') ? null : $atom;
	}

	/**
	 * Aplatit la structure en liste de parties.
	 *
	 * @param  array  $struct Structure telle que renvoyée par le serveur
	 * @param  string $prefix Préfixe de numérotation (usage interne)
	 * @return array          Liste de parties : part_id, type, subtype, params,
	 *                        encoding, size, disposition, filename
	 */
	public static function flatten($struct, $prefix = '')
	{
		$parts = array();
		if (!is_array($struct) || empty($struct)) {
			return $parts;
		}

		// Une structure dont le premier élément est lui-même une liste est un
		// multipart : ses sous-parties se numérotent 1, 2, 3… sous le préfixe.
		if (is_array($struct[0])) {
			$index = 0;
			foreach ($struct as $child) {
				if (!is_array($child)) {
					break; // le premier scalaire est le sous-type (MIXED, ALTERNATIVE…)
				}
				$index++;
				$childPrefix = ($prefix === '' ? (string) $index : $prefix.'.'.$index);
				$parts = array_merge($parts, self::flatten($child, $childPrefix));
			}

			return $parts;
		}

		$partId = ($prefix === '' ? '1' : $prefix);
		$type = dol_strtolower((string) (isset($struct[0]) ? $struct[0] : ''));
		$subtype = dol_strtolower((string) (isset($struct[1]) ? $struct[1] : ''));
		$params = self::pairsToArray(isset($struct[2]) ? $struct[2] : array());
		$encoding = dol_strtolower((string) (isset($struct[5]) ? $struct[5] : ''));
		$size = (int) (isset($struct[6]) ? $struct[6] : 0);

		// La position de la disposition varie selon le type (une partie TEXT
		// porte en plus son nombre de lignes). Plutôt que de compter les
		// champs, on cherche la première liste qui ressemble à une disposition.
		$disposition = '';
		$filename = '';
		for ($i = 7; $i < count($struct); $i++) {
			$candidate = $struct[$i];
			if (!is_array($candidate) || empty($candidate) || !isset($candidate[0]) || !is_string($candidate[0])) {
				continue;
			}
			$kind = dol_strtolower($candidate[0]);
			if ($kind !== 'attachment' && $kind !== 'inline') {
				continue;
			}
			$disposition = $kind;
			$dparams = self::pairsToArray(isset($candidate[1]) ? $candidate[1] : array());
			if (isset($dparams['filename'])) {
				$filename = $dparams['filename'];
			}
			break;
		}
		if ($filename === '' && isset($params['name'])) {
			$filename = $params['name'];
		}

		$parts[] = array(
			'part_id'     => $partId,
			'type'        => $type,
			'subtype'     => $subtype,
			'params'      => $params,
			'encoding'    => $encoding,
			'size'        => $size,
			'disposition' => $disposition,
			'filename'    => $filename,
		);

		return $parts;
	}

	/**
	 * Convertit une liste IMAP « clé, valeur, clé, valeur » en tableau associatif
	 * à clés minuscules.
	 *
	 * @param  mixed $pairs Liste plate, ou NIL
	 * @return array
	 */
	public static function pairsToArray($pairs)
	{
		$res = array();
		if (!is_array($pairs)) {
			return $res;
		}
		$count = count($pairs);
		for ($i = 0; $i + 1 < $count; $i += 2) {
			if (!is_string($pairs[$i])) {
				continue;
			}
			$res[dol_strtolower($pairs[$i])] = is_string($pairs[$i + 1]) ? $pairs[$i + 1] : '';
		}

		return $res;
	}

	/**
	 * Choisit la partie à rapatrier pour le corps : du texte brut de préférence,
	 * sinon du HTML. Une partie marquée « pièce jointe » n'est jamais le corps,
	 * même quand elle est de type texte (un .txt joint reste une pièce jointe).
	 *
	 * @param  array $parts Parties aplaties
	 * @return array|null   Partie retenue, ou null
	 */
	public static function pickBodyPart($parts)
	{
		$html = null;
		foreach ($parts as $part) {
			if ($part['type'] !== 'text' || $part['disposition'] === 'attachment') {
				continue;
			}
			if ($part['subtype'] === 'plain') {
				return $part;
			}
			if ($html === null && $part['subtype'] === 'html') {
				$html = $part;
			}
		}

		return $html;
	}

	/**
	 * Pièces jointes : tout ce qui n'est ni le corps retenu, ni une partie
	 * technique. Les images incorporées au message comptent comme pièces
	 * jointes — elles pèsent, et l'utilisateur les voit.
	 *
	 * @param  array      $parts    Parties aplaties
	 * @param  array|null $bodyPart Partie retenue pour le corps
	 * @return array                Liste [filename, mimetype, filesize, part_id]
	 */
	public static function attachments($parts, $bodyPart = null)
	{
		$res = array();
		$bodyId = ($bodyPart && isset($bodyPart['part_id'])) ? $bodyPart['part_id'] : null;
		foreach ($parts as $part) {
			if ($bodyId !== null && $part['part_id'] === $bodyId) {
				continue;
			}
			$isAttachment = ($part['disposition'] === 'attachment' || $part['disposition'] === 'inline' || $part['filename'] !== '');
			// Une seconde partie texte sans nom de fichier est l'alternative
			// (HTML quand on a gardé le texte brut) : ce n'est pas une pièce jointe.
			if (!$isAttachment && $part['type'] === 'text') {
				continue;
			}
			if (!$isAttachment && $part['type'] === 'multipart') {
				continue;
			}
			if (!$isAttachment) {
				$isAttachment = true; // partie binaire sans disposition : on la compte
			}
			$res[] = array(
				'filename' => $part['filename'],
				'mimetype' => $part['type'].'/'.$part['subtype'],
				'filesize' => $part['size'],
				'part_id'  => $part['part_id'],
			);
		}

		return $res;
	}

	/**
	 * Décode le contenu d'une partie selon son encodage de transfert.
	 *
	 * @param  string $raw      Contenu brut
	 * @param  string $encoding Encodage annoncé (base64, quoted-printable…)
	 * @return string           Contenu décodé
	 */
	public static function decodePart($raw, $encoding)
	{
		switch (dol_strtolower((string) $encoding)) {
			case 'base64':
				// Mode STRICT : un contenu qui n'est pas du base64 (serveur qui
				// annonce mal l'encodage) doit être rendu tel quel, pas
				// silencieusement transformé en octets illisibles.
				$decoded = base64_decode((string) $raw, true);
				return ($decoded === false) ? (string) $raw : $decoded;
			case 'quoted-printable':
				return quoted_printable_decode((string) $raw);
			default:
				return (string) $raw;
		}
	}
}
