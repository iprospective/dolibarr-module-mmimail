<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/class/mmimailfolders.class.php
 * \ingroup mmimail
 * \brief   L'arborescence des dossiers d'une boîte, pour le webmail (RM3333).
 *
 * Les dossiers sont lus dans l'INDEX, pas en IMAP : afficher une arborescence ne
 * doit pas dépendre de la disponibilité du serveur de messagerie, ni coûter une
 * connexion à chaque ouverture de page. L'index sait déjà quels dossiers
 * existent et combien de messages ils portent — c'est la collecte qui l'a appris.
 *
 * La construction de l'arbre et le classement sont PURS, donc testés sans base :
 * c'est là que se cachent les erreurs (un séparateur mal géré, un dossier
 * orphelin, « Sent/2024 » rangé avant « Sent »).
 */

/**
 * Arborescence et compteurs des dossiers.
 */
class MmimailFolders
{
	/** @var DoliDB */
	public $db;
	/** @var string */
	public $error = '';

	/**
	 * Les dossiers spéciaux, dans l'ordre où un utilisateur s'attend à les voir.
	 * Le reste suit par ordre alphabétique : une boîte de trente dossiers se lit
	 * mal si « Corbeille » se retrouve entre deux dossiers de classement.
	 */
	const SPECIAL_ORDER = array('INBOX', 'Drafts', 'Sent', 'Junk', 'Spam', 'Trash', 'Archive');

	/**
	 * Constructeur
	 *
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	// ─────────────────────────────── pur ────────────────────────────────────

	/**
	 * Le nom d'un dossier tel qu'on le montre à un humain.
	 *
	 * IMAP n'encode pas les noms de dossiers en UTF-8 mais en **UTF-7 modifié**
	 * (RFC 3501 § 5.1.3), une variante où « é » s'écrit « &AOk- ». Un dossier
	 * « Asso Bénévolat » arrive donc du serveur sous la forme
	 * « Asso B&AOk-n&AOk-volat », et c'est ainsi qu'il s'affichait.
	 *
	 * Le décodage se fait **à l'affichage seulement**. Le nom BRUT reste la clé
	 * technique : c'est lui qu'on envoie dans un SELECT, lui qu'on stocke dans
	 * `mmimail_location.folder`, lui qui identifie le dossier. Décoder en base
	 * casserait toutes les commandes IMAP.
	 *
	 * mbstring sait le faire (encodage « UTF7-IMAP »), et l'aller-retour est
	 * fidèle — vérifié sur des noms réels. En cas d'échec on rend le nom brut :
	 * illisible vaut mieux que vide.
	 *
	 * @param  string $raw Nom tel que le serveur l'a donné
	 * @return string      Nom lisible, en UTF-8
	 */
	public static function displayName($raw)
	{
		$raw = (string) $raw;
		if ($raw === '' || strpos($raw, '&') === false) {
			// Pas de séquence encodée : rien à faire, et on évite une
			// conversion inutile sur la grande majorité des dossiers.
			return $raw;
		}
		if (!function_exists('mb_convert_encoding')) {
			return $raw;
		}
		try {
			$decode = mb_convert_encoding($raw, 'UTF-8', 'UTF7-IMAP');
		} catch (Throwable $e) {
			return $raw;
		}

		return ($decode === false || $decode === null || $decode === '') ? $raw : $decode;
	}

