<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/class/mmimailreconcile.class.php
 * \ingroup mmimail
 * \brief   Suivre les messages que l'utilisateur déplace ou supprime (RM3330).
 *
 * Un commercial range ses emails depuis son propre client de messagerie : il en
 * déplace, il en supprime. Nos pointeurs (dossier + UID) deviennent alors faux,
 * et il faut distinguer trois situations que rien ne permet de confondre :
 *
 *  - DÉPLACÉ    : le message est ailleurs, on le retrouve par son Message-ID ;
 *  - EFFACÉ     : il n'est nulle part, APRÈS un balayage complet réussi ;
 *  - NON RETROUVÉ : le balayage n'a pas pu aller au bout (dossier inaccessible,
 *                   incident, quota) — on réessaiera, et on ne conclut RIEN.
 *
 * La règle qui tient tout : « effacé » ne se pose jamais sans avoir vraiment
 * regardé partout. Un dossier momentanément inaccessible ne doit pas faire
 * croire à une suppression.
 */

require_once dirname(__FILE__).'/mmimailaccount.class.php';
require_once dirname(__FILE__).'/mmimailsync.class.php';

/**
 * Réconciliation des emplacements.
 */
class MmimailReconcile
{
	/** @var DoliDB */
	public $db;
	/** @var string */
	public $error = '';
	/** @var array Compteurs du dernier passage */
	public $stats = array('checked' => 0, 'present' => 0, 'moved' => 0, 'deleted' => 0, 'unknown' => 0, 'errors' => 0);
	/** @var string Compte-rendu du dernier passage */
	public $output = '';

	const STATE_PRESENT = 'present';
	const STATE_MOVED = 'moved';
	const STATE_DELETED = 'deleted';
	const STATE_UNKNOWN = 'unknown';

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
	 * Point d'entrée de la tâche planifiée : vérifie les emplacements les moins
	 * récemment contrôlés.
	 *
	 * @param  int $limit Nombre d'emplacements à vérifier (0 = valeur par défaut)
	 * @return int        0 si OK (convention cron Dolibarr), < 0 sinon
	 */
	public function run($limit = 0)
	{
		$limit = (int) ($limit ?: getDolGlobalInt('MMIMAIL_RECONCILE_BATCH', 500));

		$sql = "SELECT l.rowid, l.fk_message, l.fk_account, l.folder, l.uidvalidity, l.uid, l.state,";
		$sql .= " m.message_id";
		$sql .= " FROM ".MAIN_DB_PREFIX."mmimail_location l";
		$sql .= " INNER JOIN ".MAIN_DB_PREFIX."mmimail_message m ON m.rowid = l.fk_message";
		$sql .= " INNER JOIN ".MAIN_DB_PREFIX."mmimail_account a ON a.rowid = l.fk_account";
		// Un emplacement déjà constaté effacé n'a plus à être revérifié : le
		// message ne revient pas. « Non retrouvé », en revanche, se réessaie.
		$sql .= " WHERE l.state <> '".self::STATE_DELETED."'";
		$sql .= " AND a.sync_state = '".MmimailAccount::STATE_ACTIVE."'";
		$sql .= " ORDER BY l.date_checked IS NULL DESC, l.date_checked ASC";
		$sql .= $this->db->plimit($limit, 0);

		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			return -1;
		}

