<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/test/cases/sender.test.php
 * \ingroup mmimail
 * \brief   Envois Dolibarr : choix du compte, paramètres SMTP, reconstitution
 *          du message, vidage de l'événement d'agenda (RM3346).
 */

global $db, $user, $conf;

$root = dirname(dirname(dirname(__FILE__)));
require_once $root.'/class/mmimailsender.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';

$suffix = dol_print_date(dol_now(), '%Y%m%d%H%M%S');

MmimailTestRun::group('Choix du compte d\'expédition');

$sender = new MmimailSender($db);

$owner = new User($db);
$owner->lastname = 'TESTSEND';
$owner->login = 'testsend-'.$suffix;
$ownerId = $owner->create($user);
$owner->fetch($ownerId);

$account = new MmimailAccount($db);
$account->label = 'SEND-'.$suffix;
$account->email = 'send-'.$suffix.'@example.com';
$account->imap_host = 'imap.example.com';
$account->imap_login = $account->email;
$account->imap_password = 'secret-imap';
$account->smtp_host = 'smtp.example.com';
$account->smtp_port = 465;
$account->smtp_encryption = 'ssl';
$account->smtp_login = $account->email;
$account->smtp_password = 'secret-smtp';
$account->from_name = 'Test Expéditeur';
$account->fk_user_owner = $ownerId;
$account->sync_state = MmimailAccount::STATE_ACTIVE;
$accountId = $account->create($user);

$found = $sender->accountFor($owner);
MmimailTestRun::ok($found !== null && $found->id === $accountId, 'le compte de l\'utilisateur est retenu pour ses envois');

$stranger = new User($db);
$stranger->lastname = 'TESTSEND2';
$stranger->login = 'testsend2-'.$suffix;
$strangerId = $stranger->create($user);
$stranger->fetch($strangerId);
MmimailTestRun::same(null, $sender->accountFor($stranger), 'un utilisateur sans compte n\'en emprunte pas un autre');

$conf->global->MMIMAIL_DEFAULT_SEND_ACCOUNT = (string) $accountId;
$fallback = $sender->accountFor($stranger);
MmimailTestRun::ok($fallback !== null && $fallback->id === $accountId, 'le compte d\'expédition désigné sert aux envois sans utilisateur');
MmimailTestRun::ok($sender->accountFor(null) !== null, 'un envoi automatique trouve aussi ce compte');

MmimailTestRun::group('Paramètres SMTP appliqués à l\'envoi');

$savedMode = getDolGlobalString('MAIN_MAIL_SENDMODE');
$savedServer = getDolGlobalString('MAIN_MAIL_SMTP_SERVER');
$savedFrom = getDolGlobalString('MAIN_MAIL_EMAIL_FROM');

$fakeMail = new stdClass();
$fakeMail->addr_from = '<no-reply@generique.fr>';
MmimailTestRun::same(1, $sender->applySmtp($account, $fakeMail), 'les paramètres du compte sont appliqués');
MmimailTestRun::same('smtp.example.com', getDolGlobalString('MAIN_MAIL_SMTP_SERVER'), 'le serveur SMTP est celui du compte');
MmimailTestRun::same('smtps', getDolGlobalString('MAIN_MAIL_SENDMODE'), 'l\'envoi passe en SMTP authentifié');
MmimailTestRun::same($account->email, getDolGlobalString('MAIN_MAIL_EMAIL_FROM'), 'l\'adresse d\'expédition est celle du compte');
MmimailTestRun::ok(strpos($fakeMail->addr_from, $account->email) !== false, 'l\'en-tête From est réécrit : le message ne part plus de l\'adresse générique');
MmimailTestRun::ok(strpos($fakeMail->addr_from, 'Test Expéditeur') !== false, 'le nom d\'expéditeur du compte est utilisé');

$noSmtp = new MmimailAccount($db);
$noSmtp->email = 'x@example.com';
MmimailTestRun::same(0, $sender->applySmtp($noSmtp, $fakeMail), 'un compte sans SMTP ne modifie rien');

// Remise en état de la configuration de l'instance.
$conf->global->MAIN_MAIL_SENDMODE = $savedMode;
$conf->global->MAIN_MAIL_SMTP_SERVER = $savedServer;
$conf->global->MAIN_MAIL_EMAIL_FROM = $savedFrom;

MmimailTestRun::group('Reconstitution du message envoyé');

