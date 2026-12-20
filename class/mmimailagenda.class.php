<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/class/mmimailagenda.class.php
 * \ingroup mmimail
 * \brief   Reprise des emails stockés dans l'agenda Dolibarr (RM3347).
 *
 * `llx_actioncomm` porte 74 051 emails pour 148 Mo de notes, accumulés depuis
 * 2022 par les envois de l'ERP. L'agenda doit redevenir un agenda : il garde
 * l'événement — sa date, son sujet, son lien vers le devis ou la facture — et
 * le contenu part dans mmimail.
 *
 * Mesuré avant d'écrire une ligne, parce que tout en dépend : **aucun** des
 * 74 051 Message-ID de l'agenda ne se retrouve dans les boîtes collectées, même
 * en ignorant les chevrons. Les envois de l'ERP n'ont donc jamais été déposés
 * dans un dossier « Sent » visible — il n'y a rien à apparier, tout est à
 * importer, et le risque de doublon est nul. Le code vérifie quand même
 * l'appariement à chaque passage : la mesure valait pour ce parc, à cette date.
 *
 * Trois temps, dans cet ordre, et le troisième ne s'exécute pas tout seul :
 *   1. apparier   — un email de l'agenda dont le Message-ID est déjà dans
 *                   mmimail ne sera pas réimporté, seulement relié ;
 *   2. importer   — les autres deviennent des messages sans emplacement IMAP,
 *                   avec leur texte, leur date, leur expéditeur, leurs
 *                   destinataires et leurs rattachements ;
 *   3. vider      — et seulement alors, la note de l'agenda peut être effacée.
 *
 * Rien n'est effacé avant d'avoir été importé ET vérifié : l'étape 3 refuse de
 * vider une note dont le message n'est pas retrouvé avec son corps.
 */
require_once dirname(__FILE__).'/mmimailmessage.class.php';
require_once dirname(__FILE__).'/mmimailaddress.class.php';
require_once dirname(__FILE__).'/mmimailparser.class.php';
require_once dirname(__FILE__).'/mmimailtrackid.class.php';

/**
 * Reprise des emails de l'agenda vers mmimail.
 */
class MmimailAgenda
{
	/** @var DoliDB */
	public $db;
	/** @var string */
	public $error = '';
	/** @var array Compteurs du dernier passage */
	public $stats = array();

	/**
	 * Au-delà, le relevé ne cherche plus les exemplaires fusionnés un par un.
	 * C'est un relevé : il doit rester instantané. Sur ce parc le reliquat est
	 * de quelques centaines ; s'il explosait, c'est l'import qu'il faut lancer,
	 * pas un balayage de plus.
	 */
	const MERGED_SCAN_MAX = 5000;

	/**
	 * Constructeur
	 *
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	// ───────────────────────────── mesure ──────────────────────────────────

	/**
	 * L'état du stock, sans rien modifier.
	 *
	 * @return array {total, matched, to_import, imported, notes_bytes}
	 */
	public function survey()
	{
		$P = MAIN_DB_PREFIX;
		$out = array('total' => 0, 'matched' => 0, 'merged' => 0, 'to_import' => 0,
			'imported' => 0, 'notes_bytes' => 0);

		$sql = "SELECT COUNT(*) n, COALESCE(SUM(LENGTH(COALESCE(a.note, ''))), 0) b";
		$sql .= " FROM ".$P."actioncomm a WHERE ".$this->whereEmails('a');
		if ($o = $this->one($sql)) {
			$out['total'] = (int) $o->n;
			$out['notes_bytes'] = (int) $o->b;
		}

		// Appariés par Message-ID : le gros du compte, en une requête indexée.
		$sql = "SELECT COUNT(*) n FROM ".$P."actioncomm a";
		$sql .= " INNER JOIN ".$P."mmimail_message m ON m.message_id = a.email_msgid";
		$sql .= " WHERE ".$this->whereEmails('a');
		if ($o = $this->one($sql)) {
			$out['matched'] = (int) $o->n;
		}

		// Puis, SEULEMENT sur le reliquat, la résolution par empreinte. Ce sont
		// les exemplaires fusionnés à la collecte : leur contenu est repris,
		// sous un autre Message-ID. Les compter « à importer » ferait un
		// compteur qui ne tombe jamais à zéro — et une purge bloquée à vie.
		$out['merged'] = 0;
		$reste = $out['total'] - $out['matched'];
		if ($reste > 0 && $reste <= self::MERGED_SCAN_MAX) {
			$sql = "SELECT a.* FROM ".$P."actioncomm a";
			$sql .= " LEFT JOIN ".$P."mmimail_message m ON m.message_id = a.email_msgid";
			$sql .= " WHERE ".$this->whereEmails('a')." AND m.rowid IS NULL";
			$resql = $this->db->query($sql);
			while ($resql && ($obj = $this->db->fetch_object($resql))) {
				if ($this->resolveMessageFor($obj) > 0) {
					$out['merged']++;
				}
			}
		}

		// Déjà importés par ce même outil (le lien est posé à l'insertion).
		$sql = "SELECT COUNT(*) n FROM ".$P."mmimail_message m";
		$sql .= " INNER JOIN ".$P."actioncomm a ON a.id = m.fk_actioncomm";
		$sql .= " WHERE ".$this->whereEmails('a');
		if ($o = $this->one($sql)) {
			$out['imported'] = (int) $o->n;
		}

		$out['to_import'] = max(0, $out['total'] - $out['matched'] - $out['merged']);

		return $out;
	}

