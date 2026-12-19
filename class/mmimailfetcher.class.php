<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/class/mmimailfetcher.class.php
 * \ingroup mmimail
 * \brief   Relecture d'un message sur le serveur, à la demande (RM3332).
 *
 * Rien n'est copié sur le disque de Dolibarr : ni le message original, ni ses
 * pièces jointes. On va les chercher au moment où l'utilisateur les demande, et
 * on les lui transmet directement.
 */

require_once dirname(__FILE__).'/mmimailaccount.class.php';
require_once dirname(__FILE__).'/mmimailsync.class.php';
require_once dirname(__FILE__).'/mmimailbodystructure.class.php';
require_once dirname(__FILE__).'/mmimailparser.class.php';
require_once dirname(__FILE__).'/mmimailreconcile.class.php';

/**
 * Lecture à la demande.
 */
class MmimailFetcher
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
	 * Ouvre une connexion vers la boîte d'un emplacement.
	 *
	 * @param  object $location Ligne d'emplacement (fk_account, folder…)
	 * @return array|null       ['protocol' => …, 'account' => …] ou null
	 */
	private function open($location)
	{
		$account = new MmimailAccount($this->db);
		if ($account->fetch((int) $location->fk_account) <= 0) {
			$this->error = 'Compte de messagerie introuvable';
			return null;
		}
		$sync = new MmimailSync($this->db);
		$protocol = $sync->openProtocol($account);
		if ($protocol === null) {
			$this->error = $sync->error;
			return null;
		}
		if ($protocol->examineFolder($location->folder) === false) {
			$this->error = 'Dossier inaccessible : '.$location->folder;
			$protocol->logout();
			return null;
		}

		return array('protocol' => $protocol, 'account' => $account, 'sync' => $sync);
	}

	/**
	 * Récupère le message original, en HTML si le message en contenait.
	 *
	 * @param  object $location      Emplacement à lire
	 * @param  bool   $allowRelocate Chercher le message ailleurs s'il a bougé
	 * @return array                 ['html' => string, 'text' => string, 'attachments' => array, 'ok' => bool]
	 */
	public function fetchOriginal($location, $allowRelocate = true)
	{
		$out = array('html' => '', 'text' => '', 'attachments' => array(), 'ok' => false);

		$conn = $this->open($location);
		if ($conn === null) {
			return $out;
		}
		$protocol = $conn['protocol'];
		$sync = $conn['sync'];

		try {
			$structures = $protocol->fetchStructureRaw(array((int) $location->uid));
		} catch (Exception $e) {
			$this->error = $e->getMessage();
			$protocol->logout();
			return $out;
		}

		$structure = isset($structures[(int) $location->uid])
			? MmimailBodystructure::parseRaw($structures[(int) $location->uid]) : array();
		if (empty($structure)) {
			// Le message n'est plus là où on l'avait laissé. Plutôt que d'afficher
			// une erreur pour un message simplement rangé ailleurs, on le cherche
			// TOUT DE SUITE par son Message-ID (RM3330).
			$protocol->logout();
			if (!$allowRelocate) {
				$this->error = 'message introuvable même après recherche dans les autres dossiers';
				return $out;
			}
			$reconcile = new MmimailReconcile($this->db);
			$relocated = $reconcile->relocateNow($location);
			if ($relocated === null) {
				$this->error = $reconcile->error ?: 'message introuvable à son emplacement enregistré';
				return $out;
			}

			// Retrouvé : on relit à son nouvel emplacement, une seule fois.
			return $this->fetchOriginal($relocated, false);
		}

		$parts = MmimailBodystructure::flatten($structure);
		$parser = new MmimailParser();

		foreach ($parts as $part) {
			if ($part['type'] !== 'text' || $part['disposition'] === 'attachment') {
				continue;
			}
			$raw = $sync->fetchPart($protocol, (int) $location->uid, $part['part_id']);
			$decoded = MmimailBodystructure::decodePart($raw, $part['encoding']);
			$charset = isset($part['params']['charset']) ? $part['params']['charset'] : '';
			$decoded = MmimailParser::toUtf8($decoded, $charset);
			if ($part['subtype'] === 'html' && $out['html'] === '') {
				$out['html'] = $decoded;
			} elseif ($part['subtype'] !== 'html' && $out['text'] === '') {
				$out['text'] = $decoded;
			}
		}

		$body = MmimailBodystructure::pickBodyPart($parts);
		$out['attachments'] = MmimailBodystructure::attachments($parts, $body);
		$out['ok'] = ($out['html'] !== '' || $out['text'] !== '');
		if (!$out['ok'] && $this->error === '') {
			// Ne jamais renvoyer un échec sans motif : l'utilisateur voyait
			// « l'original n'a pas pu être relu () », parenthèses vides.
			$this->error = 'aucune partie texte lisible dans ce message';
		}

		$protocol->logout();

		return $out;
	}

	/**
	 * En-têtes complets du message source, relus sur le serveur.
	 *
	 * Ils ne sont pas conservés en base : ils pèsent plusieurs kilo-octets par
	 * message et ne servent qu'au diagnostic (chemin suivi, SPF/DKIM, client
	 * d'origine). On va donc les chercher au moment où on les demande.
	 *
	 * @param  object $location Emplacement à lire
	 * @return string           En-têtes bruts, ou chaîne vide (erreur dans $this->error)
	 */
	public function fetchHeaders($location)
	{
		$conn = $this->open($location);
		if ($conn === null) {
			return '';
		}
		$protocol = $conn['protocol'];
		$sync = $conn['sync'];

		try {
			$res = $protocol->fetchItems(array('UID', 'BODY.PEEK[HEADER]'), array((int) $location->uid), null, true);
		} catch (Exception $e) {
			$this->error = $e->getMessage();
			$protocol->logout();
			return '';
		}
		$protocol->logout();

		$fields = isset($res[(int) $location->uid]) ? (array) $res[(int) $location->uid] : array();
		$headers = MmimailSync::fieldValue($fields, array('BODY[HEADER]', 'BODY.PEEK[HEADER]', 'RFC822.HEADER'));
		if (!is_string($headers) || trim($headers) === '') {
			$this->error = 'en-têtes introuvables à l\'emplacement enregistré';
			return '';
		}

		return $headers;
	}

	/**
	 * Transmet une pièce jointe au navigateur, sans passer par le disque.
	 *
	 * @param  object $location Emplacement
	 * @param  string $partId   Numéro de partie
	 * @param  string $filename Nom proposé au téléchargement
	 * @param  string $mimetype      Type du fichier
	 * @param  bool   $allowRelocate Chercher le message ailleurs s'il a bougé
	 * @return int                   1 si envoyé, -1 sinon (erreur dans $this->error)
	 */
	public function streamAttachment($location, $partId, $filename, $mimetype, $allowRelocate = true, $inline = false)
	{
		$conn = $this->open($location);
		if ($conn === null) {
			return -1;
		}
		$protocol = $conn['protocol'];
		$sync = $conn['sync'];

		try {
			$structures = $protocol->fetchStructureRaw(array((int) $location->uid));
		} catch (Exception $e) {
			$this->error = $e->getMessage();
			$protocol->logout();
			return -1;
		}
		$structure = isset($structures[(int) $location->uid])
			? MmimailBodystructure::parseRaw($structures[(int) $location->uid]) : array();
		if (empty($structure) && $allowRelocate) {
			// Message déplacé depuis la dernière collecte : on le retrouve avant
			// de renoncer, sinon le téléchargement échouerait pour rien.
			$protocol->logout();
			$reconcile = new MmimailReconcile($this->db);
			$relocated = $reconcile->relocateNow($location);
			if ($relocated === null) {
				$this->error = $reconcile->error ?: 'pièce jointe introuvable';
				return -1;
			}

			return $this->streamAttachment($relocated, $partId, $filename, $mimetype, false, $inline);
		}
		$encoding = '';
		if (!empty($structure)) {
			foreach (MmimailBodystructure::flatten($structure) as $part) {
				if ($part['part_id'] === $partId) {
					$encoding = $part['encoding'];
					break;
				}
			}
		}

		$raw = $sync->fetchPart($protocol, (int) $location->uid, $partId);
		$protocol->logout();

		if ($raw === '') {
			$this->error = 'Pièce jointe introuvable sur le serveur';
			return -1;
		}
		$content = MmimailBodystructure::decodePart($raw, $encoding);

		$safeName = dol_sanitizeFileName($filename !== '' ? $filename : 'piece-jointe');
		// Affichage demandé (RM4258) : seulement si le type est sûr ET que le
		// contenu le confirme ; sinon on retombe sur le téléchargement.
		if ($inline) {
			dol_include_once('/mmimail/class/mmimailattachmentview.class.php');
			$canonical = MmimailAttachmentView::inlineType($mimetype, $filename, $content);
			if ($canonical !== '') {
				foreach (MmimailAttachmentView::inlineHeaders($canonical, $safeName, $content) as $h) {
					header($h);
				}
				header('Content-Length: '.strlen($content));
				echo $content;

				return 1;
			}
		}

		// Le type est repris tel quel du message : on force le téléchargement
		// plutôt que l'affichage, pour ne pas exécuter un contenu piégé.
		top_httphead($mimetype !== '' ? $mimetype : 'application/octet-stream');
		header('Content-Disposition: attachment; filename="'.$safeName.'"');
		header('Content-Length: '.strlen($content));
		header('X-Content-Type-Options: nosniff');
		echo $content;

		return 1;
	}
}
