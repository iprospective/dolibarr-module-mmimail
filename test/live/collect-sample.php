<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/test/live/collect-sample.php
 * \ingroup mmimail
 * \brief   Vérification sur un VRAI serveur : collecte d'un échantillon et
 *          contrôle qu'aucun message n'a été modifié (RM3326).
 *
 * Ce script ne fait pas partie de la campagne automatique : il demande un compte
 * réel. Le mot de passe se passe par l'environnement, jamais en argument (il
 * resterait dans l'historique du shell et dans la liste des processus).
 *
 * Usage :
 *   MMIMAIL_IMAP_PASSWORD=… php8.3 test/live/collect-sample.php \
 *       --host=mail.example.com --login=user@example.com --email=user@example.com \
 *       --folder="INBOX/2023" [--limit=10] [--keep]
 */

require_once dirname(dirname(__FILE__)).'/bootstrap.inc.php';

global $db, $user;

$root = dirname(dirname(dirname(__FILE__)));
require_once $root.'/class/mmimailsync.class.php';
require_once $root.'/class/mmimailconnector.class.php';

$opts = getopt('', array('host:', 'login:', 'email:', 'folder:', 'limit::', 'port::', 'keep'));
foreach (array('host', 'login', 'folder') as $required) {
	if (empty($opts[$required])) {
		die("Option --$required obligatoire.\n");
	}
}
$password = getenv('MMIMAIL_IMAP_PASSWORD');
if ($password === false || $password === '') {
	die("Renseigne MMIMAIL_IMAP_PASSWORD dans l'environnement.\n");
}

$limit = (int) (isset($opts['limit']) ? $opts['limit'] : 10);
$folder = $opts['folder'];

$account = new MmimailAccount($db);
$account->label = 'LIVE-'.dol_print_date(dol_now(), '%Y%m%d%H%M%S');
$account->email = isset($opts['email']) ? $opts['email'] : $opts['login'];
$account->imap_host = $opts['host'];
$account->imap_port = (int) (isset($opts['port']) ? $opts['port'] : 993);
$account->imap_login = $opts['login'];
$account->imap_password = $password;
$account->sync_state = MmimailAccount::STATE_ACTIVE;
$accountId = $account->create($user);
if ($accountId <= 0) {
	die("Création du compte impossible : ".$account->error."\n");
}
echo "compte de test #$accountId créé\n";

$sync = new MmimailSync($db);
$protocol = $sync->openProtocol($account);
if ($protocol === null) {
	die("connexion impossible : ".$sync->error."\n");
}

/**
 * Relève les drapeaux des N premiers messages d'un dossier.
 *
 * @param  MmimailProtocol $protocol Connexion
 * @param  string          $folder   Dossier
 * @param  int             $limit    Nombre de messages
 * @return array                     uid => liste de drapeaux
 */
function mmimailReadFlags($protocol, $folder, $limit)
{
	$protocol->examineFolder($folder);
	$res = $protocol->fetchItems(array("UID", "FLAGS"), $protocol->search(array("UID 1:*"), true), null, true);
	$flags = array();
	if (is_array($res)) {
		ksort($res, SORT_NUMERIC);
		foreach ($res as $uid => $fields) {
			$flags[(int) $uid] = (array) MmimailSync::fieldValue($fields, array('FLAGS'));
			if (count($flags) >= $limit) {
				break;
			}
		}
	}

	return $flags;
}

$before = mmimailReadFlags($protocol, $folder, $limit);
echo "drapeaux relevés avant collecte : ".count($before)." message(s)\n";

$start = microtime(true);
$stored = $sync->syncFolder($protocol, $account, $folder, $limit);
$duration = microtime(true) - $start;
echo "collecte : $stored message(s) enregistré(s) en ".round($duration, 1)." s";
echo " (".($stored > 0 ? round($duration / $stored, 2) : 0)." s/message)\n";
echo "compteurs : ".json_encode($sync->stats)."\n";

$after = mmimailReadFlags($protocol, $folder, $limit);
$changed = array();
foreach ($before as $uid => $flags) {
	$now = isset($after[$uid]) ? $after[$uid] : array();
	sort($flags);
	sort($now);
	if ($flags !== $now) {
		$changed[$uid] = array('avant' => $flags, 'après' => $now);
	}
}
echo (empty($changed) ? "OK : aucun drapeau modifié sur le serveur\n"
	: "ANOMALIE : drapeaux modifiés ".json_encode($changed)."\n");

