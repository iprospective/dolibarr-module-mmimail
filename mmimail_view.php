<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/mmimail_view.php
 * \ingroup mmimail
 * \brief   Lecture d'un email : texte enregistré, original relu en IMAP à la
 *          demande, pièces jointes et rattachements (RM3332).
 */

require_once dirname(__FILE__).'/main_load.inc.php';
dol_include_once('/mmimail/lib/mmimail.lib.php');
dol_include_once('/mmimail/lib/mmimail_display.lib.php');
dol_include_once('/mmimail/class/mmimailacl.class.php');
dol_include_once('/mmimail/class/mmimailfetcher.class.php');

global $conf, $db, $langs, $user;

$langs->loadLangs(array("mmimail@mmimail", "mails"));

if (empty($user->rights->mmimail->message->read) && empty($user->admin)) {
	accessforbidden();
}

$id = GETPOSTINT('id');
$showOriginal = GETPOSTINT('original');
$showHeaders = GETPOSTINT('headers');

$acl = new MmimailAcl($db);
if ($id <= 0 || !$acl->canReadMessage($user, $id)) {
	// On ne distingue pas « inexistant » de « pas le droit » : cela renseignerait
	// sur le contenu des boîtes auxquelles l'utilisateur n'a pas accès.
	accessforbidden();
}

$sql = "SELECT m.rowid, m.message_id, m.subject, m.date_msg, m.direction, m.size_bytes, m.thread_key,";
$sql .= " m.fk_actioncomm, b.body_text, b.is_truncated, a.email as sender_email, a.display_name_last as sender_name";
$sql .= " FROM ".MAIN_DB_PREFIX."mmimail_message m";
$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."mmimail_body b ON b.fk_message = m.rowid";
$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."mmimail_address a ON a.rowid = m.fk_sender_address";
$sql .= " WHERE m.rowid = ".(int) $id;
$resql = $db->query($sql);
$message = ($resql ? $db->fetch_object($resql) : null);
if (!$message) {
	accessforbidden();
}

$location = $acl->readableLocation($user, $id);

llxHeader('', $langs->trans("MMIMailMessages"), '');

print load_fiche_titre(dol_escape_htmltag((string) ($message->subject !== '' ? $message->subject : $langs->trans("MMIMailNoSubject"))),
	'<a href="'.dol_buildpath('/mmimail/mmimail_list.php', 1).'">'.$langs->trans("BackToList").'</a>', 'email');

// --- En-tête du message
print '<div class="fichecenter"><div class="fichehalfleft">';
print '<table class="border centpercent">';
print '<tr><td class="titlefield">'.$langs->trans("Date").'</td><td>'.dol_print_date($db->jdate($message->date_msg), 'dayhour').' '.mmimailDirectionBadge($message->direction).'</td></tr>';
print '<tr><td>'.$langs->trans("MMIMailFrom").'</td><td>';
print dol_escape_htmltag((string) ($message->sender_name ? $message->sender_name.' <'.$message->sender_email.'>' : $message->sender_email));
print '</td></tr>';

