<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/test/cases/agenda.test.php
 * \ingroup mmimail
 * \brief   Reprise des emails de l'agenda vers mmimail (RM3347).
 *
 * Deux choses à prouver, et la seconde est la plus importante :
 *   1. l'import reconstruit un message fidèle depuis un événement d'agenda ;
 *   2. la purge ne vide JAMAIS une note dont l'email n'est pas sûrement repris.
 *
 * 148 Mo de notes sont en jeu, et pour une partie d'entre elles l'agenda est le
 * seul exemplaire : une purge trop permissive perd la donnée sans retour.
 */

global $db, $user;

$root = dirname(dirname(dirname(__FILE__)));
require_once $root.'/class/mmimailagenda.class.php';

MmimailTestRun::group('Reprise de l\'agenda — règle de purge');

// La règle de sûreté, cas par cas. C'est elle qui protège les 148 Mo.
MmimailTestRun::ok(!MmimailAgenda::purgeIsSafe(500, 0, 0),
	'note pleine, AUCUN message en face : on ne touche à rien');
MmimailTestRun::ok(!MmimailAgenda::purgeIsSafe(500, 42, 0),
	'note pleine, message présent mais corps VIDE : on ne touche à rien');
MmimailTestRun::ok(MmimailAgenda::purgeIsSafe(500, 42, 480),
	'note pleine, message avec corps : on peut vider');
MmimailTestRun::ok(MmimailAgenda::purgeIsSafe(0, 42, 0),
	'note déjà vide et message présent : rien à perdre');
MmimailTestRun::ok(!MmimailAgenda::purgeIsSafe(0, 0, 0),
	'note vide SANS message : on ne touche pas — l\'événement n\'est pas repris');
MmimailTestRun::ok(MmimailAgenda::purgeIsSafe(500, 42, 1),
	'un corps plus court suffit : le texte est nettoyé à l\'import (HTML retiré)');

MmimailTestRun::group('Reprise de l\'agenda — types d\'objet');

// Dolibarr n'écrit pas les mêmes noms que nous : une traduction fausse
// rattacherait un email au mauvais document.
MmimailTestRun::same('propal', MmimailAgenda::normalizeElementType('propal'), 'propal');
MmimailTestRun::same('commande', MmimailAgenda::normalizeElementType('order'), 'order → commande');
MmimailTestRun::same('facture', MmimailAgenda::normalizeElementType('invoice'), 'invoice → facture');
MmimailTestRun::same('invoice_supplier', MmimailAgenda::normalizeElementType('facture_fourn'),
	'facture_fourn → invoice_supplier');
MmimailTestRun::same('order_supplier', MmimailAgenda::normalizeElementType('commande_fournisseur'),
	'commande_fournisseur → order_supplier');
MmimailTestRun::same('shipping', MmimailAgenda::normalizeElementType('expedition'), 'expedition → shipping');
MmimailTestRun::same('fichinter', MmimailAgenda::normalizeElementType('intervention'),
	'intervention → fichinter');
MmimailTestRun::same('societe', MmimailAgenda::normalizeElementType('thirdparty'), 'thirdparty → societe');
MmimailTestRun::same('socpeople', MmimailAgenda::normalizeElementType('contact'), 'contact → socpeople');
MmimailTestRun::same('propal', MmimailAgenda::normalizeElementType('PROPAL'), 'la casse n\'importe pas');
MmimailTestRun::same('propal', MmimailAgenda::normalizeElementType('propal@propal'),
	'le suffixe de module est ignoré');
MmimailTestRun::same('', MmimailAgenda::normalizeElementType('truc_inconnu'),
	'un type inconnu ne produit AUCUN lien — mieux vaut rien qu\'un lien faux');
MmimailTestRun::same('', MmimailAgenda::normalizeElementType(''), 'un type vide non plus');

MmimailTestRun::group('Reprise de l\'agenda — reconstruction du message');

$ev = array(
	'id' => 1234,
	'datep' => '2026-03-15 10:30:00',
	'label' => 'Envoi mail : Votre devis',
	'note' => '<p>Bonjour,</p><p>Veuillez trouver votre devis.</p><p>Cordialement</p>',
	'email_msgid' => '1768322878.phpmail-dolibarr-pro44283@exemple',
	'email_subject' => 'Votre proposition PR2602-000123',
	'email_from' => 'Claire <claire@exemple-interne.fr>',
	'email_sender' => '',
	'email_to' => 'Client <client@exemple.fr>, autre@exemple.fr',
	'email_tocc' => 'compta@exemple-interne.fr',
	'email_tobcc' => '',
	'fk_soc' => 77, 'fk_contact' => 88, 'fk_project' => 99,
	'fk_element' => 44283, 'elementtype' => 'propal',
);
$d = MmimailAgenda::buildData($ev);

