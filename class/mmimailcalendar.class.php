<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/class/mmimailcalendar.class.php
 * \ingroup mmimail
 * \brief   Agenda Dolibarr depuis un email : événements, rendez-vous, .ics (RM3336).
 *
 * Trois gestes que l'on fait en lisant un email et qui obligent sinon à
 * recopier : créer un événement d'agenda à partir du message, voir les
 * prochains rendez-vous du client à côté de ce qu'il écrit, et verser au
 * calendrier une invitation `.ics` reçue.
 *
 * L'événement créé **pointe** le message au lieu d'en recopier le contenu —
 * `fk_element` et `elementtype`, comme le fait Dolibarr pour ses propres
 * objets. Recopier un corps d'email dans une note d'agenda crée une seconde
 * version qui divergera.
 */

dol_include_once('/mmimail/class/mmimailacl.class.php');

/**
 * Pont entre les emails et l'agenda Dolibarr.
 */
class MmimailCalendar
{
	/**
	 * @var DoliDB Base
	 */
	public $db;

	/**
	 * @var string Dernière erreur
	 */
	public $error = '';

	/**
	 * Constructeur.
	 *
	 * @param DoliDB $db Base
	 */
	/** Type d'élément porté par un événement créé depuis un email. */
	const ELEMENT_TYPE = 'mmimail_message';

	public function __construct(DoliDB $db)
	{
		$this->db = $db;
	}

	/**
	 * Le libellé d'un événement créé depuis un message.
	 *
	 * Fonction pure. Le sujet est tronqué proprement, sur un mot et non au
	 * milieu, parce qu'un libellé d'agenda coupé en plein mot se lit mal dans
	 * une liste. Le préfixe dit d'où vient l'événement.
	 *
	 * @param  string $sujet Sujet du message
	 * @param  int    $max   Longueur maximale
	 * @return string        Libellé
	 */
	public static function eventLabel($sujet, $max = 90)
	{
		$sujet = trim(preg_replace('/\s+/', ' ', (string) $sujet));
		if ($sujet === '') {
			return 'Email sans sujet';
		}
		$prefixe = 'Email : ';
		$place = max(10, (int) $max - strlen($prefixe));
		if (function_exists('mb_strlen') && mb_strlen($sujet, 'UTF-8') > $place) {
			$coupe = mb_substr($sujet, 0, $place, 'UTF-8');
			// Couper sur le dernier espace : « Re: Votre comm… » plutôt que
			// « Re: Votre commandeen cours ».
			$espace = mb_strrpos($coupe, ' ', 0, 'UTF-8');
			if ($espace !== false && $espace > $place / 2) {
				$coupe = mb_substr($coupe, 0, $espace, 'UTF-8');
			}
			$sujet = $coupe.'…';
		}

		return $prefixe.$sujet;
	}

	/**
	 * Crée un événement d'agenda à partir d'un message indexé.
	 *
	 * @param  User   $user       Utilisateur
	 * @param  int    $fk_message Message
	 * @param  int    $datep      Date de l'événement
	 * @param  int    $duree      Durée en minutes
	 * @param  string $type       Code de type d'action Dolibarr
	 * @return int                Identifiant créé, ou -1
	 */
	public function createEvent(User $user, $fk_message, $datep = 0, $duree = 60, $type = 'AC_RDV')
	{
		$acl = new MmimailAcl($this->db);
		if (!$acl->canReadMessage($user, (int) $fk_message)) {
			$this->error = 'Message introuvable ou non autorisé';

			return -1;
		}

		$sql = "SELECT m.rowid, m.subject, m.date_msg, m.fk_sender_address, a.email";
		$sql .= " FROM ".MAIN_DB_PREFIX."mmimail_message m";
		$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."mmimail_address a ON a.rowid = m.fk_sender_address";
		$sql .= " WHERE m.rowid = ".((int) $fk_message);
		$resql = $this->db->query($sql);
		$msg = ($resql ? $this->db->fetch_object($resql) : null);
		if (!$msg) {
			$this->error = 'Message introuvable';

			return -1;
		}

		// Le tiers et le contact, déduits du message : c'est ce qui évite de les
		// ressaisir, et c'est tout l'intérêt de partir de l'email.
		$cibles = $this->partiesOf((int) $fk_message);

		require_once DOL_DOCUMENT_ROOT.'/comm/action/class/actioncomm.class.php';
		$event = new ActionComm($this->db);
		$event->type_code = $type;
		$event->label = self::eventLabel((string) $msg->subject);
		$event->datep = ((int) $datep > 0 ? (int) $datep : dol_now());
		$event->datef = $event->datep + (max(0, (int) $duree) * 60);
		$event->percentage = -1;
		$event->userownerid = (int) $user->id;
		if (!empty($cibles['fk_soc'])) {
			$event->socid = (int) $cibles['fk_soc'];
		}
		if (!empty($cibles['fk_contact'])) {
			$event->contact_id = (int) $cibles['fk_contact'];
		}
		// On POINTE le message, on ne recopie pas son contenu : une seconde
		// version du corps divergerait de l'originale.
		$event->fk_element = (int) $fk_message;
		$event->elementtype = self::ELEMENT_TYPE;
		$event->note_private = 'Créé depuis l\'email du '
			.dol_print_date($this->db->jdate($msg->date_msg), 'dayhour')
			.' ('.(string) $msg->email.')';

		$res = $event->create($user);
		if ($res <= 0) {
			$this->error = $event->error ?: implode(', ', (array) $event->errors);

			return -1;
		}

		return (int) $res;
	}

