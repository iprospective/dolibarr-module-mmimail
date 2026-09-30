<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/test/live/append-test.php
 * \ingroup mmimail
 * \brief   Vérifie le dépôt IMAP d'un message envoyé, sur un VRAI serveur (RM3346).
 *
 * Écrit dans un dossier de test dédié, puis le supprime : les dossiers utiles de
 * la boîte ne sont jamais touchés. Aucun email n'est envoyé — on ne teste ici
 * que le dépôt, l'indexation et le rattachement.
 *
 * Usage : php8.3 test/live/append-test.php --account=37 [--keep]
 */

require_once dirname(dirname(__FILE__)).'/bootstrap.inc.php';

global $db, $user;

$root = dirname(dirname(dirname(__FILE__)));
require_once $root.'/class/mmimailsender.class.php';

$opts = getopt('', array('account:', 'keep'));
if (empty($opts['account'])) {
	die("Option --account obligatoire.\n");
}

$account = new MmimailAccount($db);
if ($account->fetch((int) $opts['account']) <= 0) {
	die("Compte introuvable.\n");
}
echo "compte : ".$account->label." (".$account->email.")\n";

$sender = new MmimailSender($db);
$sync = new MmimailSync($db);
$protocol = $sync->openProtocol($account);
if ($protocol === null) {
	die("connexion impossible : ".$sync->error."\n");
}

$testFolder = 'mmimail-test';
$protocol->createFolder($testFolder);
echo "dossier de test créé : ".$testFolder."\n";

$messageId = 'mmimail-append-'.dol_now().'@'.($account->email ? substr(strrchr($account->email, '@'), 1) : 'local');
$trackid = 'pro44283';
$raw = "From: ".$account->email."\r\n";
$raw .= "To: destinataire-de-test@example.com\r\n";
$raw .= "Subject: Test de depot mmimail\r\n";
$raw .= "Date: ".date('r')."\r\n";
$raw .= "Message-ID: <".$messageId.">\r\n";
$raw .= "X-Dolibarr-TRACKID: ".$trackid."@test\r\n";
$raw .= "Content-Type: text/plain; charset=UTF-8\r\n";
$raw .= "\r\n";
$raw .= "Message de test du dépôt IMAP.\r\nIl doit apparaître comme lu.\r\n";

$appended = $protocol->appendMessage($testFolder, $raw, array('\\Seen'));
echo "dépôt : ".($appended === false ? 'ÉCHEC' : 'OK')."\n";

$protocol->examineFolder($testFolder);
$found = $protocol->search(array('HEADER Message-ID "'.$messageId.'"'), true);
$uid = (is_array($found) && !empty($found)) ? (int) end($found) : 0;
echo "retrouvé par son identifiant : ".($uid > 0 ? 'oui (uid '.$uid.')' : 'NON')."\n";

if ($uid > 0) {
	$flags = $protocol->fetchItems(array('UID', 'FLAGS'), array($uid), null, true);
	$read = MmimailSync::fieldValue((array) (isset($flags[$uid]) ? $flags[$uid] : array()), array('FLAGS'));
	echo "drapeaux : ".json_encode($read)." (le message doit être \\Seen)\n";
}

// Indexation par le même chemin que la collecte.
$stored = $sync->syncFolder($protocol, $account, $testFolder, 0);
echo "indexation : ".$stored." message(s)\n";

$resql = $db->query("SELECT m.rowid, m.direction, m.trackid, m.dedup_key FROM ".MAIN_DB_PREFIX."mmimail_message m"
	." WHERE m.message_id = '".$db->escape($messageId)."'");
$msg = ($resql ? $db->fetch_object($resql) : null);
if ($msg) {
	echo "  message #".$msg->rowid." sens=".$msg->direction." trackid=".$msg->trackid." empreinte=".substr((string) $msg->dedup_key, 0, 12)."…\n";
	$sender->linkToObject((int) $msg->rowid, new stdClass(), array('message_id' => $messageId));
	$resql = $db->query("SELECT element_type, fk_element, matched_by FROM ".MAIN_DB_PREFIX."mmimail_message_link"
		." WHERE fk_message = ".(int) $msg->rowid);
	while ($link = $db->fetch_object($resql)) {
		echo "  rattaché à ".$link->element_type." #".$link->fk_element." (".$link->matched_by.")\n";
	}
} else {
	echo "  ANOMALIE : message non indexé\n";
}

// Deuxième dépôt du MÊME message, avec un autre identifiant : le dédoublonnage
// doit le reconnaître et ne pas créer de seconde fiche.
$raw2 = str_replace('Message-ID: <'.$messageId.'>', 'Message-ID: <autre-'.$messageId.'>', $raw);
$protocol->appendMessage($testFolder, $raw2, array('\\Seen'));
$before = $db->query("SELECT COUNT(*) as nb FROM ".MAIN_DB_PREFIX."mmimail_message");
$nbBefore = (int) $db->fetch_object($before)->nb;
$sync->syncFolder($protocol, $account, $testFolder, 0);
$after = $db->query("SELECT COUNT(*) as nb FROM ".MAIN_DB_PREFIX."mmimail_message");
$nbAfter = (int) $db->fetch_object($after)->nb;
echo "second exemplaire (autre identifiant, même contenu) : ".($nbAfter === $nbBefore
	? "OK, aucune nouvelle fiche créée" : "ANOMALIE, ".($nbAfter - $nbBefore)." fiche(s) en plus")."\n";

if (empty($opts['keep']) && !isset($opts['keep'])) {
	$protocol->deleteFolder($testFolder);
	echo "dossier de test supprimé\n";
	if ($msg) {
		$ids = (int) $msg->rowid;
		$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_location WHERE fk_message = ".$ids);
		$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_body WHERE fk_message = ".$ids);
		$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_recipient WHERE fk_message = ".$ids);
		$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_message_link WHERE fk_message = ".$ids);
		$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_message WHERE rowid = ".$ids);
	}
	$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_folderstate WHERE folder = '".$db->escape($testFolder)."'");
	echo "données de test retirées\n";
}

$protocol->logout();