		$rows = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$rows[] = $obj;
		}

		// Une connexion par compte, pas une par message.
		$byAccount = array();
		foreach ($rows as $row) {
			$byAccount[(int) $row->fk_account][] = $row;
		}

		foreach ($byAccount as $accountId => $locations) {
			$account = new MmimailAccount($this->db);
			if ($account->fetch($accountId) <= 0) {
				continue;
			}
			$sync = new MmimailSync($this->db);
			$protocol = $sync->openProtocol($account);
			if ($protocol === null) {
				// Compte injoignable : aucun de ses messages ne peut être
				// déclaré effacé. On les laisse tels quels.
				$this->stats['errors']++;
				dol_syslog('MmimailReconcile: compte '.$accountId.' injoignable — '.$sync->error, LOG_WARNING);
				continue;
			}
			foreach ($locations as $location) {
				$this->reconcileOne($protocol, $account, $location);
			}
			$protocol->logout();
		}

		$this->output = sprintf('%d emplacement(s) vérifié(s) : %d présent(s), %d déplacé(s), %d effacé(s), %d non retrouvé(s), %d erreur(s)',
			$this->stats['checked'], $this->stats['present'], $this->stats['moved'],
			$this->stats['deleted'], $this->stats['unknown'], $this->stats['errors']);

		return 0;
	}

	/**
	 * Vérifie un emplacement et met son état à jour.
	 *
	 * @param  MmimailProtocol $protocol Connexion ouverte
	 * @param  MmimailAccount  $account  Compte
	 * @param  object          $location Ligne d'emplacement (avec message_id)
	 * @return string                    Nouvel état
	 */
	public function reconcileOne($protocol, MmimailAccount $account, $location)
	{
		$this->stats['checked']++;

		// 1. Le message est-il encore là où on l'avait laissé ?
		if ($this->uidStillThere($protocol, $location->folder, (int) $location->uid)) {
			$this->saveState((int) $location->rowid, self::STATE_PRESENT, $location->folder, (int) $location->uid, (int) $location->uidvalidity);
			$this->stats['present']++;

			return self::STATE_PRESENT;
		}

		// 2. Sinon, on le cherche — par son Message-ID, qui ne change pas.
		$found = $this->locate($protocol, $account, (string) $location->message_id, (string) $location->folder);

		if ($found === null) {
			// Le balayage n'a pas pu être mené à son terme : on ne conclut rien.
			$this->saveState((int) $location->rowid, self::STATE_UNKNOWN, $location->folder, (int) $location->uid, (int) $location->uidvalidity);
			$this->stats['unknown']++;

			return self::STATE_UNKNOWN;
		}

		if ($found === false) {
			// Balayage complet, message introuvable : il a été supprimé.
			$this->saveState((int) $location->rowid, self::STATE_DELETED, $location->folder, (int) $location->uid, (int) $location->uidvalidity);
			$this->stats['deleted']++;

			return self::STATE_DELETED;
		}

		$this->saveState((int) $location->rowid, self::STATE_MOVED, $found['folder'], (int) $found['uid'], (int) $found['uidvalidity']);
		$this->stats['moved']++;

		return self::STATE_MOVED;
	}

	/**
	 * L'UID existe-t-il encore dans ce dossier ?
	 *
	 * @param  MmimailProtocol $protocol Connexion
	 * @param  string          $folder   Dossier
	 * @param  int             $uid      UID
	 * @return bool
	 */
	public function uidStillThere($protocol, $folder, $uid)
	{
		if ($uid <= 0) {
			return false;
		}
		try {
			if ($protocol->examineFolder($folder) === false) {
				return false;
			}
			$res = $protocol->fetchItems(array('UID', 'FLAGS'), array($uid), null, true);
		} catch (Exception $e) {
			return false;
		}

		return (is_array($res) && isset($res[$uid]));
	}

	/**
	 * Cherche un message dans la boîte, par son Message-ID.
	 *
	 * L'ordre d'exploration n'est pas anodin : on commence par les dossiers où
	 * un message rangé a le plus de chances de se trouver (archives de l'année,
	 * Envoyés, Réception, Corbeille), puis on balaie le reste. Sur une boîte de
	 * cinquante dossiers, cela évite cinquante requêtes pour un message qui a
	 * simplement été archivé.
	 *
	 * @param  MmimailProtocol $protocol    Connexion
	 * @param  MmimailAccount  $account     Compte
	 * @param  string          $messageId   Identifiant du message
	 * @param  string          $fromFolder  Dossier où il était (exclu de la recherche)
	 * @return array|false|null             Emplacement trouvé, false si absent
	 *                                      partout, null si le balayage a échoué
	 */
	public function locate($protocol, MmimailAccount $account, $messageId, $fromFolder = '')
	{
		$messageId = trim($messageId, " <>\t");
		if ($messageId === '') {
			return null;
		}

		try {
			$all = $protocol->folders('', '*');
		} catch (Exception $e) {
			$this->error = $e->getMessage();
			return null;
		}
		if (!is_array($all) || empty($all)) {
			return null;
		}

		$delimiter = $account->hierarchy_delimiter ?: '/';
		$year = dol_print_date(dol_now(), '%Y');
		$priority = array();
		foreach (array($account->folder_sent, 'INBOX', $account->folder_trash, $account->folder_junk) as $base) {
			$base = (string) $base;
			if ($base === '') {
				continue;
			}
			$priority[] = $base.$delimiter.$year;
			$priority[] = $base;
		}

		$ordered = array();
		foreach ($priority as $path) {
			if (isset($all[$path]) && $path !== $fromFolder) {
				$ordered[$path] = true;
			}
		}
		foreach (array_keys($all) as $path) {
			if ($path !== $fromFolder) {
				$ordered[$path] = true;
			}
		}

		$complete = true;
		foreach (array_keys($ordered) as $path) {
			$flags = isset($all[$path]['flags']) ? (array) $all[$path]['flags'] : array();

			// Le MÊME juge que la collecte (RM4091) : sans ça, la
			// réconciliation retrouverait un message dans un dossier que la
			// collecte refuse, et l'y relocaliserait.
			$hors = MmimailSync::folderOutOfScope($account, $path, $flags, $delimiter);
			if ($hors !== '') {
				// Distinction qui compte pour la conclusion « supprimé du
				// serveur ». Un dossier EXCLU, hors liste blanche ou spécial non
				// collecté reste un endroit où le message peut être rangé : ne
				// l'ayant pas regardé, on ne peut pas affirmer qu'il a disparu,
				// et la recherche est déclarée incomplète.
				//
				// Un « noselect » n'est pas un dossier, et une VUE (\All,
				// \Flagged) ne range rien — elle reflète des messages qui sont
				// dans de vrais dossiers, lesquels sont fouillés par ailleurs.
				// Ces deux cas ne rendent donc PAS la recherche incomplète.
				if ($hors !== 'noselect' && $hors !== 'virtuel') {
					$complete = false;
				}

				continue;
			}

			try {
				$info = $protocol->examineFolder($path);
				if ($info === false) {
					$complete = false;
					continue;
				}
				$found = $protocol->search(array('HEADER Message-ID "'.$messageId.'"'), true);
			} catch (Exception $e) {
				$complete = false;
				continue;
			}

			if (is_array($found) && !empty($found)) {
				return array(
					'folder'      => $path,
					'uid'         => (int) end($found),
					'uidvalidity' => (int) (isset($info['uidvalidity']) ? $info['uidvalidity'] : 0),
				);
			}
		}

		// Introuvable : « effacé » seulement si TOUS les dossiers ont pu être lus.
		return $complete ? false : null;
	}

	/**
	 * Enregistre l'état d'un emplacement.
	 *
	 * @param  int    $rowid       Emplacement
	 * @param  string $state       Nouvel état
	 * @param  string $folder      Dossier (mis à jour si le message a bougé)
	 * @param  int    $uid         UID
	 * @param  int    $uidvalidity UIDVALIDITY
	 * @return int                 1 si OK, -1 sinon
	 */
	public function saveState($rowid, $state, $folder, $uid, $uidvalidity)
	{
		$sql = "UPDATE ".MAIN_DB_PREFIX."mmimail_location SET";
		$sql .= " state = '".$this->db->escape($state)."'";
		$sql .= ", folder = '".$this->db->escape($folder)."'";
		$sql .= ", uid = ".(int) $uid;
		$sql .= ", uidvalidity = ".(int) $uidvalidity;
		$sql .= ", date_checked = '".$this->db->idate(dol_now())."'";
		$sql .= " WHERE rowid = ".(int) $rowid;

		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			return -1;
		}

		return 1;
	}

	/**
	 * Localisation À LA DEMANDE, quand l'utilisateur ouvre un message qui n'est
	 * plus à son emplacement. C'est le chemin qui évite de lui montrer une
	 * erreur pour un message simplement rangé ailleurs.
	 *
	 * @param  object $location Ligne d'emplacement (rowid, fk_account, folder, uid)
	 * @return object|null      Emplacement à jour, ou null si introuvable
	 */
	public function relocateNow($location)
	{
		$account = new MmimailAccount($this->db);
		if ($account->fetch((int) $location->fk_account) <= 0) {
			$this->error = 'compte de messagerie introuvable';
			return null;
		}

		$sql = "SELECT message_id FROM ".MAIN_DB_PREFIX."mmimail_message WHERE rowid = ".(int) $location->fk_message;
		$resql = $this->db->query($sql);
		if (!$resql || !($row = $this->db->fetch_object($resql))) {
			return null;
		}

		$sync = new MmimailSync($this->db);
		$protocol = $sync->openProtocol($account);
		if ($protocol === null) {
			$this->error = $sync->error;
			return null;
		}

		$found = $this->locate($protocol, $account, (string) $row->message_id, (string) $location->folder);
		$protocol->logout();

		if (!is_array($found)) {
			// Introuvable ou balayage incomplet : on note l'état, sans conclure
			// à tort, et l'appelant se rabattra sur le texte enregistré.
			$this->saveState((int) $location->rowid, ($found === false ? self::STATE_DELETED : self::STATE_UNKNOWN),
				$location->folder, (int) $location->uid, (int) $location->uidvalidity);
			$this->error = ($found === false)
				? 'message supprimé du serveur'
				: 'message introuvable pour le moment (dossier inaccessible)';

			return null;
		}

		$this->saveState((int) $location->rowid, self::STATE_MOVED, $found['folder'], (int) $found['uid'], (int) $found['uidvalidity']);

		$location->folder = $found['folder'];
		$location->uid = (int) $found['uid'];
		$location->uidvalidity = (int) $found['uidvalidity'];
		$location->state = self::STATE_MOVED;

		return $location;
	}
}
