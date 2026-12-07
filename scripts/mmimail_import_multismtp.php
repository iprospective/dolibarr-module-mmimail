<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/scripts/mmimail_import_multismtp.php
 * \ingroup mmimail
 * \brief   Reprend la configuration de multismtp dans mmimail (RM3346).
 *
 * multismtp répartit sa configuration en DEUX endroits, ce que la lecture de la
 * seule table `llx_user2smtp` ne laisse pas deviner :
 *
 *   - le **serveur** IMAP est GLOBAL, dans les constantes
 *     `MULTISMTP_IMAP_CONF_SERVER`, `_PORT`, `_TLS`, `_NOVALIDATECERT` ;
 *   - l'**identifiant** et le **mot de passe** sont par utilisateur, dans
 *     `llx_user2smtp` (`imap_id`, `imap_pw`, `imap_folder`), **EN CLAIR**.
 *
 * Mesuré sur l'environnement de développement le 2026-12-07 : les 15 lignes de
 * `llx_user2smtp` ont leur `imap_pw` rempli, et AUCUNE n'a de `imap_server` ni de
 * `smtp_server`. Un script qui n'aurait lu que la table aurait donc conclu, à
 * tort, que rien n'est configuré.
 *
 * mmimail, lui, stocke tout par compte dans `llx_mmimail_account`, mots de passe
 * chiffrés par `dolEncrypt()`.
 *
 * Ce script lit la première table et alimente la seconde. Il ne supprime rien :
 * `llx_user2smtp` reste en place, intacte, le temps de vérifier. La désactivation
 * de multismtp est un geste à part — `--disable-multismtp` — parce qu'elle change
 * le comportement des envois et mérite sa propre décision.
 *
 *   php8.3 scripts/mmimail_import_multismtp.php --survey     # dit ce qu'il ferait
 *   php8.3 scripts/mmimail_import_multismtp.php --import --write
 *   php8.3 scripts/mmimail_import_multismtp.php --disable-multismtp --write
 *
 * Sans `--write`, rien n'est écrit : le script décrit son intention et s'arrête.
 *
 * ⚠ Les mots de passe traversent ce script en clair, par construction — c'est
 * tout son objet. Il ne les AFFICHE jamais, et les colonnes lues sont nommées
 * explicitement pour qu'un `SELECT *` ne les fasse pas apparaître dans un
 * journal par accident.
 */

$sapi = php_sapi_name();
if (substr($sapi, 0, 3) !== 'cli') {
	print "Ce script s'exécute en ligne de commande.\n";
	exit(1);
}

$path = dirname(__FILE__).'/';
require_once $path.'../../../master.inc.php';
dol_include_once('/mmimail/class/mmimailaccount.class.php');
dol_include_once('/mmimail/class/mmimailsender.class.php');
dol_include_once('/mmimail/lib/mmimail_multismtp.lib.php');

global $db, $conf, $langs, $user;

$opts = array('survey' => false, 'import' => false, 'disable' => false, 'write' => false,
	'keep_plaintext' => false);
foreach ($argv as $a) {
	if ($a === '--survey') {
		$opts['survey'] = true;
	} elseif ($a === '--import') {
		$opts['import'] = true;
	} elseif ($a === '--disable-multismtp') {
		$opts['disable'] = true;
	} elseif ($a === '--write') {
		$opts['write'] = true;
	} elseif ($a === '--keep-plaintext') {
		$opts['keep_plaintext'] = true;
	}
}
if (!$opts['survey'] && !$opts['import'] && !$opts['disable']) {
	print "Usage : --survey | --import [--write] | --disable-multismtp [--write]\n";
	exit(1);
}

$P = MAIN_DB_PREFIX;

// ───────────────────────────── état des lieux ───────────────────────────────

$rows = mmimailMultismtpRows($db);
print "== Configuration multismtp ==\n";
print '  '.count($rows)." utilisateur(s) configuré(s) dans llx_user2smtp\n";

$existants = array();
$resql = $db->query("SELECT rowid, email, fk_user_owner FROM ".$P."mmimail_account");
while ($resql && ($o = $db->fetch_object($resql))) {
	$existants[strtolower((string) $o->email)] = (int) $o->rowid;
}
print '  '.count($existants)." compte(s) déjà dans mmimail\n";

