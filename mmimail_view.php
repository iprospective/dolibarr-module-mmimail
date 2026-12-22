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

// Créer un contact ou un événement depuis cette page écrit dans Dolibarr :
// le jeton est donc exigé pour toute requête portant un « action ».
define('CSRFCHECK_WITH_TOKEN', 1);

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
// Source du corps (RM4101) : l'option, sauf choix explicite pour ce message.
$source = mmimailViewSource(getDolGlobalString('MMIMAIL_VIEW_SOURCE', 'imap'),
	GETPOSTISSET('original') ? GETPOST('original', 'aZ09') : null);
$showOriginal = ($source === 'imap');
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

// ───────── Carnet et agenda depuis le message (RM3336) ──────────────────────
$rm3336Message = '';
$rm3336Erreur = false;
$rm3336Action = GETPOST('action', 'aZ09');
if (in_array($rm3336Action, array('createcontact', 'createevent'), true) && $id > 0) {
	// Le jeton est vérifié par le cœur, via CSRFCHECK_WITH_TOKEN défini en tête
	// de page : il n'y a pas de fonction à appeler soi-même. J'ai inventé
	// « verifCsrfTokenSafe() » ici, comme « verifCsrfToken() » en RM4056 — deux
	// fois le même réflexe pour un mécanisme qui est déclaratif.
	if ($rm3336Action === 'createcontact') {
		dol_include_once('/mmimail/class/mmimaildirectory.class.php');
		$carnet = new MmimailDirectory($db);
		$res = $carnet->createContact($user, GETPOST('email', 'alphanohtml'),
			GETPOST('libelle', 'alphanohtml'), GETPOSTINT('fk_soc'));
		if ($res > 0) {
			$rm3336Message = $langs->trans('MMIMailContactCreated', $res);
		} else {
			$rm3336Message = $carnet->error;
			$rm3336Erreur = true;
		}
	} else {
		dol_include_once('/mmimail/class/mmimailcalendar.class.php');
		$cal = new MmimailCalendar($db);
		$quand = dol_mktime(GETPOSTINT('hour'), GETPOSTINT('min'), 0,
			GETPOSTINT('month'), GETPOSTINT('day'), GETPOSTINT('year'));
		$res = $cal->createEvent($user, $id, $quand ?: 0, GETPOSTINT('duree') ?: 60);
		if ($res > 0) {
			$rm3336Message = $langs->trans('MMIMailEventCreated', $res);
		} else {
			$rm3336Message = $cal->error;
			$rm3336Erreur = true;
		}
	}
}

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
// ───────── Carnet et agenda depuis ce message (RM3336) ──────────────────────
if ($rm3336Message !== '') {
	print '<tr><td colspan="2"><div class="'.($rm3336Erreur ? 'error' : 'info').'">'
		.dol_escape_htmltag($rm3336Message).'</div></td></tr>';
}

dol_include_once('/mmimail/class/mmimailcalendar.class.php');
dol_include_once('/mmimail/class/mmimaildirectory.class.php');
$rm3336Form = new Form($db);
$rm3336Cal = new MmimailCalendar($db);
$rm3336Parties = $rm3336Cal->partiesOf((int) $id);
$rm3336Sender = isset($message->sender_email) ? (string) $message->sender_email : '';

// Les événements déjà créés depuis ce message, AVANT le formulaire : savoir
// qu'un rendez-vous existe évite d'en créer un second (RM4259).
$rm4259Events = $rm3336Cal->eventsOf((int) $id);
if (!empty($rm4259Events)) {
	print '<tr><td class="titlefield">'.$langs->trans('MMIMailEventsFromMessage').'</td><td>'.mmimailEventsHtml($db, $rm4259Events).'</td></tr>';
}

print '<tr><td class="titlefield">'.$langs->trans('MMIMailAgendaActions').'</td><td>';

// Créer un événement : seule la date se choisit, le reste est déduit du
// message — c'est l'intérêt de partir de l'email plutôt que de l'agenda.
print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="createevent">';
print '<input type="hidden" name="id" value="'.((int) $id).'">';
print $rm3336Form->selectDate('', '', 1, 1, 0, '', 1, 0);
print ' <input type="text" name="duree" size="3" value="60"> '.$langs->trans('MMIMailMinutes');
print ' <input type="submit" class="button small" value="'.$langs->trans('MMIMailCreateEvent').'">';
print '</form>';

print '</td></tr>';

