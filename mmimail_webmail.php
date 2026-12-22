<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/mmimail_webmail.php
 * \ingroup mmimail
 * \brief   Webmail intégré — lecture (RM3333).
 *
 * Trois zones sur une page : les dossiers, la liste du dossier courant, le
 * message ouvert. Pas de framework, pas d'appel asynchrone : chaque geste est
 * un lien, donc une URL partageable et un bouton « retour » qui fonctionne.
 * C'est ce qui manque le plus souvent aux webmails intégrés.
 *
 * Tout se lit dans l'INDEX. Le serveur IMAP n'est sollicité que pour deux
 * choses demandées explicitement : relire un original et télécharger une pièce
 * jointe. Une boîte injoignable n'empêche donc pas de consulter le courrier
 * déjà collecté.
 *
 * Les droits passent par `MmimailAcl` aux trois niveaux — dossiers, liste,
 * message — parce qu'un filtre posé sur la seule liste laisse deviner le reste
 * en jouant sur l'URL.
 */

// Fait vérifier le jeton par le cœur (main.inc.php) pour TOUTE requête portant
// un « action », même si MAIN_SECURITY_CSRF_WITH_TOKEN est désactivé sur
// l'instance. C'est le mécanisme de Dolibarr ; il n'y a pas de fonction à
// appeler soi-même, et la constante doit être définie AVANT le chargement.
define('CSRFCHECK_WITH_TOKEN', 1);

require_once dirname(__FILE__).'/main_load.inc.php';
dol_include_once('/mmimail/lib/mmimail_display.lib.php');
dol_include_once('/mmimail/class/mmimailacl.class.php');
dol_include_once('/mmimail/class/mmimailaccount.class.php');
dol_include_once('/mmimail/class/mmimailfolders.class.php');
dol_include_once('/mmimail/class/mmiexchanges.class.php');

global $conf, $db, $langs, $user;

$langs->loadLangs(array("mmimail@mmimail", "mails", "companies"));

if (empty($user->rights->mmimail->message->read) && empty($user->admin)) {
	accessforbidden();
}

/**
 * Taille du lot d'un rafraîchissement déclenché depuis le webmail.
 *
 * Volontairement petit : ce geste sert à voir le message qui vient d'arriver,
 * pas à rattraper un retard de collecte. Une page web qui lance une passe
 * illimitée finit par expirer en laissant le travail à moitié fait.
 */
define('MMIMAIL_WEBMAIL_REFRESH_LIMIT', 50);

$acl = new MmimailAcl($db);
$allowed = $acl->allowedAccounts($user);

$accountFilter = GETPOSTINT('fk_account');
$folder = GETPOST('folder', 'alphanohtml');
// Sous-dossiers inclus par défaut (RM4256) : le paramètre dit l'exception.
$onlyFolder = GETPOSTINT('onlyfolder') ? 1 : 0;
$search = GETPOST('search', 'alphanohtml');
$unread = GETPOSTINT('unread');
$openId = GETPOSTINT('id');
$action = GETPOST('action', 'aZ09');
$page = GETPOSTINT('page') > 0 ? GETPOSTINT('page') : 0;
$limit = GETPOSTINT('limit') > 0 ? GETPOSTINT('limit') : 40;

// Un compte demandé mais non autorisé est refusé, pas silencieusement ignoré :
// un filtre ignoré afficherait le courrier d'une autre boîte.
if ($accountFilter > 0 && !in_array($accountFilter, $allowed, true) && empty($user->admin)) {
	accessforbidden();
}

llxHeader('', $langs->trans("MMIMailWebmail"), '');

print load_fiche_titre($langs->trans("MMIMailWebmail"), '', 'email');

$selfUrl = $_SERVER["PHP_SELF"];

/**
 * URL d'un geste du webmail, en conservant le contexte courant.
 *
 * @param  array $override Paramètres à remplacer
 * @return string          URL
 */
