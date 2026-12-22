<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/lib/mmimail_display.lib.php
 * \ingroup mmimail
 * \brief   Affichage des emails : liste, rattachements, liens (RM3332).
 */

require_once dirname(dirname(__FILE__)).'/class/mmimailattachmentview.class.php';

/** Au-delà, la liste d'adresses ne vaut plus mieux que la recherche directe (RM4267). */
define('MMIMAIL_PEER_MAX_ADDRESSES', 2000);

/**
 * Les adresses qui répondent à une recherche de correspondant (RM4267).
 *
 * @param  DoliDB $db   Base
 * @param  string $peer Texte cherché dans l'adresse ou le nom
 * @return int[]|null   Identifiants (vide si aucune), null si trop nombreuses
 */
function mmimailPeerAddressIds($db, $peer)
{
	$peer = trim((string) $peer);
	if ($peer === '') {
		return array();
	}
	$like = "'%".$db->escape($db->escapeforlike($peer))."%'";
	$sql = "SELECT rowid FROM ".MAIN_DB_PREFIX."mmimail_address";
	$sql .= " WHERE email LIKE ".$like." OR display_name_last LIKE ".$like;
	$sql .= $db->plimit(MMIMAIL_PEER_MAX_ADDRESSES + 1, 0);
	$res = $db->query($sql);
	if (!$res) {
		return null;
	}
	$ids = array();
	while ($o = $db->fetch_object($res)) {
		$ids[] = (int) $o->rowid;
	}

	return count($ids) > MMIMAIL_PEER_MAX_ADDRESSES ? null : $ids;
}

/** Au-delà, la liste de messages ne vaut plus mieux que la condition directe (RM4267). */
define('MMIMAIL_PEER_MAX_MESSAGES', 5000);

/**
 * Les messages dont l'une de ces adresses est l'expéditeur ou un destinataire (RM4267).
 *
 * @param  DoliDB $db  Base
 * @param  int[]  $ids Adresses
 * @return int[]|null  Messages, null si trop nombreux
 */
function mmimailPeerMessageIds($db, array $ids)
{
	$in = implode(',', array_map('intval', $ids));
	$out = array();
	foreach (array("SELECT rowid AS id FROM ".MAIN_DB_PREFIX."mmimail_message WHERE fk_sender_address IN (".$in.")",
		"SELECT DISTINCT fk_message AS id FROM ".MAIN_DB_PREFIX."mmimail_recipient WHERE fk_address IN (".$in.")") as $sql) {
		$res = $db->query($sql.$db->plimit(MMIMAIL_PEER_MAX_MESSAGES + 1, 0));
		if (!$res) {
			return null;
		}
		while ($o = $db->fetch_object($res)) {
			$out[(int) $o->id] = true;
		}
		if (count($out) > MMIMAIL_PEER_MAX_MESSAGES) {
			return null;
		}
	}

	return array_keys($out);
}

/**
 * Les mots d'une recherche, s'ils se prêtent à l'index plein texte (RM4273).
 *
 * Un mot = lettres et chiffres, au moins MMIMAIL_FT_MIN caractères (le seuil de
 * l'index, innodb_ft_min_token_size). Une recherche qui contient autre chose
 * (une adresse, un « 100% », un mot trop court) reste sur la recherche directe :
 * mieux vaut lent et exact que rapide et faux.
 *
 * @param  string $search Saisie
 * @return string[]|null  Mots, ou null si l'index ne convient pas
 */
function mmimailFulltextWords($search)
{
	$search = trim((string) $search);
	if ($search === '' || preg_match('/[^\p{L}\p{N}\s\'’-]/u', $search)) {
		return null;
	}
	$mots = preg_split('/[\s\'’-]+/u', $search, -1, PREG_SPLIT_NO_EMPTY);
	if (empty($mots) || count($mots) > 8) {
		return null;
	}
	foreach ($mots as $m) {
		if ((function_exists('mb_strlen') ? mb_strlen($m, 'UTF-8') : strlen($m)) < MMIMAIL_FT_MIN) {
			return null;
		}
	}

	return array_values($mots);
}
define('MMIMAIL_FT_MIN', 3);

/**
 * Les index plein texte sont-ils en place ? (une instance pas encore mise à jour
 * garde la recherche directe, au lieu d'une erreur SQL)
 *
 * @param  DoliDB $db Base
 * @return bool
 */
function mmimailFulltextReady($db)
{
	static $pret = null;
	if ($pret !== null) {
		return $pret;
	}
	$trouves = 0;
	foreach (array('mmimail_body' => 'ft_mmimail_body_text', 'mmimail_message' => 'ft_mmimail_message_subject') as $t => $idx) {
		$res = $db->query("SHOW INDEX FROM ".MAIN_DB_PREFIX.$t." WHERE Key_name = '".$idx."'");
		if ($res && $db->num_rows($res) > 0) {
			$trouves++;
		}
	}

	return $pret = ($trouves === 2);
}

/**
 * Condition SQL d'une recherche par mots-clés servie par les index (RM4273), ou
 * '' si elle ne s'y prête pas (l'appelant garde alors la recherche directe).
 *
 * Un mot : en début de mot (« devis » trouve « devis » et « devisés », plus
 * « antidevis » — c'est la seule différence avec la recherche directe). Plusieurs
 * mots : l'expression exacte, comme avant, l'index ne servant qu'à présélectionner. Le corps et le sujet passent par leurs index ; l'expéditeur et les
 * destinataires par les adresses trouvées d'abord (comme RM4267).
 *
 * @param  DoliDB $db     Base
 * @param  string $search Saisie
 * @return string         Condition entre parenthèses, ou ''
 */
function mmimailFulltextCondition($db, $search)
{
	$mots = mmimailFulltextWords($search);
	if ($mots === null || !mmimailFulltextReady($db)) {
		return '';
	}
	$P = MAIN_DB_PREFIX;
	$booleen = $db->escape(implode(' ', array_map(function ($m) {
		return '+'.$m.'*';
	}, $mots)));
	$dansCorps = "m.rowid IN (SELECT bb.fk_message FROM ".$P."mmimail_body bb WHERE MATCH(bb.body_text) AGAINST ('".$booleen."' IN BOOLEAN MODE))";
	$dansSujet = "MATCH(m.subject) AGAINST ('".$booleen."' IN BOOLEAN MODE)";
	if (count($mots) > 1) {
		// Plusieurs mots : la recherche d'avant trouvait l'EXPRESSION exacte
		// (« couverture barres » à la suite : 4 emails sur la recette), pas les
		// emails qui contiennent les deux mots n'importe où (13 421). L'index
		// présélectionne les emails qui ont tous les mots, l'expression est
		// vérifiée sur cette présélection seule — même sens, sans tout relire.
		$expr = "'%".$db->escape($db->escapeforlike(trim(preg_replace('/\s+/u', ' ', (string) $search))))."%'";
		$dansCorps = "(".$dansCorps." AND b.body_text LIKE ".$expr.")";
		$dansSujet = "(".$dansSujet." AND m.subject LIKE ".$expr.")";
	}
	$cond = $dansCorps." OR ".$dansSujet;
	// Une recherche d'un seul mot porte aussi sur les adresses (nom ou adresse
	// de l'expéditeur et des destinataires), comme avant.
	if (count($mots) === 1) {
		$ids = mmimailPeerAddressIds($db, $mots[0]);
		if ($ids === null) {
			return '';
		}
		if (!empty($ids)) {
			$in = implode(',', $ids);
			$cond .= " OR m.fk_sender_address IN (".$in.")";
			$cond .= " OR m.rowid IN (SELECT rr.fk_message FROM ".$P."mmimail_recipient rr WHERE rr.fk_address IN (".$in."))";
		}
	}

	return '('.$cond.')';
}

/**
 * Condition SQL « ce dossier », ou « ce dossier et tous ses descendants » (RM4256).
 *
 * Un descendant commence par le dossier SUIVI du séparateur de hiérarchie : `Sent`
 * inclut `Sent/2024`, jamais `Sent Messages` ni `Sentinelle`. Plusieurs boîtes
 * peuvent avoir des séparateurs différents (`/`, `.`) : on les accepte tous.
 * Les jokers du LIKE saisis dans un nom de dossier (`%`, `_`) sont neutralisés.
 *
 * @param  DoliDB   $db         Base
 * @param  string   $column     Colonne du dossier, ex. « lf.folder »
 * @param  string   $folder     Dossier choisi
 * @param  string[] $separators Séparateurs à suivre ; vide = le dossier seul
 * @return string               Condition entre parenthèses, sans « AND »
 */
function mmimailFolderCondition($db, $column, $folder, $separators = array())
{
	$cond = $column." = '".$db->escape($folder)."'";
	$vus = array();
	foreach ((array) $separators as $sep) {
		$sep = (string) $sep;
		if ($sep === '' || isset($vus[$sep])) {
			continue;
		}
		$vus[$sep] = true;
		$cond .= " OR ".$column." LIKE '".$db->escape($db->escapeforlike($folder.$sep))."%'";
	}

	return '('.$cond.')';
}

