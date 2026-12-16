<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/test/cases/rules.test.php
 * \ingroup mmimail
 * \brief   Règles de tri : validation, évaluation, ordre, actions, simulation (RM3337).
 *
 * Ce qui est protégé, dans l'ordre :
 *   1. une règle sans condition ne correspond à RIEN (elle déplacerait tout) ;
 *   2. sur un compte en lecture seule, aucune action IMAP ne part — et le journal
 *      le dit, au lieu d'une règle qui ne fait rien en silence ;
 *   3. l'ordre décide : la première règle qui déplace gagne, et les suivantes
 *      ne déplacent pas un message déjà parti ;
 *   4. une règle en simulation ne touche à rien et journalise ce qu'elle ferait ;
 *   5. « exclure » empêche l'indexation, et seulement hors simulation ;
 *   6. la simulation sur l'existant ne modifie rien, pas même le journal.
 *
 * Les actions IMAP passent par un exécuteur FACTICE qui enregistre les appels :
 * on vérifie ce qui serait parti vers le serveur, sans serveur.
 */

global $db, $user;

$root = dirname(dirname(dirname(__FILE__)));
require_once $root.'/class/mmimailrule.class.php';
require_once $root.'/class/mmimailruleengine.class.php';
require_once $root.'/class/mmimailsync.class.php';
require_once $root.'/class/mmimailmessage.class.php';
require_once $root.'/class/mmimailaccount.class.php';

/**
 * Exécuteur IMAP factice : enregistre les appels.
 */
class MmimailRulesTestExecutor
{
	public $calls = array();
	public $error = '';
	public $fail = false;

	public function move($user, $fk_location, $folder)
	{
		$this->calls[] = array('move', (int) $fk_location, $folder);
		$this->error = $this->fail ? 'refus du serveur' : '';

		return $this->fail ? -1 : 1;
	}

	public function setFlag($user, $fk_location, $flag, $value)
	{
		$this->calls[] = array('flag', (int) $fk_location, $flag, (int) $value);

		return $this->fail ? -1 : 1;
	}
}

$P = MAIN_DB_PREFIX;
$suffix = dol_print_date(dol_now(), '%Y%m%d%H%M%S').mt_rand(100, 999);
$tag = 'TESTrule'.$suffix;

/**
 * Une règle en mémoire.
 */
function mmimailRulesMake($db, $label, $conditions, $actions, $extra = array())
{
	$r = new MmimailRule($db);
	$r->label = $label;
	$r->conditions = $conditions;
	$r->actions = $actions;
	foreach ($extra as $k => $v) {
		$r->$k = $v;
	}

	return $r;
}

// ── 1. Validation ───────────────────────────────────────────────────────────

MmimailTestRun::group('Règles : validation');

$facture = array(array('field' => 'subject', 'op' => 'contains', 'value' => 'facture'));
$r = mmimailRulesMake($db, 'x', array(), array(array('type' => 'mark_read')));
MmimailTestRun::ok(!$r->validate() && in_array('MMIMailRuleErrNoCondition', $r->errors, true),
	'une règle SANS condition est refusée');
$r = mmimailRulesMake($db, 'x', $facture, array());
MmimailTestRun::ok(!$r->validate() && in_array('MMIMailRuleErrNoAction', $r->errors, true), 'une règle sans action est refusée');
$r = mmimailRulesMake($db, 'x', $facture, array(array('type' => 'exclude'), array('type' => 'move', 'value' => 'X')));
MmimailTestRun::ok(!$r->validate() && in_array('MMIMailRuleErrExcludeAlone', $r->errors, true),
	'« exclure » ne se combine avec rien : un message exclu n\'a pas d\'emplacement à déplacer');
$r = mmimailRulesMake($db, 'x', $facture, array(array('type' => 'move', 'value' => 'A'), array('type' => 'move', 'value' => 'B')));
MmimailTestRun::ok(!$r->validate() && in_array('MMIMailRuleErrMoveTwice', $r->errors, true), 'deux déplacements dans une règle sont refusés');
$r = mmimailRulesMake($db, 'x', array(array('field' => 'subject', 'op' => 'contains', 'value' => '  ')), array(array('type' => 'mark_read')));
MmimailTestRun::ok(!$r->validate() && in_array('MMIMailRuleErrEmptyValue', $r->errors, true),
	'« contient » une valeur vide est refusé : ce serait une règle sans condition déguisée');
