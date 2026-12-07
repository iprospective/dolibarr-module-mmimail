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