/**
 * Requête de base des messages visibles par l'utilisateur.
 *
 * Le filtre de droits est posé ICI, dans le SQL, et pas après coup : c'est la
 * seule façon d'avoir des compteurs et une pagination justes.
 *
 * @param  DoliDB $db      Base
 * @param  User   $user    Utilisateur
 * @param  array  $filters element_type/fk_element, search, fk_account, folder
 * @return string          Clause FROM + WHERE, sans SELECT ni ORDER BY
 */
function mmimailListSql($db, User $user, $filters = array())
{
	dol_include_once('/mmimail/class/mmimailacl.class.php');
	$acl = new MmimailAcl($db);
	$P = MAIN_DB_PREFIX;

	// EXISTS plutôt que LEFT JOIN + DISTINCT sur les emplacements (RM3333).
	// Un message présent dans deux dossiers sortait deux fois, et le DISTINCT
	// forçait un tri de l'ensemble : mesuré 197 ms pour une page de 50 sur
	// 77 324 messages, contre 8 ms ainsi — et 24 ms à la page 1400. Les
	// jointures qui restent (adresse, corps) sont des 1-à-1 : elles ne
	// dupliquent rien et ne coûtent rien.
	$sql = " FROM ".$P."mmimail_message m";
	$sql .= " LEFT JOIN ".$P."mmimail_address a ON a.rowid = m.fk_sender_address";
	$sql .= " LEFT JOIN ".$P."mmimail_body b ON b.fk_message = m.rowid";
	$sql .= " WHERE 1 = 1";
	$sql .= $acl->sqlFilterExists($user, 'm');

	if (!empty($filters['element_type']) && !empty($filters['fk_element'])) {
		$sql .= " AND EXISTS (SELECT 1 FROM ".$P."mmimail_message_link ml";
		$sql .= " WHERE ml.fk_message = m.rowid AND ml.element_type = '".$db->escape($filters['element_type'])."'";
		$sql .= " AND ml.fk_element = ".(int) $filters['fk_element'].")";
	}
	// Les filtres d'emplacement passent par un seul EXISTS : exiger le MÊME
	// emplacement pour le compte ET le dossier, sinon un message rangé dans le
	// dossier d'une autre boîte ressortirait.
	$loc = array();
	if (!empty($filters['fk_account'])) {
		$loc[] = " AND lf.fk_account = ".(int) $filters['fk_account'];
	}
	if (!empty($filters['folder'])) {
		// Avec ses sous-dossiers (RM4256) : `Sent` montre aussi `Sent/2024`, comme
		// son compteur dans l'arbre les additionne déjà.
		$seps = !empty($filters['subfolders']) ? (array) $filters['subfolders'] : array();
		$loc[] = " AND ".mmimailFolderCondition($db, 'lf.folder', (string) $filters['folder'], $seps);
	}
	if (!empty($filters['unread'])) {
		$loc[] = " AND lf.flag_seen = 0";
	}
	if (!empty($loc)) {
		$sql .= " AND EXISTS (SELECT 1 FROM ".$P."mmimail_location lf";
		$sql .= " WHERE lf.fk_message = m.rowid AND lf.state <> 'deleted'";
		$sql .= implode('', $loc).")";
	}
	if (!empty($filters['direction'])) {
		$sql .= " AND m.direction = '".$db->escape($filters['direction'])."'";
	}
	// Filtres par colonne (RM4100). Les valeurs passent par escapeforlike : un
	// « % » ou un « _ » saisi est cherché tel quel, pas pris pour un joker.
	if (isset($filters['subject']) && trim((string) $filters['subject']) !== '') {
		$sql .= " AND m.subject LIKE '%".$db->escape($db->escapeforlike(trim((string) $filters['subject'])))."%'";
	}
	if (isset($filters['peer']) && trim((string) $filters['peer']) !== '') {
		// Le correspondant est l'expéditeur d'un message reçu, le destinataire d'un
		// message envoyé : on cherche des deux côtés, sur l'adresse et sur le nom.
		// Les adresses d'abord (RM4267) : quelques dizaines parmi des dizaines de
		// milliers, trouvées en un balayage ; puis les messages par les index
		// expéditeur et destinataire. Avant, le LIKE était rejoué sur toutes les
		// adresses pour chaque message (0,16 s par requête sur la recette).
		$ids = mmimailPeerAddressIds($db, (string) $filters['peer']);
		if ($ids === null) {
			// Trop d'adresses pour une liste : on garde la recherche directe.
			$like = "'%".$db->escape($db->escapeforlike(trim((string) $filters['peer'])))."%'";
			$sql .= " AND (a.email LIKE ".$like." OR a.display_name_last LIKE ".$like;
			$sql .= " OR EXISTS (SELECT 1 FROM ".$P."mmimail_recipient rp";
			$sql .= "   INNER JOIN ".$P."mmimail_address rpa ON rpa.rowid = rp.fk_address";
			$sql .= "   WHERE rp.fk_message = m.rowid AND (rpa.email LIKE ".$like." OR rpa.display_name_last LIKE ".$like.")))";
		} elseif (empty($ids)) {
			$sql .= " AND 1 = 0";
		} else {
			// Puis les messages concernés, par les deux index (expéditeur, destinataire),
			// en deux requêtes : un « expéditeur OU destinataire » dans la requête de la
			// liste balayait encore tous les messages, et une sous-requête UNION est
			// réévaluée par MariaDB pour chacun (mesuré : 3 fois plus lent).
			$msgIds = mmimailPeerMessageIds($db, $ids);
			if ($msgIds === null) {
				$in = implode(',', $ids);
				$sql .= " AND (m.fk_sender_address IN (".$in.")";
				$sql .= " OR EXISTS (SELECT 1 FROM ".$P."mmimail_recipient rp WHERE rp.fk_message = m.rowid AND rp.fk_address IN (".$in.")))";
			} elseif (empty($msgIds)) {
				$sql .= " AND 1 = 0";
			} else {
				$sql .= " AND m.rowid IN (".implode(',', $msgIds).")";
			}
		}
	}
	if (isset($filters['linked']) && trim((string) $filters['linked']) !== '') {
		// « Rattaché à » : le nom du tiers, du contact ou du projet, ou la référence du projet.
		$like = "'%".$db->escape($db->escapeforlike(trim((string) $filters['linked'])))."%'";
		$sql .= " AND EXISTS (SELECT 1 FROM ".$P."mmimail_message_link mlk";
		$sql .= "   LEFT JOIN ".$P."societe lks ON mlk.element_type = 'societe' AND lks.rowid = mlk.fk_element";
		$sql .= "   LEFT JOIN ".$P."socpeople lkc ON mlk.element_type = 'socpeople' AND lkc.rowid = mlk.fk_element";
		$sql .= "   LEFT JOIN ".$P."projet lkp ON mlk.element_type = 'projet' AND lkp.rowid = mlk.fk_element";
		$sql .= "   WHERE mlk.fk_message = m.rowid AND (lks.nom LIKE ".$like;
		$sql .= "     OR CONCAT(COALESCE(lkc.firstname, ''), ' ', COALESCE(lkc.lastname, '')) LIKE ".$like;
		$sql .= "     OR lkp.title LIKE ".$like." OR lkp.ref LIKE ".$like."))";
	}
	if (!empty($filters['date_from'])) {
		$sql .= " AND m.date_msg >= '".$db->idate((int) $filters['date_from'])."'";
	}
	if (!empty($filters['date_to'])) {
		$sql .= " AND m.date_msg <= '".$db->idate((int) $filters['date_to'])."'";
	}
	if (isset($filters['attachments']) && in_array($filters['attachments'], array('yes', 'no'), true)) {
		$sql .= " AND m.has_attachments = ".($filters['attachments'] === 'yes' ? 1 : 0);
	}
	if (!empty($filters['search']) && ($cond = mmimailFulltextCondition($db, (string) $filters['search'])) !== '') {
		// Index plein texte (RM4273) : chaque recherche relisait tous les corps.
		$sql .= " AND ".$cond;
	} elseif (!empty($filters['search'])) {
		$search = $db->escape($filters['search']);
		$sql .= " AND (m.subject LIKE '%".$search."%' OR b.body_text LIKE '%".$search."%'";
		$sql .= " OR a.email LIKE '%".$search."%'";
		// La recherche porte aussi sur les destinataires : chercher le nom d'un
		// client ne doit pas échouer parce qu'il était en destinataire et non en
		// expéditeur.
		$sql .= " OR EXISTS (SELECT 1 FROM ".$P."mmimail_recipient r";
		$sql .= "   INNER JOIN ".$P."mmimail_address ra ON ra.rowid = r.fk_address";
		$sql .= "   WHERE r.fk_message = m.rowid AND (ra.email LIKE '%".$search."%'";
		$sql .= "     OR ra.display_name_last LIKE '%".$search."%')))";
	}

	return $sql;
}

