<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/test/cases/sync.test.php
 * \ingroup mmimail
 * \brief   Collecte : structure MIME, adresses, sens du message, reprise (RM3326).
 */

global $db, $user;

$root = dirname(dirname(dirname(__FILE__)));
require_once $root.'/class/mmimailbodystructure.class.php';
require_once $root.'/class/mmimailaddress.class.php';
require_once $root.'/class/mmimailmessage.class.php';
require_once $root.'/class/mmimailsync.class.php';

MmimailTestRun::group('Analyse d\'une structure MIME brute');

// Structure réellement renvoyée par Dovecot pour un message « texte + PDF ».
// L'analyseur de la librairie IMAP la rendait à plat : le PDF finissait
// enregistré en text/plain et le corps disparaissait. On l'analyse nous-mêmes.
$rawStructure = '(("text" "plain" ("charset" "UTF-8" "format" "flowed") NIL NIL "8bit" 3365 66 NIL NIL NIL NIL)'
	.'("application" "pdf" ("name" "RIB SOCIETE.pdf") NIL NIL "base64" 16474 NIL '
	.'("attachment" ("filename" "RIB SOCIETE.pdf" "size" "12039")) NIL NIL) "mixed" ("boundary" "----=_Part_1") NIL NIL NIL)';

$parsed = MmimailBodystructure::parseRaw($rawStructure);
$parts = MmimailBodystructure::flatten($parsed);
MmimailTestRun::same(2, count($parts), 'les deux parties sont distinguees');
MmimailTestRun::same('text', $parts[0]['type'], 'la premiere partie est le texte');
MmimailTestRun::same('application', $parts[1]['type'], 'la seconde est la piece jointe');
MmimailTestRun::same('pdf', $parts[1]['subtype'], 'son sous-type est correct, et non plain');
MmimailTestRun::same('RIB SOCIETE.pdf', $parts[1]['filename'], 'son nom de fichier est lu');
MmimailTestRun::same('attachment', $parts[1]['disposition'], 'elle est marquee comme piece jointe');
MmimailTestRun::same('base64', $parts[1]['encoding'], 'son encodage est lu');

$body = MmimailBodystructure::pickBodyPart($parts);
MmimailTestRun::same('1', $body['part_id'], 'le corps est la partie texte, pas le PDF');
$att = MmimailBodystructure::attachments($parts, $body);
MmimailTestRun::same(1, count($att), 'une seule piece jointe');
MmimailTestRun::same('application/pdf', $att[0]['mimetype'], 'le type transmis au telechargement est celui du PDF');
MmimailTestRun::same('2', $att[0]['part_id'], 'et il pointe la bonne partie du message');

$withParen = '(("text" "plain" ("charset" "utf-8") NIL NIL "7bit" 10 1 NIL NIL NIL NIL)'
	.'("application" "pdf" ("name" "Devis (copie).pdf") NIL NIL "base64" 100 NIL '
	.'("attachment" ("filename" "Devis (copie).pdf")) NIL NIL) "mixed" ("boundary" "x") NIL NIL NIL)';
$parts = MmimailBodystructure::flatten(MmimailBodystructure::parseRaw($withParen));
MmimailTestRun::same('Devis (copie).pdf', $parts[1]['filename'], 'une parenthese dans un nom de fichier ne casse pas l analyse');
MmimailTestRun::same(2, count($parts), 'et la structure reste correcte');

MmimailTestRun::same(array(), MmimailBodystructure::parseRaw('pas une structure'), 'une structure illisible ne fait pas echouer la collecte');
MmimailTestRun::same(array(), MmimailBodystructure::parseRaw(''), 'une structure vide non plus');

MmimailTestRun::same('(("a" "b"))', MmimailProtocol::extractBalanced('(("a" "b")) reste'), 'la liste equilibree est extraite');
MmimailTestRun::same('("x)y")', MmimailProtocol::extractBalanced('("x)y") suite'), 'une parenthese entre guillemets ne ferme pas la liste');

MmimailTestRun::group('Structure MIME — message simple');