// Seconde passe. Avec une limite, elle poursuit le dossier (c'est le
// comportement attendu) : ce qui doit être vrai, c'est qu'elle ne retraite
// AUCUN des messages déjà vus. Sans limite, le dossier est épuisé et elle ne
// doit rien enregistrer du tout.
$seen = array();
$resql = $db->query("SELECT uid FROM ".MAIN_DB_PREFIX."mmimail_location WHERE fk_account = ".(int) $accountId);
while ($obj = $db->fetch_object($resql)) {
	$seen[(int) $obj->uid] = true;
}
$sync->stats = array('folders' => 0, 'fetched' => 0, 'stored' => 0, 'skipped' => 0, 'errors' => 0);
$again = $sync->syncFolder($protocol, $account, $folder, $limit);
$resql = $db->query("SELECT uid FROM ".MAIN_DB_PREFIX."mmimail_location WHERE fk_account = ".(int) $accountId);
$reprocessed = 0;
$after_uids = array();
while ($obj = $db->fetch_object($resql)) {
	$after_uids[(int) $obj->uid] = true;
}
foreach ($sync->stats as $k => $v) {
	// rien à faire ici : les compteurs sont affichés plus bas
}
if ($limit > 0) {
	echo "seconde passe : $again message(s) — elle POURSUIT le dossier (limite active)\n";
	$overlap = count(array_intersect_key($seen, $after_uids)) - count($seen);
	echo ($overlap === 0 ? "OK : aucun message déjà collecté n'a été retraité\n"
		: "ANOMALIE : $overlap message(s) retraité(s)\n");
} else {
	echo ($again === 0 ? "OK : le dossier est épuisé, la seconde passe ne retraite rien\n"
		: "ANOMALIE : seconde passe a enregistré $again message(s)\n");
}

// Aperçu de ce qui a été stocké
$sql = "SELECT m.rowid, m.subject, m.date_msg, m.direction, m.has_attachments, m.size_bytes,";
$sql .= " LENGTH(b.body_text) as body_len, a.email as sender";
$sql .= " FROM ".MAIN_DB_PREFIX."mmimail_message m";
$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."mmimail_body b ON b.fk_message = m.rowid";
$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."mmimail_address a ON a.rowid = m.fk_sender_address";
$sql .= " INNER JOIN ".MAIN_DB_PREFIX."mmimail_location l ON l.fk_message = m.rowid AND l.fk_account = ".(int) $accountId;
$sql .= " ORDER BY m.date_msg DESC LIMIT 5";
$resql = $db->query($sql);
echo "\naperçu :\n";
$totalBody = 0;
$totalSize = 0;
while ($obj = $db->fetch_object($resql)) {
	printf("  %-19s %-8s %-32s %6d o de texte / %7.0f Ko de message %s\n",
		dol_print_date($db->jdate($obj->date_msg), 'dayhour'), $obj->direction,
		dol_trunc((string) $obj->subject, 32), (int) $obj->body_len, ((int) $obj->size_bytes) / 1024,
		$obj->has_attachments ? '[PJ]' : '');
}
$sql = "SELECT SUM(LENGTH(b.body_text)) as body, SUM(m.size_bytes) as raw, COUNT(*) as nb";
$sql .= " FROM ".MAIN_DB_PREFIX."mmimail_message m";
$sql .= " INNER JOIN ".MAIN_DB_PREFIX."mmimail_location l ON l.fk_message = m.rowid AND l.fk_account = ".(int) $accountId;
$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."mmimail_body b ON b.fk_message = m.rowid";
$resql = $db->query($sql);
if ($obj = $db->fetch_object($resql)) {
	$nb = max(1, (int) $obj->nb);
	printf("\n%d message(s) : %.0f Ko de texte conservé pour %.1f Mo de messages d'origine (ratio 1/%d)\n",
		$obj->nb, $obj->body / 1024, $obj->raw / 1048576, $obj->body > 0 ? round($obj->raw / $obj->body) : 0);
}

$protocol->logout();

// Attention : une option sans valeur vaut `false` dans getopt — c'est isset()
// qui répond, jamais empty().
if (!isset($opts['keep'])) {
	$sql = "SELECT DISTINCT fk_message FROM ".MAIN_DB_PREFIX."mmimail_location WHERE fk_account = ".(int) $accountId;
	$resql = $db->query($sql);
	$ids = array();
	while ($obj = $db->fetch_object($resql)) {
		$ids[] = (int) $obj->fk_message;
	}
	$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_location WHERE fk_account = ".(int) $accountId);
	if ($ids) {
		$in = implode(',', $ids);
		foreach (array('mmimail_recipient', 'mmimail_attachment', 'mmimail_body') as $table) {
			$db->query("DELETE FROM ".MAIN_DB_PREFIX.$table." WHERE fk_message IN (".$in.")");
		}
		$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_message WHERE rowid IN (".$in.")");
	}
	$account->fetch($accountId);
	$account->delete($user);
	echo "\nnettoyage fait (compte, messages et emplacements retirés)\n";
} else {
	echo "\ndonnées conservées (compte #$accountId)\n";
}