	/**
	 * Construit l'arbre depuis une liste plate de dossiers. PURE.
	 *
	 * Les dossiers intermédiaires ABSENTS de la liste sont créés au passage :
	 * la collecte peut connaître « Sent/2024 » sans avoir rien à dire de
	 * « Sent », et l'arbre doit quand même porter la branche — sinon le dossier
	 * annuel disparaît de l'affichage.
	 *
	 * @param  array  $folders   [['folder' => 'Sent/2024', 'total' => 12, 'unread' => 2], …]
	 * @param  string $separator Séparateur de hiérarchie IMAP
	 * @return array             Arbre : [['name', 'path', 'depth', 'total', 'unread', 'own', 'children'…]]
	 */
	public static function buildTree($folders, $separator = '/')
	{
		$separator = ($separator === '' ? '/' : $separator);
		$noeuds = array();

		foreach ((array) $folders as $f) {
			$path = isset($f['folder']) ? (string) $f['folder'] : '';
			if ($path === '') {
				continue;
			}
			$parts = explode($separator, $path);
			$courant = '';
			foreach ($parts as $i => $part) {
				$courant = ($courant === '' ? $part : $courant.$separator.$part);
				if (!isset($noeuds[$courant])) {
					$noeuds[$courant] = array('name' => self::displayName($part), 'path' => $courant,
						'depth' => $i, 'total' => 0, 'unread' => 0, 'own' => false);
				}
			}
			// Les compteurs PROPRES ne vont qu'au dossier nommé ; les parents
			// créés en chemin restent à zéro tant qu'ils n'ont rien à eux.
			$noeuds[$path]['total'] += (int) (isset($f['total']) ? $f['total'] : 0);
			$noeuds[$path]['unread'] += (int) (isset($f['unread']) ? $f['unread'] : 0);
			$noeuds[$path]['own'] = true;
		}

		$liste = array_values($noeuds);
		usort($liste, function ($a, $b) use ($separator) {
			return self::compare($a['path'], $b['path'], $separator);
		});

		return $liste;
	}

	/**
	 * Ordre d'affichage de deux chemins de dossier. PURE.
	 *
	 * Comparaison segment par segment : « Sent » passe avant « Sent/2024 », et
	 * « Sent/2024 » avant « Spam » — ce qu'un tri alphabétique brut sur le
	 * chemin complet ne garantit pas dès que le séparateur n'est pas le plus
	 * petit caractère.
	 *
	 * @param  string $a         Premier chemin
	 * @param  string $b         Second chemin
	 * @param  string $separator Séparateur
	 * @return int
	 */
	public static function compare($a, $b, $separator = '/')
	{
		$pa = explode($separator, (string) $a);
		$pb = explode($separator, (string) $b);
		$n = min(count($pa), count($pb));
		for ($i = 0; $i < $n; $i++) {
			if ($pa[$i] === $pb[$i]) {
				continue;
			}
			$ra = self::specialRank($pa[$i]);
			$rb = self::specialRank($pb[$i]);
			if ($ra !== $rb) {
				return $ra < $rb ? -1 : 1;
			}

			return strcasecmp($pa[$i], $pb[$i]);
		}
		// Un préfixe passe avant ce qu'il contient.
		return count($pa) <=> count($pb);
	}

	/**
	 * Rang d'un dossier spécial, ou un rang commun pour les autres. PURE.
	 *
	 * @param  string $name Nom du dossier (un seul segment)
	 * @return int          Plus petit = plus haut dans la liste
	 */
	public static function specialRank($name)
	{
		$i = 0;
		foreach (self::SPECIAL_ORDER as $special) {
			if (strcasecmp((string) $name, $special) === 0) {
				return $i;
			}
			$i++;
		}

		return count(self::SPECIAL_ORDER);
	}

	/**
	 * Les compteurs cumulés d'une branche. PURE.
	 *
	 * Un dossier annuel porte les messages, le dossier parent porte la somme :
	 * replier « Sent » ne doit pas faire disparaître 3 500 messages de la vue.
	 *
	 * @param  array  $tree      Arbre rendu par buildTree
	 * @param  string $separator Séparateur
	 * @return array             Arbre, chaque nœud gagnant 'total_tree' et 'unread_tree'
	 */
	public static function withSubtotals($tree, $separator = '/')
	{
		$out = array();
		foreach ((array) $tree as $noeud) {
			$prefixe = $noeud['path'].$separator;
			$total = (int) $noeud['total'];
			$unread = (int) $noeud['unread'];
			foreach ((array) $tree as $autre) {
				if ($autre['path'] !== $noeud['path'] && strpos($autre['path'], $prefixe) === 0) {
					$total += (int) $autre['total'];
					$unread += (int) $autre['unread'];
				}
			}
			$noeud['total_tree'] = $total;
			$noeud['unread_tree'] = $unread;
			$out[] = $noeud;
		}

		return $out;
	}

