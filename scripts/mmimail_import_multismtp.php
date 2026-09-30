<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/scripts/mmimail_import_multismtp.php
 * \ingroup mmimail
 * \brief   Reprend la configuration du module multismtp (RM3346).
 *
 * `llx_user2smtp` conserve les identifiants IMAP et SMTP de chaque utilisateur
 * EN CLAIR. On les reprend dans les comptes mmimail, où ils sont chiffrés, puis
 * le module multismtp peut être désactivé.
 *
 * Usage :
 *   php8.3 scripts/mmimail_import_multismtp.php            # simulation
 *   php8.3 scripts/mmimail_import_multismtp.php --write
 */

if (PHP_SAPI !== 'cli') {
	die("Ce script ne s'exécute qu'en ligne de commande.\n");
}

define('NOREQUIRESOC', '1');
define('NOREQUIRETRAN', '1');
define('NOLOGIN', '1');
define('NOREQUIREMENU', '1');
define('NOREQUIREHTML', '1');
define('NOREQUIREAJAX', '1');
define('NOSESSION', '1');

$script_dir = dirname(__FILE__);
require_once $script_dir.'/../../../master.inc.php';
require_once $script_dir.'/../class/mmimailaccount.class.php';
require_once DOL_DOCUMENT_ROOT.'/user/class/user.class.php';

global $db, $conf;

$opts = getopt('', array('write'));
$write = isset($opts['write']);
$admin = new User($db);
$admin->fetch(1);

/**
 * Convertit un dossier au format multismtp en simple chemin.
 * Exemple : « {mail.example.com:143/novalidate-cert}Sent » devient « Sent ».
 *
 * @param  string $raw Valeur enregistrée par multismtp
 * @return string      Chemin du dossier
 */
function mmimailCleanFolder($raw)
{
	$raw = (string) $raw;
	$pos = strpos($raw, '}');

	return ($pos === false) ? $raw : substr($raw, $pos + 1);
}

$sql = "SELECT u2s.fk_user, u2s.smtp_server, u2s.smtp_port, u2s.smtp_tls, u2s.smtp_starttls,";
$sql .= " u2s.smtp_id, u2s.smtp_pw, u2s.imap_server, u2s.imap_port, u2s.imap_tls,";
$sql .= " u2s.imap_id, u2s.imap_pw, u2s.imap_folder,";
$sql .= " u.login, u.email as user_email, u.lastname, u.firstname";
$sql .= " FROM ".MAIN_DB_PREFIX."user2smtp as u2s";
$sql .= " INNER JOIN ".MAIN_DB_PREFIX."user as u ON u.rowid = u2s.fk_user";
$sql .= " ORDER BY u2s.fk_user";

$resql = $db->query($sql);
if (!$resql) {
	die("Lecture de llx_user2smtp impossible : ".$db->lasterror()."\n");
}

$imported = 0;
$skipped = 0;
$existing = 0;

while ($obj = $db->fetch_object($resql)) {
	$email = $obj->imap_id ?: $obj->user_email;
	$label = trim($obj->firstname.' '.$obj->lastname);
	if ($label === '') {
		$label = $obj->login;
	}

	if (empty($email) || strpos($email, '@') === false) {
		echo "— ".$obj->login." : aucune adresse exploitable, ignoré\n";
		$skipped++;
		continue;
	}

	$already = $db->query("SELECT rowid FROM ".MAIN_DB_PREFIX."mmimail_account WHERE imap_login = '".$db->escape($email)."'");
	if ($already && $db->fetch_object($already)) {
		echo "= ".$email." : compte déjà présent\n";
		$existing++;
		continue;
	}

	$imapHost = $obj->imap_server ?: getDolGlobalString('MULTISMTP_IMAP_CONF_SERVER');
	$imapPort = (int) ($obj->imap_port ?: getDolGlobalInt('MULTISMTP_IMAP_CONF_PORT', 143));
	// Le port 143 est en clair : on privilégie 993 et le chiffrement, plutôt
	// que de reprendre une configuration qui expose les identifiants.
	$encryption = 'ssl';
	if ($imapPort === 143) {
		$imapPort = 993;
	}

	echo ($write ? '+' : '?')." ".$email." (".$label.") → ".$imapHost.":".$imapPort;
	echo ", dossier envoyés « ".mmimailCleanFolder($obj->imap_folder)." »";
	echo (empty($obj->smtp_server) ? ", pas de SMTP renseigné" : ", SMTP ".$obj->smtp_server)."\n";

	if (!$write) {
		$imported++;
		continue;
	}

	$account = new MmimailAccount($db);
	$account->label = $label.' ('.$email.')';
	$account->email = $email;
	$account->imap_host = $imapHost;
	$account->imap_port = $imapPort;
	$account->imap_encryption = $encryption;
	$account->imap_login = $email;
	$account->imap_password = (string) $obj->imap_pw;
	$account->smtp_host = $obj->smtp_server ?: $imapHost;
	$account->smtp_port = (int) ($obj->smtp_port ?: 465);
	$account->smtp_encryption = 'ssl';
	$account->smtp_login = $obj->smtp_id ?: $email;
	$account->smtp_password = (string) ($obj->smtp_pw ?: $obj->imap_pw);
	$account->from_name = $label;
	$account->fk_user_owner = (int) $obj->fk_user;
	$account->folder_sent = mmimailCleanFolder($obj->imap_folder);
	// Volontairement désactivé : chaque compte est testé, puis activé à la main.
	$account->sync_state = MmimailAccount::STATE_DISABLED;

	if ($account->create($admin) > 0) {
		$imported++;
	} else {
		echo "  ! échec : ".$account->error."\n";
		$skipped++;
	}
}

echo "\n".($write ? "importés" : "à importer")." : ".$imported.", déjà présents : ".$existing.", ignorés : ".$skipped."\n";
if (!$write) {
	echo "Simulation — relancer avec --write pour créer les comptes.\n";
} else {
	echo "Les comptes sont créés DÉSACTIVÉS : tester la connexion, puis activer la synchronisation.\n";
	echo "Penser ensuite à désactiver le module multismtp pour éviter un double dépôt IMAP.\n";
}