	/**
	 * Le tiers et le contact rattachés à un message.
	 *
	 * @param  int $fk_message Message
	 * @return array           ['fk_soc' =>, 'fk_contact' =>]
	 */
	public function partiesOf($fk_message)
	{
		$out = array('fk_soc' => 0, 'fk_contact' => 0);
		$sql = "SELECT l.element_type, l.fk_element FROM ".MAIN_DB_PREFIX."mmimail_message_link l";
		$sql .= " WHERE l.fk_message = ".((int) $fk_message);
		$sql .= " AND l.element_type IN ('societe', 'socpeople')";
		$resql = $this->db->query($sql);
		while ($resql && ($o = $this->db->fetch_object($resql))) {
			if ((string) $o->element_type === 'societe' && empty($out['fk_soc'])) {
				$out['fk_soc'] = (int) $o->fk_element;
			}
			if ((string) $o->element_type === 'socpeople' && empty($out['fk_contact'])) {
				$out['fk_contact'] = (int) $o->fk_element;
			}
		}

		// Un contact sans tiers : on prend celui de sa fiche, pour que
		// l'événement soit rattaché à la société et apparaisse sur sa page.
		if (empty($out['fk_soc']) && !empty($out['fk_contact'])) {
			$sql = "SELECT fk_soc FROM ".MAIN_DB_PREFIX."socpeople WHERE rowid = ".((int) $out['fk_contact']);
			$resql = $this->db->query($sql);
			if ($resql && ($o = $this->db->fetch_object($resql))) {
				$out['fk_soc'] = (int) $o->fk_soc;
			}
		}

		return $out;
	}

	/**
	 * Les événements d'agenda créés depuis ce message (RM4259).
	 *
	 * createEvent() fait POINTER l'événement sur le message (fk_element,
	 * elementtype) : on relit ce lien, pour dire qu'un rendez-vous existe déjà
	 * avant d'en proposer un second.
	 *
	 * @param  int $fk_message Message
	 * @return array           Lignes : id, label, datep, percent, type_label
	 */
	public function eventsOf($fk_message)
	{
		$out = array();
		if ((int) $fk_message <= 0) {
			return $out;
		}
		$sql = "SELECT a.id, a.label, a.datep, a.percent, c.libelle AS type_label";
		$sql .= " FROM ".MAIN_DB_PREFIX."actioncomm a";
		$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."c_actioncomm c ON c.id = a.fk_action";
		$sql .= " WHERE a.elementtype = '".self::ELEMENT_TYPE."'";
		$sql .= " AND a.fk_element = ".((int) $fk_message);
		$sql .= " AND a.entity IN (".getEntity('agenda').")";
		$sql .= " ORDER BY a.datep DESC";
		$resql = $this->db->query($sql);
		while ($resql && ($o = $this->db->fetch_object($resql))) {
			$out[] = $o;
		}

		return $out;
	}

	/**
	 * Parmi ces messages, ceux qui ont déjà un événement — une seule requête pour
	 * toute une page de liste (RM4259).
	 *
	 * @param  int[] $ids Messages
	 * @return array      fk_message => nombre d'événements
	 */
	public function countEventsFor(array $ids)
	{
		$ids = array_values(array_filter(array_map('intval', $ids)));
		$out = array();
		if (empty($ids)) {
			return $out;
		}
		$sql = "SELECT a.fk_element, COUNT(*) AS n FROM ".MAIN_DB_PREFIX."actioncomm a";
		$sql .= " WHERE a.elementtype = '".self::ELEMENT_TYPE."'";
		$sql .= " AND a.fk_element IN (".implode(',', $ids).")";
		$sql .= " AND a.entity IN (".getEntity('agenda').")";
		$sql .= " GROUP BY a.fk_element";
		$resql = $this->db->query($sql);
		while ($resql && ($o = $this->db->fetch_object($resql))) {
			$out[(int) $o->fk_element] = (int) $o->n;
		}

		return $out;
	}

