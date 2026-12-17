<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/test/cases/headers8bit.test.php
 * \ingroup mmimail
 * \brief   En-têtes en 8 bits bruts et RFC 2047 : aucun caractère ne disparaît (RM4225).
 *
 * Le défaut : iconv_mime_decode() supprimait en silence tout octet non ASCII
 * d'un en-tête non encodé. « Devis demandé » était stocké « Devis demand »,
 * « Hélène Dupré » devenait « Hlne Dupr ». Les en-têtes 8 bits bruts sont
 * légaux (RFC 6532) et courants.
 *
 * Le remplaçant décode mot par mot : il doit tenir aussi bien qu'iconv les
 * cas du RFC 2047 — mots adjacents, mélange encodé/brut, langue RFC 2231 —, et
 * ne jamais faire échouer la collecte sur un mot mal formé.
 */

$root = dirname(dirname(dirname(__FILE__)));
require_once $root.'/class/mmimailparser.class.php';

$d = function ($v) {
	return MmimailParser::decodeMimeHeader($v);
};

MmimailTestRun::group('En-têtes : 8 bits bruts');

MmimailTestRun::same('Devis demandé', $d('Devis demandé'), 'UTF-8 brut : intact');
MmimailTestRun::same('Devis demandé', $d("Devis demand\xe9"), 'Latin-1 brut : converti, pas tronqué');
MmimailTestRun::same('Acompte 100 €', $d("Acompte 100 \x80"), 'Windows-1252 brut : le « € » (0x80) est reconnu');
MmimailTestRun::same('Réunion — 9h', $d('Réunion — 9h'), 'UTF-8 brut avec tiret cadratin');
MmimailTestRun::same('Simple ASCII', $d('Simple ASCII'), 'ASCII pur : inchangé');
MmimailTestRun::same('', $d(''), 'vide : vide');

MmimailTestRun::group('En-têtes : RFC 2047 (non-régression)');

MmimailTestRun::same('Devis demandé', $d('=?UTF-8?Q?Devis_demand=C3=A9?='), 'Q en UTF-8, « _ » vaut une espace');
MmimailTestRun::same('Hélène', $d('=?UTF-8?B?SMOpbMOobmU=?='), 'B en UTF-8');
MmimailTestRun::same('Devis demandé', $d('=?ISO-8859-1?Q?Devis_demand=E9?='), 'Q en ISO-8859-1');
MmimailTestRun::same('Devis demandé', $d('=?utf-8?q?Devis_demand=C3=A9?='), 'jeu et encodage en minuscules');
MmimailTestRun::same('Devis demandé', $d('=?UTF-8?Q?Devis_?= =?UTF-8?Q?demand=C3=A9?='),
	'deux mots ADJACENTS : le blanc qui les sépare ne compte pas (RFC 2047 § 6.2)');
MmimailTestRun::same('Re: Devis demandé', $d('=?UTF-8?Q?Re=3A?= Devis demandé'),
	'un mot encodé suivi de texte brut UTF-8 : les deux sont gardés, avec leur espace');
MmimailTestRun::same('Devis demandé (urgent)', $d('=?UTF-8?Q?Devis_demand=C3=A9?= (urgent)'), 'texte brut après un mot encodé');
MmimailTestRun::same('Devis demandé', $d('=?UTF-8*fr?Q?Devis_demand=C3=A9?='), 'langue RFC 2231 après le jeu de caractères');
MmimailTestRun::same('plan rénové.png', $d('=?UTF-8?Q?plan_r=C3=A9nov=C3=A9.png?='), 'nom de pièce jointe encodé');

MmimailTestRun::group('En-têtes : robustesse');

$odd = $d('=?X-INCONNU-42?Q?Devis_demand=E9?=');
MmimailTestRun::ok(is_string($odd) && strpos($odd, 'Devis demand') === 0, 'un jeu de caractères inconnu ne fait pas échouer : le texte reste lisible ('.$odd.')');
MmimailTestRun::same('Devis demandé', $d('=?UTF-8?Q?Devis_demand=E9?='),
	'un mot annoncé UTF-8 mais en Latin-1 est rattrapé, pas tronqué');
MmimailTestRun::ok(is_string($d('=?UTF-8?B?!!!pas du base64!!!?=')), 'un base64 invalide ne fait pas échouer');
MmimailTestRun::same('=?incomplet', $d('=?incomplet'), 'un début de mot encodé sans fin est laissé tel quel');

MmimailTestRun::group('En-têtes : de bout en bout');

$p = new MmimailParser();
$h = $p->parseHeaders("Subject: Devis demandé\r\nFrom: Hélène Dupré <helene@exemple.fr>\r\nTo: Zoé Müller <zoe@exemple.fr>\r\n\r\n");
MmimailTestRun::same('Devis demandé', $h['subject'], 'le sujet UTF-8 brut arrive intact dans la collecte');
MmimailTestRun::same('Hélène Dupré', $h['from_name'], 'le nom de l\'expéditeur aussi');
MmimailTestRun::same('Zoé Müller', isset($h['to'][0]['name']) ? $h['to'][0]['name'] : null, 'et celui du destinataire');
$h = $p->parseHeaders("Subject: =?UTF-8?Q?Devis_?=\r\n =?UTF-8?Q?demand=C3=A9?=\r\n\r\n");
MmimailTestRun::same('Devis demandé', $h['subject'], 'un sujet encodé replié sur deux lignes se recolle');