// Les correspondants, avec leur contact et leur tiers (RM4271). Le correspondant
// est l'expéditeur d'un email reçu, les destinataires d'un envoi — jamais nous :
// l'ancien bouton proposait de créer l'EXPÉDITEUR, donc notre propre adresse sur
// chaque envoi. « Créer un contact » n'est offert qu'à un correspondant qui n'est
// le contact de personne, avec son tiers prérempli quand on le connaît.
$rm4271Corr = mmimailCorrespondents($db, (int) $id);
if (!empty($rm4271Corr)) {
	print '<tr><td class="titlefield">'.$langs->trans(count($rm4271Corr) > 1 ? 'MMIMailCorrespondents' : 'MMIMailCorrespondent').'</td><td>';
	foreach ($rm4271Corr as $i => $c) {
		print ($i > 0 ? '<br>' : '').mmimailCorrespondentHtml($db, $c);
		if (empty($c['contacts'])) {
			print ' <form method="POST" action="'.$_SERVER['PHP_SELF'].'" style="display:inline">';
			print '<input type="hidden" name="token" value="'.newToken().'">';
			print '<input type="hidden" name="action" value="createcontact">';
			print '<input type="hidden" name="id" value="'.((int) $id).'">';
			print '<input type="hidden" name="email" value="'.dol_escape_htmltag($c['email']).'">';
			print '<input type="hidden" name="libelle" value="'.dol_escape_htmltag($c['name']).'">';
			if (count($c['societes']) === 1) {
				print '<input type="hidden" name="fk_soc" value="'.((int) $c['societes'][0]).'">';
			} else {
				print $rm3336Form->select_company('', 'fk_soc', '', '1', 0, 0, array(), 0, 'minwidth150');
				print ' ';
			}
			print '<input type="submit" class="button small" value="'.$langs->trans('MMIMailCreateContact').'">';
			print '</form>';
		}
	}
	print '</td></tr>';
}

// Les prochains rendez-vous du client, à côté de ce qu'il écrit.
if (!empty($rm3336Parties['fk_soc'])) {
	$rm3336Rdv = $rm3336Cal->upcoming((int) $rm3336Parties['fk_soc'], 5);
	if (!empty($rm3336Rdv)) {
		print '<tr><td>'.$langs->trans('MMIMailUpcomingTitle').'</td><td>';
		foreach ($rm3336Rdv as $rdv) {
			print dol_print_date($db->jdate($rdv->datep), 'dayhour').' — ';
			print '<a href="'.dol_buildpath('/comm/action/card.php', 1).'?id='.((int) $rdv->id).'">';
			print dol_escape_htmltag((string) $rdv->label).'</a><br>';
		}
		print '</td></tr>';
	}
}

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
	print '<a class="butAction" href="?id='.$id.'&original='.($showOriginal ? '1' : '0').'&headers='.($showHeaders ? '0' : '1').'">';
	print $langs->trans($showHeaders ? "MMIMailHideHeaders" : "MMIMailShowHeaders").'</a>';
}
// Bascule pour CE message : le choix est explicite dans l'URL (original=1 ou 0),
// sinon l'option de la configuration reprendrait la main (RM4101).
if (!$showOriginal && $location !== null) {
	print '<a class="butAction" href="?id='.$id.'&original=1">'.$langs->trans("MMIMailViewOriginal").'</a>';
} elseif ($showOriginal) {
	print '<a class="butAction" href="?id='.$id.'&original=0">'.$langs->trans("MMIMailBodyStored").'</a>';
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
	// Ses liens s'ouvrent à côté, sans référent (RM4332).
	print '<div class="mmimail-body">'.mmimailLinksNewTab($html).'</div>';
} else {
	$text = ($original !== null && $original['text'] !== '') ? $original['text'] : (string) $message->body_text;
	print '<div class="mmimail-body"><pre style="white-space:pre-wrap;font-family:inherit;margin:0">';
	// Troisième paramètre à 1 : sans lui, l'échappement de Dolibarr remplace
	// les retours à la ligne par des « \n » littéraux et le message devient
	// illisible.
	// Normalisé à l'affichage (RM4285) : les emails repris de l'agenda avant la
	// correction ont des fins de ligne mélangées et des sauts en cascade.
	dol_include_once('/mmimail/class/mmimailparser.class.php');
	// Adresses web et email cliquables, APRÈS l'échappement (RM4332).
	print mmimailLinkify(dol_escape_htmltag(MmimailParser::normalizeText($text), 0, 1));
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
			// Type sûr : bouton « Afficher » en plus du téléchargement (RM4258).
			if (MmimailAttachmentView::canonicalType((string) $att->mimetype, (string) $att->filename) !== '') {
				// La modale (RM4263) : le bouton porte les attributs, la classe d'affichage s'y ajoute.
				$canonVue = MmimailAttachmentView::canonicalType((string) $att->mimetype, (string) $att->filename);
				print '<a href="'.$dl.'&inline=1" target="_blank" rel="noopener"'
					.str_replace('class="mmimail-att-view"', 'class="butAction small mmimail-att-view"',
						mmimailAttachmentViewAttrs($dl, (string) $att->filename, $canonVue, (int) $id))
					.'>'.$langs->trans("MMIMailAttachmentShowShort").'</a>';
			}
			print '<a class="butAction small" href="'.$dl.'">'.$langs->trans("Download").'</a>';
		}
		print '</td></tr>';
	}
	print '</table>';
	print mmimailAttachmentModal();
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