$r = mmimailRulesMake($db, 'x', $facture, array(array('type' => 'link', 'value' => 'facture:12')));
MmimailTestRun::ok(!$r->validate() && in_array('MMIMailRuleErrLinkTarget', $r->errors, true), 'une cible de rattachement hors liste est refusée');
$r = mmimailRulesMake($db, 'x', array(array('field' => 'subject', 'op' => 'regex', 'value' => '.*')), array(array('type' => 'mark_read')));
MmimailTestRun::ok(!$r->validate() && in_array('MMIMailRuleErrOperator', $r->errors, true), 'un opérateur inconnu est refusé');
$r = mmimailRulesMake($db, 'Factures', $facture, array(array('type' => 'move', 'value' => 'Factures'), array('type' => 'mark_read')));
MmimailTestRun::ok($r->validate(), 'une règle complète est acceptée');
MmimailTestRun::same(array('societe', 12), MmimailRule::parseLinkTarget('societe:12'), 'la cible « societe:12 » est lue');

// ── 2. Évaluation ───────────────────────────────────────────────────────────

MmimailTestRun::group('Règles : évaluation');

$facts = array('from' => 'Compta@Fournisseur.example', 'to' => array('moi@ici.example', 'equipe@ici.example'),
	'subject' => 'Votre FACTURE de décembre', 'folder' => 'INBOX', 'thirdparties' => array(7));

MmimailTestRun::ok(MmimailRule::textMatches('contains', 'Votre FACTURE', 'facture'), '« contient » ignore la casse');
MmimailTestRun::ok(MmimailRule::textMatches('equals', ' inbox ', 'INBOX'), '« égal » ignore la casse et les espaces de bord');
MmimailTestRun::ok(MmimailRule::textMatches('startswith', 'Re: devis', 're:'), '« commence par »');
MmimailTestRun::ok(MmimailRule::textMatches('endswith', 'compta@fournisseur.example', '@FOURNISSEUR.example'), '« finit par »');
MmimailTestRun::ok(MmimailRule::textMatches('contains', 'Décembre', 'décembre'), 'les accents sont comparés en UTF-8');

MmimailTestRun::ok(MmimailRule::conditionMatches(array('field' => 'to', 'op' => 'equals', 'value' => 'equipe@ici.example'), $facts),
	'un destinataire parmi plusieurs suffit');
MmimailTestRun::ok(!MmimailRule::conditionMatches(array('field' => 'to', 'op' => 'not_contains', 'value' => 'equipe'), $facts),
	'« ne contient pas » doit être vrai de TOUS les destinataires');
MmimailTestRun::ok(MmimailRule::conditionMatches(array('field' => 'thirdparty', 'op' => 'is', 'value' => '7'), $facts), '« rattaché au tiers 7 »');
MmimailTestRun::ok(MmimailRule::conditionMatches(array('field' => 'thirdparty', 'op' => 'linked'), $facts), '« rattaché à un tiers »');
MmimailTestRun::ok(!MmimailRule::conditionMatches(array('field' => 'thirdparty', 'op' => 'not_linked'), $facts), '« non rattaché » est faux ici');

$all = mmimailRulesMake($db, 'x', array($facture[0], array('field' => 'folder', 'op' => 'equals', 'value' => 'Sent')), array(), array('match_mode' => 'all'));
$any = mmimailRulesMake($db, 'x', array($facture[0], array('field' => 'folder', 'op' => 'equals', 'value' => 'Sent')), array(), array('match_mode' => 'any'));
MmimailTestRun::ok(!$all->matches($facts), 'mode « toutes » : une condition fausse suffit à écarter');
MmimailTestRun::ok($any->matches($facts), 'mode « au moins une » : une condition vraie suffit');
MmimailTestRun::ok(!mmimailRulesMake($db, 'x', array(), array())->matches($facts),
	'une règle sans condition ne correspond à RIEN, même si on la force en base');