$sqlTo = "SELECT r.kind, a.email, a.display_name_last FROM ".MAIN_DB_PREFIX."mmimail_recipient r";
$sqlTo .= " INNER JOIN ".MAIN_DB_PREFIX."mmimail_address a ON a.rowid = r.fk_address";
$sqlTo .= " WHERE r.fk_message = ".(int) $id." ORDER BY r.kind";
$resTo = $db->query($sqlTo);
$recipients = array('to' => array(), 'cc' => array(), 'bcc' => array());
while ($resTo && ($row = $db->fetch_object($resTo))) {
	$recipients[$row->kind][] = $row->email;
}
foreach (array('to' => 'MMIMailTo', 'cc' => 'CC', 'bcc' => 'BCC') as $kind => $label) {
	if (!empty($recipients[$kind])) {
		print '<tr><td>'.$langs->trans($label).'</td><td class="wordbreak">'.dol_escape_htmltag(implode(', ', $recipients[$kind])).'</td></tr>';
	}
}
print '</table>';
print '</div><div class="fichehalfright">';
print '<table class="border centpercent">';
$documentLinks = mmimailLinksToHtml($db, $id, 10, 'documents');
print '<tr><td class="titlefield">'.$langs->trans("MMIMailLinkedDocuments").'</td><td>';
print ($documentLinks !== '' ? $documentLinks : '<span class="opacitymedium">'.$langs->trans("MMIMailNoLinkedDocument").'</span>');
print '</td></tr>';
print '<tr><td>'.$langs->trans("MMIMailLinkedTo").'</td><td>'.mmimailLinksToHtml($db, $id, 10, 'fiches').'</td></tr>';
print '<tr><td>'.$langs->trans("MMIMailLocation").'</td><td>'.dol_escape_htmltag(mmimailLocationLabel($db, $id, $user));
if ($location !== null && $location->state !== 'present') {
	print ' <span class="badge badge-status8 badge-status">'.dol_escape_htmltag($location->state).'</span>';
}
print '</td></tr>';
print '<tr><td>'.$langs->trans("Size").'</td><td>'.mmimailHumanSize((int) $message->size_bytes).'</td></tr>';
if ($message->fk_actioncomm > 0) {
	require_once DOL_DOCUMENT_ROOT.'/comm/action/class/actioncomm.class.php';
	$event = new ActionComm($db);
	if ($event->fetch((int) $message->fk_actioncomm) > 0) {
		print '<tr><td>'.$langs->trans("Event").'</td><td>'.$event->getNomUrl(1).'</td></tr>';
	}
}
print '</table>';
print '</div></div>';

print '<div class="clearboth"></div><br>';

// --- Corps
$original = null;
if ($showOriginal && $location !== null) {
	$fetcher = new MmimailFetcher($db);
	$original = $fetcher->fetchOriginal($location);
	if (empty($original['ok'])) {
		setEventMessages($langs->trans("MMIMailOriginalUnavailable", $fetcher->error), null, 'warnings');
		$original = null;
	}
}

// Sans emplacement, trois boutons manquent et rien ne l'explique : l'utilisateur
// croit à une panne. On le dit (RM3407).
if ($location === null) {
	print '<div class="info">'.$langs->trans("MMIMailNoLocationNotice").'</div>';
}

print '<div class="tabsAction">';
if ($location !== null) {
	print '<a class="butAction" href="?id='.$id.($showOriginal ? '&original=1' : '').'&headers='.($showHeaders ? '0' : '1').'">';
	print $langs->trans($showHeaders ? "MMIMailHideHeaders" : "MMIMailShowHeaders").'</a>';
}
if (!$showOriginal && $location !== null) {
	print '<a class="butAction" href="?id='.$id.'&original=1">'.$langs->trans("MMIMailViewOriginal").'</a>';
} elseif ($showOriginal) {
	print '<a class="butAction" href="?id='.$id.'">'.$langs->trans("MMIMailBodyStored").'</a>';
}
print '</div>';

// En-têtes du message source, relus sur le serveur à la demande.
if ($showHeaders && $location !== null) {
	$fetcher = isset($fetcher) ? $fetcher : new MmimailFetcher($db);
	$rawHeaders = $fetcher->fetchHeaders($location);
	print '<div class="fichecenter"><div class="underbanner clearboth"></div>';
	print '<div class="paddingtop paddingbottom">';
	if ($rawHeaders === '') {
		print '<div class="warning">'.$langs->trans("MMIMailHeadersUnavailable", $fetcher->error).'</div>';
	} else {
		print '<pre style="white-space:pre-wrap;font-family:monospace;font-size:0.85em;background:#f8f8f8;padding:8px;border:1px solid #ddd;margin:0;max-height:400px;overflow:auto">';
		print dol_escape_htmltag($rawHeaders, 0, 1);
		print '</pre>';
	}
	print '</div></div>';
}

