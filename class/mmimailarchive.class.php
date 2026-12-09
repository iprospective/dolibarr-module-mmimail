<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/class/mmimailarchive.class.php
 * \ingroup mmimail
 * \brief   Archivage annuel : ranger les boîtes volumineuses (RM3338).
 *
 * Déplacer les messages d'une année vers `Archives/AAAA`, et les envoyés vers
 * le sous-dossier annuel des Envoyés. C'est une opération qui **modifie la
 * messagerie de quelqu'un**, donc elle obéit aux mêmes règles que les actions
 * du webmail : rien sans autorisation d'écriture sur la boîte, rien sans
 * confirmation, et jamais d'effacement.
 *
 * Le parti pris de cette classe est de **proposer** avant d'agir. `survey()`
 * regarde la boîte et dit ce qu'il y a à archiver, année par année, avec le
 * volume et le dossier cible calculé. L'utilisateur choisit dans une liste de
 * propositions au lieu de deviner un nom de dossier et une année.
 */

dol_include_once('/mmimail/class/mmimailaccount.class.php');
dol_include_once('/mmimail/class/mmimailsync.class.php');
dol_include_once('/mmimail/class/mmimailfolders.class.php');

/**
 * Archivage annuel des boîtes.
 */
class MmimailArchive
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
	 * @var array Compteurs de la dernière opération
	 */
	public $stats = array('moved' => 0, 'created' => 0, 'skipped' => 0, 'errors' => 0);

	/**
	 * Nom du dossier d'archives, sous lequel les années sont rangées.
	 */
	const BASE = 'Archives';

	/**
	 * Constructeur.
	 *
	 * @param DoliDB $db Base
	 */
	public function __construct(DoliDB $db)
	{
		$this->db = $db;
	}

	/**
	 * Le dossier cible pour une année donnée.
	 *
	 * Fonction pure. Deux conventions, et le choix n'est pas arbitraire :
	 *
	 *   - un message REÇU va sous `Archives/AAAA`, à la racine de la boîte,
	 *     parce qu'on cherche « mes archives de 2023 » sans se souvenir du
	 *     dossier d'origine ;
	 *   - un message ENVOYÉ va sous `Envoyés/AAAA`, c'est-à-dire un
	 *     sous-dossier du dossier d'envois lui-même, parce qu'on cherche
	 *     « ce que j'ai envoyé en 2023 » et qu'on le cherche dans les Envoyés.
	 *
	 * Le séparateur est celui du serveur : « / » chez la plupart, « . » chez
	 * Dovecot et Courier. Le composer à la main donnerait des dossiers nommés
	 * « Archives/2023 » là où le serveur attend « Archives.2023 ».
	 *
	 * @param  int    $year      Année
	 * @param  string $separator Séparateur de hiérarchie
	 * @param  bool   $isSent    Le message vient-il du dossier d'envois
	 * @param  string $sentRoot  Nom du dossier d'envois
	 * @return string            Chemin du dossier cible, ou '' si l'année est absurde
	 */
	public static function targetFolder($year, $separator = '/', $isSent = false, $sentRoot = '')
	{
		$year = (int) $year;
		// Une année hors de ces bornes signale une date d'en-tête fantaisiste —
		// il en existe — et non une volonté d'archiver.
		if ($year < 1990 || $year > 2200) {
			return '';
		}
		$sep = ($separator !== '' ? $separator : '/');

		if ($isSent) {
			$racine = trim((string) $sentRoot);
			if ($racine === '') {
				return '';
			}

			return $racine.$sep.$year;
		}

		return self::BASE.$sep.$year;
	}

	/**
	 * Ce dossier est-il ce dossier-là, ou l'un de ses sous-dossiers ?
	 *
	 * Fonction pure. « Sent/2023 » appartient à « Sent », et ce n'est pas un
	 * détail : sans cela, les envois déjà rangés par année étaient traités
	 * comme des messages reçus.
	 *
	 * @param  string $folder    Dossier à juger
	 * @param  string $racine    Dossier de référence
	 * @param  string $separator Séparateur de hiérarchie
	 * @return bool              Vrai si $folder est $racine ou en dessous
	 */
	public static function belongsTo($folder, $racine, $separator = '/')
	{
		$folder = (string) $folder;
		$racine = trim((string) $racine);
		if ($folder === '' || $racine === '') {
			return false;
		}
		if ($folder === $racine) {
			return true;
		}
		$sep = ($separator !== '' ? $separator : '/');

		return strpos($folder, $racine.$sep) === 0;
	}

	/**
	 * Ce dossier doit-il rester où il est, quoi qu'il arrive ?
	 *
	 * La corbeille, les indésirables et les brouillons ne s'archivent pas :
	 *
	 *   - un message jeté reste jeté. L'archiver le ferait ressurgir dans les
	 *     archives, c'est-à-dire exactement là où on va chercher ce qu'on veut
	 *     garder ;
	 *   - un indésirable archivé polluerait ces mêmes archives ;
	 *   - un brouillon n'a jamais été envoyé, il n'appartient à aucune année
	 *     d'échanges.
	 *
	 * Fonction pure, hors la lecture du compte pour les noms de dossiers.
	 *
	 * @param  string         $folder  Dossier
	 * @param  MmimailAccount $account Compte
	 * @return bool                    Vrai s'il ne faut pas y toucher
	 */
	public static function isNotArchivable($folder, MmimailAccount $account)
	{
		$folder = (string) $folder;
		if ($folder === '') {
			return true;
		}
		$nature = MmimailSync::specialKind(array(), $account, $folder);

		return in_array($nature, array('trash', 'junk', 'drafts'), true);
	}

	/**
	 * Ce qu'il y a à archiver dans cette boîte, année par année.
	 *
	 * C'est la partie « options intelligentes » : plutôt que de demander une
	 * année et un dossier, on regarde l'index et on propose. L'année en cours
	 * et la précédente sont écartées des propositions par défaut — archiver ce
	 * sur quoi on travaille encore n'a pas de sens, et c'est l'erreur qu'on
	 * commet quand une liste propose tout.
	 *
	 * @param  MmimailAccount $account Compte
	 * @param  int            $garde   Années récentes à ne pas proposer
	 * @return array                   Propositions, l'année la plus ancienne d'abord
	 */
	public function survey(MmimailAccount $account, $garde = 2)
	{
		$separator = (string) ($account->hierarchy_delimiter ?: '/');
		$sentRoot = (string) $account->folder_sent;
		$limite = (int) date('Y') - max(0, (int) $garde) + 1;

		$sql = "SELECT YEAR(m.date_msg) AS annee, l.folder, m.direction, COUNT(*) AS nb";
		$sql .= " FROM ".MAIN_DB_PREFIX."mmimail_location l";
		$sql .= " INNER JOIN ".MAIN_DB_PREFIX."mmimail_message m ON m.rowid = l.fk_message";
		$sql .= " WHERE l.fk_account = ".((int) $account->id);
		$sql .= " AND l.state = 'present'";
		$sql .= " AND m.date_msg IS NOT NULL";
		$sql .= " GROUP BY annee, l.folder, m.direction";
		$sql .= " ORDER BY annee ASC";

		$parAnnee = array();
		$resql = $this->db->query($sql);
		while ($resql && ($o = $this->db->fetch_object($resql))) {
			$annee = (int) $o->annee;
			if ($annee <= 0 || $annee >= $limite) {
				continue;
			}
			// C'est le DOSSIER qui décide, pas la direction du message. Un
			// courrier reçu dans INBOX mais marqué « sortant » — une copie à
			// soi-même, un retour de liste — n'a rien à faire dans les Envoyés
			// archivés. Constaté sur une vraie boîte : deux messages d'INBOX
			// partaient vers Sent/2023.
			// Un sous-dossier du dossier d'envois en fait partie : « Sent/2023 »
			// est un dossier d'envois, pas un dossier reçu.
			$estEnvoi = self::belongsTo((string) $o->folder, $sentRoot, $separator);

			// On n'archive PAS la corbeille, les indésirables ni les brouillons.
			// Constaté sur une vraie boîte : « Spam » et « Trash » partaient
			// vers Archives/2024, ce qui polluerait les archives de ce que
			// l'utilisateur avait précisément jeté. Un message supprimé reste
			// dans la corbeille, où son sort appartient à son propriétaire.
			if (self::isNotArchivable((string) $o->folder, $account)) {
				continue;
			}

			$cible = self::targetFolder($annee, $separator, $estEnvoi, $sentRoot);
			if ($cible === '') {
				continue;
			}
			// Déjà rangé : un dossier dont la cible est lui-même n'a rien à
			// faire. C'est ce test, et lui seul, qui écarte « Sent/2023 »
			// — dont la cible EST « Sent/2023 ». J'avais ajouté une règle
			// « se termine par l'année » en plus : elle écartait aussi
			// « INBOX/2023 », qui doit bien être archivé, et ne proposait donc
			// plus rien du tout. Une seule règle suffit.
			if ((string) $o->folder === $cible) {
				continue;
			}
			if (!isset($parAnnee[$annee])) {
				$parAnnee[$annee] = array('year' => $annee, 'messages' => 0, 'folders' => array());
			}
			$parAnnee[$annee]['messages'] += (int) $o->nb;
			// Regroupé par couple source/cible : la requête groupe aussi par
			// direction, ce qui donnait deux lignes « INBOX/2023 → Archives/2023 »
			// dans la confirmation. Afficher deux fois le même mouvement fait
			// douter de ce qu'on s'apprête à lancer.
			$cle = (string) $o->folder.'>'.$cible;
			if (!isset($parAnnee[$annee]['folders'][$cle])) {
				$parAnnee[$annee]['folders'][$cle] = array(
					'from' => (string) $o->folder,
					'to' => $cible,
					'messages' => 0,
					'is_sent' => $estEnvoi,
				);
			}
			$parAnnee[$annee]['folders'][$cle]['messages'] += (int) $o->nb;
		}
		ksort($parAnnee);
		foreach ($parAnnee as $a => $def) {
			$parAnnee[$a]['folders'] = array_values($def['folders']);
		}

		return array_values($parAnnee);
	}

	/**
	 * Archive une année.
	 *
	 * @param  User           $user    Utilisateur
	 * @param  MmimailAccount $account Compte
	 * @param  int            $year    Année
	 * @param  bool           $dryRun  Ne rien déplacer, seulement compter
	 * @param  int            $lot     Taille des lots
	 * @return int                      Nombre de messages déplacés, ou -1
	 */
	public function run(User $user, MmimailAccount $account, $year, $dryRun = true, $lot = 200)
	{
		$this->stats = array('moved' => 0, 'created' => 0, 'skipped' => 0, 'errors' => 0);

		// Même règle que les actions du webmail (RM4091) : une boîte en lecture
		// seule ne se fait pas réorganiser. L'archivage déplace des centaines
		// de messages ; c'est l'opération la moins réversible du module.
		if (!$dryRun && !$account->allowsWrite()) {
			$this->error = 'Cette boîte est en LECTURE SEULE : l\'archivage déplacerait des messages.'
				.' Autoriser l\'écriture sur la fiche du compte avant de l\'utiliser.';

			return -1;
		}

		$propositions = $this->survey($account, 0);
		$cible = null;
		foreach ($propositions as $p) {
			if ((int) $p['year'] === (int) $year) {
				$cible = $p;
				break;
			}
		}
		if ($cible === null) {
			$this->error = 'Rien à archiver pour '.((int) $year);

			return 0;
		}

		if ($dryRun) {
			$this->stats['skipped'] = (int) $cible['messages'];

			return 0;
		}

		$sync = new MmimailSync($this->db);
		$protocol = $sync->openProtocol($account);
		if ($protocol === null) {
			$this->error = 'Connexion impossible : '.$sync->error;

			return -1;
		}

		$deplaces = 0;
		foreach ($cible['folders'] as $mouvement) {
			$res = $this->moveFolderYear($protocol, $account, $mouvement, (int) $year, $lot);
			if ($res < 0) {
				$this->stats['errors']++;
				continue;
			}
			$deplaces += $res;
		}
		$this->stats['moved'] = $deplaces;

		dol_syslog('MmimailArchive: compte '.$account->id.' année '.$year.' — '
			.$deplaces.' message(s) déplacé(s) par l\'utilisateur '.$user->id, LOG_NOTICE);

		return $deplaces;
	}

	/**
	 * Déplace les messages d'une année, d'un dossier vers son archive.
	 *
	 * @param  MmimailProtocol $protocol  Protocole
	 * @param  MmimailAccount  $account   Compte
	 * @param  array           $mouvement ['from' =>, 'to' =>]
	 * @param  int             $year      Année
	 * @param  int             $lot       Taille des lots
	 * @return int                        Messages déplacés, ou -1
	 */
	private function moveFolderYear($protocol, MmimailAccount $account, $mouvement, $year, $lot = 200)
	{
		$source = (string) $mouvement['from'];
		$destination = (string) $mouvement['to'];

		$info = $protocol->examineFolder($source);
		if ($info === false) {
			$this->error = 'Dossier source inaccessible : '.$source;

			return -1;
		}
		$uidvalidity = isset($info['uidvalidity']) ? (int) $info['uidvalidity'] : 0;

		// Le dossier cible, créé au besoin. Un CREATE sur un dossier existant
		// échoue : ce n'est pas une erreur, c'est le cas normal à la reprise.
		if ($protocol->createFolder($destination) !== false) {
			$this->stats['created']++;
		}

		// Les UID à déplacer viennent de l'INDEX et non d'une recherche IMAP :
		// l'index sait l'année de chaque message, le serveur ne sait chercher
		// que sur une date d'en-tête parfois absente ou fantaisiste.
		$sql = "SELECT l.rowid, l.uid FROM ".MAIN_DB_PREFIX."mmimail_location l";
		$sql .= " INNER JOIN ".MAIN_DB_PREFIX."mmimail_message m ON m.rowid = l.fk_message";
		$sql .= " WHERE l.fk_account = ".((int) $account->id);
		$sql .= " AND l.folder = '".$this->db->escape($source)."'";
		$sql .= " AND l.state = 'present'";
		$sql .= " AND YEAR(m.date_msg) = ".((int) $year);
		if ($uidvalidity > 0) {
			$sql .= " AND l.uidvalidity = ".$uidvalidity;
		}
		$sql .= " ORDER BY l.uid";
		$sql .= $this->db->plimit((int) $lot, 0);

		$lignes = array();
		$resql = $this->db->query($sql);
		while ($resql && ($o = $this->db->fetch_object($resql))) {
			$lignes[] = $o;
		}
		if (empty($lignes)) {
			return 0;
		}

		$deplaces = 0;
		foreach ($lignes as $ligne) {
			$res = $protocol->moveMessage($destination, (int) $ligne->uid, (int) $ligne->uid, true);
			if ($res === false) {
				$this->stats['errors']++;
				continue;
			}
			// L'UID change en changeant de dossier et nous ne le connaissons
			// pas : on marque « déplacé », et la collecte du dossier d'archives
			// créera le nouvel emplacement. Le message reste consultable
			// pendant l'intervalle, par son autre emplacement s'il en a un.
			$up = "UPDATE ".MAIN_DB_PREFIX."mmimail_location";
			$up .= " SET state = 'moved', date_checked = '".$this->db->idate(dol_now())."'";
			$up .= " WHERE rowid = ".((int) $ligne->rowid);
			$this->db->query($up);
			$deplaces++;
		}

		return $deplaces;
	}
}