/**
 * D'où afficher le corps d'un message (RM4101).
 *
 * Deux formulations du demandeur se complètent : une option pour voir
 * systématiquement le message d'origine (9/12), et, sans stockage local, « on
 * fait toujours une requête IMAP et on affiche depuis IMAP » (16/12, RM4215).
 * D'où le défaut « imap ». RM4215 ajoutera « local ».
 *
 * Un choix explicite dans l'URL l'emporte sur l'option : c'est le bouton qui
 * bascule pour UN message. Une valeur d'option inconnue retombe sur le défaut.
 *
 * @param  string      $option Valeur de MMIMAIL_VIEW_SOURCE
 * @param  string|null $url    Paramètre « original » de l'URL, ou null s'il est absent
 * @return string              'imap' ou 'indexed'
 */
function mmimailViewSource($option, $url = null)
{
	if ($url !== null && $url !== '') {
		return ((string) $url === '1') ? 'imap' : 'indexed';
	}

	return ((string) $option === 'indexed') ? 'indexed' : 'imap';
}

/**
 * Paramètres de liste sous forme de query string, pour print_barre_liste (RM4100).
 *
 * Le « & » initial est la convention du cœur : il colle « &page=N » derrière ce
 * qu'on lui donne, sans séparateur. Sans ce préfixe, l'URL de la page suivante
 * devenait « ?page=1limit=40 » et la pagination ne bougeait plus (défaut vécu
 * dans le webmail). Une valeur vide n'est pas transmise : pas de « & » orphelin.
 *
 * Pure : elle ne lit que ce qu'on lui donne, contrairement à
 * mmimailWebmailQueryString() qui lit des globales.
 *
 * @param  array  $params Nom => valeur
 * @return string         « &a=1&b=2 », ou chaîne vide
 */
function mmimailQueryString(array $params)
{
	$query = array();
	foreach ($params as $k => $v) {
		if ($v === '' || $v === null || $v === 0 || $v === '0' || $v === false) {
			continue;
		}
		$query[] = urlencode((string) $k).'='.urlencode((string) $v);
	}

	return empty($query) ? '' : '&'.implode('&', $query);
}

/**
 * Des liens cliquables à partir de couples (type, identifiant).
 *
 * La vue live (RM4099) connaît les rattachements d'une adresse sans passer par
 * un message : elle a donc des couples en main, pas un `fk_message`. Plutôt que
 * de dupliquer la fabrication des liens, on la partage.
 *
 * @param  DoliDB $db     Base
 * @param  array  $pairs  Couples ['element_type' =>, 'fk_element' =>]
 * @param  int    $max    Nombre maximal de liens affichés
 * @return string         Code HTML
 */
function mmimailLinksFromPairs($db, $pairs, $max = 4)
{
	dol_include_once('/mmimail/class/mmiexchanges.class.php');
	$types = MmiExchanges::objectTypes();
	$vus = array();
	$out = array();
	foreach ((array) $pairs as $p) {
		$type = isset($p['element_type']) ? (string) $p['element_type'] : '';
		$id = isset($p['fk_element']) ? (int) $p['fk_element'] : 0;
		if ($type === '' || $id <= 0 || !isset($types[$type])) {
			continue;
		}
		$cle = $type.':'.$id;
		if (isset($vus[$cle])) {
			continue;
		}
		$vus[$cle] = true;
		if (count($out) >= (int) $max) {
			$out[] = '…';
			break;
		}
		$def = $types[$type];
		if (empty($def['file']) || empty($def['class'])) {
			continue;
		}
		dol_include_once($def['file']);
		if (!class_exists($def['class'])) {
			continue;
		}
		$objet = new $def['class']($db);
		if ($objet->fetch($id) > 0) {
			$out[] = $objet->getNomUrl(1);
		}
	}

	return implode(' ', $out);
}

/**
 * Les destinataires d'un message, par nature.
 *
 * Extrait de la fiche de consultation pour que le webmail n'en fasse pas une
 * seconde version (RM3333) : deux lectures du même contenu finissent toujours
 * par afficher deux choses différentes.
 *
 * @param  DoliDB $db         Base
 * @param  int    $fk_message Message
 * @return array              ['to' => [...], 'cc' => [...], 'bcc' => [...]]
 */
function mmimailRecipientsOf($db, $fk_message)
{
	$out = array('to' => array(), 'cc' => array(), 'bcc' => array());
	$sql = "SELECT r.kind, a.email, a.display_name_last FROM ".MAIN_DB_PREFIX."mmimail_recipient r";
	$sql .= " INNER JOIN ".MAIN_DB_PREFIX."mmimail_address a ON a.rowid = r.fk_address";
	$sql .= " WHERE r.fk_message = ".(int) $fk_message;
	$sql .= " ORDER BY r.kind, a.email";
	$resql = $db->query($sql);
	while ($resql && ($row = $db->fetch_object($resql))) {
		$kind = isset($out[$row->kind]) ? $row->kind : 'to';
		$out[$kind][] = ($row->display_name_last !== '' && $row->display_name_last !== null)
			? $row->display_name_last.' <'.$row->email.'>'
			: (string) $row->email;
	}

	return $out;
}

/**
 * Les pièces jointes d'un message, prêtes à afficher.
 *
 * Le lien de téléchargement n'existe que si le message a un emplacement
 * lisible : les pièces jointes ne sont PAS stockées, elles sont relues en IMAP
 * à la demande. Un envoi repris de l'agenda (RM3347) n'en a donc aucune à
 * offrir, et proposer un lien mort serait pire que ne rien proposer.
 *
 * @param  DoliDB $db          Base
 * @param  int    $fk_message  Message
 * @param  bool   $downloadable Le message a-t-il un emplacement lisible
 * @return string              Code HTML, ou '' s'il n'y a pas de pièce jointe
 */
function mmimailAttachmentsHtml($db, $fk_message, $downloadable = true)
{
	global $langs;

	$sql = "SELECT rowid, filename, mimetype, filesize, part_id FROM ".MAIN_DB_PREFIX."mmimail_attachment";
	$sql .= " WHERE fk_message = ".(int) $fk_message." ORDER BY rowid";
	$resql = $db->query($sql);
	$lignes = array();
	while ($resql && ($att = $db->fetch_object($resql))) {
		$nom = dol_escape_htmltag((string) $att->filename);
		$taille = ' <span class="opacitymedium small">'.mmimailHumanSize((int) $att->filesize).'</span>';
		if ($downloadable && (string) $att->part_id !== '') {
			$url = dol_buildpath('/mmimail/mmimail_attachment.php', 1)
				.'?id='.(int) $fk_message.'&attid='.(int) $att->rowid.'&token='.newToken();
			// Type sûr : le nom ouvre l'affichage dans un nouvel onglet, et un lien
			// à part garde le téléchargement (RM4258). Le serveur recontrôle le
			// contenu : un fichier qui ment sur son type sera téléchargé.
			$canon = MmimailAttachmentView::canonicalType((string) $att->mimetype, (string) $att->filename);
			if ($canon !== '') {
				// La modale (RM4263) prend le lien en charge ; sans script, il ouvre
				// toujours un nouvel onglet.
				$lignes[] = '<a href="'.$url.'&inline=1" target="_blank" rel="noopener"'
					.mmimailAttachmentViewAttrs($url, (string) $att->filename, $canon, (int) $fk_message).' title="'
					.dol_escape_htmltag($langs->trans("MMIMailAttachmentShow")).'">📎 '.$nom.'</a>'.$taille
					.' <a href="'.$url.'" title="'.dol_escape_htmltag($langs->trans("Download")).'">'
					.img_picto($langs->trans("Download"), 'download').'</a>';
			} else {
				$lignes[] = '<a href="'.$url.'">📎 '.$nom.'</a>'.$taille;
			}
		} else {
			// Pas de lien : dire pourquoi plutôt que d'afficher un nom inerte.
			$lignes[] = '<span title="'.dol_escape_htmltag($langs->trans("MMIMailNoLocationNotice")).'">📎 '
				.$nom.'</span>'.$taille;
		}
	}
	if (empty($lignes)) {
		return '';
	}

	return implode('<br>', $lignes).mmimailAttachmentModal();
}

/**
 * Attributs qui confient un lien de pièce jointe à la modale (RM4263).
 *
 * @param  string $url       URL de téléchargement (sans inline)
 * @param  string $filename  Nom affiché
 * @param  string $canonical Type canonique contrôlé (MmimailAttachmentView)
 * @param  int    $group     Groupe de défilement : l'email
 * @return string            Attributs HTML, précédés d'une espace
 */
function mmimailAttachmentViewAttrs($url, $filename, $canonical, $group)
{
	$kind = (strpos($canonical, 'image/') === 0) ? 'image' : ($canonical === 'application/pdf' ? 'pdf' : 'text');

	return ' class="mmimail-att-view" data-group="'.((int) $group).'" data-kind="'.$kind.'"'
		.' data-name="'.dol_escape_htmltag($filename).'"'
		.' data-src="'.dol_escape_htmltag($url.'&inline=1').'" data-download="'.dol_escape_htmltag($url).'"';
}

