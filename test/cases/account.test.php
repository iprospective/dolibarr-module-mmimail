<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/test/cases/account.test.php
 * \ingroup mmimail
 * \brief   Comptes de messagerie : validation, secrets, dossiers exclus,
 *          interrupteur de synchronisation, cycle de vie en base (RM3325).
 */

global $db, $user;

MmimailTestRun::group('Normalisation des noms de dossiers');

MmimailTestRun::same('prive', MmimailAccount::normalizeFolderName('Privé'), 'accent et casse retirés');
MmimailTestRun::same('personnel', MmimailAccount::normalizeFolderName('  Personnel '), 'espaces de bord retirés');

MmimailTestRun::group('Dossiers exclus de la collecte');

$account = new MmimailAccount($db);
$account->hierarchy_delimiter = '/';
$account->folders_excluded = 'personnel, Privé';

MmimailTestRun::ok($account->isFolderExcluded('Privé'), 'le dossier « Privé » est exclu');
MmimailTestRun::ok($account->isFolderExcluded('prive'), 'la variante sans accent est exclue');
MmimailTestRun::ok($account->isFolderExcluded('INBOX/Personnel/2025'), 'un sous-dossier de « Personnel » est exclu');
MmimailTestRun::ok(!$account->isFolderExcluded('INBOX'), 'la boîte de réception n\'est pas exclue');
MmimailTestRun::ok(!$account->isFolderExcluded('Clients privés'), 'un dossier dont le nom CONTIENT « privé » n\'est pas exclu');

$account->hierarchy_delimiter = '.';
MmimailTestRun::ok($account->isFolderExcluded('INBOX.Prive.2024'), 'séparateur « . » (Maildir++) pris en compte');

MmimailTestRun::group('Secrets');

$clear = 'mot-de-passe-ΓΘ-42!';
$cipher = MmimailAccount::encryptSecret($clear);
MmimailTestRun::ok($cipher !== $clear, 'le secret stocké diffère du secret en clair');
MmimailTestRun::same($clear, MmimailAccount::decryptSecret($cipher), 'déchiffrement fidèle');
MmimailTestRun::same('', MmimailAccount::encryptSecret(''), 'un secret vide reste vide');
MmimailTestRun::same('', MmimailAccount::decryptSecret(''), 'déchiffrer du vide ne produit pas de bruit');
MmimailTestRun::same('LOGIN user ***', MmimailConnector::scrubSecret('LOGIN user '.$clear, $clear), 'le secret est masqué dans les messages');

MmimailTestRun::group('Validation');

$a = new MmimailAccount($db);
MmimailTestRun::same(-1, $a->validate(), 'un compte vide est refusé');
$a->label = 'Pilote';
$a->email = 'pas-une-adresse';
MmimailTestRun::same(-1, $a->validate(), 'une adresse invalide est refusée');
$a->email = 'pilote@example.com';
MmimailTestRun::same(-1, $a->validate(), 'un hôte IMAP manquant est refusé');
$a->imap_host = 'imap.example.com';
$a->imap_login = 'pilote@example.com';
MmimailTestRun::same(1, $a->validate(), 'un compte complet est accepté');
$a->sync_state = 'nimporte-quoi';
MmimailTestRun::same(-1, $a->validate(), 'un état de synchronisation inconnu est refusé');

MmimailTestRun::group('Cycle de vie en base');

$acc = new MmimailAccount($db);
$acc->label = 'TEST-mmimail-'.dol_print_date(dol_now(), '%Y%m%d%H%M%S');
$acc->email = 'test-mmimail@example.com';
$acc->imap_host = 'imap.example.com';
$acc->imap_login = 'test-mmimail@example.com';
$acc->imap_password = 'secret-imap';
$acc->smtp_host = 'smtp.example.com';
$acc->smtp_login = 'test-mmimail@example.com';
$acc->smtp_password = 'secret-smtp';

$id = $acc->create($user);
MmimailTestRun::ok($id > 0, 'création du compte');

if ($id > 0) {
	$reloaded = new MmimailAccount($db);
	MmimailTestRun::same(1, $reloaded->fetch($id), 'relecture du compte');
	MmimailTestRun::same('secret-imap', $reloaded->imap_password, 'le mot de passe IMAP se relit en clair');
	MmimailTestRun::same('secret-smtp', $reloaded->smtp_password, 'le mot de passe SMTP se relit en clair');
	MmimailTestRun::same(MmimailAccount::STATE_DISABLED, $reloaded->sync_state, 'un compte neuf n\'est pas synchronisé par défaut');

	$sql = "SELECT imap_password FROM ".MAIN_DB_PREFIX."mmimail_account WHERE rowid = ".(int) $id;
	$resql = $db->query($sql);
	$stored = $resql ? $db->fetch_object($resql)->imap_password : '';
	MmimailTestRun::ok($stored !== 'secret-imap' && $stored !== '', 'le mot de passe est chiffré en base');

	$reloaded->imap_password = '';
	$reloaded->smtp_password = '';
	$reloaded->from_name = 'Pilote';
	MmimailTestRun::same(1, $reloaded->update($user), 'mise à jour sans toucher aux secrets');

	$check = new MmimailAccount($db);
	$check->fetch($id);
	MmimailTestRun::same('secret-imap', $check->imap_password, 'un secret laissé vide n\'écrase pas celui en base');
	MmimailTestRun::same('Pilote', $check->from_name, 'les autres champs sont bien mis à jour');

	MmimailTestRun::same(-1, $check->setSyncState('suspended', '', $user), 'suspendre sans motif est refusé');
	MmimailTestRun::same(1, $check->setSyncState('suspended', 'mot de passe refusé par le serveur', $user), 'suspension avec motif');
	MmimailTestRun::same(1, $check->setSyncState('active', '', $user), 'réactivation');

	$after = new MmimailAccount($db);
	$after->fetch($id);
	MmimailTestRun::same(MmimailAccount::STATE_ACTIVE, $after->sync_state, 'l\'état est persisté');
	MmimailTestRun::same(0, $after->error_count, 'la réactivation remet le compteur d\'erreurs à zéro');

	MmimailTestRun::same(1, $after->delete($user), 'suppression du compte');
	$gone = new MmimailAccount($db);
	MmimailTestRun::same(0, $gone->fetch($id), 'le compte a bien disparu');
}