// ── 3. Persistance et ordre ─────────────────────────────────────────────────

MmimailTestRun::group('Règles : persistance et ordre');

$ids = array();
foreach (array('A', 'B', 'C') as $l) {
	$r = mmimailRulesMake($db, $tag.'-'.$l, $facture, array(array('type' => 'mark_read')));
	$ids[$l] = $r->create($user);
}
MmimailTestRun::ok($ids['A'] > 0 && $ids['B'] > 0 && $ids['C'] > 0, 'trois règles créées');

/** Ordre des règles de ce test. */
function mmimailRulesOrder($db, $tag)
{
	$out = array();
	foreach (MmimailRule::fetchOrdered($db, false) as $r) {
		if (strpos($r->label, $tag.'-') === 0) {
			$out[] = substr($r->label, -1);
		}
	}

	return implode('', $out);
}
MmimailTestRun::same('ABC', mmimailRulesOrder($db, $tag), 'elles s\'appliquent dans l\'ordre de création');
$c = new MmimailRule($db);
$c->fetch($ids['C']);
MmimailTestRun::same(1, $c->shift(-1), 'C monte');
MmimailTestRun::same('ACB', mmimailRulesOrder($db, $tag), 'et passe avant B');
$a = new MmimailRule($db);
$a->fetch($ids['A']);
$a->shift(-1);
MmimailTestRun::same('ACB', mmimailRulesOrder($db, $tag), 'A est déjà en tête de ses voisines : il ne bouge pas sous elles');
$back = new MmimailRule($db);
$back->fetch($ids['B']);
MmimailTestRun::same(1, $back->fetch($ids['B']), 'relecture');
MmimailTestRun::same(array(array('field' => 'subject', 'op' => 'contains', 'value' => 'facture')), $back->conditions,
	'les conditions reviennent telles qu\'enregistrées');
foreach ($ids as $id) {
	$d = new MmimailRule($db);
	$d->fetch($id);
	$d->delete($user);
}

// ── 4. Le moteur, sur un vrai message indexé ────────────────────────────────

MmimailTestRun::group('Règles : application à la collecte');

$account = new MmimailAccount($db);
$account->label = $tag;
$account->email = 'boite@'.$tag.'.example';
$account->imap_host = 'imap.example.com';
$account->imap_login = $account->email;
$accountId = $account->create($user);
$account->fetch($accountId);

$msgTool = new MmimailMessage($db);
$headers = array('message_id' => 'rules-'.$suffix.'@example.com', 'date' => dol_now(),
	'subject' => 'Votre facture de décembre', 'from' => 'compta@fournisseur-'.$suffix.'.example', 'from_name' => '',
	'to' => array(array('email' => $account->email, 'name' => '')), 'cc' => array(), 'bcc' => array(),
	'in_reply_to' => '', 'references' => array(), 'thread_key' => 'rules-'.$suffix, 'is_bulk' => false);
$messageId = $msgTool->store(array('headers' => $headers, 'body' => array('text' => 'corps', 'truncated' => false),
	'attachments' => array(), 'direction' => 'in', 'size' => 1000),
	array('fk_account' => $accountId, 'folder' => 'INBOX', 'uidvalidity' => 1, 'uid' => 501, 'flags' => array()));
$locationId = (int) $db->fetch_object($db->query("SELECT rowid FROM ".$P."mmimail_location WHERE fk_message = ".(int) $messageId))->rowid;
MmimailTestRun::ok($messageId > 0 && $locationId > 0, 'un message indexé, avec son emplacement');

$r1 = mmimailRulesMake($db, $tag.'-1', $facture, array(array('type' => 'move', 'value' => 'Factures')), array('fk_account' => $accountId));
$r2 = mmimailRulesMake($db, $tag.'-2', $facture, array(array('type' => 'move', 'value' => 'Archives')), array('fk_account' => $accountId));
$r3 = mmimailRulesMake($db, $tag.'-3', $facture, array(array('type' => 'mark_read')), array('fk_account' => $accountId));
foreach (array($r1, $r2, $r3) as $r) {
	$r->create($user);
}

