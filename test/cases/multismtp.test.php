<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/test/cases/multismtp.test.php
 * \ingroup mmimail
 * \brief   Cohabitation avec multismtp et reprise de sa configuration (RM3346).
 *
 * Les cas couverts ici sont ceux de `doc/envois-cas-de-figure.md`, axe C et
 * reprise de configuration. Le cas critique est C1 : quand multismtp dépose
 * déjà, nous ne devons PAS déposer — sinon chaque envoi arrive deux fois dans
 * Envoyés, sans qu'aucune erreur ne le signale.
 */

global $db, $conf;

$root = dirname(dirname(dirname(__FILE__)));
require_once $root.'/class/mmimailsender.class.php';
require_once $root.'/lib/mmimail_multismtp.lib.php';

MmimailTestRun::group('multismtp — détection du dépôt concurrent (axe C)');

// On manipule la configuration en mémoire : ces tests ne doivent rien écrire.
$sauve = array(
	'imap' => isset($conf->global->MULTISMTP_IMAP_ENABLED) ? $conf->global->MULTISMTP_IMAP_ENABLED : null,
	'mod'  => isset($conf->multismtp) ? $conf->multismtp : null,
);

// C3 — multismtp éteint : à nous de déposer.
$conf->global->MULTISMTP_IMAP_ENABLED = 0;
MmimailTestRun::ok(!MmimailSender::multismtpDepositActive(),
	'C3 — dépôt de multismtp désactivé : nous déposons');

// C1 — multismtp actif avec dépôt : nous devons nous abstenir.
$conf->global->MULTISMTP_IMAP_ENABLED = 1;
if (isModEnabled('multismtp')) {
	MmimailTestRun::ok(MmimailSender::multismtpDepositActive(),
		'C1 — multismtp dépose : détecté, nous nous abstenons');
} else {
	MmimailTestRun::ok(!MmimailSender::multismtpDepositActive(),
		'C1 — module multismtp absent : rien à craindre même si la constante est à 1');
}

// Remise en l'état : un test qui laisse la configuration modifiée fait échouer
// les suivants de façon incompréhensible.
if ($sauve['imap'] === null) {
	unset($conf->global->MULTISMTP_IMAP_ENABLED);
} else {
	$conf->global->MULTISMTP_IMAP_ENABLED = $sauve['imap'];
}

MmimailTestRun::group('multismtp — le chiffrement du transport');

MmimailTestRun::same('tls', mmimailEncryptionFromFlags(0, 1),
	'starttls chez multismtp vaut « tls » chez nous (négocié après coup)');
MmimailTestRun::same('ssl', mmimailEncryptionFromFlags(1, 0),
	'tls chez multismtp vaut « ssl » chez nous (chiffré dès l\'ouverture)');
MmimailTestRun::same('tls', mmimailEncryptionFromFlags(1, 1),
	'les deux drapeaux : starttls l\'emporte');
MmimailTestRun::same('', mmimailEncryptionFromFlags(0, 0),
	'aucun drapeau : pas de chiffrement, et on ne l\'invente pas');

MmimailTestRun::group('multismtp — ce qui manque pour reprendre une ligne');

// Le serveur global suffit : c'est le montage réel, et le piège qui aurait fait
// conclure « rien n'est configuré » à qui n'aurait lu que la table.
$conf->global->MULTISMTP_IMAP_CONF_SERVER = 'imap.exemple-technique.fr';
$ligne = (object) array('email' => 'bruno@exemple-interne.fr', 'imap_server' => '',
	'smtp_server' => '', 'imap_pw' => 'x', 'smtp_pw' => '', 'statut' => 1);
MmimailTestRun::same(array(), mmimailMultismtpGaps($ligne),
	'une ligne sans serveur mais avec le serveur GLOBAL est complète');

$sansMdp = clone $ligne;
$sansMdp->imap_pw = '';
MmimailTestRun::ok(in_array('pas de mot de passe IMAP (le dépôt dans Envoyés sera impossible)',
	mmimailMultismtpGaps($sansMdp), true), 'sans mot de passe IMAP, le dépôt est impossible : signalé');