$aCreer = array();
$deja = array();
$incomplets = array();
foreach ($rows as $row) {
	$gaps = mmimailMultismtpGaps($row);
	$cle = strtolower((string) $row->email);
	if (!empty($gaps)) {
		$incomplets[] = array('row' => $row, 'gaps' => $gaps);
	} elseif (isset($existants[$cle])) {
		$deja[] = $row;
	} else {
		$aCreer[] = $row;
	}
}

print "\n== Ce qui serait fait ==\n";
print '  à créer    : '.count($aCreer)."\n";
foreach ($aCreer as $row) {
	// Le serveur effectif, pas la colonne : elle est vide quand la
	// configuration est globale, ce qui est le cas courant.
	$srv = (string) ($row->imap_server !== '' && $row->imap_server !== null
		? $row->imap_server : getDolGlobalString('MULTISMTP_IMAP_CONF_SERVER'));
	print '    + '.$row->login.' <'.$row->email.'> imap='.($srv !== '' ? $srv : '(aucun)')
		.' login='.((string) $row->imap_id !== '' ? $row->imap_id : '(= email)')."\n";
}
print '  déjà connu : '.count($deja)."\n";
foreach ($deja as $row) {
	print '    = '.$row->login.' <'.$row->email.">\n";
}
print '  incomplet  : '.count($incomplets)."\n";
foreach ($incomplets as $bad) {
	print '    ! '.$bad['row']->login.' <'.(string) $bad['row']->email.'> — '
		.implode(' ; ', $bad['gaps'])."\n";
}

// Le conflit, qui est la raison d'être de ce script.
print "\n== Serveur IMAP (configuration GLOBALE de multismtp) ==\n";
print '  serveur : '.(getDolGlobalString('MULTISMTP_IMAP_CONF_SERVER') ?: '(aucun)')."\n";
print '  port    : '.(getDolGlobalInt('MULTISMTP_IMAP_CONF_PORT') ?: '(défaut)')
	.' | TLS : '.(getDolGlobalInt('MULTISMTP_IMAP_CONF_TLS') ? 'oui' : 'NON (connexion en clair)')."\n";
if (!getDolGlobalInt('MULTISMTP_IMAP_CONF_TLS') && getDolGlobalString('MULTISMTP_IMAP_CONF_SERVER')) {
	$t = mmimailSecureImapTransport(getDolGlobalInt('MULTISMTP_IMAP_CONF_PORT'),
		getDolGlobalInt('MULTISMTP_IMAP_CONF_TLS'), $opts['keep_plaintext']);
	if (!empty($t['changed'])) {
		print '  → les comptes seront créés en '.$t['port'].'/'.$t['encryption']
			." et NON en clair : reprendre une configuration\n";
		print "    est l'occasion de la corriger. Utiliser --keep-plaintext pour conserver\n";
		print "    le réglage d'origine (si le serveur n'écoute vraiment que 143).\n";
	} else {
		print "  → conservé tel quel (--keep-plaintext).\n";
	}
}

print "\n== Dépôt IMAP ==\n";
$conflit = MmimailSender::multismtpDepositActive();
print '  multismtp actif          : '.(isModEnabled('multismtp') ? 'oui' : 'non')."\n";
print '  son dépôt IMAP actif     : '.(getDolGlobalInt('MULTISMTP_IMAP_ENABLED', 0) ? 'oui' : 'non')."\n";
print '  reprise mmimail active   : '.(getDolGlobalInt('MMIMAIL_TAKEOVER_SENDING', 0) ? 'oui' : 'non')."\n";
if ($conflit && getDolGlobalInt('MMIMAIL_TAKEOVER_SENDING', 0)) {
	print "  ⚠ LES DEUX déposent : chaque envoi arriverait deux fois dans Envoyés.\n";
	print "    mmimail s'abstient donc de déposer tant que multismtp le fait.\n";
} elseif ($conflit) {
	print "  → multismtp dépose seul aujourd'hui. Reprendre sa configuration, le\n";
	print "    désactiver, puis activer MMIMAIL_TAKEOVER_SENDING.\n";
}

if ($opts['survey']) {
	print "\n(--survey : rien n'a été écrit)\n";
	$db->close();
	exit(0);
}

// ─────────────────────────────── import ─────────────────────────────────────