function mmimailWebmailUrl($override = array())
{
	global $selfUrl, $accountFilter, $folder, $onlyFolder, $search, $unread, $openId, $page, $limit;

	$params = array('fk_account' => $accountFilter, 'folder' => $folder, 'onlyfolder' => $onlyFolder,
		'search' => $search, 'unread' => $unread, 'id' => $openId,
		'page' => $page, 'limit' => $limit);
	foreach ($override as $k => $v) {
		$params[$k] = $v;
	}
	$query = array();
	foreach ($params as $k => $v) {
		if ($v !== '' && $v !== null && $v !== 0 && $v !== '0') {
			$query[] = urlencode($k).'='.urlencode((string) $v);
		}
	}

	return $selfUrl.(empty($query) ? '' : '?'.implode('&', $query));
}

/**
 * Les paramètres courants sous forme de query string, pour print_barre_liste.
 *
 * La pagination de Dolibarr ajoute « &page=N » à ce qu'on lui donne : sans les
 * autres paramètres, changer de page perdrait le dossier et la recherche.
 *
 * @return string Query string sans le « ? » initial
 */
function mmimailWebmailQueryString()
{
	global $accountFilter, $folder, $onlyFolder, $search, $unread, $openId, $limit;

	$params = array('fk_account' => $accountFilter, 'folder' => $folder, 'onlyfolder' => $onlyFolder,
		'search' => $search, 'unread' => $unread, 'id' => $openId, 'limit' => $limit);
	$query = array();
	foreach ($params as $k => $v) {
		if ($v !== '' && $v !== null && $v !== 0 && $v !== '0') {
			$query[] = urlencode($k).'='.urlencode((string) $v);
		}
	}
	if (empty($query)) {
		return '';
	}

	// Le « & » initial est la CONVENTION de print_barre_liste : le cœur colle
	// ses propres paramètres derrière sans séparateur. Sans lui, l'URL de la
	// page suivante devenait « ?page=1limit=40 » — « page » valait
	// « 1limit=40 », et la pagination ne bougeait plus.
	return '&'.implode('&', $query);
}

// ─────────────── actions sur un message : drapeaux, déplacer ────────────────
//
// Elles écrivent dans la boîte de quelqu'un : jeton obligatoire, et le droit
// `webmail.use` en plus de la lecture — lire le courrier d'un collègue ne donne
// pas le droit de le classer. Le contrôle d'accès à l'emplacement est refait
// dans MmimailActions, parce qu'une vérification faite ici seulement se
// contourne en appelant l'URL autrement.
$actionMessage = '';
$actionErreur = false;
if (in_array($action, array('setflag', 'move', 'trash'), true)) {
	// Le jeton est déjà vérifié par le cœur (CSRFCHECK_WITH_TOKEN ci-dessus).
	if (empty($user->rights->mmimail->webmail->use) && empty($user->admin)) {
		accessforbidden();
	}
	dol_include_once('/mmimail/class/mmimailactions.class.php');
	$actions = new MmimailActions($db);
	$locId = GETPOSTINT('location');
	$res = -1;
	if ($action === 'setflag') {
		$res = $actions->setFlag($user, $locId, GETPOST('flag', 'aZ09'), GETPOSTINT('value') ? true : false);
	} elseif ($action === 'move') {
		$res = $actions->move($user, $locId, GETPOST('dest', 'alphanohtml'));
	} else {
		$res = $actions->trash($user, $locId);
	}
	if ($res > 0) {
		$actionMessage = $langs->trans('MMIMailActionDone');
	} else {
		$actionMessage = $actions->error;
		$actionErreur = true;
	}
}

