<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/test/live/seed-testbox.php
 * \ingroup mmimail
 * \brief   Dépose des messages dans une boîte de TEST, pour éprouver les actions (RM3334).
 *
 * Les actions du webmail — marquer lu, déplacer, mettre à la corbeille — ne se
 * prouvent pas sans messages. Ce script en dépose dans une boîte qu'on accepte
 * de salir, par `APPEND`, puis laisse la collecte faire son travail.
 *
 *   php8.3 test/live/seed-testbox.php 622 --write
 *
 * Il REFUSE de s'exécuter sur un compte dont l'adresse ne contient pas « test » :
 * se tromper de compte ici voudrait dire écrire dans la boîte d'un vrai
 * utilisateur, et un APPEND ne se reprend pas.
 */

if (substr(php_sapi_name(), 0, 3) !== 'cli') {
	print "Ligne de commande uniquement.\n";
	exit(1);
}

require_once dirname(__FILE__).'/../../../../master.inc.php';
dol_include_once('/mmimail/class/mmimailaccount.class.php');
dol_include_once('/mmimail/class/mmimailsync.class.php');

global $db, $user;

$id = isset($argv[1]) ? (int) $argv[1] : 0;
$write = in_array('--write', (array) $argv, true);
$dossier = 'INBOX';
foreach ((array) $argv as $a) {
	if (strpos($a, '--folder=') === 0) {
		$dossier = substr($a, 9);
	}
}

if ($id <= 0) {
	print "Usage : php8.3 test/live/seed-testbox.php <id_compte> [--folder=INBOX] --write\n";
	exit(1);
}

$account = new MmimailAccount($db);
if ($account->fetch($id) <= 0) {
	print "✗ compte ".$id." introuvable\n";
	exit(1);
}

// Le garde-fou qui compte : on n'écrit QUE dans une boîte de test.
if (stripos((string) $account->email, 'test') === false) {
	print "✗ Refusé : l'adresse « ".$account->email."  » ne contient pas « test ».\n";
	print "  Ce script dépose de vrais messages par APPEND, et un APPEND ne se reprend pas.\n";
	exit(1);
}

print "== Dépôt de messages de test ==\n";
print '  compte  : '.$account->email."\n";
print '  dossier : '.$dossier."\n";

$hote = 'exemple-interne.fr';
$maintenant = dol_now();

/** Les messages à déposer : des cas différents, pas trois fois le même. */
$messages = array(
	array(
		'subject' => 'RM3334 message simple en texte',
		'from'    => 'client@exemple-client.fr',
		'body'    => "Bonjour,\n\nCeci est un message de test pour les actions du webmail.\n\nCordialement",
		'flags'   => array(),
	),
	array(
		'subject' => 'RM3334 message déjà lu',
		'from'    => 'fournisseur@exemple-client.fr',
		'body'    => "Message déposé avec le drapeau \\Seen, pour vérifier que l'index le\nreprend tel quel.",
		'flags'   => array('\\Seen'),
	),
	array(
		'subject' => 'RM3334 accents et caractères : éàüç €',
		'from'    => 'compta@exemple-client.fr',
		'body'    => "Un corps avec des accents (éàüç), un symbole € et une ligne très longue "
			.str_repeat('pour éprouver le repliage ', 6),
		'flags'   => array(),
	),
);

$sync = new MmimailSync($db);
$protocol = $sync->openProtocol($account);
if ($protocol === null) {
	print '✗ connexion impossible : '.$sync->error."\n";
	exit(1);
}

if (!$write) {
	print "\n  (--write absent : ".count($messages)." message(s) seraient déposés, rien n'est écrit)\n";
	exit(0);
}

$ok = 0;
foreach ($messages as $n => $m) {
	// Un Message-ID stable et reconnaissable : c'est la clé de dédoublonnage du
	// module, et il permet de retrouver ces messages plus tard.
	$msgid = '<rm3334-'.($n + 1).'-'.$maintenant.'@'.$hote.'>';
	$brut = "Message-ID: ".$msgid."\r\n";
	$brut .= "Date: ".date('r', $maintenant - (($n + 1) * 3600))."\r\n";
	$brut .= "From: ".$m['from']."\r\n";
	$brut .= "To: ".$account->email."\r\n";
	$brut .= "Subject: ".mb_encode_mimeheader($m['subject'], 'UTF-8', 'B')."\r\n";
	$brut .= "MIME-Version: 1.0\r\n";
	$brut .= "Content-Type: text/plain; charset=UTF-8\r\n";
	$brut .= "Content-Transfer-Encoding: 8bit\r\n";
	$brut .= "\r\n";
	$brut .= $m['body']."\r\n";

	$res = $protocol->appendMessage($dossier, $brut, !empty($m['flags']) ? $m['flags'] : null);
	if ($res === false) {
		print '  ✗ '.$m['subject']." : APPEND refusé\n";
	} else {
		$ok++;
		print '  ✓ '.$m['subject'].' → '.$msgid."\n";
	}
}

print "\n  ".$ok.' message(s) déposé(s) sur '.count($messages)."\n";
print "  Lancer la collecte : php8.3 scripts/mmimail_sync.php --account ".$id."\n";

$db->close();