if ($opts['import']) {
	if (!$opts['write']) {
		print "\n(--write absent : rien n'a été écrit)\n";
		$db->close();
		exit(0);
	}
	print "\n== Import ==\n";
	$ok = 0;
	$ko = 0;
	foreach ($aCreer as $row) {
		$account = new MmimailAccount($db);
		$account->label = trim((string) $row->firstname.' '.(string) $row->lastname);
		if ($account->label === '') {
			$account->label = (string) $row->login;
		}
		$account->email = (string) $row->email;
		$account->imap_host = (string) ($row->imap_server !== '' && $row->imap_server !== null
			? $row->imap_server : getDolGlobalString('MULTISMTP_IMAP_CONF_SERVER'));
		$portLu = (int) ($row->imap_port ? $row->imap_port : getDolGlobalInt('MULTISMTP_IMAP_CONF_PORT'));
		$tlsLu = ($row->imap_tls !== null && $row->imap_tls !== '')
			? $row->imap_tls : getDolGlobalInt('MULTISMTP_IMAP_CONF_TLS');
		$transport = mmimailSecureImapTransport($portLu, $tlsLu, $opts['keep_plaintext']);
		$account->imap_port = $transport['port'];
		$account->imap_encryption = $transport['encryption'];
		$account->imap_login = (string) ($row->imap_id !== '' ? $row->imap_id : $row->email);
		$account->imap_password = (string) $row->imap_pw;
		$account->smtp_host = (string) $row->smtp_server;
		$account->smtp_port = (int) $row->smtp_port ? (int) $row->smtp_port : 465;
		$account->smtp_encryption = mmimailEncryptionFromFlags($row->smtp_tls, $row->smtp_starttls);
		$account->smtp_login = (string) ($row->smtp_id !== '' ? $row->smtp_id : $row->email);
		$account->smtp_password = (string) $row->smtp_pw;
		$account->from_name = $account->label;
		$account->fk_user_owner = (int) $row->fk_user;
		// Créé INACTIF : un compte importé n'a jamais été testé, et une collecte
		// qui démarre seule sur huit boîtes d'un coup est difficile à arrêter.
		// Par `sync_state` : il n'y a pas de propriété `active` sur la classe,
		// et l'affecter ne faisait rien (le défaut SQL sauvait les apparences).
		$account->sync_state = MmimailAccount::STATE_DISABLED;

		$res = $account->create($user);
		if ($res > 0) {
			$ok++;
			print '  ✓ '.$row->login.' → compte '.$res." (inactif)\n";
		} else {
			$ko++;
			print '  ✗ '.$row->login.' : '.$account->error."\n";
		}
	}
	print "\n  créés : ".$ok.' | échecs : '.$ko."\n";
	print "  Les comptes sont INACTIFS : les vérifier puis les activer un par un.\n";
	print "  Les mots de passe sont chiffrés (dolEncrypt). llx_user2smtp est intacte.\n";
}

// ──────────────────────── désactivation de multismtp ────────────────────────

if ($opts['disable']) {
	print "\n== Désactivation de multismtp ==\n";
	if (!$opts['write']) {
		print "  (--write absent : rien n'a été écrit)\n";
		print "  Ferait : MULTISMTP_IMAP_ENABLED=0, MULTISMTP_SMTP_ENABLED=0.\n";
		print "  Le module reste installé ; sa table llx_user2smtp n'est pas touchée.\n";
		$db->close();
		exit(0);
	}
	// On éteint ses deux fonctions plutôt que de désinstaller le module : une
	// désinstallation supprimerait llx_user2smtp, donc la seule copie des mots
	// de passe, avant qu'on ait pu vérifier que la reprise fonctionne.
	$n = 0;
	foreach (array('MULTISMTP_IMAP_ENABLED', 'MULTISMTP_SMTP_ENABLED') as $k) {
		if (dolibarr_set_const($db, $k, '0', 'chaine', 0, '', $conf->entity) > 0) {
			$n++;
			print '  ✓ '.$k." = 0\n";
		} else {
			print '  ✗ '.$k." : échec\n";
		}
	}
	print "\n  ".$n." constante(s) mise(s) à 0. Le module reste installé et sa table\n";
	print "  llx_user2smtp est intacte — c'est la seule copie des mots de passe\n";
	print "  tant que la reprise n'est pas vérifiée.\n";
}

$db->close();
