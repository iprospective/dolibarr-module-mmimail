<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/lib/mmimail_display.lib.php
 * \ingroup mmimail
 * \brief   Affichage des emails : liste, rattachements, liens (RM3332).
 */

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

	$sql = " FROM ".MAIN_DB_PREFIX."mmimail_message m";
	// LEFT, pas INNER : un message sans emplacement IMAP existe (envois repris
	// de l'agenda, RM3347) et doit rester visible. En INNER, les 74 051 messages
	// repris disparaissaient de toutes les listes, pour tous les utilisateurs.
	$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."mmimail_location l ON l.fk_message = m.rowid";
	$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."mmimail_address a ON a.rowid = m.fk_sender_address";
	$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."mmimail_body b ON b.fk_message = m.rowid";
	$sql .= " WHERE 1 = 1";
	$sql .= $acl->sqlFilter($user, 'l');

	if (!empty($filters['element_type']) && !empty($filters['fk_element'])) {
		$sql .= " AND EXISTS (SELECT 1 FROM ".MAIN_DB_PREFIX."mmimail_message_link ml";
		$sql .= " WHERE ml.fk_message = m.rowid AND ml.element_type = '".$db->escape($filters['element_type'])."'";
		$sql .= " AND ml.fk_element = ".(int) $filters['fk_element'].")";
	}
	if (!empty($filters['fk_account'])) {
		$sql .= " AND l.fk_account = ".(int) $filters['fk_account'];
	}
	if (!empty($filters['folder'])) {
		$sql .= " AND l.folder = '".$db->escape($filters['folder'])."'";
	}
	if (!empty($filters['direction'])) {
		$sql .= " AND m.direction = '".$db->escape($filters['direction'])."'";
	}
	if (!empty($filters['search'])) {
		$search = $db->escape($filters['search']);
		$sql .= " AND (m.subject LIKE '%".$search."%' OR b.body_text LIKE '%".$search."%'";
		$sql .= " OR a.email LIKE '%".$search."%')";
	}

	return $sql;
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

	$out = array();
	$more = 0;
	foreach ($links as $one) {
		if (count($out) >= $max) {
			$more++;
			continue;
		}
		$html = mmimailElementLink($db, $one['element_type'], (int) $one['fk_element']);
		if ($html !== '') {
			$out[] = $html;
		}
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

	$sql = "SELECT element_type, fk_element, matched_by FROM ".MAIN_DB_PREFIX."mmimail_message_link";
	$sql .= " WHERE fk_message = ".(int) $fk_message;
	$sql .= " AND element_type <> 'user'";
	if ($only === 'documents') {
		$sql .= " AND element_type IN ('".implode("','", $documents)."')";
	} elseif ($only === 'fiches') {
		$sql .= " AND element_type NOT IN ('".implode("','", $documents)."')";
	}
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
 * Lien vers une fiche Dolibarr.
 *
 * @param  DoliDB $db           Base
 * @param  string $element_type societe | socpeople | user | projet | propal | commande | facture
 * @param  int    $fk_element   Identifiant
 * @return string               Code HTML
 */
function mmimailElementLink($db, $element_type, $fk_element)
{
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
	require_once DOL_DOCUMENT_ROOT.$classes[$element_type][0];
	$className = $classes[$element_type][1];
	$object = new $className($db);
	if ($object->fetch($fk_element) <= 0) {
		return '';
	}

	return $object->getNomUrl(1, '', 0, '', -1, 1);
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