// ──────────────── rafraîchir un dossier : une passe ciblée ──────────────────
//
// Un message arrivé depuis la dernière passe n'est pas dans l'index : sans ce
// geste, l'utilisateur ne peut que patienter jusqu'au prochain passage du cron.
// La passe est bornée au dossier affiché et à un petit lot — on rafraîchit une
// vue, on ne relance pas une collecte complète depuis une page web.
$refreshMessage = '';
if ($action === 'refreshfolder' && $folder !== '') {
	// Jeton vérifié par le cœur (CSRFCHECK_WITH_TOKEN).
	$cible = $accountFilter > 0 ? $accountFilter : (count($allowed) === 1 ? (int) $allowed[0] : 0);
	if ($cible <= 0) {
		$refreshMessage = $langs->trans("MMIMailRefreshPickAccount");
	} elseif (!in_array($cible, $allowed, true) && empty($user->admin)) {
		accessforbidden();
	} else {
		dol_include_once('/mmimail/class/mmimailsync.class.php');
		$compte = new MmimailAccount($db);
		if ($compte->fetch($cible) > 0) {
			$sync = new MmimailSync($db);
			$protocol = $sync->openProtocol($compte);
			if ($protocol === null) {
				$refreshMessage = $langs->trans("MMIMailRefreshFailed", dol_escape_htmltag($sync->error));
			} else {
				$avant = (int) $sync->stats['stored'];
				$sync->syncFolder($protocol, $compte, $folder, MMIMAIL_WEBMAIL_REFRESH_LIMIT);
				$nouveaux = max(0, (int) $sync->stats['stored'] - $avant);
				$refreshMessage = $langs->trans("MMIMailRefreshDone", $nouveaux);
			}
		}
	}
}

// ─────────────────────────── zone 1 : les dossiers ──────────────────────────

$foldersTool = new MmimailFolders($db);
$tree = $foldersTool->tree($user, $accountFilter);

print '<div class="fichecenter"><div class="fichehalfleft" style="width:22%;min-width:200px">';
print '<div class="div-table-responsive-no-min"><table class="noborder centpercent">';
print '<tr class="liste_titre"><td>'.$langs->trans("MMIMailFolders").'</td></tr>';

if (empty($tree)) {
	print '<tr class="oddeven"><td class="opacitymedium">'.$langs->trans("MMIMailNoFolder").'</td></tr>';
}
foreach ($tree as $node) {
	$actif = ($node['path'] === $folder);
	print '<tr class="oddeven"><td class="nowraponall"'.($actif ? ' style="font-weight:bold"' : '').'>';
	print str_repeat('&nbsp;&nbsp;&nbsp;', (int) $node['depth']);
	// Tout dossier s'ouvre, même une simple branche (RM4256) : avec ses
	// sous-dossiers, `Sent` montre ce que son compteur additionne déjà.
	print '<a href="'.mmimailWebmailUrl(array('folder' => $node['path'], 'page' => 0, 'id' => 0)).'"'.(empty($node['own']) ? ' class="opacitymedium"' : '').'>';
	print dol_escape_htmltag($node['name']).'</a>';
	if (!empty($node['unread_tree'])) {
		print ' <span class="badge badge-status1 badge-status">'.(int) $node['unread_tree'].'</span>';
	}
	print ' <span class="opacitymedium small">'.(int) $node['total_tree'].'</span>';
	print '</td></tr>';
}
print '</table></div>';

// Les boîtes, quand l'utilisateur en lit plusieurs.
$accounts = (new MmimailAccount($db))->fetchAll();
$lisibles = array();
foreach ((array) $accounts as $one) {
	if (in_array((int) $one->id, $allowed, true)) {
		$lisibles[] = $one;
	}
}
if (count($lisibles) > 1) {
	print '<br><div class="div-table-responsive-no-min"><table class="noborder centpercent">';
	print '<tr class="liste_titre"><td>'.$langs->trans("MMIMailAccounts").'</td></tr>';
	print '<tr class="oddeven"><td><a href="'.mmimailWebmailUrl(array('fk_account' => 0, 'folder' => '', 'id' => 0, 'page' => 0)).'">';
	print $langs->trans("MMIMailAllAccounts").'</a></td></tr>';
	foreach ($lisibles as $one) {
		print '<tr class="oddeven"><td'.($accountFilter == $one->id ? ' style="font-weight:bold"' : '').'>';
		print '<a href="'.mmimailWebmailUrl(array('fk_account' => $one->id, 'folder' => '', 'id' => 0, 'page' => 0)).'">';
		print dol_escape_htmltag($one->label).'</a></td></tr>';
	}
	print '</table></div>';
}
print '</div>';