/** Journal de ce message : « action:résultat » dans l'ordre. */
function mmimailRulesLog($db, $messageId)
{
	$out = array();
	$res = $db->query("SELECT action, result, detail FROM ".MAIN_DB_PREFIX."mmimail_rule_log WHERE fk_message = ".(int) $messageId." ORDER BY rowid");
	while ($res && ($o = $db->fetch_object($res))) {
		$out[] = $o->action.':'.$o->result;
	}
	$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_rule_log WHERE fk_message = ".(int) $messageId);

	return $out;
}

// 4a. Lecture seule
$account->allow_write = 0;
$exec = new MmimailRulesTestExecutor();
$engine = new MmimailRuleEngine($db, $user);
$engine->executor = $exec;
$engine->applyToMessages($account, array($messageId));
MmimailTestRun::same(array(), $exec->calls, 'COMPTE EN LECTURE SEULE : aucune action ne part vers le serveur');
MmimailTestRun::same(array('move:skipped', 'move:skipped', 'mark_read:skipped'), mmimailRulesLog($db, $messageId),
	'et le journal le dit pour chaque règle, au lieu de se taire');

// 4b. Écriture autorisée : l'ordre décide
$account->allow_write = 1;
$exec = new MmimailRulesTestExecutor();
$engine = new MmimailRuleEngine($db, $user);
$engine->executor = $exec;
$done = $engine->applyToMessages($account, array($messageId));
MmimailTestRun::same(array(array('move', $locationId, 'Factures')), $exec->calls,
	'UN SEUL déplacement part : celui de la première règle, vers « Factures »');
MmimailTestRun::same(array('move:done', 'move:skipped', 'mark_read:skipped'), mmimailRulesLog($db, $messageId),
	'les règles suivantes ne touchent pas un message déjà parti, et le journal l\'indique');
MmimailTestRun::same(1, $done, 'une action exécutée');

// 4c. Simulation : la règle 1 ne fait rien, la 2 agit donc réellement
$r1->simulate = 1;
$r1->update($user);
$exec = new MmimailRulesTestExecutor();
$engine = new MmimailRuleEngine($db, $user);
$engine->executor = $exec;
$engine->applyToMessages($account, array($messageId));
MmimailTestRun::same(array(array('move', $locationId, 'Archives')), $exec->calls,
	'une règle EN SIMULATION ne déplace rien : c\'est la suivante qui agit');
MmimailTestRun::same(array('move:simulated', 'move:done', 'mark_read:skipped'), mmimailRulesLog($db, $messageId),
	'et le journal montre ce que la simulation aurait fait');
$r1->simulate = 0;
$r1->update($user);

// 4d. stop_processing
$r1->stop_processing = 1;
$r1->update($user);
$exec = new MmimailRulesTestExecutor();
$engine = new MmimailRuleEngine($db, $user);
$engine->executor = $exec;
$engine->applyToMessages($account, array($messageId));
MmimailTestRun::same(array('move:done'), mmimailRulesLog($db, $messageId), '« arrêter ici » : les règles suivantes ne sont même pas évaluées');

// 4e. Échec du serveur : journalisé en erreur
$exec = new MmimailRulesTestExecutor();
$exec->fail = true;
$engine = new MmimailRuleEngine($db, $user);
$engine->executor = $exec;
$engine->applyToMessages($account, array($messageId));
MmimailTestRun::same(array('move:error'), mmimailRulesLog($db, $messageId), 'un refus du serveur est journalisé en erreur');
MmimailTestRun::same(1, $engine->stats['errors'], 'et compté');

// 4f. Rattacher
foreach (array($r1, $r2, $r3) as $r) {
	$r->delete($user);
}
$socId = (int) $db->fetch_object($db->query("SELECT MIN(rowid) r FROM ".$P."societe"))->r;
$rl = mmimailRulesMake($db, $tag.'-link', $facture, array(array('type' => 'link', 'value' => 'societe:'.$socId)), array('fk_account' => $accountId));
$rl->create($user);
$account->allow_write = 0;
$engine = new MmimailRuleEngine($db, $user);
$engine->executor = new MmimailRulesTestExecutor();
$engine->applyToMessages($account, array($messageId));
$n = (int) $db->fetch_object($db->query("SELECT COUNT(*) c FROM ".$P."mmimail_message_link WHERE fk_message = ".(int) $messageId
	." AND element_type = 'societe' AND fk_element = ".$socId." AND matched_by = 'rule'"))->c;