/**
 * La fenêtre modale des pièces jointes : HTML, style et script, une seule fois
 * par page (RM4263).
 *
 * Elle prend en charge tout lien `.mmimail-att-view` : ouvre la pièce cliquée,
 * passe aux autres pièces affichables du même email (boutons, ← →), se ferme
 * par Échap, le bouton ou un clic hors du contenu. Image affichée telle quelle,
 * PDF et texte dans un cadre. Sans script, rien ne change : le lien ouvre un
 * nouvel onglet.
 *
 * @return string HTML, '' si déjà fourni dans la page
 */
function mmimailAttachmentModal()
{
	global $langs;
	static $deja = false;
	if ($deja) {
		return '';
	}
	$deja = true;

	$t = array(
		'prev' => $langs->trans('Previous'), 'next' => $langs->trans('Next'),
		'close' => $langs->trans('Close'), 'download' => $langs->trans('Download'),
		'broken' => $langs->trans('MMIMailAttachmentPreviewFailed'),
	);
	$h = function ($k) use ($t) {
		return dol_escape_htmltag($t[$k]);
	};

	$html = '<div id="mmimail-att-modal" role="dialog" aria-modal="true" style="display:none">'
		.'<div class="mmimail-att-box">'
		.'<div class="mmimail-att-bar">'
		.'<button type="button" class="button small" data-act="prev" title="'.$h('prev').' (←)">&larr;</button>'
		.' <span class="mmimail-att-pos"></span> '
		.'<button type="button" class="button small" data-act="next" title="'.$h('next').' (→)">&rarr;</button>'
		.' <strong class="mmimail-att-name"></strong>'
		.'<span class="mmimail-att-tools">'
		.'<a class="button small" data-act="download" href="#">'.$h('download').'</a>'
		.' <button type="button" class="button small" data-act="close" title="'.$h('close').' (Échap)">&times;</button>'
		.'</span></div>'
		.'<div class="mmimail-att-stage"></div>'
		.'</div></div>';
	$html .= '<style>'
		.'#mmimail-att-modal{position:fixed;inset:0;z-index:10000;background:rgba(0,0,0,.72);display:flex;align-items:center;justify-content:center}'
		.'#mmimail-att-modal .mmimail-att-box{background:#fff;width:92vw;height:90vh;display:flex;flex-direction:column;border-radius:4px;overflow:hidden}'
		.'#mmimail-att-modal .mmimail-att-bar{display:flex;align-items:center;gap:6px;padding:6px 10px;border-bottom:1px solid #ddd}'
		.'#mmimail-att-modal .mmimail-att-name{overflow:hidden;text-overflow:ellipsis;white-space:nowrap;flex:1}'
		.'#mmimail-att-modal .mmimail-att-stage{flex:1;display:flex;align-items:center;justify-content:center;background:#f4f4f4;min-height:0}'
		.'#mmimail-att-modal .mmimail-att-stage img{max-width:100%;max-height:100%;object-fit:contain}'
		.'#mmimail-att-modal .mmimail-att-stage iframe{width:100%;height:100%;border:0;background:#fff}'
		.'</style>';
	$html .= '<script>(function () {'
		.'var modal = document.getElementById("mmimail-att-modal"), stage = modal.querySelector(".mmimail-att-stage"), liste = [], i = 0;'
		.'var broken = '.json_encode($t['broken']).';'
		.'function montrer() {'
		.' var a = liste[i]; stage.innerHTML = "";'
		.' var el;'
		.' if (a.dataset.kind === "image") { el = document.createElement("img"); el.alt = a.dataset.name;'
		.'  el.onerror = function () { stage.textContent = broken; }; }'
		.' else { el = document.createElement("iframe"); el.title = a.dataset.name; }'
		.' el.src = a.dataset.src; stage.appendChild(el);'
		.' modal.querySelector(".mmimail-att-name").textContent = a.dataset.name;'
		.' modal.querySelector(".mmimail-att-pos").textContent = (i + 1) + " / " + liste.length;'
		.' modal.querySelector("[data-act=download]").href = a.dataset.download;'
		.' var seul = liste.length < 2;'
		.' modal.querySelector("[data-act=prev]").disabled = seul; modal.querySelector("[data-act=next]").disabled = seul;'
		.'}'
		.'function ouvrir(a) {'
		.' liste = Array.prototype.slice.call(document.querySelectorAll(".mmimail-att-view[data-group=\"" + a.dataset.group + "\"]"));'
		.' i = Math.max(0, liste.indexOf(a)); modal.style.display = "flex"; montrer();'
		.'}'
		.'function fermer() { modal.style.display = "none"; stage.innerHTML = ""; }'
		.'function aller(d) { if (liste.length > 1) { i = (i + d + liste.length) % liste.length; montrer(); } }'
		.'document.addEventListener("click", function (e) {'
		.' var a = e.target.closest ? e.target.closest(".mmimail-att-view") : null;'
		.' if (a) { e.preventDefault(); ouvrir(a); return; }'
		.' if (modal.style.display === "none") { return; }'
		.' var b = e.target.closest ? e.target.closest("[data-act]") : null;'
		.' if (b && b.dataset.act === "prev") { aller(-1); } else if (b && b.dataset.act === "next") { aller(1); }'
		.' else if (b && b.dataset.act === "close") { fermer(); } else if (e.target === modal) { fermer(); }'
		.'});'
		.'document.addEventListener("keydown", function (e) {'
		.' if (modal.style.display === "none") { return; }'
		.' if (e.key === "Escape") { fermer(); } else if (e.key === "ArrowLeft") { aller(-1); } else if (e.key === "ArrowRight") { aller(1); }'
		.'});'
		.'})();</script>';

	return $html;
}

/**
 * Rattachements d'un message, sous forme de liens cliquables.
 *
 * @param  DoliDB $db         Base
 * @param  int    $fk_message Message
 * @param  int    $max        Nombre maximal de liens affichés
 * @return string             Code HTML
 */
function mmimailLinksToHtml($db, $fk_message, $max = 4, $only = '')
{
	$links = mmimailLinksOf($db, $fk_message, $only);

	// Dédoublonnage sur le LIBELLÉ rendu, pas seulement sur (type, identifiant) :
	// un même correspondant existe souvent en tiers ET en contact, et la colonne
	// affichait « Adam Arnaud Adam Arnaud » (RM3406). Ce que l'utilisateur lit
	// deux fois est un doublon, que la base les distingue ou non. Les liens
	// arrivent déjà triés documents d'abord, donc c'est la forme la plus utile
	// qui est gardée.
	$out = array();
	$vus = array();
	$more = 0;
	foreach ($links as $one) {
		$html = mmimailElementLink($db, $one['element_type'], (int) $one['fk_element']);
		if ($html === '') {
			continue;
		}
		$texte = trim(preg_replace('/\s+/u', ' ', dol_string_nohtmltag($html)));
		if ($texte !== '' && isset($vus[$texte])) {
			continue;
		}
		$vus[$texte] = true;
		if (count($out) >= $max) {
			$more++;
			continue;
		}
		$out[] = $html;
	}
	$html = implode(' ', $out);
	if ($more > 0) {
		$html .= ' <span class="opacitymedium">+'.$more.'</span>';
	}

	return $html;
}

/**
 * Types d'éléments considérés comme des DOCUMENTS (par opposition aux fiches).
 *
 * @return string[]
 */
function mmimailDocumentTypes()
{
	return array('propal', 'commande', 'facture', 'order_supplier', 'shipping', 'ticket', 'projet');
}

/**
 * Rattachements d'un message, triés pour l'affichage.
 *
 * Les documents passent AVANT les fiches : sur une liste d'échanges, savoir
 * qu'un email parle du devis PR2408-025911 apprend davantage que de revoir le
 * nom du client, déjà présent dans la colonne du correspondant.
 *
 * Les liens vers un utilisateur interne sont écartés de l'affichage : ils sont
 * présents sur presque tous les messages (le commercial est destinataire) et
 * n'apprennent rien. Ils restent en base, où ils servent aux filtres.
 *
 * @param  DoliDB $db         Base
 * @param  int    $fk_message Message
 * @param  string $only       '' | 'documents' | 'fiches'
 * @return array              Lignes [element_type, fk_element, matched_by]
 */
function mmimailLinksOf($db, $fk_message, $only = '')
{
	$documents = mmimailDocumentTypes();
	// Préchargé pour la page (RM4274) : une requête pour toute la liste.
	$pre = mmimailPreloadRegistry();
	if ($only === '' && isset($pre['links'][(int) $fk_message])) {
		return $pre['links'][(int) $fk_message];
	}

	// GROUP BY : un même objet porte une ligne PAR SOURCE de rattachement
	// (`trackid`, `sender`, `recipient`, `agenda`…). La traçabilité a sa valeur
	// — elle dit comment un lien douteux a été trouvé — mais la colonne ne doit
	// pas répéter trois fois la même propale (RM3406). Les sources sont
	// agrégées pour rester lisibles à l'infobulle.
	$sql = "SELECT element_type, fk_element, GROUP_CONCAT(DISTINCT matched_by) matched_by";
	$sql .= " FROM ".MAIN_DB_PREFIX."mmimail_message_link";
	$sql .= " WHERE fk_message = ".(int) $fk_message;
	$sql .= " AND element_type <> 'user'";
	if ($only === 'documents') {
		$sql .= " AND element_type IN ('".implode("','", $documents)."')";
	} elseif ($only === 'fiches') {
		$sql .= " AND element_type NOT IN ('".implode("','", $documents)."')";
	}
	$sql .= " GROUP BY element_type, fk_element";
	$resql = $db->query($sql);
	if (!$resql) {
		return array();
	}

	$rows = array();
	while ($obj = $db->fetch_object($resql)) {
		$rows[] = array('element_type' => $obj->element_type, 'fk_element' => (int) $obj->fk_element,
			'matched_by' => $obj->matched_by);
	}

	usort($rows, function ($a, $b) use ($documents) {
		$rankA = in_array($a['element_type'], $documents, true) ? 0 : ($a['element_type'] === 'societe' ? 1 : 2);
		$rankB = in_array($b['element_type'], $documents, true) ? 0 : ($b['element_type'] === 'societe' ? 1 : 2);

		return $rankA <=> $rankB;
	});

	return $rows;
}