// ──────────────────── zone 2 : la liste du dossier courant ──────────────────

print '<div class="fichehalfright" style="width:77%">';
// La liste et le message ouvert occupent la MÊME place (RM4257) : un message
// ouvert masque la liste, « Retour à la liste » fait l'inverse sans recharger —
// même dossier, même page, mêmes filtres, la liste étant déjà là.
print '<div id="mmimail-list"'.($openId > 0 ? ' style="display:none"' : '').'>';

print '<form method="GET" action="'.$selfUrl.'">';
print '<input type="hidden" name="fk_account" value="'.(int) $accountFilter.'">';
print '<input type="hidden" name="folder" value="'.dol_escape_htmltag($folder).'">';
if ($onlyFolder) {
	print '<input type="hidden" name="onlyfolder" value="1">';
}
print '<input type="text" class="minwidth300" name="search" value="'.dol_escape_htmltag($search).'" placeholder="'.$langs->trans("MMIMailSearchPlaceholder").'"> ';
print '<input type="submit" class="button small" value="'.$langs->trans("Search").'">';
if ($search !== '') {
	print ' <a class="button button-cancel small" href="'.mmimailWebmailUrl(array('search' => '', 'page' => 0)).'">'.$langs->trans("Reset").'</a>';
}
print ' <a class="button small'.($unread ? ' button-cancel' : '').'" href="'.mmimailWebmailUrl(array('unread' => $unread ? 0 : 1, 'page' => 0)).'">';
print $langs->trans($unread ? "MMIMailAllMessages" : "MMIMailUnreadOnly").'</a>';
if ($folder !== '') {
	// La case navigue d'elle-même : décochée, l'URL porte onlyfolder=1.
	$avec = mmimailWebmailUrl(array('onlyfolder' => 0, 'page' => 0, 'id' => 0));
	$sans = mmimailWebmailUrl(array('onlyfolder' => 1, 'page' => 0, 'id' => 0));
	print ' <label class="nowraponall"><input type="checkbox" id="mmimail_subfolders"'.($onlyFolder ? '' : ' checked')
		.' onchange="window.location.href = this.checked ? '.dol_escape_htmltag(json_encode($avec)).' : '.dol_escape_htmltag(json_encode($sans)).';"> '
		.$langs->trans("MMIMailIncludeSubfolders").'</label>';
	print ' <a class="button small" href="'.mmimailWebmailUrl(array('action' => 'refreshfolder', 'token' => newToken())).'">';
	print $langs->trans("MMIMailRefreshFolder").'</a>';
}
print '</form>';

if ($refreshMessage !== '') {
	print '<div class="info">'.$refreshMessage.'</div>';
}
// Le résultat d'une action est montré avec l'email ouvert quand il y en a un :
// la liste est alors masquée, et le message y passerait inaperçu (RM4257).
if ($actionMessage !== '' && $openId <= 0) {
	print '<div class="'.($actionErreur ? 'error' : 'info').'">'
		.dol_escape_htmltag($actionMessage).'</div>';
}

$filters = array('fk_account' => $accountFilter, 'folder' => $folder,
	'subfolders' => ($onlyFolder ? array() : $foldersTool->separators($accountFilter)),
	'search' => $search, 'unread' => $unread);
$fromWhere = mmimailListSql($db, $user, $filters);

$resCount = $db->query("SELECT COUNT(*) n".$fromWhere);
$nbtotal = ($resCount && ($o = $db->fetch_object($resCount))) ? (int) $o->n : 0;

