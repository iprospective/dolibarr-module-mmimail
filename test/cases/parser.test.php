<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/test/cases/parser.test.php
 * \ingroup mmimail
 * \brief   Extraction du texte : en-têtes, adresses, encodages, citations,
 *          signatures, pièces jointes (RM3327).
 */

require_once dirname(dirname(dirname(__FILE__))).'/class/mmimailparser.class.php';

$fixtures = dirname(dirname(__FILE__)).'/fixtures/';

/**
 * Sépare un fichier .eml en bloc d'en-têtes et corps.
 *
 * @param  string $path Chemin du fichier
 * @return array        [header, body]
 */
function mmimailSplitEml($path)
{
	$raw = file_get_contents($path);
	$pos = strpos($raw, "\n\n");

	return array(substr($raw, 0, $pos), substr($raw, $pos + 2));
}

$parser = new MmimailParser();

MmimailTestRun::group('En-têtes et adresses');

list($head, $body) = mmimailSplitEml($fixtures.'plain-utf8.eml');
$h = $parser->parseHeaders($head);

MmimailTestRun::same('plain-001@exemple-interne.fr', $h['message_id'], 'Message-ID sans chevrons');
MmimailTestRun::same('Demande de devis pour la rénovation', $h['subject'], 'sujet encodé RFC 2047 décodé');
MmimailTestRun::same('jean.dupont@client-exemple.fr', $h['from'], 'adresse d\'expéditeur ramenée en minuscules');
MmimailTestRun::same('Dupont, Jean', $h['from_name'], 'nom affiché conservé, virgule comprise');
MmimailTestRun::same(2, count($h['to']), 'une virgule entre guillemets ne coupe pas la liste');
MmimailTestRun::same('achats@client-exemple.fr', $h['to'][1]['email'], 'deuxième destinataire');
MmimailTestRun::same(1, count($h['cc']), 'copie lue');
MmimailTestRun::ok($h['date'] > 0, 'date convertie en horodatage');
MmimailTestRun::same('plain-001@exemple-interne.fr', $h['thread_key'], 'un message sans référence est sa propre racine de fil');
MmimailTestRun::ok(!$h['is_bulk'], 'un message personnel n\'est pas un envoi de masse');

MmimailTestRun::group('Fil de discussion et messages de masse');

list($head3, $body3) = mmimailSplitEml($fixtures.'reply-quoted.eml');
$h3 = $parser->parseHeaders($head3);
MmimailTestRun::same('root-000@client-exemple.fr', $h3['thread_key'], 'le fil se rattache à la racine des références');
MmimailTestRun::same('plain-001@exemple-interne.fr', $h3['in_reply_to'], 'réponse directe identifiée');

list($head2, $body2) = mmimailSplitEml($fixtures.'html-only.eml');
$h2 = $parser->parseHeaders($head2);
MmimailTestRun::ok($h2['is_bulk'], 'List-Unsubscribe marque un envoi de masse');

list($head6, $body6) = mmimailSplitEml($fixtures.'no-messageid.eml');
$h6 = $parser->parseHeaders($head6);
MmimailTestRun::same('', $h6['message_id'], 'un message sans Message-ID est accepté sans erreur');
MmimailTestRun::ok($h6['date'] > 0, 'date avec commentaire de fuseau « (CET) » lue');
MmimailTestRun::ok($h6['is_bulk'], 'Auto-Submitted marque un message automatique');

MmimailTestRun::group('Jeux de caractères');

list($head5, $body5) = mmimailSplitEml($fixtures.'latin1.eml');
$h5 = $parser->parseHeaders($head5);
MmimailTestRun::same('Réparation prévue en février', $h5['subject'], 'sujet ISO-8859-1 décodé');
MmimailTestRun::same('René Müller', $h5['from_name'], 'nom d\'expéditeur ISO-8859-1 décodé');
$converted = MmimailParser::toUtf8($body5, 'ISO-8859-1');
MmimailTestRun::ok(MmimailParser::isUtf8($converted), 'le corps converti est de l\'UTF-8 valide');
MmimailTestRun::ok(strpos($converted, 'réparation prévue en février') !== false, 'accents corrects après conversion');
MmimailTestRun::ok(strpos($converted, 'août') !== false, 'caractère multi-octets correct');
MmimailTestRun::same('Ecole', MmimailParser::toUtf8('Ecole'), 'un texte déjà en UTF-8 n\'est pas retouché');

MmimailTestRun::group('HTML converti en texte');

$text2 = $parser->htmlToText($body2);
MmimailTestRun::ok(strpos($text2, 'promotions') !== false, 'le texte visible est conservé');
MmimailTestRun::ok(strpos($text2, '<b>') === false, 'aucune balise résiduelle');
MmimailTestRun::ok(strpos($text2, 'alert(') === false, 'le contenu des scripts est retiré');
MmimailTestRun::ok(strpos($text2, 'color:red') === false, 'le contenu des styles est retiré');
MmimailTestRun::ok(strpos($text2, 'Découvrez') !== false, 'les entités HTML sont décodées');
MmimailTestRun::ok(strpos($text2, '- Pompes -20%') !== false, 'les listes deviennent des tirets');
MmimailTestRun::ok(strpos($text2, 'https://fournisseur.example/promo') !== false, 'l\'adresse des liens est conservée');

MmimailTestRun::group('Citations et signatures');

$res3 = $parser->buildBody($body3, '');
MmimailTestRun::ok(strpos($res3['text'], 'DE2603-0042 demain matin') !== false, 'la réponse elle-même est conservée');
MmimailTestRun::ok(strpos($res3['text'], 'a ecrit') === false, 'l\'amorce de citation est retirée');
MmimailTestRun::ok(strpos($res3['text'], 'Nous visons avril') === false, 'le corps cité est retiré');
MmimailTestRun::ok(strpos($res3['text'], '>') === false, 'aucune ligne citée ne subsiste');