/**
 * Les deux côtés d'un échange : le correspondant, et nous.
 *
 * Jusqu'ici la colonne affichait l'expéditeur, ce qui montrait **le nom du
 * commercial** dès que l'email était sortant (RM3406) : sur un envoi,
 * l'expéditeur, c'est nous. Un échange a deux côtés et il faut les nommer
 * séparément.
 *
 * « Interne » se décide par la liaison de l'adresse à un utilisateur Dolibarr,
 * jamais par le domaine : un client peut écrire depuis un domaine qu'on partage,
 * un salarié depuis une adresse personnelle.
 *
 * @param  DoliDB $db         Base
 * @param  int    $fk_message Message
 * @return array              ['peer' => [id, email, name], 'staff' => [...]] ; valeurs à null si inconnues
 */
function mmimailSidesOf($db, $fk_message, $direction = null)
{
	dol_include_once('/mmimail/class/mmimailaddress.class.php');
	$internes = MmimailAddress::internalIds($db);

	$sql = "SELECT m.direction, 'from' AS kind, a.rowid, a.email, a.display_name_last AS name";
	$sql .= " FROM ".MAIN_DB_PREFIX."mmimail_message m";
	$sql .= " INNER JOIN ".MAIN_DB_PREFIX."mmimail_address a ON a.rowid = m.fk_sender_address";
	$sql .= " WHERE m.rowid = ".(int) $fk_message;
	$sql .= " UNION ALL";
	$sql .= " SELECT m2.direction, r.kind, a.rowid, a.email, a.display_name_last AS name";
	$sql .= " FROM ".MAIN_DB_PREFIX."mmimail_message m2";
	$sql .= " INNER JOIN ".MAIN_DB_PREFIX."mmimail_recipient r ON r.fk_message = m2.rowid";
	$sql .= " INNER JOIN ".MAIN_DB_PREFIX."mmimail_address a ON a.rowid = r.fk_address";
	$sql .= " WHERE m2.rowid = ".(int) $fk_message;

	$resql = $db->query($sql);
	$from = null;
	$dests = array();
	while ($resql && ($obj = $db->fetch_object($resql))) {
		if ($direction === null && !empty($obj->direction)) {
			$direction = (string) $obj->direction;
		}
		$one = array('id' => (int) $obj->rowid, 'email' => (string) $obj->email,
			'name' => (string) $obj->name, 'kind' => (string) $obj->kind);
		if ($obj->kind === 'from') {
			$from = $one;
		} else {
			$dests[] = $one;
		}
	}

	$sides = mmimailPickSides($direction, $from, $dests, $internes);
	$peer = $sides['peer'];
	$staff = $sides['staff'];

	return array('peer' => $peer, 'staff' => $staff, 'direction' => $direction);
}

/**
 * Qui est le correspondant, qui est nous. PURE — testée sans base.
 *
 * Le **sens du message** décide, et c'est la seule information toujours fiable :
 * la liste des adresses internes ignore les adresses techniques de l'ERP
 * (`webmaster@…`, l'expéditeur configuré de Dolibarr), qui ne sont rattachées à
 * aucun utilisateur. S'y fier seule donnait, pour un envoi automatique, un
 * « correspondant » qui était en réalité nous (RM3406).
 *
 *   envoyé  → nous sommes l'expéditeur, le correspondant est destinataire ;
 *   reçu    → le correspondant est l'expéditeur, nous sommes destinataire.
 *
 * La liste des internes ne sert plus qu'à CHOISIR parmi plusieurs destinataires.
 *
 * @param  string     $direction 'out' | 'in'
 * @param  array|null $from      Expéditeur [id, email, name, kind]
 * @param  array      $dests     Destinataires
 * @param  array      $internes  Identifiants d'adresses internes, en clés
 * @return array                 ['peer' => …|null, 'staff' => …|null]
 */
function mmimailPickSides($direction, $from, $dests, $internes = array())
{
	$dests = array_values((array) $dests);
	$rang = function ($d) {
		$k = isset($d['kind']) ? $d['kind'] : '';
		return $k === 'to' ? 0 : ($k === 'cc' ? 1 : 2);
	};
	usort($dests, function ($a, $b) use ($rang) {
		return $rang($a) <=> $rang($b);
	});

	$premier = function ($interne) use ($dests, $internes) {
		foreach ($dests as $d) {
			$est = isset($internes[(int) (isset($d['id']) ? $d['id'] : 0)]);
			if ($est === $interne) {
				return $d;
			}
		}
		return null;
	};

	if ($direction === 'out') {
		$staff = $from;
		$peer = $premier(false);
		if ($peer === null && !empty($dests)) {
			$peer = $dests[0];
		}
	} else {
		$peer = $from;
		$staff = $premier(true);
		if ($staff === null && !empty($dests)) {
			$staff = $dests[0];
		}
	}

	// Jamais la même personne des deux côtés : sur un envoi purement interne, le
	// seul destinataire est un collègue, et l'afficher en « correspondant »
	// reproduisait exactement ce qu'on voulait corriger — voir le nom d'un
	// collègue là où on cherche le client. Mieux vaut une case vide qu'une case
	// fausse ; la colonne « Commercial » porte déjà l'information.
	if ($peer !== null && $staff !== null
		&& (int) (isset($peer['id']) ? $peer['id'] : 0) === (int) (isset($staff['id']) ? $staff['id'] : -1)) {
		$peer = null;
	}

	return array('peer' => $peer, 'staff' => $staff);
}

/**
 * Le commercial d'un échange, en lien vers sa fiche utilisateur quand on la connaît.
 *
 * @param  DoliDB     $db    Base
 * @param  array|null $staff Côté interne rendu par mmimailSidesOf
 * @return string            Code HTML, ou ''
 */
function mmimailStaffLink($db, $staff)
{
	if (empty($staff) || empty($staff['id'])) {
		return '';
	}
	$sql = "SELECT fk_element FROM ".MAIN_DB_PREFIX."mmimail_address_link";
	$sql .= " WHERE fk_address = ".(int) $staff['id']." AND element_type = 'user' LIMIT 1";
	$resql = $db->query($sql);
	$libelle = $staff['name'] !== '' ? $staff['name'] : $staff['email'];
	if ($resql && ($obj = $db->fetch_object($resql))) {
		$lien = mmimailElementLink($db, 'user', (int) $obj->fk_element);
		if ($lien !== '') {
			return $lien;
		}
	}

	return dol_escape_htmltag($libelle);
}

/**
 * Lien vers une fiche Dolibarr.
 *
 * @param  DoliDB $db           Base
 * @param  string $element_type societe | socpeople | user | projet | propal | commande | facture
 * @param  int    $fk_element   Identifiant
 * @return string               Code HTML
 */
function mmimailElementLink($db, $element_type, $fk_element)
{
	// `getNomUrl()` de plusieurs objets Dolibarr construit son infobulle avec la
	// classe Form, que toutes les pages ne chargent pas. Dépendre de ce que
	// l'appelant a bien voulu inclure, c'est une page blanche le jour où on
	// affiche la même liste ailleurs — vu en appelant le hook hors contexte web.
	if (!class_exists('Form')) {
		require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
	}

	$classes = array(
		'societe'   => array('/societe/class/societe.class.php', 'Societe'),
		'socpeople' => array('/contact/class/contact.class.php', 'Contact'),
		'user'      => array('/user/class/user.class.php', 'User'),
		'projet'    => array('/projet/class/project.class.php', 'Project'),
		'propal'    => array('/comm/propal/class/propal.class.php', 'Propal'),
		'commande'  => array('/commande/class/commande.class.php', 'Commande'),
		'facture'   => array('/compta/facture/class/facture.class.php', 'Facture'),
		'order_supplier' => array('/fourn/class/fournisseur.commande.class.php', 'CommandeFournisseur'),
		'shipping'  => array('/expedition/class/expedition.class.php', 'Expedition'),
		'ticket'    => array('/ticket/class/ticket.class.php', 'Ticket'),
	);
	if (!isset($classes[$element_type])) {
		return '';
	}
	// Une fiche n'est chargée qu'UNE fois par page (RM4267) : une recherche par
	// correspondant ramène le même tiers à chaque ligne, et chaque chargement
	// complet d'un tiers ou d'un contact coûte (0,29 s pour 25 lignes, recette).
	static $cache = array();
	$cle = $element_type.':'.(int) $fk_element;
	if (array_key_exists($cle, $cache)) {
		return $cache[$cle];
	}
	// Libellé préchargé pour une liste (RM4274) : sans recharger la fiche.
	$pre = mmimailPreloadRegistry();
	if (isset($pre['labels'][$cle])) {
		return $cache[$cle] = $pre['labels'][$cle];
	}
	require_once DOL_DOCUMENT_ROOT.$classes[$element_type][0];
	$className = $classes[$element_type][1];
	$object = new $className($db);
	if ($object->fetch($fk_element) <= 0) {
		return $cache[$cle] = '';
	}

	return $cache[$cle] = $object->getNomUrl(1, '', 0, '', -1, 1);
}

