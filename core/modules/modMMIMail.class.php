<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \defgroup   mmimail     Module MMIMail
 * \brief      Index des emails IMAP et webmail intégré (RM3217).
 * \file       htdocs/custom/mmimail/core/modules/modMMIMail.class.php
 * \ingroup    mmimail
 */
include_once DOL_DOCUMENT_ROOT.'/core/modules/DolibarrModules.class.php';

/**
 * Descripteur du module MMIMail.
 */
class modMMIMail extends DolibarrModules
{
	/**
	 * Constructeur : nom, constantes, répertoires, permissions.
	 *
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		global $langs, $conf;
		$this->db = $db;

		// Numéro libre dans la plage MMI (le plus haut utilisé était 437826).
		$this->numero = 437827;
		$this->rights_class = 'mmimail';
		$this->family = "crm";
		$this->module_position = '91';
		$this->name = preg_replace('/^mod/i', '', get_class($this));
		$this->description = "Index des emails IMAP, rattachement aux tiers et objets, webmail intégré";
		$this->descriptionlong = "MMIMailDescription";
		$this->editor_name = 'MMI Mathieu Moulin iProspective';
		$this->editor_url = 'https://iprospective.fr';
		// 'development' est le marqueur NATIF de Dolibarr : la liste des modules
		// affiche alors un badge, et getVersion() renvoie la traduction de
		// « Development ». Mieux qu'un numéro comme 0.1, qui ne dit rien de l'état
		// réel à qui découvre le module — et ce module n'a pas encore été recetté
		// en production.
		//
		// À remplacer par un vrai numéro de version au moment de la MEP (RM3340).
		$this->version = 'development';
		$this->const_name = 'MAIN_MODULE_'.strtoupper($this->name);
		$this->picto = 'email';

		$this->module_parts = array(
			'triggers' => 1,
			// Le module répond au socle des échanges (liste unifiée des
			// communications), au même titre que les futurs modules SMS et
			// téléphonie.
			// « mmiexchangestab » : le module fournit ses emails à la liste des
			// échanges. « mail » et « main » : reprise des envois (RM3346).
			'hooks' => array('data' => array('mmiexchangestab', 'mail', 'main')),
		);

		// Répertoire temporaire (pièces jointes en cours de rédaction, RM3335).
		$this->dirs = array("/mmimail/temp");

		$this->config_page_url = array("setup.php@mmimail");

		$this->hidden = false;
		$this->depends = array();
		$this->requiredby = array();
		$this->conflictwith = array();
		$this->langfiles = array("mmimail@mmimail");
		$this->phpmin = array(7, 4);
		$this->need_dolibarr_version = array(19, 0);

		// Constantes de configuration. Les dossiers exclus par défaut sont ceux
		// que le demandeur a explicitement mis hors périmètre (RM3217).
		$this->const = array(
			1 => array('MMIMAIL_EXCLUDED_FOLDERS_DEFAULT', 'chaine', 'personnel,privé,prive,personal,private', 'Dossiers IMAP jamais collectés (séparés par des virgules)', 0, 'current', 1),
			2 => array('MMIMAIL_BODY_MAX_BYTES', 'chaine', '65536', 'Taille maximale du texte conservé pour un message', 0, 'current', 1),
			3 => array('MMIMAIL_FETCH_BATCH', 'chaine', '200', 'Nombre de messages lus par lot lors d une passe', 0, 'current', 1),
			// Livré à 0 : le module n'altère pas les envois tant qu'on ne le lui
			// demande pas. La bascule se fait en connaissance de cause, une fois
			// les comptes SMTP renseignés et testés.
			4 => array('MMIMAIL_TAKEOVER_SENDING', 'chaine', '0', 'Les envois Dolibarr partent du compte de l expediteur et sont deposes dans ses Envoyes', 0, 'current', 1),
			5 => array('MMIMAIL_DEFAULT_SEND_ACCOUNT', 'chaine', '0', 'Compte utilise pour les envois automatiques sans utilisateur connecte', 0, 'current', 1),
			6 => array('MMIMAIL_RECONCILE_BATCH', 'chaine', '500', 'Nombre d emplacements verifies par passage de la reconciliation', 0, 'current', 1),
		);

		// Onglets « Échanges », un par objet qui porte une relation (RM3377).
		// La liste n'est PAS écrite ici : elle est lue dans la table du socle,
		// celle-là même que la page utilise pour charger la fiche et vérifier les
		// droits. Deux listes à tenir d'accord auraient divergé au premier ajout,
		// et l'écart ne se voit pas — un onglet manquant ne fait pas d'erreur.
		require_once dirname(dirname(__FILE__)).'/../class/mmiexchanges.class.php';
		$this->tabs = array();
		foreach (MmiExchanges::objectTypes() as $element => $def) {
			$this->tabs[] = array('data' => $def['tab'].':+mmimail:MMIExchangeTabTitle:mmimail@mmimail'
				.':$user->rights->mmimail->message->read'
				.':/mmimail/exchanges.php?objecttype='.$element.'&id=__ID__');
		}
		// Dictionnaire des messageries grand public (RM4272) : un domaine de ces
		// fournisseurs n'appartient à aucun tiers ni à l'entreprise. Premier jeu :
		// sql/data_mmimail_public_domain.sql.
		$this->dictionaries = array(
			'langs' => 'mmimail@mmimail',
			'tabname' => array('c_mmimail_public_domain'),
			'tablib' => array('MMIMailDictPublicDomains'),
			'tabsql' => array('SELECT f.rowid as rowid, f.code, f.label, f.active FROM '.MAIN_DB_PREFIX.'c_mmimail_public_domain as f'),
			'tabsqlsort' => array('code ASC'),
			'tabfield' => array('code,label'),
			'tabfieldvalue' => array('code,label'),
			'tabfieldinsert' => array('code,label'),
			'tabrowid' => array('rowid'),
			'tabcond' => array(isModEnabled('mmimail')),
			'tabhelp' => array(array('code' => 'MMIMailDictPublicDomainsCodeHelp', 'label' => 'MMIMailDictPublicDomainsLabelHelp')),
		);
		$this->boxes = array();

		// Tâches planifiées. Déclarées DÉSACTIVÉES : elles seront activées quand
		// le moteur de collecte (RM3326) et la réconciliation (RM3330) seront livrés.
		$this->cronjobs = array(
			0 => array(
				'label' => 'MMIMailSyncJob',
				'jobtype' => 'method',
				'class' => '/custom/mmimail/class/mmimailsync.class.php',
				'objectname' => 'MmimailSync',
				'method' => 'run',
				'parameters' => '',
				'comment' => 'Collecte incrémentale des comptes actifs',
				'frequency' => 10,
				'unitfrequency' => 60,
				'status' => 0,
				'test' => '$conf->mmimail->enabled',
				'priority' => 50,
			),
			1 => array(
				'label' => 'MMIMailReconcileJob',
				'jobtype' => 'method',
				'class' => '/custom/mmimail/class/mmimailreconcile.class.php',
				'objectname' => 'MmimailReconcile',
				'method' => 'run',
				'parameters' => '',
				'comment' => 'Réconciliation nocturne des emplacements IMAP',
				'frequency' => 1,
				'unitfrequency' => 3600 * 24,
				'status' => 0,
				'test' => '$conf->mmimail->enabled',
				'priority' => 60,
			),
		);

		// Permissions. 'readall' donne accès à toutes les boîtes ; sans lui, un
		// utilisateur ne voit que celles où il figure (utilisateur ou groupe).
		$this->rights = array();
		$r = 0;
		$this->rights[$r][0] = $this->numero.sprintf("%02d", $r + 1);
		$this->rights[$r][1] = 'Lire les emails des boîtes autorisées';
		$this->rights[$r][4] = 'message';
		$this->rights[$r][5] = 'read';
		$r++;
		$this->rights[$r][0] = $this->numero.sprintf("%02d", $r + 1);
		$this->rights[$r][1] = 'Lire les emails de TOUTES les boîtes';
		$this->rights[$r][4] = 'message';
		$this->rights[$r][5] = 'readall';
		$r++;
		$this->rights[$r][0] = $this->numero.sprintf("%02d", $r + 1);
		$this->rights[$r][1] = 'Utiliser le webmail (écrire, répondre, déplacer)';
		$this->rights[$r][4] = 'webmail';
		$this->rights[$r][5] = 'use';
		$r++;
		$this->rights[$r][0] = $this->numero.sprintf("%02d", $r + 1);
		$this->rights[$r][1] = 'Archiver les emails (déplacement IMAP par année)';
		$this->rights[$r][4] = 'archive';
		$this->rights[$r][5] = 'run';
		$r++;
		$this->rights[$r][0] = $this->numero.sprintf("%02d", $r + 1);
		$this->rights[$r][1] = 'Administrer les comptes de messagerie';
		$this->rights[$r][4] = 'account';
		$this->rights[$r][5] = 'admin';
		$r++;

		// Entrée de menu : la liste des emails, accessible sans passer par une fiche.
		$this->menu = array();
		$r = 0;
		$this->menu[$r++] = array(
			'fk_menu'  => '',
			'type'     => 'top',
			'titre'    => 'MMIMailMessages',
			'prefix'   => img_picto('', $this->picto, 'class="paddingright pictofixedwidth valignmiddle"'),
			'mainmenu' => 'mmimail',
			'leftmenu' => '',
			'url'      => '/mmimail/mmimail_list.php',
			'langs'    => 'mmimail@mmimail',
			'position' => 1000 + $r,
			'enabled'  => '$conf->mmimail->enabled',
			'perms'    => '$user->rights->mmimail->message->read',
			'target'   => '',
			'user'     => 2,
		);
		$this->menu[$r++] = array(
			'fk_menu'  => 'fk_mainmenu=mmimail',
			'type'     => 'left',
			'titre'    => 'MMIMailMessages',
			'mainmenu' => 'mmimail',
			'leftmenu' => 'mmimail_list',
			'url'      => '/mmimail/mmimail_list.php',
			'langs'    => 'mmimail@mmimail',
			'position' => 1000 + $r,
			'enabled'  => '$conf->mmimail->enabled',
			'perms'    => '$user->rights->mmimail->message->read',
			'target'   => '',
			'user'     => 2,
		);
		// Le webmail (RM3333) : lecture des boîtes, dossier par dossier.
		//
		// Le droit demandé est `message.read`, le MÊME que la page vérifie. Le
		// droit dédié `webmail.use` couvre les gestes d'écriture — répondre,
		// déplacer, supprimer (RM3334, RM3335) — et sera exigé par ces lots.
		// Un menu plus restrictif que sa page laisserait une porte ouverte par
		// l'URL tout en cachant le chemin : l'inverse de ce qu'on veut.
		$this->menu[$r++] = array(
			'fk_menu'  => 'fk_mainmenu=mmimail',
			'type'     => 'left',
			'titre'    => 'MMIMailWebmail',
			'mainmenu' => 'mmimail',
			'leftmenu' => 'mmimail_webmail',
			'url'      => '/mmimail/mmimail_webmail.php',
			'langs'    => 'mmimail@mmimail',
			'position' => 1000 + $r,
			'enabled'  => '$conf->mmimail->enabled',
			'perms'    => '$user->rights->mmimail->message->read',
			'target'   => '',
			'user'     => 2,
		);
		// La vue live (RM4099) : la boîte telle qu'elle est, pas telle qu'on
		// l'a indexée. C'est depuis là qu'on découvre les correspondants
		// inconnus et qu'on déclare leur domaine.
		$this->menu[$r++] = array(
			'fk_menu'  => 'fk_mainmenu=mmimail',
			'type'     => 'left',
			'titre'    => 'MMIMailLiveTitle',
			'mainmenu' => 'mmimail',
			'leftmenu' => 'mmimail_live',
			'url'      => '/mmimail/mmimail_live.php',
			'langs'    => 'mmimail@mmimail',
			'position' => 1000 + $r,
			'enabled'  => '$conf->mmimail->enabled',
			'perms'    => '$user->rights->mmimail->message->read',
			'target'   => '',
			'user'     => 2,
		);
		// L'archivage annuel (RM3338) : droit dédié « archive.run », pas la
		// lecture — l'opération réorganise une messagerie.
		$this->menu[$r++] = array(
			'fk_menu'  => 'fk_mainmenu=mmimail',
			'type'     => 'left',
			'titre'    => 'MMIMailArchiveTitle',
			'mainmenu' => 'mmimail',
			'leftmenu' => 'mmimail_archive',
			'url'      => '/mmimail/mmimail_archive.php',
			'langs'    => 'mmimail@mmimail',
			'position' => 1000 + $r,
			'enabled'  => '$conf->mmimail->enabled',
			'perms'    => '$user->rights->mmimail->archive->run',
			'target'   => '',
			'user'     => 2,
		);
		$this->menu[$r++] = array(
			'fk_menu'  => 'fk_mainmenu=mmimail',
			'type'     => 'left',
			'titre'    => 'MMIMailAccounts',
			'mainmenu' => 'mmimail',
			'leftmenu' => 'mmimail_accounts',
			'url'      => '/mmimail/admin/setup.php',
			'langs'    => 'mmimail@mmimail',
			'position' => 1000 + $r,
			'enabled'  => '$conf->mmimail->enabled',
			'perms'    => '$user->rights->mmimail->account->admin',
			'target'   => '',
			'user'     => 2,
		);
	}

	/**
	 * Activation du module : crée les tables puis les constantes, droits et menus.
	 *
	 * @param  string $options Options d'activation
	 * @return int             1 si OK, 0 sinon
	 */
	public function init($options = '')
	{
		global $conf, $langs;

		$result = $this->_load_tables('/mmimail/sql/');
		if ($result < 0) {
			return -1;
		}

		$sql = array();

		return $this->_init($sql, $options);
	}

