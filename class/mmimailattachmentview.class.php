<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/class/mmimailattachmentview.class.php
 * \ingroup mmimail
 * \brief   Quelles pièces jointes peuvent s'afficher dans le navigateur (RM4258).
 *
 * Le type annoncé par un message n'est pas fiable : un « image/png » peut contenir
 * du HTML, qui s'exécuterait sous le domaine de Dolibarr. D'où trois règles :
 *  - une liste FERMÉE de types sans exécution (images matricielles, PDF, texte brut) ;
 *    SVG et HTML restent en téléchargement : ils peuvent porter du script ;
 *  - le CONTENU réel est contrôlé (signature du fichier) avant tout affichage ;
 *  - le navigateur reçoit le type canonique contrôlé, jamais celui du message.
 */
class MmimailAttachmentView
{
	/** Types affichables, avec leurs extensions. */
	const TYPES = array(
		'image/png'       => array('png'),
		'image/jpeg'      => array('jpg', 'jpeg', 'jpe'),
		'image/gif'       => array('gif'),
		'image/webp'      => array('webp'),
		'application/pdf' => array('pdf'),
		'text/plain'      => array('txt', 'log', 'csv'),
	);

	/** Variantes rencontrées dans les messages. */
	const ALIASES = array(
		'image/jpg' => 'image/jpeg', 'image/pjpeg' => 'image/jpeg',
		'image/x-png' => 'image/png', 'application/x-pdf' => 'application/pdf',
		'text/csv' => 'text/plain',
	);

	/** Types génériques : on se fie alors à l'extension, puis au contenu. */
	const GENERIC = array('', 'application/octet-stream', 'application/binary', 'application/unknown');

	/**
	 * Type canonique affichable d'une pièce jointe, d'après son type et son nom.
	 *
	 * Sans le contenu : sert à proposer le lien « afficher ». La décision finale
	 * est celle de inlineType(), qui contrôle le contenu.
	 *
	 * @param  string $mimetype Type annoncé par le message
	 * @param  string $filename Nom du fichier
	 * @return string           Type canonique, ou '' si non affichable
	 */
	public static function canonicalType($mimetype, $filename)
	{
		$type = strtolower(trim((string) $mimetype));
		$pos = strpos($type, ';');
		if ($pos !== false) {
			$type = trim(substr($type, 0, $pos));
		}
		if (isset(self::ALIASES[$type])) {
			$type = self::ALIASES[$type];
		}
		$ext = strtolower((string) pathinfo((string) $filename, PATHINFO_EXTENSION));

		if (in_array($type, self::GENERIC, true)) {
			foreach (self::TYPES as $canon => $exts) {
				if ($ext !== '' && in_array($ext, $exts, true)) {
					return $canon;
				}
			}

			return '';
		}
		if (!isset(self::TYPES[$type])) {
			return '';
		}
		// Un nom qui annonce un type DANGEREUX l'emporte sur un type anodin :
		// « facture.html » déclaré image/png n'est pas une image.
		if (in_array($ext, array('svg', 'svgz', 'html', 'htm', 'xhtml', 'xml', 'js', 'mht', 'mhtml'), true)) {
			return '';
		}

		return $type;
	}

	/**
	 * Le contenu correspond-il au type canonique ?
	 *
	 * @param  string $canonical Type canonique
	 * @param  string $content   Contenu décodé
	 * @return bool
	 */
	public static function contentMatches($canonical, $content)
	{
		$content = (string) $content;
		switch ($canonical) {
			case 'image/png':
				return strncmp($content, "\x89PNG\r\n\x1a\n", 8) === 0;
			case 'image/jpeg':
				return strncmp($content, "\xFF\xD8\xFF", 3) === 0;
			case 'image/gif':
				return strncmp($content, 'GIF87a', 6) === 0 || strncmp($content, 'GIF89a', 6) === 0;
			case 'image/webp':
				return strncmp($content, 'RIFF', 4) === 0 && substr($content, 8, 4) === 'WEBP';
			case 'application/pdf':
				// La signature peut être précédée de quelques octets (toléré par les lecteurs).
				$i = strpos(substr($content, 0, 1024), '%PDF-');
				return $i !== false;
			case 'text/plain':
				// Du texte : pas d'octet nul (signe d'un binaire).
				return $content !== '' && strpos($content, "\0") === false;
		}

		return false;
	}

	/**
	 * Décision finale : type à envoyer pour un affichage, ou '' pour télécharger.
	 *
	 * @param  string $mimetype Type annoncé
	 * @param  string $filename Nom
	 * @param  string $content  Contenu décodé
	 * @return string
	 */
	public static function inlineType($mimetype, $filename, $content)
	{
		$canonical = self::canonicalType($mimetype, $filename);
		if ($canonical === '' || !self::contentMatches($canonical, $content)) {
			return '';
		}

		return $canonical;
	}

	/**
	 * En-têtes HTTP d'un affichage dans le navigateur.
	 *
	 * @param  string $canonical Type contrôlé
	 * @param  string $safeName  Nom de fichier assaini
	 * @param  string $content   Contenu (pour le jeu de caractères du texte)
	 * @return string[]
	 */
	public static function inlineHeaders($canonical, $safeName, $content)
	{
		$type = $canonical;
		if ($canonical === 'text/plain') {
			$type .= '; charset='.(preg_match('//u', (string) $content) ? 'utf-8' : 'windows-1252');
		}
		$headers = array(
			'Content-Type: '.$type,
			'Content-Disposition: inline; filename="'.$safeName.'"',
			'X-Content-Type-Options: nosniff',
		);
		// Les images et le texte n'ont aucun besoin de script : bac à sable complet.
		// Le PDF en est exempté, le lecteur intégré de certains navigateurs refusant
		// de s'ouvrir sous « sandbox » ; il est servi comme le fait Dolibarr.
		if ($canonical !== 'application/pdf') {
			$headers[] = "Content-Security-Policy: sandbox; default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'";
		}

		return $headers;
	}
}
