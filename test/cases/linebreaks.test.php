<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/test/cases/linebreaks.test.php
 * \ingroup mmimail
 * \brief   Plus de sauts de ligne en trop (RM4285).
 *
 * Les emails repris de l'agenda affichaient plusieurs lignes vides entre chaque
 * paragraphe : chaque <br> devenait un saut ET le retour à la ligne du source HTML
 * était gardé (« \n\r\n\n\r\n » entre deux paragraphes, 73 397 corps sur la recette).
 *
 * Ce qui est protégé :
 *   1. en HTML, un retour à la ligne du source est un espace ; un <br> fait UN saut ;
 *   2. un paragraphe (deux <br>, ou </p>) fait UNE ligne vide ;
 *   3. le contenu d'un <pre> et un texte brut (sans balise) gardent leurs sauts ;
 *   4. les corps déjà enregistrés s'affichent correctement (normalisation à l'affichage) ;
 *   5. la reprise de l'agenda normalise comme la collecte.
 */

$root = dirname(dirname(dirname(__FILE__)));
require_once $root.'/class/mmimailparser.class.php';

$p = new MmimailParser();
$conv = function ($html) use ($p) {
	return MmimailParser::normalizeText($p->htmlToText($html));
};

MmimailTestRun::group('Sauts de ligne : conversion du HTML');

MmimailTestRun::same("Cher Monsieur,\n\nSuite à notre conversation.", $conv("Cher Monsieur,<br>\r\n<br>\r\nSuite à notre conversation."),
	'deux <br> (cas de l\'email 82128) : UNE ligne vide, plus trois');
MmimailTestRun::same("ligne 1\nligne 2", $conv("ligne 1<br>\r\nligne 2"), 'un <br> : un saut, pas deux');
MmimailTestRun::same("Premier paragraphe.\n\nSecond.", $conv("<p>Premier\r\nparagraphe.</p>\r\n<p>Second.</p>"),
	'des paragraphes : une ligne vide ; un retour dans le source devient un espace');
MmimailTestRun::same("avant\ncode  indenté\n  suite\naprès", $conv("avant<pre>code  indenté\n  suite</pre>après"), 'un <pre> garde ses sauts');
MmimailTestRun::same("texte brut\nsur deux lignes", $conv("texte brut\r\nsur deux lignes"), 'un texte sans balise garde ses sauts');

MmimailTestRun::group('Sauts de ligne : corps déjà enregistrés');

MmimailTestRun::same("Cher Monsieur,\n\nSuite.", MmimailParser::normalizeText("Cher Monsieur,\n\r\n\n\r\nSuite."), 'la séquence stockée « \\n\\r\\n\\n\\r\\n » s\'affiche en une ligne vide');
MmimailTestRun::same("a\nb", MmimailParser::normalizeText("a   \r\nb  "), 'fins de ligne et espaces de fin normalisés');
MmimailTestRun::same("a\n\nb", MmimailParser::normalizeText("a\n\n\n\n\nb"), 'les lignes vides en cascade sont réduites à une');

MmimailTestRun::group('Sauts de ligne : les pages et la reprise');

MmimailTestRun::ok(strpos(file_get_contents($root.'/mmimail_view.php'), 'MmimailParser::normalizeText($text)') !== false, 'la vue complète normalise à l\'affichage');
MmimailTestRun::ok(strpos(file_get_contents($root.'/mmimail_webmail.php'), 'MmimailParser::normalizeText((string) $message->body_text)') !== false, 'le webmail aussi');
MmimailTestRun::ok(strpos(file_get_contents($root.'/class/mmimailagenda.class.php'), "MmimailParser::normalizeText(\$parser->htmlToText(\$get('note')))") !== false, 'la reprise de l\'agenda normalise comme la collecte');