MmimailTestRun::same('1768322878.phpmail-dolibarr-pro44283@exemple', $d['headers']['message_id'],
	'le Message-ID est repris tel quel');
MmimailTestRun::same('out', $d['direction'], 'un envoi de l\'ERP part toujours de nous');
MmimailTestRun::same('claire@exemple-interne.fr', $d['headers']['from'], 'l\'expéditeur est extrait');
MmimailTestRun::same('Claire', $d['headers']['from_name'], 'son nom d\'affichage aussi');
MmimailTestRun::same(2, count($d['headers']['to']), 'les deux destinataires sont lus');
MmimailTestRun::same('client@exemple.fr', $d['headers']['to'][0]['email'],
	'sous la forme {email, name} attendue par l\'enregistrement');
MmimailTestRun::same('Client', $d['headers']['to'][0]['name'], 'avec le nom');
MmimailTestRun::same(1, count($d['headers']['cc']), 'la copie est lue');
MmimailTestRun::same(array(), $d['headers']['bcc'], 'une copie cachée vide reste un tableau');
MmimailTestRun::same('Votre proposition PR2602-000123', $d['headers']['subject'],
	'le sujet de l\'email prime sur le libellé de l\'événement');
MmimailTestRun::same('pro44283', $d['headers']['trackid'],
	'le trackid se lit dans le Message-ID : le document sera retrouvé');
MmimailTestRun::ok($d['headers']['date'] > 0, 'la date est convertie en horodatage');
MmimailTestRun::ok(strpos($d['body']['text'], 'Veuillez trouver votre devis') !== false,
	'le corps est repris');
MmimailTestRun::ok(strpos($d['body']['text'], '<p>') === false,
	'le HTML est retiré — la note d\'agenda en contient toujours');
MmimailTestRun::same('actioncomm', $d['origin'], 'l\'origine est tracée');

// Sans sujet d'email, on retombe sur le libellé NETTOYÉ de son préfixe Dolibarr.
$ev2 = $ev;
$ev2['email_subject'] = '';
$d2 = MmimailAgenda::buildData($ev2);
MmimailTestRun::same('Votre devis', $d2['headers']['subject'],
	'sans sujet, le libellé sert, débarrassé de « Envoi mail : »');

// Un événement presque vide ne doit pas faire tomber la construction.
$d3 = MmimailAgenda::buildData(array('id' => 1, 'email_msgid' => 'x@y'));
MmimailTestRun::same('x@y', $d3['headers']['message_id'], 'un événement minimal passe');
MmimailTestRun::same(array(), $d3['headers']['to'], 'sans destinataire : tableau vide');
MmimailTestRun::same('', $d3['headers']['from'], 'sans expéditeur : chaîne vide');
MmimailTestRun::same('', $d3['body']['text'], 'sans note : corps vide');

// L'expéditeur peut n'être que dans email_sender.
$ev4 = $ev;
$ev4['email_from'] = '';
$ev4['email_sender'] = 'expediteur@exemple-interne.fr';
$d4 = MmimailAgenda::buildData($ev4);
MmimailTestRun::same('expediteur@exemple-interne.fr', $d4['headers']['from'],
	'à défaut de email_from, email_sender fait l\'expéditeur');

MmimailTestRun::group('Reprise de l\'agenda — isolation des emails');

$agenda = new MmimailAgenda($db);
$where = $agenda->whereEmails('a');
MmimailTestRun::ok(strpos($where, 'email_msgid') !== false,
	'les emails sont isolés par leur Message-ID, pas par le code d\'événement');
MmimailTestRun::ok(strpos($where, 'a.') === 0, 'la condition respecte l\'alias donné');

// Le relevé tourne sur la vraie base et rend des compteurs cohérents.
$s = $agenda->survey();
foreach (array('total', 'matched', 'to_import', 'imported', 'notes_bytes') as $k) {
	MmimailTestRun::ok(isset($s[$k]) && $s[$k] >= 0, 'le relevé porte « '.$k.' »');
}
MmimailTestRun::ok($s['to_import'] <= $s['total'],
	'le reste à importer ne dépasse jamais le total');
MmimailTestRun::ok($s['matched'] <= $s['total'],
	'les appariés non plus');

// Le relevé distingue les exemplaires FUSIONNÉS du reste à importer. Sans cette
// distinction, le compteur « à importer » ne tombait jamais à zéro sur ce parc
// (556 renvois du même document à quelques minutes), et la purge, qui refuse de
// tourner tant qu'il reste des emails non repris, était bloquée à vie.
MmimailTestRun::ok(isset($s['merged']), 'le relevé compte les exemplaires fusionnés à part');
MmimailTestRun::same($s['total'], $s['matched'] + $s['merged'] + $s['to_import'],
	'les trois compteurs couvrent exactement le total — aucun email ne se perd dans les comptes');