print '<div class="fichecenter"><div class="underbanner clearboth"></div>';
print '<div class="paddingtop paddingbottom">';
if ($original !== null && $original['html'] !== '') {
	// Le HTML du message est nettoyé de tout script avant affichage, et les
	// images distantes ne sont pas chargées : un email n'a pas à savoir quand
	// il est lu, ni à exécuter quoi que ce soit dans Dolibarr.
	$html = dol_htmlwithnojs($original['html']);
	$html = preg_replace('#<img[^>]+src=["\']https?://[^"\']*["\'][^>]*>#i',
		'<span class="opacitymedium">['.$langs->trans("Image").']</span>', $html);
	print '<div class="mmimail-body">'.$html.'</div>';
} else {
	$text = ($original !== null && $original['text'] !== '') ? $original['text'] : (string) $message->body_text;
	print '<div class="mmimail-body"><pre style="white-space:pre-wrap;font-family:inherit;margin:0">';
	// Troisième paramètre à 1 : sans lui, l'échappement de Dolibarr remplace
	// les retours à la ligne par des « \n » littéraux et le message devient
	// illisible.
	print dol_escape_htmltag($text, 0, 1);
	print '</pre></div>';
	if (!empty($message->is_truncated)) {
		print '<div class="opacitymedium small">'.$langs->trans("MMIMailTruncated").'</div>';
	}
}
print '</div></div>';

// --- Pièces jointes
$sqlAtt = "SELECT rowid, filename, mimetype, filesize, part_id FROM ".MAIN_DB_PREFIX."mmimail_attachment";
$sqlAtt .= " WHERE fk_message = ".(int) $id." ORDER BY rowid";
$resAtt = $db->query($sqlAtt);
$attachments = array();
while ($resAtt && ($row = $db->fetch_object($resAtt))) {
	$attachments[] = $row;
}
if (!empty($attachments)) {
	print '<br>';
	print load_fiche_titre($langs->trans("MMIMailAttachments"), '', '');
	print '<div class="opacitymedium small">'.$langs->trans("MMIMailAttachmentNotStored").'</div>';
	print '<table class="noborder centpercent">';
	print '<tr class="liste_titre"><th>'.$langs->trans("FileName").'</th><th>'.$langs->trans("Type").'</th>';
	print '<th class="right">'.$langs->trans("Size").'</th><th></th></tr>';
	foreach ($attachments as $att) {
		print '<tr class="oddeven">';
		print '<td>'.dol_escape_htmltag($att->filename).'</td>';
		print '<td class="opacitymedium small">'.dol_escape_htmltag($att->mimetype).'</td>';
		print '<td class="right">'.mmimailHumanSize((int) $att->filesize).'</td>';
		print '<td class="right">';
		if ($location !== null && $att->part_id !== '') {
			$dl = dol_buildpath('/mmimail/mmimail_attachment.php', 1).'?id='.$id.'&attid='.$att->rowid.'&token='.newToken();
			print '<a class="butAction small" href="'.$dl.'">'.$langs->trans("Download").'</a>';
		}
		print '</td></tr>';
	}
	print '</table>';
}

// --- Fil de discussion
if (!empty($message->thread_key)) {
	$sqlThread = "SELECT DISTINCT m.rowid, m.subject, m.date_msg, m.direction FROM ".MAIN_DB_PREFIX."mmimail_message m";
	// LEFT, pas INNER : un message repris de l'agenda n'a pas d'emplacement et
	// disparaissait du fil (RM3407) — alors que c'est justement dans un fil
	// qu'on veut voir l'envoi de l'ERP à côté de la réponse du client.
	$sqlThread .= " LEFT JOIN ".MAIN_DB_PREFIX."mmimail_location l ON l.fk_message = m.rowid";
	$sqlThread .= " WHERE m.thread_key = '".$db->escape($message->thread_key)."' AND m.rowid <> ".(int) $id;
	$sqlThread .= $acl->sqlFilter($user, 'l');
	$sqlThread .= " ORDER BY m.date_msg DESC".$db->plimit(20, 0);
	$resThread = $db->query($sqlThread);
	$thread = array();
	while ($resThread && ($row = $db->fetch_object($resThread))) {
		$thread[] = $row;
	}
	if (!empty($thread)) {
		print '<br>';
		print load_fiche_titre($langs->trans("MMIMailThread"), '', '');
		print '<table class="noborder centpercent">';
		foreach ($thread as $row) {
			print '<tr class="oddeven"><td class="nowraponall">'.dol_print_date($db->jdate($row->date_msg), 'dayhour').'</td>';
			print '<td class="center">'.mmimailDirectionBadge($row->direction).'</td>';
			print '<td><a href="?id='.$row->rowid.'">'.dol_escape_htmltag((string) $row->subject).'</a></td></tr>';
		}
		print '</table>';
	}
}

llxFooter();
$db->close();
