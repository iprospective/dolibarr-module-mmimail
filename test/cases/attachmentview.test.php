<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/test/cases/attachmentview.test.php
 * \ingroup mmimail
 * \brief   Afficher une pièce jointe dans le navigateur, sans risque (RM4258).
 *
 * Ce qui est protégé :
 *   1. images matricielles, PDF et texte s'affichent ; SVG et HTML jamais ;
 *   2. un type générique (octet-stream) se décide par l'extension ;
 *   3. un nom dangereux l'emporte sur un type anodin (« x.html » en image/png) ;
 *   4. un contenu qui ne correspond pas au type annoncé est téléchargé ;
 *   5. le navigateur reçoit le type contrôlé, nosniff, et le bac à sable hors PDF ;
 *   6. les pages proposent « afficher » ET gardent le téléchargement.
 */

$root = dirname(dirname(dirname(__FILE__)));
require_once $root.'/class/mmimailattachmentview.class.php';

$png = "\x89PNG\r\n\x1a\n".str_repeat("\0", 16);
$jpg = "\xFF\xD8\xFF\xE0".str_repeat("\0", 16);
$gif = "GIF89a".str_repeat("\0", 10);
$webp = "RIFF\x10\0\0\0WEBPVP8 ";
$pdf = "%PDF-1.7\n%âãÏÓ\n";
$html = "<html><script>alert(document.cookie)</script></html>";

MmimailTestRun::group('Pièces jointes affichables : les types');

foreach (array(
	array('image/png', 'a.png', 'image/png'), array('IMAGE/JPEG; name="a.jpg"', 'a.jpg', 'image/jpeg'),
	array('image/jpg', 'a.jpg', 'image/jpeg'), array('image/pjpeg', 'a.jpg', 'image/jpeg'),
	array('image/gif', 'a.gif', 'image/gif'), array('image/webp', 'a.webp', 'image/webp'),
	array('application/pdf', 'devis.pdf', 'application/pdf'), array('application/x-pdf', 'devis.pdf', 'application/pdf'),
	array('text/plain', 'notes.txt', 'text/plain'), array('text/csv', 'export.csv', 'text/plain'),
	array('application/octet-stream', 'Devis.PDF', 'application/pdf'), array('', 'photo.jpeg', 'image/jpeg'),
	array('application/octet-stream', 'archive.zip', ''), array('image/svg+xml', 'logo.svg', ''),
	array('text/html', 'page.html', ''), array('application/octet-stream', 'logo.svg', ''),
	array('image/png', 'facture.html', ''), array('text/plain', 'piege.svg', ''),
	array('application/msword', 'lettre.doc', ''), array('application/javascript', 'x.js', ''),
) as $c) {
	MmimailTestRun::same($c[2], MmimailAttachmentView::canonicalType($c[0], $c[1]),
		'« '.$c[0].' » / '.$c[1].' → '.($c[2] === '' ? 'téléchargement' : $c[2]));
}

MmimailTestRun::group('Pièces jointes affichables : le contenu fait foi');

MmimailTestRun::same('image/png', MmimailAttachmentView::inlineType('image/png', 'a.png', $png), 'un vrai PNG s\'affiche');
MmimailTestRun::same('image/jpeg', MmimailAttachmentView::inlineType('image/jpeg', 'a.jpg', $jpg), 'un vrai JPEG s\'affiche');
MmimailTestRun::same('image/gif', MmimailAttachmentView::inlineType('image/gif', 'a.gif', $gif), 'un vrai GIF s\'affiche');
MmimailTestRun::same('image/webp', MmimailAttachmentView::inlineType('image/webp', 'a.webp', $webp), 'un vrai WebP s\'affiche');
MmimailTestRun::same('application/pdf', MmimailAttachmentView::inlineType('application/pdf', 'd.pdf', $pdf), 'un vrai PDF s\'affiche');
MmimailTestRun::same('application/pdf', MmimailAttachmentView::inlineType('application/pdf', 'd.pdf', "\r\n".$pdf), 'un PDF précédé de quelques octets s\'affiche');
MmimailTestRun::same('text/plain', MmimailAttachmentView::inlineType('text/plain', 'n.txt', "Bonjour\nà demain"), 'du texte s\'affiche');
MmimailTestRun::same('', MmimailAttachmentView::inlineType('image/png', 'a.png', $html), 'du HTML déguisé en PNG est téléchargé');
MmimailTestRun::same('', MmimailAttachmentView::inlineType('application/pdf', 'd.pdf', $png), 'une image déguisée en PDF est téléchargée');
MmimailTestRun::same('', MmimailAttachmentView::inlineType('text/plain', 'n.txt', $png), 'un binaire déguisé en texte est téléchargé');
MmimailTestRun::same('', MmimailAttachmentView::inlineType('image/png', 'a.png', ''), 'un contenu vide est téléchargé');
MmimailTestRun::same('', MmimailAttachmentView::inlineType('image/svg+xml', 'a.svg', '<svg/>'), 'un SVG est téléchargé');