/**
 * Taille lisible : 1,2 Mo plutôt que 1 251 209 octets.
 *
 * `dol_print_size()` s'arrête aux kilo-octets et arrondit à l'entier : sur des
 * messages qui pèsent couramment plusieurs mégaoctets, la colonne devenait
 * illisible.
 *
 * @param  int $bytes Taille en octets
 * @return string     Taille avec son unité
 */
function mmimailHumanSize($bytes)
{
	global $langs;

	$bytes = (int) $bytes;
	if ($bytes <= 0) {
		return '';
	}

	$units = array('o', 'Ko', 'Mo', 'Go', 'To');
	$index = 0;
	$value = $bytes;
	while ($value >= 1024 && $index < count($units) - 1) {
		$value = $value / 1024;
		$index++;
	}
	// Les octets et kilo-octets n'ont pas besoin de décimale ; au-delà, elle
	// porte l'information utile (1,2 Mo vs 1 Mo).
	$decimals = ($index >= 2 && $value < 100) ? 1 : 0;

	return price($value, 0, $langs, 0, 0, $decimals).' '.$units[$index];
}

/**
 * Le correspondant, sous forme de lien quand son adresse est reliée à une fiche.
 *
 * Un nom affiché en texte brut n'apprend rien : ce qu'on veut, depuis une liste
 * d'échanges, c'est atteindre la fiche du client en un clic. Le contact passe
 * avant le tiers (plus précis) ; sans fiche reliée, on rend le nom tel quel.
 *
 * @param  DoliDB $db         Base
 * @param  int    $fk_address Adresse du correspondant
 * @param  string $fallback   Nom ou adresse à afficher faute de fiche
 * @return string             Code HTML
 */
function mmimailPeerLink($db, $fk_address, $fallback)
{
	if ($fk_address > 0) {
		$sql = "SELECT element_type, fk_element FROM ".MAIN_DB_PREFIX."mmimail_address_link";
		$sql .= " WHERE fk_address = ".(int) $fk_address;
		$sql .= " AND element_type IN ('socpeople', 'societe')";
		$sql .= " ORDER BY CASE element_type WHEN 'socpeople' THEN 0 ELSE 1 END";
		$sql .= " LIMIT 1";
		$resql = $db->query($sql);
		if ($resql && ($obj = $db->fetch_object($resql))) {
			$link = mmimailElementLink($db, $obj->element_type, (int) $obj->fk_element);
			if ($link !== '') {
				return $link;
			}
		}
	}

	return dol_escape_htmltag((string) $fallback);
}

/**
 * Pastille du sens du message.
 *
 * @param  string $direction in | out
 * @return string            Code HTML
 */
function mmimailDirectionBadge($direction)
{
	global $langs;

	if ($direction === 'out') {
		return '<span class="badge badge-status4 badge-status" title="'.$langs->trans("MMIMailSent").'">↗</span>';
	}

	return '<span class="badge badge-status1 badge-status" title="'.$langs->trans("MMIMailReceived").'">↘</span>';
}

/**
 * Libellé court d'un emplacement (boîte et dossier).
 *
 * @param  DoliDB $db         Base
 * @param  int    $fk_message Message
 * @param  User   $user       Utilisateur (filtre de droits)
 * @return string             Texte
 */
function mmimailLocationLabel($db, $fk_message, User $user)
{
	dol_include_once('/mmimail/class/mmimailacl.class.php');
	$acl = new MmimailAcl($db);
	$location = $acl->readableLocation($user, $fk_message);
	if ($location === null) {
		return '';
	}
	$sql = "SELECT label FROM ".MAIN_DB_PREFIX."mmimail_account WHERE rowid = ".(int) $location->fk_account;
	$resql = $db->query($sql);
	$label = ($resql && ($obj = $db->fetch_object($resql))) ? $obj->label : '';

	return trim($label.' · '.$location->folder, ' ·');
}

/**
 * Les événements créés depuis un message, en HTML (RM4259).
 *
 * @param  DoliDB $db     Base
 * @param  array  $events Lignes de MmimailCalendar::eventsOf()
 * @return string         HTML, '' s'il n'y en a pas
 */
function mmimailEventsHtml($db, $events)
{
	global $langs;

	$lignes = array();
	foreach ((array) $events as $ev) {
		$fait = ((int) $ev->percent === 100) ? ' <span class="badge badge-status4 badge-status">'.$langs->trans("MMIMailEventDone").'</span>' : '';
		$lignes[] = '📅 '.dol_print_date($db->jdate($ev->datep), 'dayhour').' — '
			.'<a href="'.dol_buildpath('/comm/action/card.php', 1).'?id='.((int) $ev->id).'">'
			.dol_escape_htmltag((string) ($ev->label !== '' ? $ev->label : $ev->type_label)).'</a>'.$fait;
	}

	return implode('<br>', $lignes);
}

/**
 * Nos propres adresses (RM4271) : celles rattachées à un utilisateur, celles des
 * boîtes collectées et celles des fiches utilisateur. Jamais proposées comme
 * correspondant : un envoi proposait de « créer un contact »… pour nous.
 *
 * @param  DoliDB $db    Base
 * @param  bool   $reset Relire (une boîte vient d'être ajoutée)
 * @return array         email en minuscules => true
 */
function mmimailOwnEmails($db, $reset = false)
{
	static $cache = null;
	if ($cache !== null && !$reset) {
		return $cache;
	}
	$cache = array();
	$P = MAIN_DB_PREFIX;
	foreach (array("SELECT LOWER(a.email) AS e FROM ".$P."mmimail_address_link l INNER JOIN ".$P."mmimail_address a ON a.rowid = l.fk_address WHERE l.element_type = 'user'",
		"SELECT LOWER(email) AS e FROM ".$P."mmimail_account",
		"SELECT LOWER(imap_login) AS e FROM ".$P."mmimail_account",
		"SELECT LOWER(email) AS e FROM ".$P."user WHERE email IS NOT NULL AND email <> ''") as $sql) {
		$res = $db->query($sql);
		while ($res && ($o = $db->fetch_object($res))) {
			$e = trim((string) $o->e);
			if ($e !== '' && strpos($e, '@') !== false) {
				$cache[$e] = true;
			}
		}
	}

	return $cache;
}

/**
 * Les correspondants d'un message, avec leurs contacts et tiers (RM4271).
 *
 * Correspondant = l'expéditeur d'un email reçu, les destinataires (à, copie)
 * d'un envoi ; nos propres adresses en sont exclues. Pour chacun : les contacts
 * Dolibarr qui portent l'adresse (rattachement d'adresse, ou email de la fiche),
 * et les tiers — celui du contact, sinon celui de l'adresse ou du domaine.
 *
 * @param  DoliDB $db         Base
 * @param  int    $fk_message Message
 * @return array              Liste de ['email', 'name', 'address_id', 'contacts' => [ids], 'societes' => [ids]]
 */