	/**
	 * La condition qui isole les emails parmi les événements d'agenda.
	 *
	 * Le Message-ID fait foi, pas le code : un événement qui en porte un est un
	 * email, quel que soit le code posé par le module qui l'a créé. Se fier aux
	 * seuls codes aurait laissé de côté ce que `AC_OTH_AUTO` a enregistré.
	 *
	 * @param  string $alias Alias de la table actioncomm
	 * @return string        Fragment SQL
	 */
	public function whereEmails($alias = 'a')
	{
		return $alias.".email_msgid IS NOT NULL AND ".$alias.".email_msgid <> ''";
	}

	/**
	 * Le message mmimail qui correspond à cet événement d'agenda, ou 0.
	 *
	 * Deux voies, dans cet ordre, et la seconde n'est pas un raffinement :
	 *
	 *   1. le **Message-ID**, qui est l'identité du message ;
	 *   2. l'**empreinte** (expéditeur + destinataires + sujet, à cinq minutes
	 *      près), parce que l'ERP a parfois renvoyé le même document deux fois
	 *      de suite — même devis, même destinataire, trois minutes d'écart.
	 *      La collecte fusionne ces exemplaires : le second événement d'agenda
	 *      n'a donc AUCUN message à son propre Message-ID, et pourtant son
	 *      contenu est bien repris.
	 *
	 * Sans la seconde voie, 556 événements restaient éternellement « à
	 * importer » sur ce parc, le compteur ne tombait jamais à zéro, et la purge
	 * refusait de tourner pour toujours.
	 *
	 * @param  object $obj Ligne d'actioncomm
	 * @return int         rowid du message, ou 0
	 */
	public function resolveMessageFor($obj)
	{
		$msgid = isset($obj->email_msgid) ? (string) $obj->email_msgid : '';
		if ($msgid === '') {
			return 0;
		}
		$message = new MmimailMessage($this->db);
		$id = $message->fetchIdByMessageId($msgid);
		if ($id > 0) {
			return $id;
		}

		$d = self::buildData($obj);
		$h = $d['headers'];
		$key = MmimailMessage::dedupKey($h['from'],
			array_merge((array) $h['to'], (array) $h['cc']), $h['subject'], $h['date']);

		return (int) $message->findDuplicate($key, $h['date']);
	}

	// ──────────────────────────── import ───────────────────────────────────

