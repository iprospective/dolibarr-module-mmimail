<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/scripts/mmimail_account_add.php
 * \ingroup mmimail
 * \brief   Crée un compte de messagerie en ligne de commande (RM3346).
 *
 * La page de configuration suffit pour un usage normal. Cet outil sert aux cas
 * où l'interface ne convient pas : préparer un compte de TEST sur un
 * environnement, rejouer une configuration à l'identique, ou scripter une
 * installation.
 *
 * **Les mots de passe ne se passent JAMAIS en argument** : `ps` les montrerait à
 * tout utilisateur de la machine, et l'historique du shell les garderait. Ils se
 * donnent par variable d'environnement, ou sur l'entrée standard.
 *
 *   MMIMAIL_IMAP_PASSWORD='…' MMIMAIL_SMTP_PASSWORD='…' \
 *     php8.3 scripts/mmimail_account_add.php \
 *       --email test@exemple.fr --label 'Boîte de test' \
 *       --imap-host mail.exemple.fr --smtp-host mail.exemple.fr --write
 *
 *   # ou, sans laisser de trace dans l'environnement :
 *   printf 'motdepasse\n' | php8.3 scripts/mmimail_account_add.php --email … --password-stdin --write
 *
 *   # changer le mot de passe d'un compte qui existe déjà :
 *   php8.3 scripts/mmimail_account_add.php --email … --update-password --password-stdin --write
 *
 * Sans `--write`, rien n'est écrit. Le compte est créé **inactif** sauf
 * `--active` : une collecte qui démarre seule est difficile à arrêter.
 *
 * Après création, la connexion IMAP est ESSAYÉE (sortie 2 si elle échoue), parce
 * qu'un mot de passe erroné passerait sinon inaperçu jusqu'à la première
 * collecte. `--test` est le défaut ; il n'y a pas de raison de s'en passer.
 *
 * Par défaut IMAP 993/ssl et SMTP 465/ssl — les ports chiffrés. Pour les changer,
 * `--imap-port` / `--smtp-port` et `--imap-encryption` / `--smtp-encryption`.
 */

if (substr(php_sapi_name(), 0, 3) !== 'cli') {
	print "Ce script s'exécute en ligne de commande.\n";
	exit(1);
}

$path = dirname(__FILE__).'/';
require_once $path.'../../../master.inc.php';
dol_include_once('/mmimail/class/mmimailaccount.class.php');

global $db, $conf, $user;

$o = array('email' => '', 'label' => '', 'imap_host' => '', 'imap_port' => 993,
	'imap_encryption' => 'ssl', 'imap_login' => '', 'smtp_host' => '', 'smtp_port' => 465,
	'smtp_encryption' => 'ssl', 'smtp_login' => '', 'from_name' => '', 'owner' => 0,
	'active' => 0, 'write' => false, 'stdin' => false, 'test' => true,
	'update_password' => false);

$n = count($argv);
for ($i = 1; $i < $n; $i++) {
	$a = $argv[$i];
	$suivant = ($i + 1 < $n) ? $argv[$i + 1] : '';
	switch ($a) {
		case '--email': $o['email'] = $suivant; $i++; break;
		case '--label': $o['label'] = $suivant; $i++; break;
		case '--imap-host': $o['imap_host'] = $suivant; $i++; break;
		case '--imap-port': $o['imap_port'] = (int) $suivant; $i++; break;
		case '--imap-encryption': $o['imap_encryption'] = $suivant; $i++; break;
		case '--imap-login': $o['imap_login'] = $suivant; $i++; break;
		case '--smtp-host': $o['smtp_host'] = $suivant; $i++; break;
		case '--smtp-port': $o['smtp_port'] = (int) $suivant; $i++; break;
		case '--smtp-encryption': $o['smtp_encryption'] = $suivant; $i++; break;
		case '--smtp-login': $o['smtp_login'] = $suivant; $i++; break;
		case '--from-name': $o['from_name'] = $suivant; $i++; break;
		case '--owner': $o['owner'] = (int) $suivant; $i++; break;
		case '--active': $o['active'] = 1; break;
		case '--write': $o['write'] = true; break;
		case '--password-stdin': $o['stdin'] = true; break;
		case '--test': $o['test'] = true; break;
		case '--no-test': $o['test'] = false; break;
		case '--update-password': $o['update_password'] = true; break;
		default:
			if (strpos($a, '--password') === 0) {
				// Refus explicite : mieux vaut un message clair qu'un secret qui
				// se retrouve dans `ps` et dans l'historique du shell.
				print "Refusé : un mot de passe ne se passe pas en argument.\n";
				print "Utiliser MMIMAIL_IMAP_PASSWORD / MMIMAIL_SMTP_PASSWORD, ou --password-stdin.\n";
				exit(1);
			}
	}
}