function mmimailCorrespondents($db, $fk_message)
{
	$P = MAIN_DB_PREFIX;
	$own = mmimailOwnEmails($db);
	$res = $db->query("SELECT m.direction, a.rowid, a.email, a.display_name_last AS name FROM ".$P."mmimail_message m"
		." INNER JOIN ".$P."mmimail_address a ON a.rowid = m.fk_sender_address WHERE m.rowid = ".(int) $fk_message);
	$msg = $res ? $db->fetch_object($res) : null;
	if (!$msg) {
		return array();
	}
	$candidats = array();
	if ((string) $msg->direction === 'out') {
		$res = $db->query("SELECT a.rowid, a.email, a.display_name_last AS name FROM ".$P."mmimail_recipient r"
			." INNER JOIN ".$P."mmimail_address a ON a.rowid = r.fk_address"
			." WHERE r.fk_message = ".(int) $fk_message." AND r.kind IN ('to', 'cc') ORDER BY r.kind DESC, r.rowid");
		while ($res && ($o = $db->fetch_object($res))) {
			$candidats[] = $o;
		}
	} else {
		$candidats[] = $msg;
	}

	dol_include_once('/mmimail/class/mmimaildirectory.class.php');
	dol_include_once('/mmimail/class/mmimaildomain.class.php');
	$carnet = new MmimailDirectory($db);
	$out = array();
	$vus = array();
	foreach ($candidats as $c) {
		$email = strtolower(trim((string) $c->email));
		if ($email === '' || isset($own[$email]) || isset($vus[$email]) || MmimailDomain::isOwn($email)) {
			continue;
		}
		$vus[$email] = true;
		$contacts = array();
		$societes = array();
		$q = "SELECT DISTINCT sp.rowid, sp.fk_soc FROM ".$P."socpeople sp WHERE sp.statut = 1 AND sp.entity IN (".getEntity('contact').")"
			." AND (LOWER(sp.email) = '".$db->escape($email)."'"
			." OR sp.rowid IN (SELECT l.fk_element FROM ".$P."mmimail_address_link l WHERE l.element_type = 'socpeople' AND l.fk_address = ".(int) $c->rowid."))"
			." ORDER BY sp.rowid LIMIT 5";
		$r = $db->query($q);
		while ($r && ($o = $db->fetch_object($r))) {
			$contacts[] = (int) $o->rowid;
			if ((int) $o->fk_soc > 0) {
				$societes[(int) $o->fk_soc] = true;
			}
		}
		if (empty($societes)) {
			$r = $db->query("SELECT l.fk_element FROM ".$P."mmimail_address_link l WHERE l.element_type = 'societe' AND l.fk_address = ".(int) $c->rowid." LIMIT 5");
			while ($r && ($o = $db->fetch_object($r))) {
				$societes[(int) $o->fk_element] = true;
			}
			$r = $db->query("SELECT s.rowid FROM ".$P."societe s WHERE LOWER(s.email) = '".$db->escape($email)."' AND s.entity IN (".getEntity('societe').") LIMIT 5");
			while ($r && ($o = $db->fetch_object($r))) {
				$societes[(int) $o->rowid] = true;
			}
			if (empty($societes)) {
				$devine = (int) $carnet->guessThirdparty($email);
				if ($devine > 0) {
					$societes[$devine] = true;
				}
			}
		}
		$out[] = array('email' => $email, 'name' => (string) $c->name, 'address_id' => (int) $c->rowid,
			'contacts' => $contacts, 'societes' => array_keys($societes));
	}

	return $out;
}

/**
 * Un correspondant en HTML : son adresse, puis son contact et son tiers (RM4271).
 * Le contact est montré pour lui-même — la ligne « Rattaché à » dédoublonne sur le
 * texte et le cachait derrière un tiers du même nom.
 *
 * @param  DoliDB $db Base
 * @param  array  $c  Élément de mmimailCorrespondents()
 * @return string     HTML
 */
function mmimailCorrespondentHtml($db, $c)
{
	global $langs;

	$qui = dol_escape_htmltag($c['name'] !== '' ? $c['name'].' <'.$c['email'].'>' : $c['email']);
	$parts = array();
	foreach ($c['contacts'] as $id) {
		$h = mmimailElementLink($db, 'socpeople', (int) $id);
		if ($h !== '') {
			$parts[] = $h;
		}
	}
	$soc = array();
	foreach ($c['societes'] as $id) {
		$h = mmimailElementLink($db, 'societe', (int) $id);
		if ($h !== '') {
			$soc[] = $h;
		}
	}
	$html = '<span class="nowraponall">'.$qui.'</span>';
	if (!empty($parts)) {
		$html .= ' — '.implode(', ', $parts).(!empty($soc) ? ' <span class="opacitymedium">('.implode(', ', $soc).')</span>' : '');
	} elseif (!empty($soc)) {
		$html .= ' — '.implode(', ', $soc).' <span class="opacitymedium small">'.$langs->trans("MMIMailNoContactYet").'</span>';
	} else {
		$html .= ' <span class="opacitymedium small">'.$langs->trans("MMIMailUnknownCorrespondent").'</span>';
	}

	return $html;
}

/**
 * Le registre du préchargement d'une page de liste (RM4274).
 *
 * @param  array|null $set Nouveau contenu (null : lecture)
 * @return array           ['links' => fk_message => lignes, 'labels' => "type:id" => HTML]
 */
function mmimailPreloadRegistry($set = null)
{
	static $reg = array('links' => array(), 'labels' => array());
	if ($set !== null) {
		$reg = $set;
	}

	return $reg;
}

/**
 * Comment rendre une fiche sans la recharger : table, libellé, page, icône (RM4274).
 *
 * @return array type => [table, expression SQL du libellé, URL avec %d, picto]
 */
function mmimailLightTypes()
{
	return array(
		'societe'        => array('societe', 's.nom', '/societe/card.php?socid=%d', 'company'),
		// Contact : prénom et nom séparés, assemblés par dolGetFirstLastname() selon le
		// réglage de l'instance (MAIN_FIRSTNAME_NAME_POSITION), comme getNomUrl().
		'socpeople'      => array('socpeople', "s.firstname AS fn, s.lastname", '/contact/card.php?id=%d', 'contact'),
		'projet'         => array('projet', 's.ref', '/projet/card.php?id=%d', 'project'),
		'propal'         => array('propal', 's.ref', '/comm/propal/card.php?id=%d', 'propal'),
		'commande'       => array('commande', 's.ref', '/commande/card.php?id=%d', 'order'),
		'facture'        => array('facture', 's.ref', '/compta/facture/card.php?facid=%d', 'bill'),
		'order_supplier' => array('commande_fournisseur', 's.ref', '/fourn/commande/card.php?id=%d', 'supplier_order'),
		'shipping'       => array('expedition', 's.ref', '/expedition/card.php?id=%d', 'dolly'),
		'ticket'         => array('ticket', 's.ref', '/ticket/card.php?id=%d', 'ticket'),
	);
}

/**
 * Rend cliquables les adresses web et email d'un texte DÉJÀ ÉCHAPPÉ (RM4332).
 *
 * Appliquée après dol_escape_htmltag : le texte ne contient alors aucune balise,
 * seulement des entités. Une URL s'arrête donc au premier blanc, guillemet ou
 * chevron échappé (« &lt;https://…&gt; ») ; la ponctuation qui la suit dans la
 * phrase (point, virgule, parenthèse fermante non ouverte…) n'en fait pas partie.
 * Seuls http, https (et www., complété en http://), les adresses email et les
 * numéros de téléphone deviennent des liens : un « javascript: » reste du texte.
 * Les liens web s'ouvrent dans un nouvel onglet, sans transmettre l'adresse de
 * Dolibarr.
 *
 * Téléphones (RM4332, complément) : un numéro français (0 + 9 chiffres, en paires
 * séparées ou non par espace, point, tiret ou espace insécable), un numéro
 * international (+indicatif, « (0) » toléré, 8 à 15 chiffres) et un « tel: » déjà
 * écrit. Un numéro suivi d'autres chiffres (SIRET, référence) n'en est pas un ;
 * dates, montants, références de documents et adresses IP ne sont pas pris. Le
 * lien compose le numéro sans séparateurs ni « (0) ».
 *
 * @param  string $escaped Texte échappé
 * @return string          Le même texte, avec des liens
 */
function mmimailLinkify($escaped)
{
	$escaped = (string) $escaped;
	if ($escaped === '' || !preg_match('~https?:|www\.|@|\d~i', $escaped)) {
		return $escaped;
	}
	// L'échappement de Dolibarr passe par htmlentities : « » », un guillemet, une
	// espace insécable deviennent des entités qui CLOSENT une URL ; « &amp; » et
	// une lettre accentuée (&eacute;) en font partie.
	$fin = '(?:&(?:lt|gt|quot|#0?39|apos|laquo|raquo|lsquo|rsquo|ldquo|rdquo|sbquo|bdquo|nbsp|hellip);)';
	$url = '(?<![\w@./-])(?:https?://|www\.)(?:(?!'.$fin.')[^\s"\'<>])+';
	$mail = '(?<![\w.%+-])[A-Za-z0-9._%+-]+@[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)*\.[A-Za-z]{2,24}(?![\w-])';
	// Séparateurs d'un numéro : espace, point, tiret, espace insécable (échappée ou non).
	$sep = '(?:[ .\-]|&nbsp;|\x{00A0}|\x{202F})';
	$tel = '(?<![\w+#&/.,-])(?:tel:)?(?:0[1-9](?:'.$sep.'?\d{2}){4}'
		.'|\+\d{1,3}(?:'.$sep.'?\(0\))?(?:'.$sep.'?\d{1,4}){2,6})(?!'.$sep.'?\d)(?![\w])';

	return preg_replace_callback('~('.$url.')|('.$mail.')|('.$tel.')~iu', function ($m) {
		if (isset($m[3]) && $m[3] !== '') {
			$numero = preg_replace('~^tel:~i', '', $m[3]);
			$chiffres = preg_replace('~[^\d+]~', '', str_replace('(0)', '', $numero));
			$n = strlen(ltrim($chiffres, '+'));
			if ($n < 8 || $n > 15) {
				return $m[0];                     // trop court ou trop long : pas un téléphone
			}

			return '<a href="tel:'.$chiffres.'">'.$m[3].'</a>';
		}
		if (!empty($m[1])) {
			$lien = $m[1];
			$reste = '';
			// Ponctuation de fin de phrase : hors du lien. Une parenthèse fermante
			// n'est gardée que si l'URL en a ouvert une (https://fr.wikipedia.org/wiki/X_(Y)).
			while ($lien !== '') {
				$c = substr($lien, -1);
				if ($c === ';' && preg_match('~&(?:[a-z]+|#\d+);$~i', $lien)) {
					break;                        // le « ; » d'une entité (&eacute;) : pas une ponctuation
				}
				if (strpos('.,;:!?]', $c) !== false || ($c === ')' && substr_count($lien, '(') < substr_count($lien, ')'))) {
					$reste = $c.$reste;
					$lien = substr($lien, 0, -1);
					continue;
				}
				break;
			}
			if (preg_match('~^(?:https?://|www\.)$~i', $lien)) {
				return $m[0];                     // rien après le préfixe : pas un lien
			}
			$href = (stripos($lien, 'www.') === 0) ? 'http://'.$lien : $lien;

			return '<a href="'.$href.'" target="_blank" rel="noopener noreferrer nofollow">'.$lien.'</a>'.$reste;
		}

		return '<a href="mailto:'.$m[2].'">'.$m[2].'</a>';
	}, $escaped);
}

