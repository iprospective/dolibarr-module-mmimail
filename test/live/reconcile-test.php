<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/test/live/reconcile-test.php
 * \ingroup mmimail
 * \brief   Vérifie sur un VRAI serveur qu'un message déplacé est retrouvé et
 *          qu'un message supprimé est bien constaté comme tel (RM3330).
 *
 * Travaille dans deux dossiers de test dédiés, supprimés à la fin : les dossiers
 * utiles de la boîte ne sont jamais touchés.
 *
 * Usage : php8.3 test/live/reconcile-test.php --account=37
 */

require_once dirname(dirname(__FILE__)).'/bootstrap.inc.php';

global $db, $user;

$root = dirname(dirname(dirname(__FILE__)));
require_once $root.'/class/mmimailreconcile.class.php';
require_once $root.'/class/mmimailsync.class.php';

$opts = getopt('', array('account:'));
if (empty($opts['account'])) {
	die("Option --account obligatoire.\n");
}

$account = new MmimailAccount($db);
if ($account->fetch((int) $opts['account']) <= 0) {
	die("Compte introuvable.\n");
}
echo "compte : ".$account->label."\n";

$sync = new MmimailSync($db);
$reconcile = new MmimailReconcile($db);
$protocol = $sync->openProtocol($account);
if ($protocol === null) {
	die("connexion impossible : ".$sync->error."\n");
}

$source = 'mmimail-reco-src';
$target = 'mmimail-reco-dst';
$protocol->createFolder($source);
$protocol->createFolder($target);

$messageId = 'mmimail-reco-'.dol_now().'@exemple-interne.fr';
$raw = "From: ".$account->email."\r\nTo: test-reco@example.com\r\n";
$raw .= "Subject: Test de reconciliation\r\nDate: ".date('r')."\r\n";
$raw .= "Message-ID: <".$messageId.">\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\n";
$raw .= "Message qui va etre deplace puis supprime.\r\n";

$protocol->appendMessage($source, $raw, array('\\Seen'));
$stored = $sync->syncFolder($protocol, $account, $source, 0);
echo "message déposé et indexé : ".$stored."\n";

$sql = "SELECT l.rowid, l.fk_message, l.fk_account, l.folder, l.uid, l.uidvalidity, l.state, m.message_id";
$sql .= " FROM ".MAIN_DB_PREFIX."mmimail_location l";
$sql .= " INNER JOIN ".MAIN_DB_PREFIX."mmimail_message m ON m.rowid = l.fk_message";
$sql .= " WHERE m.message_id = '".$db->escape($messageId)."'";
$resql = $db->query($sql);
$location = ($resql ? $db->fetch_object($resql) : null);
if (!$location) {
	die("ANOMALIE : message non indexé\n");
}
echo "emplacement enregistré : ".$location->folder." uid=".$location->uid." (".$location->state.")\n";

// --- 1. Message encore en place
$state = $reconcile->reconcileOne($protocol, $account, $location);
echo "vérification sans rien changer : ".$state." ".($state === 'present' ? "OK" : "ANOMALIE")."\n";

// --- 2. Message DÉPLACÉ par « l'utilisateur »
$protocol->examineFolder($source);
$protocol->selectFolder($source);
$protocol->moveMessage($target, (int) $location->uid, null, true);
echo "message déplacé vers ".$target." (comme le ferait un commercial depuis son client)\n";

$resql = $db->query($sql);
$location = $db->fetch_object($resql);
$state = $reconcile->reconcileOne($protocol, $account, $location);
$resql = $db->query($sql);
$after = $db->fetch_object($resql);
echo "après réconciliation : ".$state." → dossier « ".$after->folder." » uid=".$after->uid;
echo " ".($state === 'moved' && $after->folder === $target ? "OK" : "ANOMALIE")."\n";

// --- 2 bis. Ouverture du message APRÈS déplacement, sans réconciliation
// préalable : c'est le geste de l'utilisateur qui clique sur « voir l'original »
// alors que le message a bougé depuis la dernière collecte.
$db->query("UPDATE ".MAIN_DB_PREFIX."mmimail_location SET folder = '".$db->escape($source)."', state = 'present'"
	." WHERE rowid = ".(int) $after->rowid);
$resql = $db->query($sql);
$stale = $db->fetch_object($resql);
require_once $root.'/class/mmimailfetcher.class.php';
$fetcher = new MmimailFetcher($db);
$original = $fetcher->fetchOriginal($stale);
echo "ouverture au clic avec un emplacement périmé : ".(!empty($original['ok'])
	? "OK, le message est retrouvé et affiché" : "ANOMALIE — ".$fetcher->error)."\n";
$resql = $db->query($sql);
$after = $db->fetch_object($resql);
echo "  emplacement corrigé au passage : ".$after->folder." (".$after->state.")\n";

// --- 3. Message SUPPRIMÉ pour de bon
$protocol->selectFolder($target);
$protocol->store(array('\\Deleted'), (int) $after->uid, null, '+', true, true);
$protocol->expunge();
echo "message supprimé du serveur\n";

$resql = $db->query($sql);
$location = $db->fetch_object($resql);
$state = $reconcile->reconcileOne($protocol, $account, $location);
echo "après réconciliation : ".$state." ".($state === 'deleted' ? "OK (balayage complet, message introuvable)" : "ANOMALIE")."\n";

$resql = $db->query("SELECT b.body_text FROM ".MAIN_DB_PREFIX."mmimail_body b"
	." INNER JOIN ".MAIN_DB_PREFIX."mmimail_message m ON m.rowid = b.fk_message"
	." WHERE m.message_id = '".$db->escape($messageId)."'");
$body = ($resql ? $db->fetch_object($resql) : null);
echo "texte conservé malgré la suppression : ".($body && trim($body->body_text) !== '' ? "OUI" : "NON")."\n";
echo "compteurs : ".json_encode($reconcile->stats)."\n";

// Ménage
$protocol->deleteFolder($source);
$protocol->deleteFolder($target);
$protocol->logout();

$resql = $db->query("SELECT rowid FROM ".MAIN_DB_PREFIX."mmimail_message WHERE message_id = '".$db->escape($messageId)."'");
if ($resql && ($row = $db->fetch_object($resql))) {
	$id = (int) $row->rowid;
	foreach (array('mmimail_location', 'mmimail_body', 'mmimail_recipient', 'mmimail_message_link') as $table) {
		$db->query("DELETE FROM ".MAIN_DB_PREFIX.$table." WHERE fk_message = ".$id);
	}
	$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_message WHERE rowid = ".$id);
}
$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_folderstate WHERE folder IN ('".$db->escape($source)."', '".$db->escape($target)."')");
echo "dossiers de test supprimés et données retirées\n";