	/**
	 * Les prochains rendez-vous d'un tiers.
	 *
	 * Affichés à côté du message : « il écrit, et on le voit mardi » change la
	 * réponse qu'on lui fait.
	 *
	 * @param  int $fk_soc Tiers
	 * @param  int $limite Nombre d'événements
	 * @return array       Lignes
	 */
	public function upcoming($fk_soc, $limite = 5)
	{
		$out = array();
		if ((int) $fk_soc <= 0) {
			return $out;
		}
		$sql = "SELECT a.id, a.label, a.datep, a.datep2, a.fk_user_action, c.libelle AS type_label";
		$sql .= " FROM ".MAIN_DB_PREFIX."actioncomm a";
		$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."c_actioncomm c ON c.id = a.fk_action";
		$sql .= " WHERE a.fk_soc = ".((int) $fk_soc);
		$sql .= " AND a.datep >= '".$this->db->idate(dol_now())."'";
		$sql .= " ORDER BY a.datep ASC";
		$sql .= $this->db->plimit(max(1, (int) $limite), 0);
		$resql = $this->db->query($sql);
		while ($resql && ($o = $this->db->fetch_object($resql))) {
			$out[] = $o;
		}

		return $out;
	}

	/**
	 * Lit une invitation iCalendar et en extrait l'essentiel.
	 *
	 * Fonction pure, et volontairement tolérante : les fichiers `.ics` produits
	 * par les clients sont souvent approximatifs — lignes repliées, champs avec
	 * paramètres, fuseaux variés. On lit ce qu'on sait lire et on laisse le
	 * reste, plutôt que de refuser une invitation parce qu'un champ manque.
	 *
	 * @param  string $ics Contenu du fichier
	 * @return array       ['summary' =>, 'dtstart' =>, 'dtend' =>, 'location' =>, 'uid' =>]
	 */
	public static function parseIcs($ics)
	{
		$out = array('summary' => '', 'dtstart' => 0, 'dtend' => 0, 'location' => '', 'uid' => '');
		$ics = (string) $ics;
		if ($ics === '' || stripos($ics, 'BEGIN:VEVENT') === false) {
			return $out;
		}

		// Les lignes repliées : la RFC 5545 coupe à 75 octets et continue par
		// une espace ou une tabulation. Sans ce dépliage, un sujet long est
		// tronqué au milieu.
		$plat = preg_replace("/\r\n[ \t]/", '', str_replace("\n", "\r\n", str_replace("\r\n", "\n", $ics)));
		foreach (preg_split("/\r\n|\n/", (string) $plat) as $ligne) {
			$pos = strpos($ligne, ':');
			if ($pos === false) {
				continue;
			}
			$cle = strtoupper(substr($ligne, 0, $pos));
			$valeur = substr($ligne, $pos + 1);
			// Les paramètres : « DTSTART;TZID=Europe/Paris » reste un DTSTART.
			if (strpos($cle, ';') !== false) {
				$cle = substr($cle, 0, strpos($cle, ';'));
			}
			switch ($cle) {
				case 'SUMMARY':
					$out['summary'] = self::unescapeIcs($valeur);
					break;
				case 'LOCATION':
					$out['location'] = self::unescapeIcs($valeur);
					break;
				case 'UID':
					$out['uid'] = trim($valeur);
					break;
				case 'DTSTART':
					$out['dtstart'] = self::icsDate($valeur);
					break;
				case 'DTEND':
					$out['dtend'] = self::icsDate($valeur);
					break;
			}
		}

		return $out;
	}

	/**
	 * Déséchappe une valeur iCalendar.
	 *
	 * @param  string $v Valeur
	 * @return string    Valeur lisible
	 */
	public static function unescapeIcs($v)
	{
		return trim(str_replace(array('\\n', '\\N', '\\,', '\;', '\\\\'),
			array("\n", "\n", ',', ';', '\\'), (string) $v));
	}

	/**
	 * Une date iCalendar en horodatage.
	 *
	 * @param  string $v Valeur, « 20261215T140000Z » ou « 20261215 »
	 * @return int       Horodatage, ou 0
	 */
	public static function icsDate($v)
	{
		$v = trim((string) $v);
		if ($v === '') {
			return 0;
		}
		if (preg_match('/^(\d{4})(\d{2})(\d{2})T(\d{2})(\d{2})(\d{2})(Z?)$/', $v, $m)) {
			if ($m[7] === 'Z') {
				return (int) gmmktime((int) $m[4], (int) $m[5], (int) $m[6], (int) $m[2], (int) $m[3], (int) $m[1]);
			}

			return (int) dol_mktime((int) $m[4], (int) $m[5], (int) $m[6], (int) $m[2], (int) $m[3], (int) $m[1]);
		}
		// Journée entière.
		if (preg_match('/^(\d{4})(\d{2})(\d{2})$/', $v, $m)) {
			return (int) dol_mktime(0, 0, 0, (int) $m[2], (int) $m[3], (int) $m[1]);
		}

		return 0;
	}
}
