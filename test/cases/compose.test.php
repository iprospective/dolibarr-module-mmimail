<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/test/cases/compose.test.php
 * \ingroup mmimail
 * \brief   Composition : sujets, fils, citation, destinataires (RM3335).
 *
 * Les fautes de composition sont silencieuses chez l'expéditeur et visibles
 * seulement chez le destinataire : un fil coupé en deux, un « Re: Re: Re: », une
 * réponse où l'on s'écrit à soi-même. D'où ces cas, un par faute possible.
 */

require_once dirname(dirname(dirname(__FILE__))).'/class/mmimailcompose.class.php';

MmimailTestRun::group('Composition — sujets');

MmimailTestRun::same('Re: Bonjour', MmimailCompose::sujetReponse('Bonjour'), 'réponse simple');
MmimailTestRun::same('Re: Bonjour', MmimailCompose::sujetReponse('Re: Bonjour'),
	'un seul Re:, pas deux');
MmimailTestRun::same('Re: Bonjour', MmimailCompose::sujetReponse('Re: Re: RE: Bonjour'),
	'trois Re: empilés sont réduits à un');
MmimailTestRun::same('Re: Bonjour', MmimailCompose::sujetReponse('Rép : Bonjour'),
	'le préfixe français est reconnu');
MmimailTestRun::same('Re: Bonjour', MmimailCompose::sujetReponse('AW: Bonjour'),
	'le préfixe allemand aussi');
MmimailTestRun::same('Re: Bonjour', MmimailCompose::sujetReponse('Re[2]: Bonjour'),
	'la forme numérotée est reconnue');
MmimailTestRun::same('Re: Bonjour', MmimailCompose::sujetReponse('Fwd: Re: Bonjour'),
	'un transfert répondu repart sur un Re: propre');
MmimailTestRun::same('Fwd: Bonjour', MmimailCompose::sujetTransfert('Re: Bonjour'),
	'transférer une réponse donne un Fwd: propre');
MmimailTestRun::same('Re: ', MmimailCompose::sujetReponse(''),
	'un sujet vide ne fait pas échouer la réponse');
// Un sujet qui CONTIENT le mot « re » sans être un préfixe doit être intact.
MmimailTestRun::same('Re: retour sur le devis', MmimailCompose::sujetReponse('retour sur le devis'),
	'« retour » n\'est pas un préfixe « re: »');
MmimailTestRun::same('Re: Réunion de mardi', MmimailCompose::sujetReponse('Réunion de mardi'),
	'« Réunion » non plus');

MmimailTestRun::group('Composition — les en-têtes qui tiennent le fil');

$f = MmimailCompose::entetesFil('<abc@x.fr>', '');
MmimailTestRun::same('<abc@x.fr>', $f['in_reply_to'], 'In-Reply-To porte le message d\'origine');
MmimailTestRun::same('<abc@x.fr>', $f['references'], 'et References le contient');

$f2 = MmimailCompose::entetesFil('<c@x.fr>', '<a@x.fr> <b@x.fr>');
MmimailTestRun::same('<a@x.fr> <b@x.fr> <c@x.fr>', $f2['references'],
	'la chaîne existante est conservée et allongée — sans ça le fil se coupe');

$f3 = MmimailCompose::entetesFil('<b@x.fr>', '<a@x.fr> <b@x.fr>');
MmimailTestRun::same('<a@x.fr> <b@x.fr>', $f3['references'],
	'un identifiant déjà présent n\'est pas répété');

$f4 = MmimailCompose::entetesFil('', '<a@x.fr>');
MmimailTestRun::same('', $f4['in_reply_to'], 'sans message d\'origine, aucun en-tête de fil inventé');
MmimailTestRun::same('', $f4['references'], 'ni References');

// Sans chevrons en base : il faut les remettre, l'en-tête les exige.
$f5 = MmimailCompose::entetesFil('abc@x.fr', '');
MmimailTestRun::same('<abc@x.fr>', $f5['in_reply_to'], 'les chevrons manquants sont remis');

// La borne : on garde la RACINE et les derniers maillons, car un References
// tronqué au milieu d'un identifiant casse le fil au lieu de l'allonger.
$longue = array();
for ($i = 1; $i <= 40; $i++) {
	$longue[] = '<m'.$i.'@x.fr>';
}
$f6 = MmimailCompose::entetesFil('<nouveau@x.fr>', implode(' ', $longue), 20);
$ids = MmimailCompose::extraireMessageIds($f6['references']);
MmimailTestRun::same(20, count($ids), 'la chaîne est bornée à 20 identifiants');
MmimailTestRun::same('<m1@x.fr>', $ids[0], 'la racine du fil est conservée');
MmimailTestRun::same('<nouveau@x.fr>', $ids[count($ids) - 1], 'et le dernier maillon est le nôtre');

