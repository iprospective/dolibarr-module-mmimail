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
	$sql .= " INNER JOIN ".MAIN_DB_PREFIX."mmimail_location l ON l.fk_message = m.rowid";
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
function mmimailLinksToHtml($db, $fk_message, $max = 4)
{
	$sql = "SELECT element_type, fk_element, matched_by FROM ".MAIN_DB_PREFIX."mmimail_message_link";
	$sql .= " WHERE fk_message = ".(int) $fk_message;
	$sql .= " ORDER BY CASE element_type WHEN 'societe' THEN 0 WHEN 'socpeople' THEN 1 ELSE 2 END";
	$resql = $db->query($sql);
	if (!$resql) {
		return '';
	}

	$out = array();
	$more = 0;
	while ($obj = $db->fetch_object($resql)) {
		if (count($out) >= $max) {
			$more++;
			continue;
		}
		$link = mmimailElementLink($db, $obj->element_type, (int) $obj->fk_element);
		if ($link !== '') {
			$out[] = $link;
		}
	}
	$html = implode(' ', $out);
	if ($more > 0) {
		$html .= ' <span class="opacitymedium">+'.$more.'</span>';
	}

	return $html;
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