// text/plain seul : une seule partie, numérotée 1.
$simple = array('TEXT', 'PLAIN', array('CHARSET', 'utf-8'), null, null, '7BIT', 1234, 45);
$parts = MmimailBodystructure::flatten($simple);
MmimailTestRun::same(1, count($parts), 'une partie');
MmimailTestRun::same('1', $parts[0]['part_id'], 'la partie unique porte le numéro 1');
MmimailTestRun::same('text', $parts[0]['type'], 'type lu');
MmimailTestRun::same('utf-8', $parts[0]['params']['charset'], 'jeu de caractères lu');
$body = MmimailBodystructure::pickBodyPart($parts);
MmimailTestRun::same('1', $body['part_id'], 'le corps est la partie 1');
MmimailTestRun::same(0, count(MmimailBodystructure::attachments($parts, $body)), 'aucune pièce jointe');

MmimailTestRun::group('Structure MIME — multipart avec pièces jointes');

// multipart/mixed( multipart/alternative(plain, html), application/pdf, image/png inline )
$mixed = array(
	array(
		array('TEXT', 'PLAIN', array('CHARSET', 'utf-8'), null, null, 'QUOTED-PRINTABLE', 500, 20),
		array('TEXT', 'HTML', array('CHARSET', 'utf-8'), null, null, 'QUOTED-PRINTABLE', 900, 30),
		'ALTERNATIVE', array('BOUNDARY', 'inner'),
	),
	array('APPLICATION', 'PDF', array('NAME', 'DE2603-0042.pdf'), null, null, 'BASE64', 128000, null,
		array('ATTACHMENT', array('FILENAME', 'DE2603-0042.pdf'))),
	array('IMAGE', 'PNG', array('NAME', 'logo.png'), '<logo@x>', null, 'BASE64', 4096, null,
		array('INLINE', array('FILENAME', 'logo.png'))),
	'MIXED', array('BOUNDARY', 'frontier'),
);
$parts = MmimailBodystructure::flatten($mixed);
$ids = array();
foreach ($parts as $p) {
	$ids[] = $p['part_id'];
}
MmimailTestRun::same(4, count($parts), 'quatre parties terminales');
MmimailTestRun::same('1.1', $ids[0], 'la première alternative est numérotée 1.1');
MmimailTestRun::same('1.2', $ids[1], 'la seconde alternative est numérotée 1.2');
MmimailTestRun::same('2', $ids[2], 'la pièce jointe suit au premier niveau');

$body = MmimailBodystructure::pickBodyPart($parts);
MmimailTestRun::same('1.1', $body['part_id'], 'le texte brut est préféré au HTML');

$att = MmimailBodystructure::attachments($parts, $body);
MmimailTestRun::same(2, count($att), 'deux pièces jointes (le HTML alternatif n\'en est pas une)');
MmimailTestRun::same('DE2603-0042.pdf', $att[0]['filename'], 'nom de la pièce jointe');
MmimailTestRun::same('application/pdf', $att[0]['mimetype'], 'type de la pièce jointe');
MmimailTestRun::same(128000, $att[0]['filesize'], 'taille de la pièce jointe');
MmimailTestRun::same('logo.png', $att[1]['filename'], 'une image incorporée compte comme pièce jointe');

// Un .txt joint reste une pièce jointe, pas le corps du message.
$withTxt = array(
	array('TEXT', 'PLAIN', array('CHARSET', 'utf-8'), null, null, '7BIT', 100, 5),
	array('TEXT', 'PLAIN', array('NAME', 'notes.txt'), null, null, '7BIT', 900, 40,
		array('ATTACHMENT', array('FILENAME', 'notes.txt'))),
	'MIXED', array('BOUNDARY', 'b'),
);
$parts = MmimailBodystructure::flatten($withTxt);
$body = MmimailBodystructure::pickBodyPart($parts);
MmimailTestRun::same('1', $body['part_id'], 'un .txt joint n\'est pas pris pour le corps');
MmimailTestRun::same(1, count(MmimailBodystructure::attachments($parts, $body)), 'le .txt joint est compté en pièce jointe');

MmimailTestRun::group('Décodage des parties');

MmimailTestRun::same('Bonjour', MmimailBodystructure::decodePart(base64_encode('Bonjour'), 'BASE64'), 'base64 décodé');
MmimailTestRun::same("Réunion", MmimailBodystructure::decodePart("R=C3=A9union", 'quoted-printable'), 'quoted-printable décodé');
MmimailTestRun::same('texte', MmimailBodystructure::decodePart('texte', '7bit'), '7bit inchangé');
MmimailTestRun::same('pas du base64 !', MmimailBodystructure::decodePart('pas du base64 !', 'base64'), 'un base64 invalide ne fait pas perdre le contenu');