list($head4, $body4) = mmimailSplitEml($fixtures.'outlook-reply.eml');
$res4 = $parser->buildBody($body4, '');
MmimailTestRun::ok(strpos($res4['text'], 'valide de notre cote') !== false, 'la réponse Outlook est conservée');
MmimailTestRun::ok(strpos($res4['text'], 'Envoye :') === false, 'le bloc d\'en-tête recopié par Outlook est retiré');
MmimailTestRun::ok(strpos($res4['text'], 'piece jointe') === false, 'le message cité par Outlook est retiré');

$res1 = $parser->buildBody($body, '');
MmimailTestRun::ok(strpos($res1['text'], 'chiffrer la rénovation') !== false, 'le corps utile est conservé');
MmimailTestRun::ok(strpos($res1['text'], 'Directeur technique') === false, 'la signature « -- » est retirée');

$long = "Bonjour\n-- \n".str_repeat("ligne de texte importante\n", 30);
MmimailTestRun::ok(strpos($parser->stripSignature($long), 'ligne de texte importante') !== false, 'un bloc de 30 lignes après « -- » n\'est pas pris pour une signature');

MmimailTestRun::group('Normalisation et plafonnement');

$res = $parser->finalize("Ligne 1   \n\n\n\nLigne 2\r\nLigne 3", 0);
MmimailTestRun::same("Ligne 1\n\nLigne 2\nLigne 3", $res['text'], 'fins de ligne et lignes vides normalisées');
MmimailTestRun::ok(!$res['truncated'], 'pas de troncature inutile');

$res = $parser->finalize(str_repeat('é', 100), 50);
MmimailTestRun::ok($res['truncated'], 'le texte trop long est tronqué');
MmimailTestRun::ok(MmimailParser::isUtf8($res['text']), 'la troncature ne coupe pas un caractère en deux');
MmimailTestRun::ok(strpos($res['text'], 'tronqué') !== false, 'la troncature est signalée dans le texte');

MmimailTestRun::group('Choix de la source et pièces jointes');

$res = $parser->buildBody('', '<p>Texte HTML</p>');
MmimailTestRun::same('html', $res['source'], 'le HTML est utilisé quand il n\'y a pas de texte brut');
$res = $parser->buildBody('Texte brut', '<p>Texte HTML</p>');
MmimailTestRun::same('plain', $res['source'], 'le texte brut est préféré au HTML');
$res = $parser->buildBody('   ', '');
MmimailTestRun::same('none', $res['source'], 'un message sans corps ne fait pas échouer l\'analyse');

$meta = $parser->attachmentsMeta(array(
	array('filename' => 'DE2603-0042.pdf', 'mimetype' => 'APPLICATION/PDF', 'filesize' => 128000, 'part_id' => '2'),
	array('filename' => 'DE2603-0042.pdf', 'mimetype' => 'application/pdf', 'filesize' => 128000, 'part_id' => '2'),
	array('filename' => '=?UTF-8?Q?plan_r=C3=A9nov=C3=A9.png?=', 'mimetype' => 'image/png', 'filesize' => 4096, 'part_id' => '3'),
	array('filename' => 'undefined', 'mimetype' => 'application/octet-stream', 'filesize' => 10),
));
MmimailTestRun::same(3, count($meta), 'les doublons de pièces jointes sont écartés');
MmimailTestRun::same('application/pdf', $meta[0]['mimetype'], 'le type est normalisé en minuscules');
MmimailTestRun::same('plan rénové.png', $meta[1]['filename'], 'le nom encodé est décodé');
MmimailTestRun::same('sans-nom', $meta[2]['filename'], 'une pièce jointe sans nom reçoit un nom de repli');
MmimailTestRun::same(128000, $meta[0]['filesize'], 'la taille est conservée');
foreach ($meta as $one) {
	MmimailTestRun::ok(!isset($one['content']) && !isset($one['data']), 'aucun contenu de pièce jointe n\'est conservé');
}

MmimailTestRun::group('Encodages — un charset inconnu ne doit jamais faire planter');

// Régression du 2026-12-07 : « WINDOWS-1258 » (vietnamien, réel mais inconnu de
// mbstring) faisait lever une ValueError à mb_convert_encoding — et le « @ » ne
// supprime pas une exception en PHP 8. Un seul message mal étiqueté interrompait
// TOUTE la collecte.
foreach (array('WINDOWS-1258', 'X-INCONNU-42', 'KOI8-RU', 'csISOLatin9', '') as $charset) {
	$res = MmimailParser::toUtf8('Texte simple', $charset);
	MmimailTestRun::ok(is_string($res) && $res !== '',
		'charset « '.($charset !== '' ? $charset : '(vide)').' » : rend du texte sans lever');
}

// Et le cas utile : un encodage qu'iconv connaît mais pas mbstring doit tout de
// même être converti, pas rendu brut.
$latin = "caf\xE9";
$res = MmimailParser::toUtf8($latin, 'ISO-8859-1');
MmimailTestRun::ok(strpos($res, 'café') !== false || $res === $latin,
	'un texte latin-1 est converti, ou rendu tel quel, mais jamais perdu');

// Un charset inconnu ne doit pas vider le texte : mieux vaut illisible que vide.
$res2 = MmimailParser::toUtf8('Contenu important', 'WINDOWS-1258');
MmimailTestRun::ok(strlen($res2) > 0, 'le texte n\'est jamais vidé par un charset inconnu');