MmimailTestRun::group('Composition — citation');

MmimailTestRun::same("> une ligne", MmimailCompose::citer('une ligne'), 'une ligne est citée');
MmimailTestRun::same("> a\n> b", MmimailCompose::citer("a\nb"), 'deux lignes');
MmimailTestRun::same("> a\n>\n> b", MmimailCompose::citer("a\n\nb"),
	'une ligne vide reçoit le chevron seul, forme que les clients replient');
MmimailTestRun::same(">> déjà cité", MmimailCompose::citer('> déjà cité'),
	'une citation de citation gagne un chevron — la profondeur du fil est gardée');
MmimailTestRun::same("> a\n> b", MmimailCompose::citer("a\r\nb"),
	'les fins de ligne Windows sont normalisées');
MmimailTestRun::same('', MmimailCompose::citer(''), 'un corps vide donne une citation vide');

$corps = MmimailCompose::corpsReponse('Bonjour', 'Jean Dupont', 0, 'fr');
MmimailTestRun::ok(strpos($corps, '> Bonjour') !== false, 'le corps cité est présent');
MmimailTestRun::ok(strpos($corps, 'Jean Dupont a écrit :') !== false, 'avec sa ligne d\'attribution');
MmimailTestRun::ok(strpos($corps, "\n\n") === 0,
	'et deux lignes vides en tête : l\'utilisateur écrit au-dessus sans rien pousser');

MmimailTestRun::group('Composition — transfert');

$fwd = MmimailCompose::corpsTransfert('Le texte', array('subject' => 'Devis',
	'from' => 'a@x.fr', 'to' => 'b@x.fr'), 'fr');
MmimailTestRun::ok(strpos($fwd, 'Message transféré') !== false, 'le transfert est annoncé');
MmimailTestRun::ok(strpos($fwd, 'Sujet : Devis') !== false, 'le sujet d\'origine est rappelé');
MmimailTestRun::ok(strpos($fwd, 'Le texte') !== false, 'le corps est présent');
MmimailTestRun::ok(strpos($fwd, '> Le texte') === false,
	'un transfert REPRODUIT, il ne cite pas : le destinataire doit voir l\'original');

MmimailTestRun::group('Composition — destinataires d\'une réponse');

$e = array('from' => 'client@x.fr', 'to' => array('moi@nous.fr', 'collegue@nous.fr'),
	'cc' => array('tiers@y.fr'));

$r = MmimailCompose::destinatairesReponse($e, array('moi@nous.fr'), false);
MmimailTestRun::same(array('client@x.fr'), $r['to'], 'répondre : à l\'expéditeur seul');
MmimailTestRun::same(array(), $r['cc'], 'et personne en copie');

$rt = MmimailCompose::destinatairesReponse($e, array('moi@nous.fr'), true);
MmimailTestRun::same(array('client@x.fr'), $rt['to'], 'répondre à tous : l\'expéditeur reste le destinataire');
MmimailTestRun::ok(!in_array('moi@nous.fr', $rt['cc'], true),
	'NOTRE adresse est retirée — sinon on s\'écrit à soi-même à chaque échange');
MmimailTestRun::ok(in_array('collegue@nous.fr', $rt['cc'], true), 'le collègue est gardé');
MmimailTestRun::ok(in_array('tiers@y.fr', $rt['cc'], true), 'et le tiers en copie aussi');

// Reply-To l'emporte sur From : c'est sa raison d'être.
$e2 = array('from' => 'noreply@x.fr', 'reply_to' => 'contact@x.fr', 'to' => array(), 'cc' => array());
$r2 = MmimailCompose::destinatairesReponse($e2, array(), false);
MmimailTestRun::same(array('contact@x.fr'), $r2['to'], 'Reply-To l\'emporte sur From');

// La casse ne doit pas laisser passer notre propre adresse.
$e3 = array('from' => 'client@x.fr', 'to' => array('MOI@Nous.FR'), 'cc' => array());
$r3 = MmimailCompose::destinatairesReponse($e3, array('moi@nous.fr'), true);
MmimailTestRun::same(array(), $r3['cc'], 'notre adresse est reconnue quelle que soit la casse');

// Un doublon dans les en-têtes ne doit pas produire deux fois le destinataire.
$e4 = array('from' => 'client@x.fr', 'to' => array('client@x.fr', 'autre@y.fr'), 'cc' => array());
$r4 = MmimailCompose::destinatairesReponse($e4, array(), true);
MmimailTestRun::ok(!in_array('client@x.fr', $r4['cc'], true),
	'celui qui est déjà destinataire principal n\'est pas remis en copie');