MmimailTestRun::group('Adresses');

MmimailTestRun::same('jean@x.fr', MmimailAddress::normalize('  <Jean@X.FR> '), 'normalisation : chevrons, espaces, casse');
MmimailTestRun::same('', MmimailAddress::normalize('pas-une-adresse'), 'une adresse sans arobase est refusée');
MmimailTestRun::same('', MmimailAddress::normalize('deux@@arobases.fr'), 'une adresse mal formée est refusée');
MmimailTestRun::same('client-exemple.fr', MmimailAddress::domainOf('jean@client-exemple.fr'), 'domaine extrait');
MmimailTestRun::ok(MmimailAddress::isGeneric('contact@x.fr'), 'contact@ est générique');
MmimailTestRun::ok(MmimailAddress::isGeneric('no-reply@x.fr'), 'no-reply@ est générique, tiret compris');
MmimailTestRun::ok(!MmimailAddress::isGeneric('jean.dupont@x.fr'), 'une adresse nominative n\'est pas générique');

$addr = new MmimailAddress($db);
MmimailAddress::resetCache();
$id1 = $addr->getOrCreate('TEST-Mmimail@Example.COM', 'Test');
$id2 = $addr->getOrCreate('test-mmimail@example.com', 'Test bis');
MmimailTestRun::ok($id1 > 0, 'adresse créée');
MmimailTestRun::same($id1, $id2, 'la même adresse en une autre casse ne crée pas de doublon');
MmimailTestRun::same(0, $addr->getOrCreate('nimportequoi', ''), 'une adresse invalide n\'est pas enregistrée');
$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_address WHERE rowid = ".(int) $id1);
MmimailAddress::resetCache();

MmimailTestRun::group('Collecte : sens du message et champs de FETCH');

$account = new MmimailAccount($db);
$account->email = 'bruno@exemple-interne.fr';
$account->folder_sent = 'Sent';
$account->hierarchy_delimiter = '/';
$sync = new MmimailSync($db);

$in = array('from' => 'client@example.com');
$out = array('from' => 'bruno@exemple-interne.fr');
MmimailTestRun::same('out', $sync->guessDirection($account, 'Sent', $in), 'le dossier Envoyés fait un message sortant');
MmimailTestRun::same('out', $sync->guessDirection($account, 'Sent/2024', $in), 'un sous-dossier des Envoyés aussi');
MmimailTestRun::same('in', $sync->guessDirection($account, 'INBOX/2024', $in), 'la réception fait un message entrant');
MmimailTestRun::same('out', $sync->guessDirection($account, 'INBOX', $out), 'un message dont on est l\'expéditeur est sortant');
MmimailTestRun::same('in', $sync->guessDirection($account, 'Sentinelle', $in), 'un dossier au nom voisin n\'est pas les Envoyés');

$fields = array('BODY[HEADER]' => 'X: 1', 'RFC822.SIZE' => '4096', 'FLAGS' => array('\\Seen'));
MmimailTestRun::same('X: 1', MmimailSync::fieldValue($fields, array('BODY.PEEK[HEADER]', 'BODY[HEADER]')), 'le serveur répond BODY[…] à une demande BODY.PEEK[…]');
MmimailTestRun::same('4096', MmimailSync::fieldValue($fields, array('RFC822.SIZE')), 'taille lue');
MmimailTestRun::same('', MmimailSync::fieldValue($fields, array('INEXISTANT')), 'un champ absent ne casse rien');

// Réponse désynchronisée : constatée en réel sur Dovecot quand BODYSTRUCTURE
// est demandé avec un item derrière lui et que la structure est imbriquée — des
// morceaux de structure deviennent des clés et l'en-tête revient vide. Le code
// ne doit pas prendre une clé parasite pour une valeur utile.
$broken = array('UID' => '3', 'FLAGS' => array(), 'BODYSTRUCTURE' => array('TEXT', 'PLAIN'),
	'alternative' => 'NIL', 'NIL' => '');
MmimailTestRun::same('', MmimailSync::fieldValue($broken, array('BODY[HEADER]', 'RFC822.HEADER')),
	'un en-tête absent d\'une réponse désynchronisée revient vide, sans emprunter une clé voisine');
MmimailTestRun::ok(is_array(MmimailSync::fieldValue($broken, array('BODYSTRUCTURE'))),
	'la structure reste lisible malgré les clés parasites');

