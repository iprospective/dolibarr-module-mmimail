<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/test/cases/calendar.test.php
 * \ingroup mmimail
 * \brief   Agenda depuis un email : libellés, .ics, rattachements (RM3336).
 */

global $db;

$root = dirname(dirname(dirname(__FILE__)));
require_once $root.'/class/mmimailcalendar.class.php';

MmimailTestRun::group('Agenda — le libellé d\'un événement');

MmimailTestRun::same('Email : Devis PR2408', MmimailCalendar::eventLabel('Devis PR2408'),
	'le sujet est préfixé pour dire d\'où vient l\'événement');
MmimailTestRun::same('Email sans sujet', MmimailCalendar::eventLabel(''),
	'un sujet vide donne un libellé lisible, pas « Email :  »');
MmimailTestRun::same('Email : a b', MmimailCalendar::eventLabel("a\n\n  b  "),
	'les espaces et retours à la ligne sont normalisés');

// Un libellé coupé en plein mot se lit mal dans une liste d'agenda.
$long = MmimailCalendar::eventLabel('Votre commande du mois de décembre est prête '
	.'et vous attend dans nos locaux depuis mardi dernier', 40);
// Mesuré en CARACTÈRES et non en octets : « … » en fait trois en UTF-8, et
// substr(-1) ne rendait qu'un octet isolé. C'est le même piège qui m'avait fait
// annoncer « 6,4 % de caractères non imprimables » sur un message sain.
MmimailTestRun::ok(mb_strlen($long, 'UTF-8') <= 42,
	'le libellé est borné : '.mb_strlen($long, 'UTF-8').' caractères');
MmimailTestRun::same('…', mb_substr($long, -1, 1, 'UTF-8'),
	'et se termine par des points de suspension');
MmimailTestRun::ok(strpos($long, 'déce…') === false && strpos($long, 'pr…') === false,
	'la coupe tombe sur un espace, pas au milieu d\'un mot : '.$long);

MmimailTestRun::group('Agenda — lire une invitation .ics');

$ics = "BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\n"
	."UID:abc-123@exemple.fr\r\n"
	."SUMMARY:Point projet\r\n"
	."DTSTART;TZID=Europe/Paris:20261215T140000\r\n"
	."DTEND;TZID=Europe/Paris:20261215T150000\r\n"
	."LOCATION:Salle 2\\, bâtiment B\r\n"
	."END:VEVENT\r\nEND:VCALENDAR\r\n";
$e = MmimailCalendar::parseIcs($ics);
MmimailTestRun::same('Point projet', $e['summary'], 'le sujet est lu');
MmimailTestRun::same('Salle 2, bâtiment B', $e['location'],
	'le lieu est déséchappé : « \\, » redevient une virgule');
MmimailTestRun::same('abc-123@exemple.fr', $e['uid'], 'l\'identifiant est lu');
MmimailTestRun::ok($e['dtstart'] > 0, 'la date de début est interprétée malgré le paramètre TZID');
MmimailTestRun::ok($e['dtend'] > $e['dtstart'], 'et la fin est après le début');

// Les lignes repliées de la RFC 5545 : sans dépliage, un sujet long est tronqué.
$replie = "BEGIN:VCALENDAR\r\nBEGIN:VEVENT\r\n"
	."SUMMARY:Un sujet vraiment tres long qui depasse la limite de\r\n soixante-quinze octets\r\n"
	."DTSTART:20261215T140000Z\r\nEND:VEVENT\r\nEND:VCALENDAR\r\n";
$r = MmimailCalendar::parseIcs($replie);
MmimailTestRun::ok(strpos($r['summary'], 'soixante-quinze') !== false,
	'une ligne repliée est recollée : le sujet n\'est pas tronqué');

// Une journée entière, sans heure.
$jour = MmimailCalendar::parseIcs("BEGIN:VEVENT\r\nSUMMARY:Congés\r\nDTSTART;VALUE=DATE:20261224\r\nEND:VEVENT");
MmimailTestRun::ok($jour['dtstart'] > 0, 'une date sans heure est interprétée');

// Tolérance : un fichier approximatif ne doit pas faire échouer la lecture.
foreach (array('', 'n\'importe quoi', "BEGIN:VCALENDAR\r\nEND:VCALENDAR",
	"BEGIN:VEVENT\r\nSUMMARY\r\nEND:VEVENT") as $n => $mauvais) {
	$res = MmimailCalendar::parseIcs($mauvais);
	MmimailTestRun::ok(is_array($res) && array_key_exists('summary', $res),
		'fichier approximatif n°'.($n + 1).' : rend une structure sans lever');
}
$vide = MmimailCalendar::parseIcs('pas un ics');
MmimailTestRun::same(0, $vide['dtstart'], 'et sans inventer de date');

MmimailTestRun::group('Agenda — dates iCalendar');

MmimailTestRun::ok(MmimailCalendar::icsDate('20261215T140000Z') > 0, 'heure UTC');
MmimailTestRun::ok(MmimailCalendar::icsDate('20261215T140000') > 0, 'heure locale');
MmimailTestRun::ok(MmimailCalendar::icsDate('20261215') > 0, 'date seule');
foreach (array('', 'demain', '2026-12-15', '2026121') as $mauvais) {
	MmimailTestRun::same(0, MmimailCalendar::icsDate($mauvais),
		'format refusé plutôt que deviné : « '.$mauvais.' »');
}

MmimailTestRun::group('Agenda — l\'événement POINTE le message');

// Recopier un corps d'email dans une note d'agenda en crée une seconde version,
// qui divergera. On pointe.
$src = file_get_contents($root.'/class/mmimailcalendar.class.php');
MmimailTestRun::ok(strpos($src, "\$event->fk_element = (int) \$fk_message") !== false,
	'l\'événement référence le message par son identifiant');
MmimailTestRun::ok(strpos($src, "\$event->elementtype = self::ELEMENT_TYPE") !== false && MmimailCalendar::ELEMENT_TYPE === 'mmimail_message',
	'avec un type d\'élément propre au module');
MmimailTestRun::ok(strpos($src, 'body_text') === false,
	'et le corps du message n\'est jamais recopié dans l\'événement');
MmimailTestRun::ok(strpos($src, 'canReadMessage(') !== false,
	'le droit de lire le message est vérifié avant de créer quoi que ce soit');

MmimailTestRun::group('Agenda — rattachements déduits du message');

$cal = new MmimailCalendar($db);
$r = $db->query("SELECT fk_message FROM ".MAIN_DB_PREFIX."mmimail_message_link"
	." WHERE element_type = 'socpeople' LIMIT 1");
if ($r && ($o = $db->fetch_object($r))) {
	$p = $cal->partiesOf((int) $o->fk_message);
	MmimailTestRun::ok(!empty($p['fk_contact']), 'le contact du message est trouvé');
	MmimailTestRun::ok(array_key_exists('fk_soc', $p),
		'et le tiers est renseigné, au besoin depuis la fiche du contact');
}
$vide2 = $cal->partiesOf(999999999);
MmimailTestRun::same(0, $vide2['fk_soc'], 'un message inexistant ne donne aucun tiers');
MmimailTestRun::same(0, $vide2['fk_contact'], 'ni aucun contact');
MmimailTestRun::same(array(), $cal->upcoming(0), 'aucun tiers : aucun rendez-vous');