MmimailTestRun::same(1, $n, '« rattacher » pose un lien au titre de la règle, même en lecture seule (ce n\'est pas une écriture IMAP)');
$engine->applyToMessages($account, array($messageId));
$n = (int) $db->fetch_object($db->query("SELECT COUNT(*) c FROM ".$P."mmimail_message_link WHERE fk_message = ".(int) $messageId
	." AND matched_by = 'rule'"))->c;
MmimailTestRun::same(1, $n, 'rejouer ne le duplique pas');
mmimailRulesLog($db, $messageId);
$rl->delete($user);

// ── 5. Exclure ──────────────────────────────────────────────────────────────

MmimailTestRun::group('Règles : exclusion de l\'index');

$spam = array(array('field' => 'from', 'op' => 'endswith', 'value' => '@spam-'.$suffix.'.example'));
$rx = mmimailRulesMake($db, $tag.'-excl', $spam, array(array('type' => 'exclude')), array('fk_account' => $accountId));
$rx->create($user);
$data = array('headers' => array('message_id' => 'spam-'.$suffix.'@x', 'subject' => 'Promo', 'from' => 'promo@spam-'.$suffix.'.example',
	'to' => array(array('email' => $account->email))));
$engine = new MmimailRuleEngine($db, $user);
$hit = $engine->exclusionFor($account, 'INBOX', $data);
MmimailTestRun::ok($hit !== null && (int) $hit->id === (int) $rx->id, 'le message est exclu par la règle');
$row = $db->fetch_object($db->query("SELECT fk_message, message_id, result FROM ".$P."mmimail_rule_log WHERE fk_rule = ".(int) $rx->id));
MmimailTestRun::ok($row && $row->fk_message === null && $row->message_id === 'spam-'.$suffix.'@x' && $row->result === 'done',
	'le journal garde son Message-ID, puisqu\'il n\'aura pas de ligne dans l\'index');
MmimailTestRun::ok($engine->exclusionFor($account, 'INBOX', array('headers' => array('from' => 'client@ailleurs.example'))) === null,
	'un autre expéditeur n\'est pas exclu');

$rx->simulate = 1;
$rx->update($user);
$engine = new MmimailRuleEngine($db, $user);
MmimailTestRun::ok($engine->exclusionFor($account, 'INBOX', $data) === null, 'EN SIMULATION, l\'exclusion n\'exclut pas');
MmimailTestRun::same(1, $engine->stats['simulated'], 'elle se contente de le journaliser');
$rx->simulate = 0;
$rx->update($user);

// Par la vraie collecte
$reflection = new ReflectionClass('MmimailProtocol');
$protocol = $reflection->newInstanceWithoutConstructor();
$account->collect_scope = 'all';
$sync = new MmimailSync($db);
$header = "From: <promo@spam-".$suffix.".example>\r\nTo: <".$account->email.">\r\nSubject: Promo\r\nMessage-ID: <spam2-".$suffix."@x>\r\nDate: ".date('r')."\r\n\r\n";
$res = $sync->storeOne($protocol, $account, 'INBOX', 1, 777, array('UID' => 777, 'FLAGS' => array(),
	'INTERNALDATE' => date('d-M-Y H:i:s O'), 'RFC822.SIZE' => 500, 'BODY.PEEK[HEADER]' => $header));
MmimailTestRun::same(0, $res, 'PAR LA COLLECTE : le message exclu n\'est pas enregistré');
MmimailTestRun::same(1, $sync->stats['excluded'], 'et le compte rendu de collecte le compte');
$n = (int) $db->fetch_object($db->query("SELECT COUNT(*) c FROM ".$P."mmimail_message WHERE message_id = 'spam2-".$suffix."@x'"))->c;
MmimailTestRun::same(0, $n, 'il n\'est pas dans l\'index');

