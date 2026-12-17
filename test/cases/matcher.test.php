<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/test/cases/matcher.test.php
 * \ingroup mmimail
 * \brief   Rattachement des emails aux fiches : liens d'adresses, multiplicité,
 *          rétroactivité, domaines (RM3328).
 */

global $db, $user, $conf;

$root = dirname(dirname(dirname(__FILE__)));
require_once $root.'/class/mmimailmatcher.class.php';
require_once $root.'/class/mmimailmessage.class.php';
require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
require_once DOL_DOCUMENT_ROOT.'/contact/class/contact.class.php';

MmimailTestRun::group('Domaines grand public');

MmimailTestRun::ok(MmimailMatcher::isPublicDomain('gmail.com'), 'gmail est un domaine grand public');
MmimailTestRun::ok(MmimailMatcher::isPublicDomain('ORANGE.FR'), 'la casse n\'a pas d\'importance');
MmimailTestRun::ok(!MmimailMatcher::isPublicDomain('client-exemple.fr'), 'un domaine d\'entreprise n\'est pas grand public');

MmimailTestRun::group('Rattachement aux fiches');

$suffix = dol_print_date(dol_now(), '%Y%m%d%H%M%S');
$matcher = new MmimailMatcher($db);
$addressTool = new MmimailAddress($db);
MmimailAddress::resetCache();

// Un tiers, deux contacts, dont un qui partage l'adresse générique du tiers.
$soc = new Societe($db);
$soc->name = 'TEST-mmimail-'.$suffix;
$soc->email = 'contact@test-mmimail-'.$suffix.'.fr';
$soc->client = 1;
$soc->status = 1;
// Cette instance exige un code client, avec une syntaxe imposée par son module
// de numérotation : -1 demande la génération automatique, comme le fait l'écran
// de création.
$soc->code_client = -1;

// Le test porte sur le rattachement, pas sur la comptabilité de l'instance (RM4226).
// La base de développement est configurée avec un module de numérotation
// comptable maison qui n'a jamais été versionné (il n'existe que sur la
// production) : Societe::create() échouait alors sur
// « ErrorAccountancyCodeNotDefined » et deux tests restaient rouges en
// permanence. On impose, EN MÉMOIRE seulement et le temps de la création, le
// module standard « panicum » du cœur, qui ne demande rien. La base n'est pas
// touchée.
$codecomptaBefore = getDolGlobalString('SOCIETE_CODECOMPTA_ADDON');
$conf->global->SOCIETE_CODECOMPTA_ADDON = 'mod_codecompta_panicum';
$socId = $soc->create($user);
$conf->global->SOCIETE_CODECOMPTA_ADDON = $codecomptaBefore;

// L'erreur de Dolibarr est souvent dans $error (singulier) et pas dans $errors :
// n'afficher que le pluriel donnait un message vide (« tiers de test créé — »).
$why = trim($soc->error.' '.implode(', ', (array) $soc->errors));
MmimailTestRun::ok($socId > 0, 'tiers de test créé'.($socId > 0 ? '' : ' — '.$why));

$c1 = new Contact($db);
$c1->lastname = 'Dupont';
$c1->firstname = 'Jean';
$c1->socid = $socId;
$c1->email = 'jean.dupont@test-mmimail-'.$suffix.'.fr';
$c1->statut = 1;
$c1Id = $c1->create($user);

$c2 = new Contact($db);
$c2->lastname = 'Accueil';
$c2->socid = $socId;
$c2->email = $soc->email; // même adresse que le tiers : multiplicité assumée
$c2->statut = 1;
$c2Id = $c2->create($user);
MmimailTestRun::ok($c1Id > 0 && $c2Id > 0, 'contacts de test créés');

// Messages collectés AVANT tout rattachement : c'est le cas réel du fonds
// historique, collecté avant que les fiches n'existent.
$msgTool = new MmimailMessage($db);
$account = new MmimailAccount($db);
$account->label = 'TEST-match-'.$suffix;
$account->email = 'pilote@example.com';
$account->imap_host = 'imap.example.com';
$account->imap_login = 'pilote@example.com';
$accountId = $account->create($user);

/**
 * Fabrique un message collecté.
 *
 * @param  MmimailMessage $msgTool   Outil d'écriture
 * @param  int            $accountId Compte
 * @param  string         $from      Expéditeur
 * @param  array          $to        Destinataires
 * @param  int            $uid       UID IMAP
 * @return int                       Identifiant du message
 */
function mmimailFakeMessage($msgTool, $accountId, $from, $to, $uid)
{
	$headers = array('message_id' => 'match-'.$uid.'-'.dol_now().'@example.com', 'date' => dol_now(),
		'subject' => 'Message de test '.$uid, 'from' => $from, 'from_name' => '',
		'to' => array_map(function ($e) {
			return array('email' => $e, 'name' => '');
		}, $to),
		'cc' => array(), 'bcc' => array(), 'in_reply_to' => '', 'references' => array(),
		'thread_key' => 'thread-'.$uid, 'is_bulk' => false);
	$data = array('headers' => $headers, 'body' => array('text' => 'corps', 'truncated' => false),
		'attachments' => array(), 'direction' => 'in', 'size' => 1000);

	return $msgTool->store($data, array('fk_account' => $accountId, 'folder' => 'INBOX',
		'uidvalidity' => 1, 'uid' => $uid, 'flags' => array()));
}