	/**
	 * Importe un lot d'emails de l'agenda vers mmimail.
	 *
	 * @param  int  $limit  Taille du lot
	 * @param  bool $dryRun Ne rien écrire
	 * @return array        Compteurs {read, matched, imported, failed, last_id}
	 */
	public function importBatch($limit = 500, $dryRun = false, $afterId = 0)
	{
		$P = MAIN_DB_PREFIX;
		$stats = array('read' => 0, 'matched' => 0, 'imported' => 0,
			'failed' => 0, 'last_id' => (int) $afterId);

		// Lecture par CURSEUR sur a.id, et AUCUNE jointure.
		//
		// La première version joignait mmimail_message pour ne lire que ce qui
		// restait à faire. Élégant sur le papier, quadratique en vrai : chaque
		// lot re-scannait les précédents, et `actioncomm.email_msgid` n'est pas
		// indexé (c'est une table du cœur, on n'y touche pas). Mesuré : les 500
		// premiers en 2 s, puis de plus en plus lent — 49 % en vingt minutes.
		//
		// Ici, actioncomm est lu séquentiellement par sa clé primaire, et
		// l'existence de chaque message est vérifiée par `message_id`, qui EST
		// indexé. Coût linéaire, sans modifier le schéma de Dolibarr.
		$sql = "SELECT a.id, a.datep, a.label, a.note, a.email_msgid, a.email_subject,";
		$sql .= " a.email_from, a.email_sender, a.email_to, a.email_tocc, a.email_tobcc,";
		$sql .= " a.fk_soc, a.fk_contact, a.fk_project, a.fk_element, a.elementtype, a.fk_user_author";
		$sql .= " FROM ".$P."actioncomm a";
		$sql .= " WHERE ".$this->whereEmails('a')." AND a.id > ".(int) $afterId;
		$sql .= " ORDER BY a.id ASC";
		$sql .= $this->db->plimit((int) $limit, 0);

		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			return $stats;
		}

