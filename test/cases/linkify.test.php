<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/test/cases/linkify.test.php
 * \ingroup mmimail
 * \brief   Liens cliquables dans l'affichage des emails (RM4332).
 *
 * Un email en texte s'affichait sans un seul lien. Les adresses web et email
 * deviennent cliquables APRÈS l'échappement, qui reste le garde-fou : le texte
 * d'un email n'injecte jamais de balise.
 *
 * Ce qui est protégé :
 *   1. la ponctuation de la phrase reste hors du lien ;
 *   2. « &amp; », les accents et les parenthèses d'une URL en font partie ;
 *   3. seuls http, https, www. et les adresses deviennent des liens ;
 *   4. le texte échappé le reste (« <script> ») ;
 *   5. les liens d'un email HTML s'ouvrent dans un nouvel onglet, sans référent ;
 *   6. la vue et le webmail s'en servent.
 */

global $db;

$root = dirname(dirname(dirname(__FILE__)));
require_once $root.'/lib/mmimail_display.lib.php';

$L = function ($texte) {
	return mmimailLinkify(dol_escape_htmltag($texte, 0, 1));
};
$a = function ($url, $href = null) {
	return '<a href="'.($href === null ? $url : $href).'" target="_blank" rel="noopener noreferrer nofollow">'.$url.'</a>';
};

MmimailTestRun::group('Liens : adresses web');

MmimailTestRun::same('Voir '.$a('https://exemple.example/page').'.', $L('Voir https://exemple.example/page.'), 'le point final reste hors du lien');
MmimailTestRun::same('('.$a('https://exemple.example').')', $L('(https://exemple.example)'), 'entre parenthèses');
MmimailTestRun::same($a('https://fr.wikipedia.org/wiki/X_(Y)'), $L('https://fr.wikipedia.org/wiki/X_(Y)'), 'une parenthèse ouverte par l\'URL lui appartient');
MmimailTestRun::same($a('https://exemple.example/?a=1&amp;b=2'), $L('https://exemple.example/?a=1&b=2'), '« &amp; » fait partie de l\'URL');
MmimailTestRun::same('&laquo; '.$a('https://exemple.example').' &raquo;', $L('« https://exemple.example »'), 'guillemets français hors du lien');
MmimailTestRun::same('&lt;'.$a('https://exemple.example/x').'&gt;', $L('<https://exemple.example/x>'), 'entre chevrons');
MmimailTestRun::same($a('www.exemple.example', 'http://www.exemple.example').', merci', $L('www.exemple.example, merci'), 'www. complété en http://');
MmimailTestRun::same($a('https://exemple.example/caf&eacute;'), $L('https://exemple.example/café'), 'une lettre accentuée reste dans l\'URL');
MmimailTestRun::same('https:// seul', $L('https:// seul'), 'un préfixe seul n\'est pas un lien');
MmimailTestRun::same('Pas de lien ici.', $L('Pas de lien ici.'), 'sans adresse : texte inchangé');

MmimailTestRun::group('Liens : adresses email');

MmimailTestRun::same('Écrire à <a href="mailto:contact@exemple.example">contact@exemple.example</a>.',
	mmimailLinkify('Écrire à contact@exemple.example.'), 'adresse, point final hors du lien');
MmimailTestRun::same($a('https://exemple.example/?mail=a@b.example'), $L('https://exemple.example/?mail=a@b.example'),
	'une adresse DANS une URL ne fait pas un second lien');

MmimailTestRun::group('Liens : sûreté');

$s = $L('<script>alert(1)</script> https://exemple.example');
MmimailTestRun::ok(strpos($s, '<script>') === false && strpos($s, '&lt;script&gt;') !== false, 'le texte échappé le reste');
MmimailTestRun::same('javascript:alert(1)', $L('javascript:alert(1)'), 'javascript: n\'est jamais un lien');
MmimailTestRun::same('ftp://exemple.example', $L('ftp://exemple.example'), 'ni un autre protocole');
MmimailTestRun::ok(strpos($L('https://exemple.example/"onmouseover="x'), '"onmouseover') === false, 'un guillemet ne sort jamais de l\'attribut');

MmimailTestRun::group('Liens : emails HTML');

MmimailTestRun::same('<a href="https://exemple.example" target="_blank" rel="noopener noreferrer nofollow">x</a>',
	mmimailLinksNewTab('<a href="https://exemple.example" target="_self" rel="opener">x</a>'), 'nouvel onglet, sans référent, quoi qu\'en dise l\'email');
MmimailTestRun::same('<a name="haut">x</a>', mmimailLinksNewTab('<a name="haut">x</a>'), 'une ancre sans lien reste telle quelle');
MmimailTestRun::same('<abbr title="x">y</abbr>', mmimailLinksNewTab('<abbr title="x">y</abbr>'), 'une autre balise n\'est pas touchée');

MmimailTestRun::group('Liens : les pages');

$vue = file_get_contents($root.'/mmimail_view.php');
MmimailTestRun::ok(strpos($vue, 'mmimailLinkify(dol_escape_htmltag(MmimailParser::normalizeText($text), 0, 1))') !== false
	&& strpos($vue, 'mmimailLinksNewTab($html)') !== false, 'la vue : texte et HTML');
MmimailTestRun::ok(strpos(file_get_contents($root.'/mmimail_webmail.php'), 'mmimailLinkify(dol_escape_htmltag($corps, 0, 1))') !== false, 'le webmail');
