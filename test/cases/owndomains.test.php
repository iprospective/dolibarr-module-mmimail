<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/test/cases/owndomains.test.php
 * \ingroup mmimail
 * \brief   Les domaines de l'entreprise, déclarés dans la configuration (RM4272).
 *
 * La boîte en direct proposait de « déclarer pour un tiers » les domaines de
 * l'entreprise elle-même : rien ne disait lesquels étaient les nôtres.
 *
 * Ce qui est protégé :
 *   1. le réglage est lu et normalisé ; sous-domaines compris, jamais un simple suffixe ;
 *   2. un domaine de l'entreprise est refusé comme domaine de tiers, et n'en désigne aucun ;
 *   3. il n'est pas proposé « à déclarer » dans la boîte en direct ;
 *   4. une adresse de ces domaines n'est jamais un correspondant, et compte parmi les nôtres ;
 *   5. les domaines des boîtes collectées sont proposés (hors messageries publiques).
 */

global $db, $user, $conf;

$root = dirname(dirname(dirname(__FILE__)));
require_once $root.'/lib/mmimail_display.lib.php';
require_once $root.'/class/mmimaildomain.class.php';
require_once $root.'/class/mmimaillive.class.php';
require_once $root.'/class/mmimailaddress.class.php';
require_once $root.'/class/mmimailmessage.class.php';
require_once $root.'/class/mmimailaccount.class.php';
require_once $root.'/class/mmimailacl.class.php';

$P = MAIN_DB_PREFIX;
$tag = 'tstod'.dol_print_date(dol_now(), '%H%M%S').mt_rand(100, 999);
$avant = isset($conf->global->MMIMAIL_OWN_DOMAINS) ? $conf->global->MMIMAIL_OWN_DOMAINS : null;
$conf->global->MMIMAIL_OWN_DOMAINS = ' Entreprise-'.$tag.'.example ; filiale-'.$tag.'.example,,';
$own = 'entreprise-'.$tag.'.example';

MmimailTestRun::group('Domaines de l\'entreprise : le réglage');

MmimailTestRun::same(array($own, 'filiale-'.$tag.'.example'), MmimailDomain::ownDomains(), 'lu, normalisé (casse, espaces, séparateurs)');
MmimailTestRun::ok(MmimailDomain::isOwn($own), 'le domaine lui-même');
MmimailTestRun::ok(MmimailDomain::isOwn('mail.'.$own), 'un sous-domaine');
MmimailTestRun::ok(MmimailDomain::isOwn('Jean@MAIL.'.$own), 'une adresse, casse comprise');
MmimailTestRun::ok(!MmimailDomain::isOwn('pas'.$own), 'un simple suffixe n\'est PAS le domaine');
MmimailTestRun::ok(!MmimailDomain::isOwn('client@autre-'.$tag.'.example'), 'un autre domaine');

MmimailTestRun::group('Domaines de l\'entreprise : jamais pour un tiers');

$dom = new MmimailDomain($db);
MmimailTestRun::same(-1, $dom->add($user, 'www.'.$own, 1), 'refusé comme domaine de tiers');
MmimailTestRun::ok(strpos((string) $dom->error, 'entreprise') !== false, 'avec la raison');
$declares = array($own => array('fk_soc' => 7, 'with_subdomains' => true, 'collect' => true),
	'client-'.$tag.'.example' => array('fk_soc' => 8, 'with_subdomains' => true, 'collect' => true));
MmimailTestRun::same(0, MmimailDomain::resolve('x@'.$own, $declares), 'même déclaré avant le réglage, il ne désigne aucun tiers');
MmimailTestRun::same(8, MmimailDomain::resolve('x@client-'.$tag.'.example', $declares), 'les autres domaines déclarés fonctionnent');
$inconnus = MmimailLive::unknownByDomain(array(
	array('from' => 'collegue@'.$own), array('from' => 'collegue@mail.'.$own), array('from' => 'prospect@nouveau-'.$tag.'.example')));
MmimailTestRun::same(array('nouveau-'.$tag.'.example'), array_keys($inconnus), 'boîte en direct : nos domaines ne sont pas proposés à la déclaration');

MmimailTestRun::group('Domaines de l\'entreprise : toujours « nous »');

$account = new MmimailAccount($db);
$account->label = $tag;
$account->email = 'boite@'.$tag.'-boite.example';
$account->imap_host = 'imap.example.com';
$account->imap_login = $account->email;
$accountId = $account->create($user);
MmimailAcl::resetCache();
mmimailOwnEmails($db, true);
$msgTool = new MmimailMessage($db);
$h = array('message_id' => 'od-'.mt_rand().'@example.com', 'date' => dol_now(), 'subject' => $tag,
	'from' => $account->email, 'from_name' => '', 'to' => array(array('email' => 'collegue@'.$own, 'name' => ''), array('email' => 'client@client-'.$tag.'.example', 'name' => '')),
	'cc' => array(), 'bcc' => array(), 'in_reply_to' => '', 'references' => array(), 'thread_key' => 'od-'.$tag, 'is_bulk' => false);
$mid = (int) $msgTool->store(array('headers' => $h, 'body' => array('text' => 'x', 'truncated' => false), 'attachments' => array(), 'direction' => 'out', 'size' => 1),
	array('fk_account' => $accountId, 'folder' => 'Sent', 'uidvalidity' => 1, 'uid' => 9801, 'flags' => array()));
MmimailTestRun::same(array('client@client-'.$tag.'.example'), array_map(function ($c) {
	return $c['email'];
}, mmimailCorrespondents($db, $mid)), 'un collègue de nos domaines n\'est pas un correspondant');
$collegue = (int) $db->fetch_object($db->query("SELECT rowid FROM ".$P."mmimail_address WHERE email = 'collegue@".$db->escape($own)."'"))->rowid;
$internes = MmimailAddress::internalIds($db, true);
MmimailTestRun::ok(isset($internes[$collegue]), 'son adresse compte parmi les nôtres (côté « Commercial »)');
$sugg = $dom->suggestOwnDomains();
MmimailTestRun::ok(isset($sugg[$tag.'-boite.example']), 'le domaine d\'une boîte collectée est proposé');
MmimailTestRun::ok(!isset($sugg[$own]), 'pas un domaine déjà déclaré');
MmimailTestRun::ok(!isset($sugg['gmail.com']), 'jamais une messagerie publique');

$setup = file_get_contents($root.'/admin/setup.php');
MmimailTestRun::ok(strpos($setup, 'name="MMIMAIL_OWN_DOMAINS"') !== false && strpos($setup, "dolibarr_set_const(\$db, 'MMIMAIL_OWN_DOMAINS'") !== false,
	'la configuration porte le réglage et l\'enregistre');

// ── Nettoyage ───────────────────────────────────────────────────────────────

foreach (array('mmimail_message_link', 'mmimail_location', 'mmimail_recipient', 'mmimail_attachment', 'mmimail_body') as $t) {
	$db->query("DELETE FROM ".$P.$t." WHERE fk_message = ".$mid);
}
$db->query("DELETE FROM ".$P."mmimail_message WHERE rowid = ".$mid);
$db->query("DELETE FROM ".$P."mmimail_address WHERE email LIKE '%".$db->escape($tag)."%'");
$db->query("DELETE FROM ".$P."mmimail_account WHERE rowid = ".(int) $accountId);
if ($avant === null) {
	unset($conf->global->MMIMAIL_OWN_DOMAINS);
} else {
	$conf->global->MMIMAIL_OWN_DOMAINS = $avant;
}
MmimailAcl::resetCache();
MmimailAddress::internalIds($db, true);
mmimailOwnEmails($db, true);