	// ─────────────────────────────── I/O ────────────────────────────────────

	/**
	 * Les dossiers d'une boîte, tels que l'index les connaît.
	 *
	 * @param  User $user       Utilisateur (le filtre de droits s'applique)
	 * @param  int  $fk_account Compte, ou 0 pour toutes ses boîtes
	 * @return array            Arbre avec compteurs propres et cumulés
	 */
	public function tree(User $user, $fk_account = 0)
	{
		dol_include_once('/mmimail/class/mmimailacl.class.php');
		$acl = new MmimailAcl($this->db);
		$autorises = $acl->allowedAccounts($user);
		if (empty($autorises)) {
			return array();
		}
		$P = MAIN_DB_PREFIX;

		$sql = "SELECT l.folder, COUNT(*) total, SUM(CASE WHEN l.flag_seen = 0 THEN 1 ELSE 0 END) unread";
		$sql .= " FROM ".$P."mmimail_location l";
		$sql .= " WHERE l.fk_account IN (".implode(',', array_map('intval', $autorises)).")";
		if ((int) $fk_account > 0) {
			$sql .= " AND l.fk_account = ".(int) $fk_account;
		}
		// Un emplacement effacé ne compte plus : le dossier ne doit pas afficher
		// des messages que le serveur n'a plus.
		$sql .= " AND l.state <> 'deleted'";
		$sql .= " GROUP BY l.folder";

		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			return array();
		}
		$plat = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$plat[] = array('folder' => $obj->folder, 'total' => (int) $obj->total,
				'unread' => (int) $obj->unread);
		}

		return self::withSubtotals(self::buildTree($plat, $this->separator($fk_account)), $this->separator($fk_account));
	}

	/**
	 * Tous les séparateurs de hiérarchie en usage (RM4256) : sur « toutes les boîtes »,
	 * une boîte en `/` et une en `.` coexistent, et un dossier doit retrouver ses
	 * sous-dossiers dans les deux.
	 *
	 * @param  int $fk_account Compte, ou 0 pour tous
	 * @return string[]        Séparateurs, `/` par défaut
	 */
	public function separators($fk_account = 0)
	{
		$sql = "SELECT DISTINCT hierarchy_delimiter d FROM ".MAIN_DB_PREFIX."mmimail_account";
		$sql .= ((int) $fk_account > 0 ? " WHERE rowid = ".(int) $fk_account : "");
		$out = array();
		$resql = $this->db->query($sql);
		while ($resql && ($obj = $this->db->fetch_object($resql))) {
			if ((string) $obj->d !== '') {
				$out[] = (string) $obj->d;
			}
		}

		return empty($out) ? array('/') : array_values(array_unique($out));
	}

	/**
	 * Séparateur de hiérarchie d'un compte (celui que le serveur a annoncé).
	 *
	 * @param  int $fk_account Compte, ou 0
	 * @return string          Séparateur, '/' par défaut
	 */
	public function separator($fk_account = 0)
	{
		$sql = "SELECT hierarchy_delimiter d FROM ".MAIN_DB_PREFIX."mmimail_account";
		$sql .= ((int) $fk_account > 0 ? " WHERE rowid = ".(int) $fk_account : "")." LIMIT 1";
		$resql = $this->db->query($sql);
		if ($resql && ($obj = $this->db->fetch_object($resql)) && (string) $obj->d !== '') {
			return (string) $obj->d;
		}

		return '/';
	}
}