$domain = 'test-mmimail-'.$suffix.'.fr';
$m1 = mmimailFakeMessage($msgTool, $accountId, 'jean.dupont@'.$domain, array('pilote@example.com'), 101);
$m2 = mmimailFakeMessage($msgTool, $accountId, 'pilote@example.com', array('contact@'.$domain), 102);
$m3 = mmimailFakeMessage($msgTool, $accountId, 'inconnu@'.$domain, array('pilote@example.com'), 103);
$m4 = mmimailFakeMessage($msgTool, $accountId, 'quelquun@gmail.com', array('pilote@example.com'), 104);
MmimailTestRun::ok($m1 > 0 && $m2 > 0 && $m3 > 0 && $m4 > 0, 'quatre messages collectés');

/**
 * Compte les rattachements d'un message.
 *
 * @param  DoliDB $db           Base
 * @param  int    $fk_message   Message
 * @param  string $element_type Type d'élément
 * @param  int    $fk_element   Identifiant
 * @return int                  Nombre de liens
 */
function mmimailCountLinks($db, $fk_message, $element_type, $fk_element)
{
	$sql = "SELECT COUNT(*) as nb FROM ".MAIN_DB_PREFIX."mmimail_message_link";
	$sql .= " WHERE fk_message = ".(int) $fk_message." AND element_type = '".$db->escape($element_type)."'";
	$sql .= " AND fk_element = ".(int) $fk_element;
	$resql = $db->query($sql);

	return $resql ? (int) $db->fetch_object($resql)->nb : -1;
}

MmimailTestRun::same(0, mmimailCountLinks($db, $m1, 'socpeople', $c1Id), 'avant la moulinette, rien n\'est rattaché');

// Rattachement rétroactif, sans relire IMAP.
$matcher->syncElementAddresses('socpeople', $c1Id, array($c1->email));
$matcher->syncElementAddresses('socpeople', $c2Id, array($c2->email));
$matcher->syncElementAddresses('societe', $socId, array($soc->email));

MmimailTestRun::same(1, mmimailCountLinks($db, $m1, 'socpeople', $c1Id), 'le message de Jean rejoint sa fiche contact rétroactivement');
MmimailTestRun::same(1, mmimailCountLinks($db, $m2, 'societe', $socId), 'un message adressé au tiers rejoint le tiers');
MmimailTestRun::same(1, mmimailCountLinks($db, $m2, 'socpeople', $c2Id), 'la même adresse rattache AUSSI le contact qui la porte (multiplicité)');
MmimailTestRun::same(0, mmimailCountLinks($db, $m3, 'societe', $socId), 'une adresse inconnue ne rattache rien par simple ressemblance');

// Idempotence : rejouer ne doit pas dupliquer.
$matcher->rematchAll(0);
MmimailTestRun::same(1, mmimailCountLinks($db, $m1, 'socpeople', $c1Id), 'rejouer la moulinette ne duplique pas les rattachements');

MmimailTestRun::group('Rattachement par domaine');

$before = mmimailCountLinks($db, $m3, 'societe', $socId);
$matcher->matchByDomain(0);
MmimailTestRun::same(1, mmimailCountLinks($db, $m3, 'societe', $socId), 'une adresse inconnue chez un domaine d\'un seul tiers rattache ce tiers');
MmimailTestRun::same(0, mmimailCountLinks($db, $m4, 'societe', $socId), 'un domaine grand public ne rattache jamais');

MmimailTestRun::group('Changement d\'adresse sur une fiche');

$newEmail = 'j.dupont@'.$domain;
$matcher->syncElementAddresses('socpeople', $c1Id, array($newEmail));
MmimailTestRun::same(0, mmimailCountLinks($db, $m1, 'socpeople', $c1Id), 'les rattachements de l\'ancienne adresse disparaissent');

$m5 = mmimailFakeMessage($msgTool, $accountId, $newEmail, array('pilote@example.com'), 105);
$matcher->rematchElement('socpeople', $c1Id);
MmimailTestRun::same(1, mmimailCountLinks($db, $m5, 'socpeople', $c1Id), 'la nouvelle adresse rattache les messages correspondants');

MmimailTestRun::group('Lien posé à la main');

$sql = "INSERT INTO ".MAIN_DB_PREFIX."mmimail_message_link (fk_message, element_type, fk_element, matched_by, date_creation)";
$sql .= " VALUES (".(int) $m4.", 'societe', ".(int) $socId.", 'manuel', '".$db->idate(dol_now())."')";
$db->query($sql);
$matcher->purgeMessageLinks('societe', $socId);
MmimailTestRun::same(1, mmimailCountLinks($db, $m4, 'societe', $socId), 'un rattachement manuel survit au recalcul');

// Ménage
$ids = array($m1, $m2, $m3, $m4, $m5);
$in = implode(',', array_map('intval', $ids));
$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_message_link WHERE fk_message IN ($in)");
$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_location WHERE fk_message IN ($in)");
$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_recipient WHERE fk_message IN ($in)");
$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_body WHERE fk_message IN ($in)");
$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_message WHERE rowid IN ($in)");
$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_address_link WHERE element_type = 'socpeople' AND fk_element IN (".(int) $c1Id.", ".(int) $c2Id.")");
$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_address_link WHERE element_type = 'societe' AND fk_element = ".(int) $socId);
$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_address WHERE domain = '".$db->escape($domain)."' OR email = 'pilote@example.com' OR email = 'quelquun@gmail.com'");
$c1->delete($user);
$c2->delete($user);
$soc->delete($socId, $user);
$account->fetch($accountId);
$account->delete($user);
MmimailAddress::resetCache();