MmimailTestRun::group('Pièces jointes affichables : les en-têtes');

$h = MmimailAttachmentView::inlineHeaders('image/png', 'a.png', $png);
MmimailTestRun::ok(in_array('Content-Type: image/png', $h, true), 'le type envoyé est le type contrôlé');
MmimailTestRun::ok(in_array('Content-Disposition: inline; filename="a.png"', $h, true), 'affichage, pas téléchargement');
MmimailTestRun::ok(in_array('X-Content-Type-Options: nosniff', $h, true), 'le navigateur ne devine pas le type');
MmimailTestRun::ok(count(preg_grep('/^Content-Security-Policy: sandbox/', $h)) === 1, 'une image s\'ouvre en bac à sable');
$h = MmimailAttachmentView::inlineHeaders('application/pdf', 'd.pdf', $pdf);
MmimailTestRun::ok(count(preg_grep('/^Content-Security-Policy/', $h)) === 0 && in_array('X-Content-Type-Options: nosniff', $h, true),
	'le PDF garde nosniff, sans bac à sable (que certains lecteurs refusent)');
MmimailTestRun::ok(in_array('Content-Type: text/plain; charset=utf-8', MmimailAttachmentView::inlineHeaders('text/plain', 'n.txt', 'é'), true),
	'texte UTF-8 annoncé comme tel');
MmimailTestRun::ok(in_array('Content-Type: text/plain; charset=windows-1252', MmimailAttachmentView::inlineHeaders('text/plain', 'n.txt', "\xE9t\xE9"), true),
	'texte non UTF-8 annoncé en windows-1252, sans caractères cassés');

MmimailTestRun::group('Pièces jointes affichables : les pages');

$lib = file_get_contents($root.'/lib/mmimail_display.lib.php');
$view = file_get_contents($root.'/mmimail_view.php');
$fetch = file_get_contents($root.'/class/mmimailfetcher.class.php');
$dlp = file_get_contents($root.'/mmimail_attachment.php');
MmimailTestRun::ok(strpos($lib, "'&inline=1\" target=\"_blank\" rel=\"noopener\"") !== false, 'webmail : le nom ouvre l\'affichage dans un nouvel onglet');
MmimailTestRun::ok(strpos($lib, "img_picto(\$langs->trans(\"Download\"), 'download')") !== false, 'webmail : le téléchargement reste à côté');
MmimailTestRun::ok(strpos($view, "&inline=1\" target=\"_blank\" rel=\"noopener\"'") !== false && strpos($view, ".'>'.\$langs->trans(\"MMIMailAttachmentShowShort\")") !== false
	&& strpos($view, "\$langs->trans(\"Download\").'</a>'") !== false, 'vue complète : « Afficher » et « Télécharger »');
MmimailTestRun::ok(strpos($dlp, "GETPOSTINT('inline') ? true : false") !== false, 'la page de téléchargement transmet la demande d\'affichage');
$i = strpos($fetch, 'MmimailAttachmentView::inlineType(');
$j = strpos($fetch, "header('Content-Disposition: attachment;");
MmimailTestRun::ok($i !== false && $j !== false && $i < $j, 'le serveur recontrôle le contenu, puis retombe sur le téléchargement');