MmimailTestRun::group('Identifiant de repli');

$a = MmimailMessage::fallbackMessageId('jean@x.fr', 1770000000, 'Sujet');
$b = MmimailMessage::fallbackMessageId('jean@x.fr', 1770000000, 'Sujet');
$c = MmimailMessage::fallbackMessageId('jean@x.fr', 1770000000, 'Autre sujet');
MmimailTestRun::same($a, $b, 'la clé de repli est stable');
MmimailTestRun::ok($a !== $c, 'deux messages différents ne se confondent pas');

MmimailTestRun::group('Enregistrement et emplacements');

$account2 = new MmimailAccount($db);
$account2->label = 'TEST-sync-'.dol_print_date(dol_now(), '%Y%m%d%H%M%S');
$account2->email = 'pilote@example.com';
$account2->imap_host = 'imap.example.com';
$account2->imap_login = 'pilote@example.com';
$account2->imap_password = 'x';
$accountId = $account2->create($user);

$headers = array('message_id' => 'test-sync-'.dol_now().'@example.com', 'date' => dol_now(), 'subject' => 'Sujet de test',
	'from' => 'client@example.com', 'from_name' => 'Client', 'to' => array(array('email' => 'pilote@example.com', 'name' => '')),
	'cc' => array(), 'bcc' => array(), 'in_reply_to' => '', 'references' => array(), 'thread_key' => 'test-thread', 'is_bulk' => false);
$data = array('headers' => $headers, 'body' => array('text' => 'Corps de test', 'truncated' => false),
	'attachments' => array(array('filename' => 'a.pdf', 'mimetype' => 'application/pdf', 'filesize' => 10, 'part_id' => '2')),
	'direction' => 'in', 'size' => 12345);

$msg = new MmimailMessage($db);
$id = $msg->store($data, array('fk_account' => $accountId, 'folder' => 'INBOX', 'uidvalidity' => 111, 'uid' => 7, 'flags' => array('\\Seen')));
MmimailTestRun::ok($id > 0, 'message enregistré');

$again = $msg->store($data, array('fk_account' => $accountId, 'folder' => 'INBOX', 'uidvalidity' => 111, 'uid' => 7, 'flags' => array()));
MmimailTestRun::same($id, $again, 'le même message n\'est pas dupliqué');

$second = $msg->store($data, array('fk_account' => $accountId, 'folder' => 'Archive', 'uidvalidity' => 222, 'uid' => 9, 'flags' => array()));
MmimailTestRun::same($id, $second, 'le même message vu ailleurs reste UN message');

$resql = $db->query("SELECT COUNT(*) as nb FROM ".MAIN_DB_PREFIX."mmimail_location WHERE fk_message = ".(int) $id);
MmimailTestRun::same(2, (int) $db->fetch_object($resql)->nb, 'mais il a deux emplacements');

$resql = $db->query("SELECT flag_seen FROM ".MAIN_DB_PREFIX."mmimail_location WHERE fk_message = ".(int) $id." AND folder = 'INBOX'");
MmimailTestRun::same(0, (int) $db->fetch_object($resql)->flag_seen, 'les drapeaux suivent le dernier état lu de CET emplacement');

$resql = $db->query("SELECT body_text FROM ".MAIN_DB_PREFIX."mmimail_body WHERE fk_message = ".(int) $id);
MmimailTestRun::same('Corps de test', $db->fetch_object($resql)->body_text, 'corps enregistré');

$resql = $db->query("SELECT COUNT(*) as nb FROM ".MAIN_DB_PREFIX."mmimail_attachment WHERE fk_message = ".(int) $id);
MmimailTestRun::same(1, (int) $db->fetch_object($resql)->nb, 'métadonnées de pièce jointe enregistrées');

$resql = $db->query("SELECT COUNT(*) as nb FROM ".MAIN_DB_PREFIX."mmimail_recipient WHERE fk_message = ".(int) $id);
MmimailTestRun::same(1, (int) $db->fetch_object($resql)->nb, 'destinataire enregistré');

MmimailTestRun::group('Reprise par dossier');