// La résolution d'un événement passe par le Message-ID, puis par l'empreinte.
$agenda2 = new MmimailAgenda($db);
MmimailTestRun::same(0, $agenda2->resolveMessageFor((object) array('email_msgid' => '')),
	'sans Message-ID, aucun message n\'est résolu');
MmimailTestRun::same(0, $agenda2->resolveMessageFor((object) array('email_msgid' => 'inexistant@nulle.part')),
	'un Message-ID inconnu ne résout rien — et ne fabrique pas de faux positif');

// La simulation ne doit RIEN écrire : on compare les compteurs avant/après.
$avant = $agenda->survey();
$r = $agenda->importBatch(3, true);
$apres = $agenda->survey();
MmimailTestRun::same($avant['matched'], $apres['matched'],
	'une simulation d\'import n\'écrit rien');
MmimailTestRun::ok($r['imported'] >= 0, 'et rend quand même ce qu\'elle aurait fait');

$avantP = $agenda->survey();
$rp = $agenda->purgeBatch(3, true);
$apresP = $agenda->survey();
MmimailTestRun::same($avantP['notes_bytes'], $apresP['notes_bytes'],
	'une simulation de purge ne vide aucune note');
MmimailTestRun::ok(isset($rp['freed_bytes']), 'et chiffre ce qu\'elle libérerait');

MmimailTestRun::group('Visibilité des messages sans emplacement');

// Le défaut qui a failli passer : avec un INNER JOIN sur les emplacements, les
// 74 051 messages repris de l'agenda devenaient invisibles pour TOUT LE MONDE,
// administrateur compris — ils n'appartiennent à aucune boîte IMAP. Le filtre
// doit les laisser passer, sans pour autant ouvrir le courrier des boîtes.
require_once $root.'/class/mmimailacl.class.php';
$acl = new MmimailAcl($db);

$admin = new User($db);
$admin->fetch(1);
$admin->getrights();
$f = $acl->sqlFilter($admin, 'l');
MmimailTestRun::ok(strpos($f, 'l.rowid IS NULL') !== false,
	'le filtre laisse passer les messages sans emplacement');
MmimailTestRun::ok(strpos($f, 'fk_account IN (') !== false,
	'et continue de borner les boîtes autorisées');

// Le même filtre, en refusant explicitement les sans-emplacement : utile au
// webmail, qui ne parle QUE de boîtes.
$f2 = $acl->sqlFilter($admin, 'l', false);
MmimailTestRun::ok(strpos($f2, 'IS NULL') === false,
	'on peut exiger un emplacement quand le contexte l\'impose (webmail)');

// Un utilisateur sans aucun droit ne voit rien, sans emplacement ou pas.
$nobody = new User($db);
$nobody->id = 0;
$nobody->admin = 0;
$nobody->rights = new stdClass();
$f3 = $acl->sqlFilter($nobody, 'l');
MmimailTestRun::same(' AND 1 = 0', $f3,
	'sans droit de lecture ET sans boîte : rien n\'est visible');

// Ce qui compte n'est pas la FORME de la requête mais son résultat : un message
// sans emplacement doit rester dans la liste. Ce test vérifiait d'abord la
// présence d'un « LEFT JOIN » — il est tombé dès que la requête est passée en
// EXISTS (RM3333), alors que le comportement était intact. Un test couplé à
// l'implémentation casse sur les bonnes nouvelles comme sur les mauvaises.
if ($sansEmplacement > 0) {
	$fw = mmimailListSql($db, $adminUser, array());
	$r = $db->query("SELECT COUNT(*) n".$fw." AND m.rowid = ".(int) $sansEmplacement);
	MmimailTestRun::same(1, (int) ($db->fetch_object($r)->n ?? 0),
		'un message sans emplacement est bien RENDU par la liste');
	$r = $db->query("SELECT COUNT(*) n".$fw." AND m.rowid = ".(int) $avecEmplacement);
	MmimailTestRun::same(1, (int) ($db->fetch_object($r)->n ?? 0),
		'et un message de boîte autorisée aussi');
}

MmimailTestRun::group('Agenda puis collecte : rattacher, pas dupliquer');

