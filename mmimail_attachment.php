<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/mmimail_attachment.php
 * \ingroup mmimail
 * \brief   Téléchargement ou affichage (RM4258) d'une pièce jointe, relue sur le serveur IMAP au
 *          moment de la demande — jamais stockée dans Dolibarr (RM3332).
 */

require_once dirname(__FILE__).'/main_load.inc.php';
dol_include_once('/mmimail/class/mmimailacl.class.php');
dol_include_once('/mmimail/class/mmimailfetcher.class.php');

global $db, $langs, $user;

if (empty($user->rights->mmimail->message->read) && empty($user->admin)) {
	accessforbidden();
}

$id = GETPOSTINT('id');
$attid = GETPOSTINT('attid');

$acl = new MmimailAcl($db);
if ($id <= 0 || $attid <= 0 || !$acl->canReadMessage($user, $id)) {
	accessforbidden();
}

$sql = "SELECT filename, mimetype, filesize, part_id FROM ".MAIN_DB_PREFIX."mmimail_attachment";
$sql .= " WHERE rowid = ".(int) $attid." AND fk_message = ".(int) $id;
$resql = $db->query($sql);
$att = ($resql ? $db->fetch_object($resql) : null);
if (!$att || $att->part_id === '') {
	accessforbidden();
}

$location = $acl->readableLocation($user, $id);
if ($location === null) {
	accessforbidden();
}

$fetcher = new MmimailFetcher($db);
// inline=1 : afficher dans le navigateur si c'est sûr (RM4258), sinon télécharger.
if ($fetcher->streamAttachment($location, $att->part_id, $att->filename, $att->mimetype, true, GETPOSTINT('inline') ? true : false) < 0) {
	top_httphead('text/plain');
	print $fetcher->error;
}

$db->close();