$sansEmail = clone $ligne;
$sansEmail->email = '';
MmimailTestRun::ok(in_array("l'utilisateur n'a pas d'adresse email dans Dolibarr",
	mmimailMultismtpGaps($sansEmail), true), 'sans adresse, le compte n\'aurait pas de sens : signalé');

$desactive = clone $ligne;
$desactive->statut = 0;
MmimailTestRun::ok(in_array('utilisateur désactivé dans Dolibarr',
	mmimailMultismtpGaps($desactive), true),
	'un utilisateur désactivé est écarté — ne pas collecter la boîte d\'un parti');

unset($conf->global->MULTISMTP_IMAP_CONF_SERVER);
$sansServeur = (object) array('email' => 'bruno@exemple-interne.fr', 'imap_server' => '',
	'smtp_server' => '', 'imap_pw' => 'x', 'smtp_pw' => '', 'statut' => 1);
MmimailTestRun::ok(in_array('pas de serveur IMAP, ni par utilisateur ni en configuration globale',
	mmimailMultismtpGaps($sansServeur), true),
	'aucun serveur nulle part : signalé, et distinctement du cas précédent');

MmimailTestRun::group('multismtp — on ne reconduit pas une connexion en clair');

// Le cas réel : multismtp en 143 sans TLS. Reprendre une configuration est
// l'occasion de la corriger, pas de figer son défaut.
$t = mmimailSecureImapTransport(143, 0);
MmimailTestRun::same(993, $t['port'], '143 en clair devient 993');
MmimailTestRun::same('ssl', $t['encryption'], 'et le transport devient ssl');
MmimailTestRun::ok(!empty($t['changed']), 'le changement est signalé, pas silencieux');

// Une configuration déjà chiffrée n'est pas touchée : son port est le bon.
$t2 = mmimailSecureImapTransport(143, 1);
MmimailTestRun::same('ssl', $t2['encryption'], 'un tls déjà posé est conservé');
MmimailTestRun::ok(empty($t2['changed']), 'et rien n\'est signalé comme changé');

// Le repli explicite, pour un serveur qui n'écouterait vraiment que 143.
$t3 = mmimailSecureImapTransport(143, 0, true);
MmimailTestRun::same(143, $t3['port'], '--keep-plaintext conserve le port 143');
MmimailTestRun::same('', $t3['encryption'], 'et l\'absence de chiffrement');
MmimailTestRun::ok(empty($t3['changed']), 'sans prétendre avoir changé quoi que ce soit');

// Port absent : on ne doit pas produire un port 0.
MmimailTestRun::same(993, mmimailSecureImapTransport(0, 0)['port'], 'port absent → 993');
MmimailTestRun::same(143, mmimailSecureImapTransport(0, 0, true)['port'],
	'port absent avec --keep-plaintext → 143, le défaut historique');

MmimailTestRun::group('droits — une boîte sans propriétaire n\'appartient à personne');

// Régression trouvée le 2026-12-07 : `fk_user_owner = 0` veut dire « aucun
// propriétaire » (boîte partagée), pas « propriétaire n° 0 ». Un utilisateur
// d'id 0 ne doit donc rien voir. Aucun compte réel ne porte l'id 0, mais le
// filtre affirmait le contraire de ce qu'il voulait dire.
$aclT = new MmimailAcl($db);
MmimailAcl::resetCache();
$anonyme = new User($db);
$anonyme->id = 0;
$anonyme->admin = 0;
$anonyme->rights = new stdClass();
MmimailTestRun::same(array(), $aclT->allowedAccounts($anonyme),
	'un utilisateur sans identifiant n\'a aucune boîte, même s\'il en existe une sans propriétaire');
MmimailTestRun::same(' AND 1 = 0', $aclT->sqlFilter($anonyme, 'l'),
	'et son filtre ne laisse rien passer');
MmimailAcl::resetCache();