$sync2 = new MmimailSync($db);
$state = $sync2->fetchFolderState($accountId, 'INBOX');
MmimailTestRun::same(0, $state['last_uid'], 'un dossier jamais synchronisé repart de zéro');
$sync2->saveFolderState($accountId, 'INBOX', 111, 42, 100, '');
$state = $sync2->fetchFolderState($accountId, 'INBOX');
MmimailTestRun::same(42, $state['last_uid'], 'avancement enregistré');
MmimailTestRun::same(111, $state['uidvalidity'], 'UIDVALIDITY enregistré');
$sync2->saveFolderState($accountId, 'INBOX', 111, 77, 100, 'erreur de test');
$state = $sync2->fetchFolderState($accountId, 'INBOX');
MmimailTestRun::same(77, $state['last_uid'], 'avancement mis à jour, pas dupliqué');

// Ménage
$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_location WHERE fk_message = ".(int) $id);
$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_recipient WHERE fk_message = ".(int) $id);
$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_attachment WHERE fk_message = ".(int) $id);
$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_body WHERE fk_message = ".(int) $id);
$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_message WHERE rowid = ".(int) $id);
$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_address WHERE email IN ('client@example.com','pilote@example.com')");
$account2->fetch($accountId);
$account2->delete($user);
MmimailAddress::resetCache();

MmimailTestRun::group('Collecte — les dossiers virtuels sont des vues, pas des rangements');

// Constaté le 2026-12-07 sur la boîte de test : Dovecot expose « virtual.All »,
// sélectionnable, qui contient TOUS les messages. Le collecter créait un second
// emplacement par message — 5 messages, 10 emplacements, et le même courrier
// affiché deux fois.
MmimailTestRun::ok(MmimailSync::isVirtualFolder(array('\\HasNoChildren', '\\All')),
	'\\All désigne une vue « tous les messages » : ignorée');
MmimailTestRun::ok(MmimailSync::isVirtualFolder(array('\\HasNoChildren', '\\Flagged')),
	'\\Flagged désigne la vue des messages suivis : ignorée');
MmimailTestRun::ok(MmimailSync::isVirtualFolder(array('\\all')),
	'la casse des drapeaux ne contourne pas le filtre');

// Et surtout : les vrais dossiers ne doivent PAS être pris pour des vues.
MmimailTestRun::ok(!MmimailSync::isVirtualFolder(array('\\HasNoChildren')),
	'un dossier ordinaire est collecté');
MmimailTestRun::ok(!MmimailSync::isVirtualFolder(array('\\Sent', '\\HasNoChildren')),
	'Envoyés est un vrai dossier, pas une vue');
MmimailTestRun::ok(!MmimailSync::isVirtualFolder(array('\\Trash')),
	'la Corbeille aussi — sinon on perdrait de vue ce qui y est');
MmimailTestRun::ok(!MmimailSync::isVirtualFolder(array('\\Junk')), 'les Indésirables aussi');
MmimailTestRun::ok(!MmimailSync::isVirtualFolder(array()), 'un dossier sans drapeau est collecté');
MmimailTestRun::ok(!MmimailSync::isVirtualFolder(array('\\Archive', '\\HasChildren')),
	'Archive est un rangement, pas une vue');

MmimailTestRun::group('Collecte — les drapeaux changés ailleurs sont repris');

// La collecte incrémentale ne lit que les UID nouveaux. Un message lu depuis un
// téléphone ne produit AUCUN nouveau message : sans passe de rafraîchissement,
// il restait « non lu » dans l'index indéfiniment. Prouvé en réel le
// 2026-12-07 contre la boîte de test, dans les deux sens (pose et retrait).
$src = file_get_contents(dirname(dirname(dirname(__FILE__))).'/class/mmimailsync.class.php');
MmimailTestRun::ok(strpos($src, 'public function refreshFlags(') !== false,
	'la passe de rafraîchissement des drapeaux existe');

// Le piège qui l'avait rendue inopérante : syncFolder() rend la main AVANT la
// fin quand aucun message n'est nouveau — soit le cas le plus fréquent.
$posEmpty = strpos($src, 'if (empty($uids)) {');
$posFin = strrpos($src, '$this->refreshFlags(');
MmimailTestRun::ok($posEmpty !== false, 'syncFolder a bien un retour anticipé sans nouveau message');
$avant = substr($src, $posEmpty, 900);
MmimailTestRun::ok(strpos($avant, 'refreshFlags(') !== false,
	'et ce chemin-là rafraîchit AUSSI les drapeaux, sinon la passe ne sert à rien');
MmimailTestRun::ok(substr_count($src, '$this->refreshFlags(') >= 2,
	'les deux sorties de syncFolder passent par le rafraîchissement');