// ── 6. Simulation sur l'existant ────────────────────────────────────────────

MmimailTestRun::group('Règles : simulation sur les derniers messages');

$probe = mmimailRulesMake($db, $tag.'-probe', $facture, array(array('type' => 'move', 'value' => 'Factures')), array('fk_account' => $accountId));
$logBefore = (int) $db->fetch_object($db->query("SELECT COUNT(*) c FROM ".$P."mmimail_rule_log"))->c;
$engine = new MmimailRuleEngine($db, $user);
$engine->executor = new MmimailRulesTestExecutor();
$sim = $engine->simulate($probe, 50);
MmimailTestRun::ok($sim['examined'] >= 1, 'la simulation examine les messages du compte ('.$sim['examined'].')');
$found = false;
foreach ($sim['matches'] as $m) {
	if ($m['id'] === (int) $messageId) {
		$found = true;
	}
}
MmimailTestRun::ok($found, 'elle liste le message qu\'elle déplacerait');
MmimailTestRun::same(array(), $engine->executor->calls, 'sans rien envoyer au serveur');
$logAfter = (int) $db->fetch_object($db->query("SELECT COUNT(*) c FROM ".$P."mmimail_rule_log"))->c;
MmimailTestRun::same($logBefore, $logAfter, 'ni écrire au journal : une simulation ne laisse aucune trace');

// ── 7. Les pages d'administration ──────────────────────────────────────────

MmimailTestRun::group('Règles et signatures : les pages');

require_once $root.'/lib/mmimail.lib.php';
foreach (array('admin/rules.php', 'admin/signatures.php', 'admin/maintenance.php') as $page) {
	$src = file_get_contents($root.'/'.$page);
	$csrf = strpos($src, "define('CSRFCHECK_WITH_TOKEN'");
	$load = strpos($src, 'main_load.inc.php');
	MmimailTestRun::ok($csrf !== false && $load !== false && $csrf < $load, $page.' : jeton CSRF déclaré AVANT le chargement du cœur');
	MmimailTestRun::ok(strpos($src, 'accessforbidden()') !== false, $page.' : accès refusé sans le droit d\'administration');
}
$tabs = array();
foreach (mmimailAdminPrepareHead() as $h) {
	$tabs[] = $h[2];
}
MmimailTestRun::same(array('accounts', 'rules', 'signatures', 'maintenance'), $tabs, 'les onglets de l\'administration, dans cet ordre');

// ── Nettoyage ───────────────────────────────────────────────────────────────

$res = $db->query("SELECT rowid FROM ".$P."mmimail_rule WHERE label LIKE '".$db->escape($tag)."%'");
$ruleIds = array();
while ($res && ($o = $db->fetch_object($res))) {
	$ruleIds[] = (int) $o->rowid;
}
if ($ruleIds) {
	$db->query("DELETE FROM ".$P."mmimail_rule_log WHERE fk_rule IN (".implode(',', $ruleIds).")");
	$db->query("DELETE FROM ".$P."mmimail_rule WHERE rowid IN (".implode(',', $ruleIds).")");
}
$res = $db->query("SELECT rowid FROM ".$P."mmimail_message WHERE message_id LIKE '%".$db->escape($suffix)."%'");
$mids = array();
while ($res && ($o = $db->fetch_object($res))) {
	$mids[] = (int) $o->rowid;
}
if ($mids) {
	$in = implode(',', $mids);
	foreach (array('mmimail_message_link', 'mmimail_location', 'mmimail_recipient', 'mmimail_attachment', 'mmimail_body') as $t) {
		$db->query("DELETE FROM ".$P.$t." WHERE fk_message IN (".$in.")");
	}
	$db->query("DELETE FROM ".$P."mmimail_rule_log WHERE fk_message IN (".$in.")");
	$db->query("DELETE FROM ".$P."mmimail_message WHERE rowid IN (".$in.")");
}
$db->query("DELETE FROM ".$P."mmimail_address WHERE email LIKE '%".$db->escape($suffix)."%'");
$db->query("DELETE FROM ".$P."mmimail_account WHERE rowid = ".(int) $accountId);
