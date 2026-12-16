<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/test/cases/signature.test.php
 * \ingroup mmimail
 * \brief   Signatures multiples par compte et variables (RM3337).
 *
 * Ce qui est protégé :
 *   1. les variables sont remplacées depuis la fiche de l'utilisateur ;
 *   2. une ligne qui ne tenait qu'à des variables vides disparaît — pas de
 *      « Mobile : » orphelin dans un message ;
 *   3. une variable inconnue reste visible, pour être corrigée ;
 *   4. un compte qui a des signatures en a TOUJOURS exactement une par défaut,
 *      y compris après suppression de celle-ci.
 */

global $db, $user, $mysoc;

$root = dirname(dirname(dirname(__FILE__)));
require_once $root.'/class/mmimailsignature.class.php';
require_once $root.'/class/mmimailaccount.class.php';

$P = MAIN_DB_PREFIX;
$suffix = dol_print_date(dol_now(), '%Y%m%d%H%M%S').mt_rand(100, 999);
$tag = 'TESTsig'.$suffix;

// ── 1 à 3. Rendu ────────────────────────────────────────────────────────────

MmimailTestRun::group('Signatures : variables');

$vars = array('FULLNAME' => 'Jeanne Martin', 'FIRSTNAME' => 'Jeanne', 'LASTNAME' => 'Martin', 'JOB' => 'Gérante',
	'PHONE' => '01 02 03 04 05', 'MOBILE' => '', 'EMAIL' => 'jeanne@exemple.fr', 'COMPANY' => 'Exemple SARL');

$out = MmimailSignature::renderVariables("{FULLNAME}\n{JOB} — {COMPANY}\nTél. : {PHONE}\nMobile : {MOBILE}", $vars);
MmimailTestRun::same("Jeanne Martin\nGérante — Exemple SARL\nTél. : 01 02 03 04 05", $out,
	'les variables sont remplacées, et la ligne « Mobile : » sans mobile disparaît');
MmimailTestRun::same("Bonjour\n\nCordialement", MmimailSignature::renderVariables("Bonjour\n\nCordialement", $vars),
	'une ligne vide SANS variable est conservée : c\'est une mise en page voulue');
MmimailTestRun::same('Contact : {SKYPE}', MmimailSignature::renderVariables('Contact : {SKYPE}', $vars),
	'une variable inconnue reste visible, pour être corrigée');
MmimailTestRun::same('Jeanne Martin', MmimailSignature::renderVariables('{FIRSTNAME} {LASTNAME}', $vars), 'plusieurs variables sur une ligne');
MmimailTestRun::same("A\nB", MmimailSignature::renderVariables("A\r\n{MOBILE}\r\nB", $vars), 'les fins de ligne Windows sont normalisées');

$fake = new stdClass();
$fake->firstname = 'Jeanne';
$fake->lastname = 'Martin';
$fake->job = 'Gérante';
$fake->office_phone = '0102';
$fake->user_mobile = '';
$fake->email = 'j@ex.fr';
$soc = new stdClass();
$soc->name = 'Exemple SARL';
$v = MmimailSignature::variablesFor($fake, $soc);
MmimailTestRun::same('Jeanne Martin', $v['FULLNAME'], 'le nom complet est composé depuis la fiche');
MmimailTestRun::same('Exemple SARL', $v['COMPANY'], 'la société vient de la fiche société');
MmimailTestRun::same(MmimailSignature::VARIABLES, array_keys($v), 'toutes les variables annoncées sont fournies');

// ── 4. Une par défaut, toujours ─────────────────────────────────────────────

MmimailTestRun::group('Signatures : une par défaut par compte');

$account = new MmimailAccount($db);
$account->label = $tag;
$account->email = 'boite@'.$tag.'.example';
$account->imap_host = 'imap.example.com';
$account->imap_login = $account->email;
$accountId = $account->create($user);

$bad = new MmimailSignature($db);
$bad->fk_account = $accountId;
$bad->label = 'Vide';
$bad->content = '   ';
MmimailTestRun::same(-1, $bad->create($user), 'une signature vide est refusée');
MmimailTestRun::same('MMIMailSignatureErrContent', $bad->error, 'avec le motif');

$ids = array();
foreach (array('Formelle' => "{FULLNAME}\n{JOB}", 'Courte' => '{FIRSTNAME}', 'Anglais' => "{FULLNAME}\nPhone: {PHONE}") as $label => $content) {
	$s = new MmimailSignature($db);
	$s->fk_account = $accountId;
	$s->label = $label;
	$s->content = $content;
	$ids[$label] = $s->create($user);
}
MmimailTestRun::ok(min($ids) > 0, 'trois signatures créées');

/** Libellé de la signature par défaut, et nombre de signatures par défaut. */
function mmimailSigDefaults($db, $accountId)
{
	$n = (int) $db->fetch_object($db->query("SELECT COUNT(*) c FROM ".MAIN_DB_PREFIX."mmimail_signature WHERE fk_account = ".(int) $accountId." AND is_default = 1"))->c;
	$d = MmimailSignature::defaultFor($db, $accountId);

	return array($d ? $d->label : null, $n);
}
MmimailTestRun::same(array('Formelle', 1), mmimailSigDefaults($db, $accountId), 'la première créée est celle par défaut, et elle seule');

$courte = new MmimailSignature($db);
$courte->fetch($ids['Courte']);
$courte->makeDefault();
MmimailTestRun::same(array('Courte', 1), mmimailSigDefaults($db, $accountId), 'en désigner une autre retire ce rang à la précédente');

$s = new MmimailSignature($db);
$s->fk_account = $accountId;
$s->label = 'Nouvelle';
$s->content = '{EMAIL}';
$s->is_default = 1;
$s->create($user);
MmimailTestRun::same(array('Nouvelle', 1), mmimailSigDefaults($db, $accountId), 'créer une signature « par défaut » la désigne bien');

$s->delete();
$after = mmimailSigDefaults($db, $accountId);
MmimailTestRun::same(1, $after[1], 'SUPPRIMER la signature par défaut en désigne une autre : le compte en a toujours une');
MmimailTestRun::same(3, count(MmimailSignature::fetchForAccount($db, $accountId)), 'les trois autres restent');

$rendered = MmimailSignature::defaultFor($db, $accountId)->render($fake, $soc);
MmimailTestRun::ok($rendered !== '' && strpos($rendered, '{') === false, 'la signature par défaut se rend sans variable restante');

// ── Nettoyage ───────────────────────────────────────────────────────────────

$db->query("DELETE FROM ".$P."mmimail_signature WHERE fk_account = ".(int) $accountId);
$db->query("DELETE FROM ".$P."mmimail_account WHERE rowid = ".(int) $accountId);
