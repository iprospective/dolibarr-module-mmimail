<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/test/cases/attachmentmodal.test.php
 * \ingroup mmimail
 * \brief   Les pièces jointes s'affichent dans une modale, de l'une à l'autre (RM4263).
 *
 * Ce qui est protégé :
 *   1. un lien affichable porte de quoi l'afficher dans la modale (type, nom, source,
 *      téléchargement, email), valeurs échappées ;
 *   2. la modale n'est ajoutée qu'une fois par page, même avec plusieurs listes ;
 *   3. elle passe d'une pièce à l'autre du MÊME email (boutons, ← →), ferme par Échap,
 *      bouton ou clic hors du contenu, télécharge la pièce affichée ;
 *   4. image en <img> (avec repli si l'aperçu échoue), PDF et texte en cadre ;
 *   5. sans script, le lien ouvre toujours un nouvel onglet ;
 *   6. webmail et vue complète en profitent.
 */

$root = dirname(dirname(dirname(__FILE__)));
require_once $root.'/lib/mmimail_display.lib.php';

MmimailTestRun::group('Modale des pièces jointes : les liens');

$attrs = mmimailAttachmentViewAttrs('/m.php?id=1&attid=2&token=t', 'Devis "final" <1>.pdf', 'application/pdf', 7);
MmimailTestRun::ok(strpos($attrs, 'class="mmimail-att-view"') !== false, 'le lien est pris en charge par la modale');
MmimailTestRun::ok(strpos($attrs, 'data-group="7"') !== false, 'il appartient au groupe de son email');
MmimailTestRun::ok(strpos($attrs, 'data-kind="pdf"') !== false, 'un PDF s\'affiche en cadre');
MmimailTestRun::ok(strpos($attrs, 'data-name="Devis &quot;final&quot; &lt;1&gt;.pdf"') !== false, 'le nom est échappé');
MmimailTestRun::ok(strpos($attrs, 'data-src="/m.php?id=1&amp;attid=2&amp;token=t&amp;inline=1"') !== false, 'la source demande l\'affichage');
MmimailTestRun::ok(strpos($attrs, 'data-download="/m.php?id=1&amp;attid=2&amp;token=t"') !== false, 'le téléchargement reste disponible');
foreach (array('image/png' => 'image', 'image/jpeg' => 'image', 'image/webp' => 'image', 'text/plain' => 'text') as $type => $kind) {
	MmimailTestRun::ok(strpos(mmimailAttachmentViewAttrs('/u', 'f', $type, 1), 'data-kind="'.$kind.'"') !== false, $type.' → '.$kind);
}

MmimailTestRun::group('Modale des pièces jointes : la fenêtre');

$modal = mmimailAttachmentModal();
MmimailTestRun::ok(strpos($modal, 'id="mmimail-att-modal"') !== false, 'la modale est fournie');
MmimailTestRun::same('', mmimailAttachmentModal(), 'une seule fois par page');
MmimailTestRun::ok(strpos($modal, 'role="dialog"') !== false && strpos($modal, 'aria-modal="true"') !== false, 'annoncée comme fenêtre modale');
foreach (array('prev', 'next', 'download', 'close') as $act) {
	MmimailTestRun::ok(strpos($modal, 'data-act="'.$act.'"') !== false, 'bouton « '.$act.' »');
}
MmimailTestRun::ok(strpos($modal, '.mmimail-att-view[data-group=') !== false, 'le défilement reste dans les pièces du même email');
MmimailTestRun::ok(strpos($modal, '"Escape"') !== false && strpos($modal, '"ArrowLeft"') !== false && strpos($modal, '"ArrowRight"') !== false,
	'clavier : Échap, ← et →');
MmimailTestRun::ok(strpos($modal, 'e.target === modal') !== false, 'un clic hors du contenu ferme');
MmimailTestRun::ok(strpos($modal, '% liste.length') !== false, 'après la dernière, on revient à la première');
MmimailTestRun::ok(strpos($modal, 'createElement("img")') !== false && strpos($modal, 'el.onerror') !== false
	&& strpos($modal, 'createElement("iframe")') !== false, 'image en <img> avec repli, PDF et texte en cadre');
MmimailTestRun::ok(strpos($modal, '.href = a.dataset.download') !== false, 'Télécharger vise la pièce affichée');
MmimailTestRun::ok(strpos($modal, 'stage.innerHTML = ""; }') !== false, 'fermer vide le contenu (un PDF ne reste pas chargé)');
MmimailTestRun::ok(strpos($modal, 'e.preventDefault(); ouvrir(a)') !== false, 'le script remplace le nouvel onglet');

MmimailTestRun::group('Modale des pièces jointes : les pages');

$lib = file_get_contents($root.'/lib/mmimail_display.lib.php');
$view = file_get_contents($root.'/mmimail_view.php');
MmimailTestRun::ok(strpos($lib, "'&inline=1\" target=\"_blank\" rel=\"noopener\"'\n\t\t\t\t\t.mmimailAttachmentViewAttrs(") !== false,
	'webmail : sans script, le lien ouvre toujours un nouvel onglet');
MmimailTestRun::ok(strpos($lib, "return implode('<br>', \$lignes).mmimailAttachmentModal();") !== false, 'webmail : la modale suit la liste des pièces');
MmimailTestRun::ok(strpos($view, 'mmimailAttachmentViewAttrs($dl,') !== false && strpos($view, 'print mmimailAttachmentModal();') !== false,
	'vue complète : le bouton Afficher ouvre la modale');