if ($o['email'] === '') {
	print "Usage : --email <adresse> [--label …] [--imap-host …] [--smtp-host …] --write\n";
	print "Mots de passe : MMIMAIL_IMAP_PASSWORD / MMIMAIL_SMTP_PASSWORD, ou --password-stdin.\n";
	exit(1);
}

$imapPass = (string) getenv('MMIMAIL_IMAP_PASSWORD');
$smtpPass = (string) getenv('MMIMAIL_SMTP_PASSWORD');
if ($o['stdin']) {
	// Une seule ligne, pour les deux : le cas courant est un compte où IMAP et
	// SMTP partagent le même mot de passe.
	$lu = trim((string) fgets(STDIN));
	if ($lu !== '') {
		$imapPass = $lu;
		$smtpPass = $lu;
	}
}

// Valeurs déduites, pour n'avoir à donner que l'essentiel.
if ($o['label'] === '') {
	$o['label'] = $o['email'];
}
if ($o['imap_login'] === '') {
	$o['imap_login'] = $o['email'];
}
if ($o['smtp_login'] === '') {
	$o['smtp_login'] = $o['email'];
}
if ($o['from_name'] === '') {
	$o['from_name'] = $o['label'];
}
if ($o['smtp_host'] === '' && $o['imap_host'] !== '') {
	$o['smtp_host'] = $o['imap_host'];
}

print "== Compte à créer ==\n";
print '  adresse   : '.$o['email']."\n";
print '  libellé   : '.$o['label']."\n";
print '  IMAP      : '.($o['imap_host'] !== '' ? $o['imap_host'] : '(aucun)')
	.':'.$o['imap_port'].' '.($o['imap_encryption'] !== '' ? $o['imap_encryption'] : 'EN CLAIR')
	.' login='.$o['imap_login']."\n";
print '  SMTP      : '.($o['smtp_host'] !== '' ? $o['smtp_host'] : '(aucun)')
	.':'.$o['smtp_port'].' '.($o['smtp_encryption'] !== '' ? $o['smtp_encryption'] : 'EN CLAIR')
	.' login='.$o['smtp_login']."\n";
print '  mdp IMAP  : '.($imapPass !== '' ? 'fourni ('.strlen($imapPass).' caractères)' : 'ABSENT')."\n";
print '  mdp SMTP  : '.($smtpPass !== '' ? 'fourni ('.strlen($smtpPass).' caractères)' : 'ABSENT')."\n";
print '  actif     : '.($o['active'] ? 'oui' : 'non (à activer après vérification)')."\n";

if ($o['imap_encryption'] === '' || $o['smtp_encryption'] === '') {
	print "\n  ⚠ Une connexion en clair est demandée : le mot de passe circulera en clair\n";
	print "    sur le réseau. Acceptable seulement si le serveur est sur la même machine.\n";
}
if ($imapPass === '' && $o['imap_host'] !== '') {
	print "\n  ⚠ Serveur IMAP sans mot de passe : ni la collecte ni le dépôt ne fonctionneront.\n";
}

// Un doublon d'adresse ferait deux comptes pour une boîte, donc deux collectes.
$existe = 0;
$resql = $db->query("SELECT rowid FROM ".MAIN_DB_PREFIX."mmimail_account"
	." WHERE LOWER(email) = '".$db->escape(strtolower($o['email']))."'");
if ($resql && ($x = $db->fetch_object($resql))) {
	$existe = (int) $x->rowid;
}
if ($existe > 0 && !$o['update_password']) {
	print "\n✗ Un compte existe déjà pour cette adresse (n° ".$existe.").\n";
	print "  Pour en changer seulement le mot de passe : --update-password.\n";
	print "  Deux comptes sur une même boîte, ce serait deux collectes et des doublons.\n";
	$db->close();
	exit(1);
}