/**
 * Les liens d'un email HTML s'ouvrent dans un nouvel onglet, sans référent
 * (RM4332) : cliquer un lien ne doit ni quitter Dolibarr ni lui révéler
 * l'adresse de l'ERP. À appliquer au HTML déjà nettoyé (dol_htmlwithnojs).
 *
 * @param  string $html HTML nettoyé
 * @return string
 */
function mmimailLinksNewTab($html)
{
	return preg_replace_callback('~<a\b([^>]*)>~i', function ($m) {
		$attrs = preg_replace('~\s(?:target|rel)\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)~i', '', $m[1]);
		if (!preg_match('~\shref\s*=~i', $attrs)) {
			return '<a'.$attrs.'>';               // ancre sans lien : laissée telle quelle
		}

		return '<a'.$attrs.' target="_blank" rel="noopener noreferrer nofollow">';
	}, (string) $html);
}

/**
 * État lu / suivi des messages d'une page, en une requête (RM4307).
 *
 * L'affichage vient de la base Dolibarr ; la collecte la remet d'accord avec
 * l'IMAP (refreshFlags). Seuls comptent les emplacements que l'utilisateur peut
 * lire, et — si la liste est bornée à une boîte ou un dossier — ceux-là
 * seulement : un message est non lu si l'un d'eux l'est, suivi si l'un d'eux
 * l'est. `location` est l'emplacement sur lequel agir (le premier d'une boîte
 * en écriture), 0 si aucune action n'est possible.
 *
 * @param  DoliDB $db      Base
 * @param  User   $user    Utilisateur
 * @param  int[]  $ids     Messages de la page
 * @param  array  $filters Filtres de la liste (fk_account, folder, subfolders)
 * @return array           id => ['seen' => bool, 'flagged' => bool, 'location' => int]
 */
function mmimailFlagsOf($db, User $user, array $ids, $filters = array())
{
	$ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
	if (empty($ids)) {
		return array();
	}
	dol_include_once('/mmimail/class/mmimailacl.class.php');
	$comptes = (new MmimailAcl($db))->allowedAccounts($user);
	if (empty($comptes)) {
		return array();
	}
	$P = MAIN_DB_PREFIX;
	$sql = "SELECT l.rowid, l.fk_message, l.flag_seen, l.flag_flagged, ac.allow_write";
	$sql .= " FROM ".$P."mmimail_location l";
	$sql .= " INNER JOIN ".$P."mmimail_account ac ON ac.rowid = l.fk_account";
	$sql .= " WHERE l.fk_message IN (".implode(',', $ids).") AND l.state <> 'deleted'";
	$sql .= " AND l.fk_account IN (".implode(',', array_map('intval', $comptes)).")";
	if (!empty($filters['fk_account'])) {
		$sql .= " AND l.fk_account = ".(int) $filters['fk_account'];
	}
	if (!empty($filters['folder'])) {
		$seps = !empty($filters['subfolders']) ? (array) $filters['subfolders'] : array();
		$sql .= " AND ".mmimailFolderCondition($db, 'l.folder', (string) $filters['folder'], $seps);
	}
	$sql .= " ORDER BY l.rowid";
	$out = array();
	$res = $db->query($sql);
	while ($res && ($o = $db->fetch_object($res))) {
		$id = (int) $o->fk_message;
		if (!isset($out[$id])) {
			$out[$id] = array('seen' => true, 'flagged' => false, 'location' => 0);
		}
		if (empty($o->flag_seen)) {
			$out[$id]['seen'] = false;
		}
		if (!empty($o->flag_flagged)) {
			$out[$id]['flagged'] = true;
		}
		if (!empty($o->allow_write) && $out[$id]['location'] === 0) {
			$out[$id]['location'] = (int) $o->rowid;
		}
	}

	return $out;
}

/**
 * L'étoile « suivi » d'une ligne (RM4307) : pleine si suivi, vide sinon ;
 * cliquable seulement si une URL d'action est donnée.
 *
 * @param  bool   $flagged Suivi
 * @param  string $url     URL qui bascule le drapeau ('' = lecture seule)
 * @return string          HTML
 */
function mmimailFlagStar($flagged, $url = '')
{
	global $langs;
	$titre = dol_escape_htmltag($langs->trans($flagged ? 'MMIMailFlagged' : 'MMIMailNotFlagged'));
	$etoile = $flagged ? '<span style="color:#e0a800">★</span>' : '<span class="opacitymedium">☆</span>';
	if ($url === '') {
		return '<span title="'.$titre.'">'.$etoile.'</span>';
	}

	return '<a href="'.$url.'" class="mmimail-star" title="'.$titre.' — '.dol_escape_htmltag($langs->trans($flagged ? 'MMIMailUnflag' : 'MMIMailFlag')).'"'
		.' style="text-decoration:none">'.$etoile.'</a>';
}

/**
 * Précharge les rattachements d'une page de liste et le libellé de leurs fiches
 * (RM4274) : une requête pour les liens, une par type de fiche, au lieu d'une
 * requête par message et d'un chargement complet par fiche (1,1 s pour 200
 * lignes sur la recette). Les vues d'un seul email n'appellent pas cette
 * fonction et gardent le lien complet de Dolibarr, avec son infobulle.
 *
 * @param  DoliDB $db  Base
 * @param  int[]  $ids Messages de la page
 * @return void
 */
function mmimailPreloadLinks($db, array $ids)
{
	$ids = array_values(array_filter(array_map('intval', $ids)));
	$reg = array('links' => array(), 'labels' => array());
	if (empty($ids)) {
		mmimailPreloadRegistry($reg);
		return;
	}
	$documents = mmimailDocumentTypes();
	$res = $db->query("SELECT fk_message, element_type, fk_element, GROUP_CONCAT(DISTINCT matched_by) matched_by"
		." FROM ".MAIN_DB_PREFIX."mmimail_message_link WHERE fk_message IN (".implode(',', $ids).") AND element_type <> 'user'"
		." GROUP BY fk_message, element_type, fk_element");
	$parType = array();
	foreach ($ids as $id) {
		$reg['links'][$id] = array();
	}
	while ($res && ($o = $db->fetch_object($res))) {
		$reg['links'][(int) $o->fk_message][] = array('element_type' => $o->element_type, 'fk_element' => (int) $o->fk_element,
			'matched_by' => $o->matched_by);
		$parType[$o->element_type][(int) $o->fk_element] = true;
	}
	foreach ($reg['links'] as $id => $rows) {
		usort($rows, function ($a, $b) use ($documents) {
			$rankA = in_array($a['element_type'], $documents, true) ? 0 : ($a['element_type'] === 'societe' ? 1 : 2);
			$rankB = in_array($b['element_type'], $documents, true) ? 0 : ($b['element_type'] === 'societe' ? 1 : 2);
			return $rankA <=> $rankB;
		});
		$reg['links'][$id] = $rows;
	}
	$types = mmimailLightTypes();
	foreach ($parType as $type => $set) {
		if (!isset($types[$type])) {
			continue;   // type sans rendu direct : lien complet, comme avant
		}
		list($table, $libelle, $url, $picto) = $types[$type];
		$r = $db->query("SELECT s.rowid, ".$libelle." AS lib FROM ".MAIN_DB_PREFIX.$table." s WHERE s.rowid IN (".implode(',', array_keys($set)).")");
		while ($r && ($o = $db->fetch_object($r))) {
			$lib = trim((string) ($type === 'socpeople' ? dolGetFirstLastname((string) $o->fn, (string) $o->lib) : $o->lib));
			$reg['labels'][$type.':'.(int) $o->rowid] = '<a href="'.dol_buildpath(sprintf($url, (int) $o->rowid), 1).'" class="classfortooltip" title="'
				.dol_escape_htmltag($lib).'">'.img_picto('', $picto, 'class="pictofixedwidth"').dol_escape_htmltag($lib).'</a>';
		}
	}
	mmimailPreloadRegistry($reg);
}