// Le sélecteur « nombre par page » soumet le formulaire qui l'entoure (RM4267) :
// il lui en faut un, qui porte le dossier, la recherche et les options en cours.
print '<form method="GET" action="'.$selfUrl.'">';
foreach (array('fk_account' => $accountFilter, 'folder' => $folder, 'onlyfolder' => $onlyFolder,
	'search' => $search, 'unread' => $unread) as $k => $v) {
	if ($v !== '' && $v !== null && $v !== 0 && $v !== '0') {
		print '<input type="hidden" name="'.$k.'" value="'.dol_escape_htmltag((string) $v).'">';
	}
}
print_barre_liste(
	($folder !== '' ? dol_escape_htmltag(MmimailFolders::displayName($folder)) : $langs->trans("MMIMailAllFolders")),
	$page, $selfUrl, mmimailWebmailQueryString(), '', '', '', $nbtotal, $nbtotal, 'email', 0, '', '', $limit
);
print '</form>';

$sql = "SELECT m.rowid, m.subject, m.date_msg, m.direction, m.has_attachments, m.size_bytes,";
$sql .= " m.fk_sender_address, a.email as sender_email, a.display_name_last as sender_name";
$sql .= $fromWhere;
$sql .= " ORDER BY m.date_msg DESC";
$sql .= $db->plimit($limit, $page * $limit);
$resql = $db->query($sql);

dol_include_once('/mmimail/class/mmimailcalendar.class.php');
$calendrier = new MmimailCalendar($db);
$lignesPage = array();
while ($resql && ($obj = $db->fetch_object($resql))) {
	$lignesPage[] = $obj;
}
// Les messages de la page qui ont déjà un rendez-vous : une requête, pas une par ligne (RM4259).
$avecEvenement = $calendrier->countEventsFor(array_map(function ($o) {
	return (int) $o->rowid;
}, $lignesPage));

// Rattachements de la page préchargés (RM4274).
mmimailPreloadLinks($db, array_map(function ($o) {
	return (int) $o->rowid;
}, $lignesPage));
// État lu / suivi de la page, d'après la base (RM4307) : la collecte le tient à
// jour depuis l'IMAP. L'étoile n'agit que sur une boîte en écriture.
$drapeaux = mmimailFlagsOf($db, $user, array_map(function ($o) {
	return (int) $o->rowid;
}, $lignesPage), $filters);
$peutAgirListe = (!empty($user->rights->mmimail->webmail->use) || !empty($user->admin));
$rows = array();
foreach ($lignesPage as $obj) {
	$etat = isset($drapeaux[(int) $obj->rowid]) ? $drapeaux[(int) $obj->rowid] : array('seen' => true, 'flagged' => false, 'location' => 0);
	$urlEtoile = ($peutAgirListe && $etat['location'] > 0)
		? mmimailWebmailUrl(array('action' => 'setflag', 'location' => $etat['location'], 'flag' => 'flagged',
			'value' => $etat['flagged'] ? 0 : 1, 'token' => newToken()))
		: '';
	$sides = mmimailSidesOf($db, (int) $obj->rowid, $obj->direction);
	$peerAddr = $sides['peer'];
	$rows[] = array(
		'date'      => $db->jdate($obj->date_msg),
		'channel'   => 'email',
		'direction' => $obj->direction,
		'peer'      => $peerAddr
			? mmimailPeerLink($db, (int) $peerAddr['id'],
				(string) ($peerAddr['name'] !== '' ? $peerAddr['name'] : $peerAddr['email']))
			: mmimailPeerLink($db, (int) $obj->fk_sender_address,
				(string) ($obj->sender_name ?: $obj->sender_email)),
		'staff'     => mmimailStaffLink($db, $sides['staff']),
		'subject'   => dol_escape_htmltag((string) $obj->subject),
		'excerpt'   => '',
		// L'ancre amène la page sur le message ouvert, affiché sous la liste (RM4257).
		'url'       => mmimailWebmailUrl(array('id' => (int) $obj->rowid)),
		'badges'    => (!empty($obj->has_attachments) ? '<span title="'.$langs->trans("MMIMailHasAttachment").'">📎</span>' : '')
			.(!empty($avecEvenement[(int) $obj->rowid]) ? ' <span title="'.dol_escape_htmltag($langs->trans("MMIMailHasEvent")).'">📅</span>' : ''),
		'links'     => mmimailLinksToHtml($db, (int) $obj->rowid, 3),
		'location'  => '',
		'size'      => mmimailHumanSize((int) $obj->size_bytes),
		'unread'    => !$etat['seen'],
		'flag'      => mmimailFlagStar($etat['flagged'], $urlEtoile),
	);
}