		$rows = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$rows[] = $obj;
		}

		$message = new MmimailMessage($this->db);
		foreach ($rows as $obj) {
			$stats['read']++;
			$stats['last_id'] = (int) $obj->id;

			// Déjà connu ? Alors il est apparié, pas à importer : on se contente
			// de reporter les rattachements que l'agenda connaissait. La
			// résolution passe par l'empreinte quand le Message-ID ne suffit
			// pas — cas du même document renvoyé quelques minutes plus tard.
			$existing = $this->resolveMessageFor($obj);
			if ($existing > 0) {
				$stats['matched']++;
				if (!$dryRun) {
					$this->linkOrigins($existing, $obj);
				}
				continue;
			}

			if ($dryRun) {
				$stats['imported']++;
				continue;
			}
			$id = $this->importOne($obj);
			if ($id > 0) {
				$stats['imported']++;
			} else {
				$stats['failed']++;
			}
		}

		$this->stats = $stats;

		return $stats;
	}

	/**
	 * Importe un événement d'agenda comme message mmimail.
	 *
	 * @param  object $obj Ligne d'actioncomm
	 * @return int         rowid du message, ou -1
	 */
	public function importOne($obj)
	{
		$data = self::buildData($obj);
		$message = new MmimailMessage($this->db);
		// Pas d'emplacement : ce message n'existe dans aucune boîte collectée.
		$id = $message->store($data, null);
		if ($id <= 0) {
			$this->error = $message->error;
			return -1;
		}
		$this->linkOrigins($id, $obj);

		return $id;
	}

	/**
	 * Construit les données d'un message depuis un événement d'agenda. PURE.
	 *
	 * @param  object|array $obj Ligne d'actioncomm
	 * @return array             Données au format attendu par MmimailMessage::store
	 */
	public static function buildData($obj)
	{
		$o = is_array($obj) ? (object) $obj : $obj;
		$get = function ($k) use ($o) {
			return isset($o->$k) ? (string) $o->$k : '';
		};

		$from = MmimailParser::parseAddressList($get('email_from'));
		if (empty($from)) {
			$from = MmimailParser::parseAddressList($get('email_sender'));
		}
		$fromEmail = !empty($from[0]['email']) ? $from[0]['email'] : '';
		$fromName = !empty($from[0]['name']) ? $from[0]['name'] : '';

		// Les destinataires gardent la forme {email, name} : c'est ce qu'attend
		// l'insertion, qui crée l'adresse ET son nom d'affichage. Les aplatir en
		// chaînes faisait tomber l'enregistrement — le lint ne le voyait pas.
		$peers = function ($raw) {
			$out = array();
			foreach (MmimailParser::parseAddressList($raw) as $a) {
				if (!empty($a['email'])) {
					$out[] = array('email' => $a['email'],
						'name' => isset($a['name']) ? $a['name'] : '');
				}
			}
			return $out;
		};
		$to = $peers($get('email_to'));
		$cc = $peers($get('email_tocc'));
		$bcc = $peers($get('email_tobcc'));

		// Le sujet de l'email prime sur le libellé de l'événement : le libellé
		// est souvent préfixé par Dolibarr (« Envoi mail … »).
		$subject = $get('email_subject');
		if ($subject === '') {
			$subject = preg_replace('/^(Envoi\s+(mail|email)\s*:?\s*)/iu', '', $get('label'));
		}

		// `htmlToText` est une méthode d'instance : un appel statique passerait
		// le lint et casserait à l'exécution.
		$parser = new MmimailParser();
		// Normalisé comme la collecte (RM4285) : sans finalize(), la reprise gardait
		// des fins de ligne mélangées et des sauts en cascade.
		$text = MmimailParser::normalizeText($parser->htmlToText($get('note')));
		$msgid = $get('email_msgid');

		$date = 0;
		if (!empty($o->datep)) {
			$date = is_numeric($o->datep) ? (int) $o->datep : (int) strtotime((string) $o->datep);
		}

		return array(
			'headers' => array(
				'message_id'  => $msgid,
				'from'        => $fromEmail,
				'from_name'   => $fromName,
				'to'          => $to,
				'cc'          => $cc,
				'bcc'         => $bcc,
				'subject'     => trim($subject),
				'date'        => $date,
				'in_reply_to' => '',
				'thread_key'  => '',
				'trackid'     => MmimailTrackid::fromMessageId($msgid),
			),
			// Un envoi de l'ERP part toujours de nous.
			'direction'     => 'out',
			'body'          => array('text' => $text, 'truncated' => false),
			'attachments'   => array(),
			'size'          => strlen($get('note')),
			'internal_date' => $date,
			'origin'        => 'actioncomm',
		);
	}

	/**
	 * Reporte les rattachements que portait l'événement d'agenda.
	 *
	 * Le matcher saura retrouver le tiers par l'adresse, et le document par le
	 * trackid. Mais l'agenda sait parfois des choses que ni l'un ni l'autre ne
	 * retrouvent — un projet, un contact précis : on ne jette pas ce savoir.
	 *
	 * @param  int    $fk_message Message importé
	 * @param  object $obj        Ligne d'actioncomm
	 * @return int                Nombre de liens posés
	 */
	public function linkOrigins($fk_message, $obj)
	{
		$liens = array();
		if (!empty($obj->fk_soc)) {
			$liens[] = array('societe', (int) $obj->fk_soc);
		}
		if (!empty($obj->fk_contact)) {
			$liens[] = array('socpeople', (int) $obj->fk_contact);
		}
		if (!empty($obj->fk_project)) {
			$liens[] = array('projet', (int) $obj->fk_project);
		}
		if (!empty($obj->fk_element) && !empty($obj->elementtype)) {
			$type = self::normalizeElementType((string) $obj->elementtype);
			if ($type !== '') {
				$liens[] = array($type, (int) $obj->fk_element);
			}
		}

		$n = 0;
		foreach ($liens as $l) {
			if ($this->addLink($fk_message, $l[0], $l[1], 'agenda') > 0) {
				$n++;
			}
		}

		return $n;
	}

	/**
	 * Traduit un `elementtype` d'agenda vers nos element_type. PURE.
	 *
	 * Dolibarr n'écrit pas toujours le même nom que nous : `order` pour une
	 * commande, `invoice` pour une facture, et parfois le nom de la classe.
	 * Un type inconnu rend '' — mieux vaut pas de lien qu'un lien faux.
	 *
	 * @param  string $elementtype Valeur de actioncomm.elementtype
	 * @return string              Notre element_type, ou ''
	 */
	public static function normalizeElementType($elementtype)
	{
		$e = strtolower(trim((string) $elementtype));
		if ($e === '') {
			return '';
		}
		// La partie après « @ » est le module (ex. « mymodule@mymodule ») : on
		// ne garde que l'élément.
		if (strpos($e, '@') !== false) {
			$e = substr($e, 0, strpos($e, '@'));
		}
		$map = array(
			'propal' => 'propal', 'propale' => 'propal',
			'commande' => 'commande', 'order' => 'commande',
			'facture' => 'facture', 'invoice' => 'facture', 'facture_fourn' => 'invoice_supplier',
			'order_supplier' => 'order_supplier', 'commande_fournisseur' => 'order_supplier',
			'invoice_supplier' => 'invoice_supplier', 'facturefourn' => 'invoice_supplier',
			'supplier_proposal' => 'supplier_proposal',
			'shipping' => 'shipping', 'expedition' => 'shipping', 'delivery' => 'shipping',
			'contrat' => 'contrat', 'contract' => 'contrat',
			'ticket' => 'ticket',
			'fichinter' => 'fichinter', 'ficheinter' => 'fichinter', 'intervention' => 'fichinter',
			'societe' => 'societe', 'thirdparty' => 'societe',
			'socpeople' => 'socpeople', 'contact' => 'socpeople',
			'projet' => 'projet', 'project' => 'projet',
			'adherent' => 'adherent', 'member' => 'adherent',
			'user' => 'user',
		);

		return isset($map[$e]) ? $map[$e] : '';
	}

	/**
	 * Pose un lien message → objet, sans doublon.
	 *
	 * @param  int    $fk_message   Message
	 * @param  string $element_type Type d'objet
	 * @param  int    $fk_element   Identifiant
	 * @param  string $matched_by   Origine du lien
	 * @return int                  1 si posé, 0 s'il existait, -1 en erreur
	 */
	public function addLink($fk_message, $element_type, $fk_element, $matched_by = 'agenda')
	{
		if ($fk_element <= 0 || $element_type === '') {
			return 0;
		}
		$P = MAIN_DB_PREFIX;
		$sql = "SELECT rowid FROM ".$P."mmimail_message_link";
		$sql .= " WHERE fk_message = ".(int) $fk_message;
		$sql .= " AND element_type = '".$this->db->escape($element_type)."'";
		$sql .= " AND fk_element = ".(int) $fk_element;
		$resql = $this->db->query($sql);
		if ($resql && $this->db->fetch_object($resql)) {
			return 0;
		}
		$sql = "INSERT INTO ".$P."mmimail_message_link";
		$sql .= " (fk_message, element_type, fk_element, matched_by, date_creation) VALUES (";
		$sql .= (int) $fk_message.", '".$this->db->escape($element_type)."', ".(int) $fk_element;
		$sql .= ", '".$this->db->escape($matched_by)."', '".$this->db->idate(dol_now())."')";
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			return -1;
		}

		return 1;
	}

	// ──────────────────────────── purge ────────────────────────────────────

	/**
	 * Un événement d'agenda est-il SÛREMENT repris dans mmimail ?
	 *
	 * La condition est volontairement stricte : le message existe, il est relié
	 * à cet événement OU porte le même Message-ID, et son corps est non vide
	 * dès que la note ne l'était pas. Vider une note sans cette certitude, c'est
	 * perdre le seul exemplaire.
	 *
	 * @param  int $actioncomm_id Événement
	 * @return bool
	 */
	public function isSafelyMigrated($actioncomm_id)
	{
		$P = MAIN_DB_PREFIX;
		$sql = "SELECT a.id, LENGTH(COALESCE(a.note, '')) note_len,";
		$sql .= " m.rowid fk_message, LENGTH(COALESCE(b.body_text, '')) body_len";
		$sql .= " FROM ".$P."actioncomm a";
		$sql .= " LEFT JOIN ".$P."mmimail_message m ON m.message_id = a.email_msgid";
		$sql .= " LEFT JOIN ".$P."mmimail_body b ON b.fk_message = m.rowid";
		$sql .= " WHERE a.id = ".(int) $actioncomm_id;
		$o = $this->one($sql);
		if (!$o) {
			return false;
		}

		return self::purgeIsSafe((int) $o->note_len, (int) $o->fk_message, (int) $o->body_len);
	}

	/**
	 * La règle de sûreté de la purge. PURE — c'est elle qui protège la donnée.
	 *
	 * @param  int $noteLen    Longueur de la note d'agenda
	 * @param  int $fk_message Message mmimail trouvé (0 si aucun)
	 * @param  int $bodyLen    Longueur du corps du message
	 * @return bool            true si la note peut être vidée
	 */
	public static function purgeIsSafe($noteLen, $fk_message, $bodyLen)
	{
		if ($fk_message <= 0) {
			return false;           // rien en face : on ne touche à rien
		}
		if ($noteLen <= 0) {
			return true;            // note déjà vide : rien à perdre
		}

		// La note était remplie : le corps doit l'être aussi. On n'exige pas
		// l'égalité des longueurs — le texte est nettoyé à l'import (HTML
		// retiré) — mais on refuse un corps vide en face d'une note pleine.
		return $bodyLen > 0;
	}

	/**
	 * Vide les notes d'agenda dont l'email est sûrement repris dans mmimail.
	 *
	 * L'événement SURVIT : date, sujet, liens vers le devis ou la facture. Seul
	 * le contenu part, puisqu'il vit désormais dans mmimail.
	 *
	 * @param  int  $limit  Taille du lot
	 * @param  bool $dryRun Ne rien écrire
	 * @return array        {read, purged, skipped, freed_bytes}
	 */
	public function purgeBatch($limit = 500, $dryRun = false)
	{
		$P = MAIN_DB_PREFIX;
		$stats = array('read' => 0, 'purged' => 0, 'skipped' => 0, 'freed_bytes' => 0);

		$sql = "SELECT a.*, LENGTH(COALESCE(a.note, '')) note_len,";
		$sql .= " m.rowid fk_message, LENGTH(COALESCE(b.body_text, '')) body_len";
		$sql .= " FROM ".$P."actioncomm a";
		$sql .= " LEFT JOIN ".$P."mmimail_message m ON m.message_id = a.email_msgid";
		$sql .= " LEFT JOIN ".$P."mmimail_body b ON b.fk_message = m.rowid";
		$sql .= " WHERE ".$this->whereEmails('a')." AND LENGTH(COALESCE(a.note, '')) > 0";
		$sql .= " ORDER BY a.id ASC";
		$sql .= $this->db->plimit((int) $limit, 0);

		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			return $stats;
		}
		$rows = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$rows[] = $obj;
		}

		foreach ($rows as $o) {
			$stats['read']++;
			$fk = (int) $o->fk_message;
			$bodyLen = (int) $o->body_len;
			if ($fk <= 0) {
				// Pas de message à ce Message-ID : peut-être un exemplaire
				// fusionné à la collecte. On le résout avant de conclure — mais
				// on ne vide toujours que si un corps est bien en face.
				$fk = $this->resolveMessageFor($o);
				$bodyLen = $fk > 0 ? $this->bodyLength($fk) : 0;
			}
			if (!self::purgeIsSafe((int) $o->note_len, $fk, $bodyLen)) {
				$stats['skipped']++;
				continue;
			}
			if (!$dryRun) {
				$sql = "UPDATE ".$P."actioncomm SET note = NULL WHERE id = ".(int) $o->id;
				if (!$this->db->query($sql)) {
					$this->error = $this->db->lasterror();
					$stats['skipped']++;
					continue;
				}
			}
			$stats['purged']++;
			$stats['freed_bytes'] += (int) $o->note_len;
		}

		$this->stats = $stats;

		return $stats;
	}

	/**
	 * Longueur du corps d'un message.
	 *
	 * @param  int $fk_message Message
	 * @return int             Caractères
	 */
	public function bodyLength($fk_message)
	{
		$sql = "SELECT LENGTH(COALESCE(body_text, '')) l FROM ".MAIN_DB_PREFIX."mmimail_body";
		$sql .= " WHERE fk_message = ".(int) $fk_message;
		$o = $this->one($sql);

		return $o ? (int) $o->l : 0;
	}

	/**
	 * Première ligne d'une requête, ou null.
	 *
	 * @param  string $sql Requête
	 * @return object|null
	 */
	private function one($sql)
	{
		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			return null;
		}

		return $this->db->fetch_object($resql) ?: null;
	}
}