	/**
	 * Crée les tables et index manquants, sans désactiver le module (RM3337).
	 *
	 * `_load_tables()` n'est appelé qu'à l'activation. Pour une instance déjà
	 * active, ajouter une table demandait de désactiver puis réactiver le module —
	 * ce qui RETIRE les droits accordés aux utilisateurs. Les fichiers sont
	 * idempotents (CREATE TABLE ignoré s'il existe, ADD COLUMN IF NOT EXISTS) :
	 * les rejouer ne touche à rien de ce qui est déjà en place.
	 *
	 * @return int 1 si OK, -1 si erreur
	 */
	public function loadTables()
	{
		return $this->_load_tables('/mmimail/sql/') < 0 ? -1 : 1;
	}

	/**
	 * Les index plein texte déclarés dans sql/*.key.sql, et les clés étrangères de
	 * sql/update_*.sql (RM4276), absents de la base (RM4273). La Maintenance ne voyait que les tables : un index ajouté à une
	 * table existante n'était jamais créé hors réactivation.
	 *
	 * @return string[] « table.index » manquants
	 */
	public function missingIndexes()
	{
		$missing = array();
		foreach ((array) glob(dirname(__FILE__).'/../../sql/llx_*.key.sql') as $file) {
			if (preg_match('/_v\d+\.key\.sql$/', $file)) {
				continue;
			}
			if (!preg_match_all('/ALTER TABLE llx_(\w+) ADD FULLTEXT INDEX (\w+)/i', (string) file_get_contents($file), $m, PREG_SET_ORDER)) {
				continue;
			}
			foreach ($m as $one) {
				$res = $this->db->query("SHOW INDEX FROM ".MAIN_DB_PREFIX.$one[1]." WHERE Key_name = '".$this->db->escape($one[2])."'");
				if (!$res || $this->db->num_rows($res) === 0) {
					$missing[] = $one[1].'.'.$one[2];
				}
			}
		}
		// Clés étrangères (RM4276) : déclarées dans sql/update_*.sql, jouées après la purge des orphelins.
		foreach ((array) glob(dirname(__FILE__).'/../../sql/update_*.sql') as $file) {
			if (!preg_match_all('/ALTER TABLE llx_(\\w+) ADD CONSTRAINT (\\w+) FOREIGN KEY/i', (string) file_get_contents($file), $m, PREG_SET_ORDER)) {
				continue;
			}
			foreach ($m as $one) {
				$res = $this->db->query("SELECT 1 FROM information_schema.TABLE_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE()"
					." AND TABLE_NAME = '".$this->db->escape(MAIN_DB_PREFIX.$one[1])."' AND CONSTRAINT_NAME = '".$this->db->escape($one[2])."'"
					." AND CONSTRAINT_TYPE = 'FOREIGN KEY'");
				if (!$res || $this->db->num_rows($res) === 0) {
					$missing[] = $one[1].'.'.$one[2];
				}
			}
		}
		sort($missing);

		return $missing;
	}

	/**
	 * Tables du module attendues mais absentes de la base.
	 *
	 * @return string[] Noms sans préfixe
	 */
	public function missingTables()
	{
		$missing = array();
		foreach ((array) glob(dirname(__FILE__).'/../../sql/llx_*.sql') as $file) {
			$base = basename($file, '.sql');
			// Les fichiers d'index et de migration ne créent pas de table.
			if (preg_match('/(\.key|_v\d+)$/', $base)) {
				continue;
			}
			$table = preg_replace('/^llx_/', '', $base);
			$res = $this->db->query("SHOW TABLES LIKE '".$this->db->escape(MAIN_DB_PREFIX.$table)."'");
			if (!$res || !$this->db->fetch_row($res)) {
				$missing[] = $table;
			}
		}
		sort($missing);

		return $missing;
	}

	/**
	 * Désactivation du module. Les tables sont CONSERVÉES : l'index représente
	 * un travail de collecte long, et aucune donnée IMAP n'a été modifiée.
	 *
	 * @param  string $options Options
	 * @return int             1 si OK, 0 sinon
	 */
	public function remove($options = '')
	{
		$sql = array();

		return $this->_remove($sql, $options);
	}
}