// ─────────────── changer le mot de passe d'un compte existant ───────────────
if ($o['update_password']) {
	if ($existe <= 0) {
		print "\n✗ Aucun compte pour cette adresse : --update-password n'a rien à modifier.\n";
		$db->close();
		exit(1);
	}
	if ($imapPass === '' && $smtpPass === '') {
		print "\n✗ Aucun mot de passe fourni.\n";
		print "  MMIMAIL_IMAP_PASSWORD / MMIMAIL_SMTP_PASSWORD, ou --password-stdin.\n";
		$db->close();
		exit(1);
	}
	$cible = new MmimailAccount($db);
	if ($cible->fetch($existe) <= 0) {
		print "\n✗ compte ".$existe." illisible\n";
		$db->close();
		exit(1);
	}
	print "\n== Changement de mot de passe sur le compte ".$existe." ==\n";
	print '  adresse : '.$cible->email."\n";
	if (!$o['write']) {
		print "  (--write absent : rien n'a été écrit)\n";
		$db->close();
		exit(0);
	}
	// Seuls les mots de passe fournis sont remplacés : passer --password-stdin
	// remplit les deux, une variable d'environnement seule ne touche qu'à l'un.
	if ($imapPass !== '') {
		$cible->imap_password = $imapPass;
	}
	if ($smtpPass !== '') {
		$cible->smtp_password = $smtpPass;
	}
	if ($cible->update($user) <= 0) {
		print '  ✗ échec : '.$cible->error."\n";
		$db->close();
		exit(1);
	}
	print "  ✓ enregistré, chiffré (dolEncrypt)\n";

	// Et on vérifie tout de suite : c'est tout l'intérêt, sinon on refait la
	// même erreur sans le savoir.
	if ($cible->imap_host !== '') {
		dol_include_once('/mmimail/class/mmimailconnector.class.php');
		print "\n== Essai de connexion IMAP ==\n";
		$relu = new MmimailAccount($db);
		$relu->fetch($existe);
		$connecteur = new MmimailConnector($db, $relu);
		if ($connecteur->connect() >= 0) {
			$dossiers = $connecteur->listFolders();
			print '  ✓ identifiants acceptés, '
				.(is_array($dossiers) ? count($dossiers).' dossier(s) visible(s)' : 'dossiers illisibles')."\n";
			$connecteur->disconnect();
			print "\n  Le compte reste dans l'état « ".$relu->sync_state." » :\n";
			print "  l'activer depuis la page de configuration pour lancer la collecte.\n";
		} else {
			print '  ✗ '.$connecteur->error."\n";
			print "  Le mot de passe enregistré ne fonctionne pas davantage.\n";
			$db->close();
			exit(2);
		}
	}
	$db->close();
	exit(0);
}

if (!$o['write']) {
	print "\n(--write absent : rien n'a été écrit)\n";
	$db->close();
	exit(0);
}

$account = new MmimailAccount($db);
$account->label = $o['label'];
$account->email = $o['email'];
$account->imap_host = $o['imap_host'];
$account->imap_port = $o['imap_port'];
$account->imap_encryption = $o['imap_encryption'];
$account->imap_login = $o['imap_login'];
$account->imap_password = $imapPass;
$account->smtp_host = $o['smtp_host'];
$account->smtp_port = $o['smtp_port'];
$account->smtp_encryption = $o['smtp_encryption'];
$account->smtp_login = $o['smtp_login'];
$account->smtp_password = $smtpPass;
$account->from_name = $o['from_name'];
$account->fk_user_owner = $o['owner'];
// `sync_state`, et NON une propriété `active` : celle-ci n'existe pas sur la
// classe, donc l'affecter ne faisait rien. Le compte restait désactivé par le
// défaut SQL — ce qui tombait bien pour le cas par défaut, mais rendait
// l'option --active inopérante en silence.
$account->sync_state = $o['active']
	? MmimailAccount::STATE_ACTIVE : MmimailAccount::STATE_DISABLED;

$res = $account->create($user);
if ($res > 0) {
	print "\n✓ compte ".$res." créé".($o['active'] ? '' : ' (inactif)').
		". Mots de passe chiffrés (dolEncrypt).\n";

	// On ESSAIE la connexion tout de suite. Sans ça, un mot de passe erroné
	// passe inaperçu : la fiche existe, tout a l'air normal, et le défaut ne se
	// voit qu'à la première collecte — ou jamais, si le compte reste inactif.
	// C'est exactement ce qui est arrivé le 2026-12-07.
	if ($o['test'] && $account->imap_host !== '') {
		dol_include_once('/mmimail/class/mmimailconnector.class.php');
		print "\n== Essai de connexion IMAP ==\n";
		$relu = new MmimailAccount($db);
		$relu->fetch((int) $res);
		$connecteur = new MmimailConnector($db, $relu);
		if ($connecteur->connect() >= 0) {
			$dossiers = $connecteur->listFolders();
			print '  ✓ identifiants acceptés, '
				.(is_array($dossiers) ? count($dossiers).' dossier(s) visible(s)' : 'dossiers illisibles')."\n";
			$connecteur->disconnect();
		} else {
			print '  ✗ '.$connecteur->error."\n";
			print "  Le compte est créé mais INUTILISABLE en l'état : corriger le mot de\n";
			print "  passe depuis la page de configuration avant de l'activer.\n";
			$db->close();
			exit(2);
		}
	}

	$db->close();
	exit(0);
}

print "\n✗ échec : ".$account->error."\n";
$db->close();
exit(1);