print MmiExchanges::render($rows, array(
	'columns' => array('flag', 'date', 'way', 'peer', 'staff', 'subject', 'links', 'size'),
	'empty'   => $langs->trans("MMIMailNoMessage"),
));
print '</div>'; // #mmimail-list

// ─────────────────────── zone 3 : le message ouvert ─────────────────────────

if ($openId > 0) {
	// Le même contrôle que la page de consultation : sans lui, l'URL suffirait
	// à lire un message d'une boîte non autorisée (RM3470).
	if (!$acl->canReadMessage($user, $openId)) {
		accessforbidden();
	}
	$sqlOne = "SELECT m.rowid, m.subject, m.date_msg, m.direction, m.size_bytes, m.fk_actioncomm,";
	$sqlOne .= " b.body_text, b.is_truncated, a.email as sender_email, a.display_name_last as sender_name";
	$sqlOne .= " FROM ".MAIN_DB_PREFIX."mmimail_message m";
	$sqlOne .= " LEFT JOIN ".MAIN_DB_PREFIX."mmimail_body b ON b.fk_message = m.rowid";
	$sqlOne .= " LEFT JOIN ".MAIN_DB_PREFIX."mmimail_address a ON a.rowid = m.fk_sender_address";
	$sqlOne .= " WHERE m.rowid = ".(int) $openId;
	$resOne = $db->query($sqlOne);
	$message = ($resOne ? $db->fetch_object($resOne) : null);

	if (!$message) {
		// Message disparu entre-temps : on rend la liste plutôt qu'une page vide.
		print '<div class="warning">'.$langs->trans("MMIMailMessageNotFound").'</div>';
		print '<script>document.getElementById("mmimail-list").style.display = "";</script>';
	}
	if ($message) {
		if ($actionMessage !== '') {
			print '<div class="'.($actionErreur ? 'error' : 'info').'">'
				.dol_escape_htmltag($actionMessage).'</div>';
		}
		print '<div class="tabBar" id="mmimail-open">';
		// Sans recharger : masquer le message, rendre la liste, et remettre l'URL de
		// la liste (le bouton Précédent du navigateur reste cohérent). Sans script,
		// le lien recharge la liste : même résultat.
		$urlListe = mmimailWebmailUrl(array('id' => 0));
		print '<a class="button small" id="mmimail-back" href="'.$urlListe.'" onclick="'
			.dol_escape_htmltag('document.getElementById("mmimail-open").style.display = "none";'
			.' document.getElementById("mmimail-list").style.display = "";'
			.' if (window.history && history.replaceState) { history.replaceState(null, "", '.json_encode($urlListe).'); }'
			.' window.scrollTo(0, 0); return false;').'">'
			.'&larr; '.$langs->trans("MMIMailBackToList").'</a> ';
		print '<div class="titre inline-block">';
		print dol_escape_htmltag((string) ($message->subject !== '' ? $message->subject : $langs->trans("MMIMailNoSubject")));
		print '</div>';
		print ' <a class="button small" href="'.dol_buildpath('/mmimail/mmimail_view.php', 1).'?id='.(int) $openId.'">';
		print $langs->trans("MMIMailOpenFullView").'</a>';

		// Les actions, sur l'EMPLACEMENT lisible par cet utilisateur — pas sur
		// le message : le même courrier peut être dans deux boîtes, et agir sur
		// « le message » ne voudrait rien dire.
		$loc = $acl->readableLocation($user, (int) $openId);
		$peutAgir = (!empty($user->rights->mmimail->webmail->use) || !empty($user->admin));
		$compteLu = null;
		if ($loc !== null) {
			$compteLu = new MmimailAccount($db);
			if ($compteLu->fetch((int) (is_object($loc) ? $loc->fk_account : $loc['fk_account'])) <= 0) {
				$compteLu = null;
			}
		}
		if ($loc !== null && $peutAgir && $compteLu !== null && !$compteLu->allowsWrite()) {
			// Lecture seule (réglage par défaut) : le serveur refuserait toute action.
			// On le dit d'emblée, boutons grisés, plutôt que de laisser cliquer pour
			// rien (RM4257).
			$pourquoi = dol_escape_htmltag($langs->trans('MMIMailReadOnlyBoxHint'));
			$estLuRo = (int) (is_object($loc) ? $loc->flag_seen : $loc['flag_seen']);
			foreach (array($estLuRo ? 'MMIMailMarkUnread' : 'MMIMailMarkRead', 'MMIMailFlag', 'MMIMailMove', 'MMIMailTrash') as $libelle) {
				print ' <span class="button small mmimail-readonly" style="opacity:0.45;cursor:not-allowed" title="'.$pourquoi.'">'
					.$langs->trans($libelle).'</span>';
			}
			print ' <span class="opacitymedium small">🔒 '.$langs->trans('MMIMailReadOnlyBox').'</span>';
		} elseif ($loc !== null && $peutAgir) {
			$locId = (int) (is_object($loc) ? $loc->rowid : $loc['rowid']);
			$estLu = (int) (is_object($loc) ? $loc->flag_seen : $loc['flag_seen']);
			$estSuivi = (int) (is_object($loc) ? $loc->flag_flagged : $loc['flag_flagged']);

			print ' <a class="button small" href="'.mmimailWebmailUrl(array('action' => 'setflag',
				'location' => $locId, 'flag' => 'seen', 'value' => $estLu ? 0 : 1,
				'token' => newToken())).'">';
			print $langs->trans($estLu ? 'MMIMailMarkUnread' : 'MMIMailMarkRead').'</a>';

			print ' <a class="button small" href="'.mmimailWebmailUrl(array('action' => 'setflag',
				'location' => $locId, 'flag' => 'flagged', 'value' => $estSuivi ? 0 : 1,
				'token' => newToken())).'">';
			print $langs->trans($estSuivi ? 'MMIMailUnflag' : 'MMIMailFlag').'</a>';

			// Déplacer : la liste des dossiers de CETTE boîte, pas de toutes.
			$compteDuMessage = (int) (is_object($loc) ? $loc->fk_account : $loc['fk_account']);
			$dossiers = $foldersTool->tree($user, $compteDuMessage);
			if (!empty($dossiers)) {
				print '<form method="POST" action="'.$selfUrl.'" style="display:inline">';
				print '<input type="hidden" name="token" value="'.newToken().'">';
				print '<input type="hidden" name="action" value="move">';
				print '<input type="hidden" name="location" value="'.$locId.'">';
				print '<input type="hidden" name="id" value="'.(int) $openId.'">';
				print '<input type="hidden" name="fk_account" value="'.(int) $accountFilter.'">';
				print '<input type="hidden" name="folder" value="'.dol_escape_htmltag($folder).'">';
				print ' <select name="dest" class="minwidth150">';
				print '<option value="">'.$langs->trans('MMIMailMoveTo').'</option>';
				foreach ($dossiers as $d) {
					if (empty($d['own'])) {
						continue;
					}
					// La valeur reste le chemin BRUT (c'est elle qu'IMAP attend),
					// seul le libellé est décodé.
					print '<option value="'.dol_escape_htmltag($d['path']).'">'
						.dol_escape_htmltag(MmimailFolders::displayName($d['path'])).'</option>';
				}
				print '</select> <input type="submit" class="button small" value="'
					.$langs->trans('MMIMailMove').'">';
				print '</form>';
			}

			print ' <a class="button button-cancel small" href="'.mmimailWebmailUrl(array('action' => 'trash',
				'location' => $locId, 'token' => newToken())).'"';
			print ' title="'.dol_escape_htmltag($langs->trans('MMIMailTrashHint')).'">';
			print $langs->trans('MMIMailTrash').'</a>';
		} elseif ($loc === null) {
			print ' <span class="opacitymedium small">'.$langs->trans('MMIMailNoActionNoLocation').'</span>';
		}

		$sides = mmimailSidesOf($db, (int) $openId, $message->direction);
		print '<div class="underbanner clearboth"></div>';
		print '<table class="border centpercent"><tbody>';
		print '<tr><td class="titlefield">'.$langs->trans("Date").'</td><td>'.dol_print_date($db->jdate($message->date_msg), 'dayhour').'</td></tr>';
		print '<tr><td>'.$langs->trans("MMIExchangeWay").'</td><td>'.MmiExchanges::cell('way', array('direction' => $message->direction)).'</td></tr>';
		print '<tr><td>'.$langs->trans("MMIExchangePeer").'</td><td>';
		print $sides['peer'] ? mmimailPeerLink($db, (int) $sides['peer']['id'],
			(string) ($sides['peer']['name'] !== '' ? $sides['peer']['name'] : $sides['peer']['email'])) : '';
		print '</td></tr>';
		print '<tr><td>'.$langs->trans("MMIExchangeStaff").'</td><td>'.mmimailStaffLink($db, $sides['staff']).'</td></tr>';
		$destinataires = mmimailRecipientsOf($db, (int) $openId);
		foreach (array('to' => 'MMIMailTo', 'cc' => 'MMIMailCc', 'bcc' => 'MMIMailBcc') as $kind => $libelle) {
			if (!empty($destinataires[$kind])) {
				print '<tr><td>'.$langs->trans($libelle).'</td><td>';
				print dol_escape_htmltag(implode(', ', $destinataires[$kind])).'</td></tr>';
			}
		}
		// Le correspondant, avec son contact et son tiers (RM4271).
		$correspondants = mmimailCorrespondents($db, (int) $openId);
		if (!empty($correspondants)) {
			print '<tr><td>'.$langs->trans(count($correspondants) > 1 ? 'MMIMailCorrespondents' : 'MMIMailCorrespondent').'</td><td>'
				.implode('<br>', array_map(function ($c) use ($db) {
					return mmimailCorrespondentHtml($db, $c);
				}, $correspondants)).'</td></tr>';
		}
		print '<tr><td>'.$langs->trans("MMIMailLinkedTo").'</td><td>'.mmimailLinksToHtml($db, (int) $openId, 10).'</td></tr>';
		// Rendez-vous déjà créés depuis ce message (RM4259).
		$evenements = $calendrier->eventsOf((int) $openId);
		if (!empty($evenements)) {
			print '<tr><td>'.$langs->trans("MMIMailEventsFromMessage").'</td><td>'.mmimailEventsHtml($db, $evenements).'</td></tr>';
		}

		$location = $acl->readableLocation($user, (int) $openId);
		$attachments = mmimailAttachmentsHtml($db, (int) $openId, $location !== null);
		if ($attachments !== '') {
			print '<tr><td>'.$langs->trans("MMIMailAttachments").'</td><td>'.$attachments.'</td></tr>';
		}
		print '</tbody></table>';

		if ($location === null) {
			print '<div class="info">'.$langs->trans("MMIMailNoLocationNotice").'</div>';
		}
		print '<div class="div-table-responsive-no-min" style="margin-top:8px">';
		// Normalisé à l'affichage (RM4285), comme la vue complète.
		dol_include_once('/mmimail/class/mmimailparser.class.php');
		$corps = MmimailParser::normalizeText((string) $message->body_text);
		print '<pre style="white-space:pre-wrap;word-break:break-word">'.mmimailLinkify(dol_escape_htmltag($corps, 0, 1)).'</pre>';
		if (!empty($message->is_truncated)) {
			print '<div class="opacitymedium small">'.$langs->trans("MMIMailBodyTruncated").'</div>';
		}
		print '</div>';
		print '</div>';
	}
}

print '</div></div>';

llxFooter();
$db->close();