// Ce qui va arriver pour de vrai sur ~65 000 emails. Neuf comptes ont une
// configuration multismtp et déposent bien une copie dans leur dossier Sent
// (vérifié avec le demandeur le 2026-11-25) ; ces boîtes ne sont pas encore
// collectées. Quand elles le seront, la collecte retrouvera des emails DÉJÀ
// importés depuis l'agenda.
//
// Ce n'est pas un doublon à craindre mais une réconciliation à réussir : la
// copie déposée porte le MÊME Message-ID que celui enregistré dans l'agenda —
// CMailFile écrit `Message-ID: <$this->msgid>` et actions_sendmails stocke ce
// même `$mailfile->msgid` dans `actioncomm.email_msgid`. Le message doit donc
// gagner un emplacement, pas un jumeau. Et il y gagne son original relisible.

$suffixe = dol_print_date(dol_now(), '%Y%m%d%H%M%S').'-'.mt_rand(1000, 9999);
$msgid = time().'.phpmail-dolibarr-pro999999@test-'.$suffixe;

$evenement = array(
	'id' => 0,
	'datep' => dol_print_date(dol_now(), '%Y-%m-%d %H:%M:%S'),
	'label' => 'Envoi mail : Devis de test',
	'note' => '<p>Corps de test agenda puis collecte.</p>',
	'email_msgid' => $msgid,
	'email_subject' => 'Devis de test '.$suffixe,
	'email_from' => 'David <david@exemple-interne.fr>',
	'email_to' => 'Client Test <client-'.$suffixe.'@exemple.test>',
	'email_tocc' => '', 'email_tobcc' => '', 'email_sender' => '',
	'fk_soc' => 0, 'fk_contact' => 0, 'fk_project' => 0,
	'fk_element' => 0, 'elementtype' => '',
);

// 1. L'import depuis l'agenda : un message, aucun emplacement.
$data = MmimailAgenda::buildData($evenement);
$msg = new MmimailMessage($db);
$idAgenda = $msg->store($data, null);
MmimailTestRun::ok($idAgenda > 0, 'l\'email de l\'agenda est importé');

$r = $db->query("SELECT COUNT(*) n FROM ".MAIN_DB_PREFIX."mmimail_location WHERE fk_message = ".(int) $idAgenda);
MmimailTestRun::same(0, (int) $db->fetch_object($r)->n, 'et il n\'a aucun emplacement');

// 2. La collecte retrouve le même message dans le dossier Sent du commercial.
$compte = $db->query("SELECT rowid FROM ".MAIN_DB_PREFIX."mmimail_account LIMIT 1");
$fkCompte = ($o = $db->fetch_object($compte)) ? (int) $o->rowid : 0;
$emplacement = array('fk_account' => $fkCompte, 'folder' => 'Sent/'.date('Y'),
	'uidvalidity' => 1695196460, 'uid' => mt_rand(900000, 999999),
	'flags' => array('\\Seen'), 'state' => 'present');
$idCollecte = $msg->store($data, $emplacement);

MmimailTestRun::same($idAgenda, $idCollecte,
	'la collecte REJOINT le message importé — pas de second message');
$r = $db->query("SELECT COUNT(*) n FROM ".MAIN_DB_PREFIX."mmimail_message WHERE message_id = '".$db->escape($msgid)."'");
MmimailTestRun::same(1, (int) $db->fetch_object($r)->n, 'un seul message porte ce Message-ID');
$r = $db->query("SELECT COUNT(*) n FROM ".MAIN_DB_PREFIX."mmimail_location WHERE fk_message = ".(int) $idAgenda);
MmimailTestRun::same(1, (int) $db->fetch_object($r)->n,
	'il a maintenant son emplacement : l\'original devient relisible');

// 3. Un second passage de collecte ne crée rien de plus.
$idRejoue = $msg->store($data, $emplacement);
MmimailTestRun::same($idAgenda, $idRejoue, 'une collecte rejouée ne duplique rien');
$r = $db->query("SELECT COUNT(*) n FROM ".MAIN_DB_PREFIX."mmimail_location WHERE fk_message = ".(int) $idAgenda);
MmimailTestRun::same(1, (int) $db->fetch_object($r)->n, 'ni l\'emplacement');

// Ménage : ce cas écrit en base, il ne doit pas polluer les mesures du parc.
$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_location WHERE fk_message = ".(int) $idAgenda);
$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_recipient WHERE fk_message = ".(int) $idAgenda);
$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_body WHERE fk_message = ".(int) $idAgenda);
$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_message_link WHERE fk_message = ".(int) $idAgenda);
$db->query("DELETE FROM ".MAIN_DB_PREFIX."mmimail_message WHERE rowid = ".(int) $idAgenda);
$r = $db->query("SELECT COUNT(*) n FROM ".MAIN_DB_PREFIX."mmimail_message WHERE rowid = ".(int) $idAgenda);
MmimailTestRun::same(0, (int) $db->fetch_object($r)->n, 'le cas de test est nettoyé derrière lui');