// Mode mail() : en-têtes et corps séparés.
$mailMode = new stdClass();
$mailMode->headers = "From: a@b.fr\r\nTo: c@d.fr\r\nSubject: Test\r\n";
$mailMode->message = "Corps du message";
$raw = $sender->buildRawMessage($mailMode);
MmimailTestRun::ok(strpos($raw, 'Subject: Test') !== false, 'les en-têtes sont présents');
MmimailTestRun::ok(strpos($raw, "\r\n\r\nCorps du message") !== false, 'le corps est séparé des en-têtes par une ligne vide');

// Mode SMTP authentifié : la librairie interne rend le message.
class MmimailFakeSmtps
{
	/** @return string En-têtes */
	public function getHeader()
	{
		return "From: e@f.fr\r\nSubject: Depuis SMTP\r\n";
	}

	/** @return string Corps */
	public function getBodyContent()
	{
		return "Contenu SMTP";
	}
}
$smtpMode = new stdClass();
$smtpMode->smtps = new MmimailFakeSmtps();
$raw = $sender->buildRawMessage($smtpMode);
MmimailTestRun::ok(strpos($raw, 'Depuis SMTP') !== false && strpos($raw, 'Contenu SMTP') !== false, 'le mode SMTP authentifié est pris en charge');

$unknown = new stdClass();
MmimailTestRun::same('', $sender->buildRawMessage($unknown), 'un mode d\'envoi inattendu renvoie une chaîne vide, avec un motif');
MmimailTestRun::ok($sender->error !== '', 'et le motif est renseigné');

MmimailTestRun::group('Événement d\'agenda vidé de son contenu');

require_once DOL_DOCUMENT_ROOT.'/comm/action/class/actioncomm.class.php';
$event = new ActionComm($db);
$event->type_code = 'AC_OTH_AUTO';
$event->label = 'Envoi de test '.$suffix;
$event->datep = dol_now();
$event->percentage = -1;
$event->userownerid = $user->id;
$event->email_msgid = 'send-test-'.$suffix.'@example.com';
$event->note_private = 'Corps complet de l\'email, avec ses en-têtes recopiés';
$eventId = $event->create($user);

$msgTool = new MmimailMessage($db);
$headers = array('message_id' => $event->email_msgid, 'date' => dol_now(), 'subject' => 'Envoi de test',
	'from' => $account->email, 'from_name' => '', 'to' => array(), 'cc' => array(), 'bcc' => array(),
	'in_reply_to' => '', 'references' => array(), 'thread_key' => 'send-test', 'is_bulk' => false);
$data = array('headers' => $headers, 'body' => array('text' => 'corps', 'truncated' => false),
	'attachments' => array(), 'direction' => 'out', 'size' => 50);
$msgId = $msgTool->store($data, array('fk_account' => $accountId, 'folder' => 'Sent/2026',
	'uidvalidity' => 1, 'uid' => 1, 'flags' => array('\\Seen')));

MmimailTestRun::ok($eventId > 0 && $msgId > 0, 'événement d\'agenda et message indexé créés');
MmimailTestRun::same(1, $sender->stripActioncommContent($eventId, $msgId), 'le contenu de l\'événement est vidé');

$resql = $db->query("SELECT note, label, email_msgid FROM ".MAIN_DB_PREFIX."actioncomm WHERE id = ".(int) $eventId);
$row = $db->fetch_object($resql);
MmimailTestRun::ok(empty($row->note), 'la note de l\'événement est vide');
MmimailTestRun::ok(!empty($row->label), 'mais l\'événement existe toujours, avec son libellé');
MmimailTestRun::ok(!empty($row->email_msgid), 'et son identifiant de message, qui fait le lien');

$resql = $db->query("SELECT fk_actioncomm FROM ".MAIN_DB_PREFIX."mmimail_message WHERE rowid = ".(int) $msgId);
MmimailTestRun::same($eventId, (int) $db->fetch_object($resql)->fk_actioncomm, 'le message pointe l\'événement');

MmimailTestRun::same(0, $sender->stripActioncommContent(0, $msgId), 'sans événement, rien n\'est fait');

// Ménage
$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_location WHERE fk_message = ".(int) $msgId);
$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_body WHERE fk_message = ".(int) $msgId);
$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_message_link WHERE fk_message = ".(int) $msgId);
$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_message WHERE rowid = ".(int) $msgId);
$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_address WHERE email = '".$db->escape($account->email)."'");
$db->query("DELETE FROM ".MAIN_DB_PREFIX."actioncomm WHERE id = ".(int) $eventId);
$db->query("DELETE FROM ".MAIN_DB_PREFIX."const WHERE name = 'MMIMAIL_DEFAULT_SEND_ACCOUNT'");
$account->fetch($accountId);
$account->delete($user);
$owner->fetch($ownerId);
$owner->delete($user);
$stranger->fetch($strangerId);
$stranger->delete($user);
MmimailAddress::resetCache();
