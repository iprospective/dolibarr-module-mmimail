<?php
/* Copyright (C) 2026 MMI le demandeur Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/test/cases/webmailopen.test.php
 * \ingroup mmimail
 * \brief   Le message ouvert prend la place de la liste (RM4257).
 *
 * Affiché sous la liste de 50 lignes, le message ouvert passait inaperçu. Retour
 * de le demandeur : le message doit prendre la place de la liste, et un bouton faire
 * l'opération inverse.
 *
 * Ce qui est protégé :
 *   1. un message ouvert masque la liste ; sans message ouvert, elle est visible ;
 *   2. la liste reste dans la page : le retour est instantané, mêmes dossier, page, filtres ;
 *   3. « Retour à la liste » masque le message, rend la liste et remet l'URL de la liste,
 *      sans recharger — et, sans script, son lien recharge la liste ;
 *   4. un message introuvable rend la liste au lieu d'une page vide ;
 *   5. plus de placement sous la liste (ancre, défilement forcé).
 */

$root = dirname(dirname(dirname(__FILE__)));
$page = file_get_contents($root.'/mmimail_webmail.php');

MmimailTestRun::group('Webmail : le message prend la place de la liste');

MmimailTestRun::ok(strpos($page, "print '<div id=\"mmimail-list\"'.(\$openId > 0 ? ' style=\"display:none\"' : '').'>';") !== false,
	'un message ouvert masque la liste, sinon elle est visible');
$i = strpos($page, 'MmiExchanges::render($rows');
$j = strpos($page, "print '</div>'; // #mmimail-list");
$k = strpos($page, 'zone 3 : le message ouvert');
MmimailTestRun::ok($i !== false && $j !== false && $k !== false && $i < $j && $j < $k,
	'la liste entière (barre d\'outils, liste, pagination) est dans le bloc masqué, le message après');
MmimailTestRun::same(1, substr_count($page, 'id="mmimail-open"'), 'le message a son bloc, une seule fois');

$b = strpos($page, 'id="mmimail-back"');
MmimailTestRun::ok($b !== false, 'un bouton « Retour à la liste »');
$onclick = $b !== false ? substr($page, $b, 900) : '';
MmimailTestRun::ok(strpos($onclick, 'getElementById("mmimail-open").style.display = "none"') !== false
	&& strpos($onclick, 'getElementById("mmimail-list").style.display = ""') !== false, 'il masque le message et rend la liste');
MmimailTestRun::ok(strpos($onclick, 'history.replaceState') !== false && strpos($onclick, 'return false') !== false,
	'sans rechargement, et l\'URL redevient celle de la liste');
MmimailTestRun::ok(strpos($page, "\$urlListe = mmimailWebmailUrl(array('id' => 0));") !== false && strpos($page, "href=\"'.\$urlListe.'\"") !== false,
	'sans script, le lien recharge la liste (mêmes dossier, page, filtres)');
MmimailTestRun::ok(strpos($page, 'MMIMailMessageNotFound') !== false
	&& strpos($page, 'document.getElementById("mmimail-list").style.display = "";</script>') !== false,
	'un message introuvable rend la liste');
MmimailTestRun::ok(strpos($page, '#mmimail-open') === false && strpos($page, 'scrollIntoView') === false,
	'plus d\'ancre ni de défilement forcé vers le bas');
MmimailTestRun::ok(strpos($page, "mmimailWebmailUrl(array('id' => (int) \$obj->rowid))") !== false, 'une ligne ouvre son message');

MmimailTestRun::group('Webmail : le résultat d\'une action se voit, email ouvert');

// Retour de le demandeur : « marquer non lu » ne changeait rien. La boîte était en
// lecture seule et le refus s'affichait dans la liste, masquée par l'email ouvert.
$z3 = strpos($page, 'zone 3 : le message ouvert');
$liste = substr($page, 0, $z3);
$ouvert = substr($page, $z3);
MmimailTestRun::ok(strpos($liste, "if (\$actionMessage !== '' && \$openId <= 0) {") !== false,
	'dans la liste, le résultat ne s\'affiche que si aucun email n\'est ouvert');
$m = strpos($ouvert, "if (\$actionMessage !== '') {");
$t = strpos($ouvert, 'id="mmimail-open"');
MmimailTestRun::ok($m !== false && $t !== false && $m < $t, 'email ouvert : le résultat s\'affiche au-dessus de l\'email');

MmimailTestRun::group('Webmail : boîte en lecture seule');

$ro = strpos($ouvert, '!$compteLu->allowsWrite()');
$rw = strpos($ouvert, "'action' => 'setflag'");
MmimailTestRun::ok($ro !== false && $rw !== false && $ro < $rw, 'la lecture seule est testée AVANT de proposer les actions');
$fin = strpos($ouvert, '} elseif ($loc !== null && $peutAgir) {');
$bloc = ($ro !== false && $fin !== false) ? substr($ouvert, $ro, $fin - $ro) : '';
MmimailTestRun::ok(strpos($bloc, 'cursor:not-allowed') !== false && strpos($bloc, "'action' =>") === false,
	'en lecture seule : boutons grisés, sans aucun lien d\'action');
MmimailTestRun::ok(strpos($bloc, "MMIMailReadOnlyBox") !== false && strpos($bloc, 'MMIMailReadOnlyBoxHint') !== false,
	'et l\'explication est donnée');
