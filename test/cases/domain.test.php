<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/test/cases/domain.test.php
 * \ingroup mmimail
 * \brief   Domaines déclarés par tiers (RM4098).
 *
 * Le besoin vient d'un cas réel : `calyclay.com` et `calyclay.shop` sont la
 * même entreprise, et le rattachement automatique ne savait deviner qu'un
 * domaine par fiche.
 *
 * Deux endroits où l'on se trompe facilement : la normalisation de ce qu'un
 * humain tape, et la résolution des sous-domaines — c'est la règle la plus
 * spécifique qui doit gagner.
 */

global $db;

require_once dirname(dirname(dirname(__FILE__))).'/class/mmimaildomain.class.php';

MmimailTestRun::group('Domaines — normaliser ce qu\'un humain tape');

// Tout ceci désigne le même domaine. Refuser la saisie plutôt que la comprendre
// n'apporterait rien.
foreach (array('calyclay.com', 'CalyClay.COM', '  calyclay.com  ', '@calyclay.com',
	'contact@calyclay.com', 'https://calyclay.com/', 'http://www.calyclay.com',
	'www.calyclay.com', 'calyclay.com/contact') as $saisie) {
	MmimailTestRun::same('calyclay.com', MmimailDomain::normalize($saisie),
		'« '.$saisie.' » → calyclay.com');
}

// Et ce qui n'est pas un domaine ne doit pas en devenir un.
foreach (array('', '   ', 'calyclay', 'pas de domaine ici', 'a b.fr', '.', '..') as $mauvais) {
	MmimailTestRun::same('', MmimailDomain::normalize($mauvais),
		'refusé : « '.($mauvais !== '' ? $mauvais : '(vide)').' »');
}

// Un sous-domaine reste un sous-domaine : on ne le réduit pas.
MmimailTestRun::same('mail.calyclay.com', MmimailDomain::normalize('mail.calyclay.com'),
	'un sous-domaine est conservé tel quel');

MmimailTestRun::group('Domaines — extraire celui d\'une adresse');

MmimailTestRun::same('calyclay.shop', MmimailDomain::domainOf('contact@calyclay.shop'), 'adresse simple');
MmimailTestRun::same('calyclay.shop', MmimailDomain::domainOf('Contact@CalyClay.Shop'), 'casse ignorée');
MmimailTestRun::same('', MmimailDomain::domainOf('pas-une-adresse'), 'sans @ : rien');
MmimailTestRun::same('', MmimailDomain::domainOf(''), 'vide : rien');
// Une adresse biscornue avec deux « @ » : c'est le DERNIER qui compte.
MmimailTestRun::same('calyclay.com', MmimailDomain::domainOf('"a@b"@calyclay.com'),
	'le dernier @ délimite le domaine');

MmimailTestRun::group('Domaines — résoudre le tiers, plusieurs domaines par entreprise');

// Le cas du demandeur : deux domaines, une seule entreprise.
$declares = array(
	'calyclay.com' => array('fk_soc' => 6, 'with_subdomains' => true, 'collect' => true),
	'calyclay.shop' => array('fk_soc' => 6, 'with_subdomains' => true, 'collect' => true),
	'eoris.fr' => array('fk_soc' => 12, 'with_subdomains' => false, 'collect' => true),
	'interne.fr' => array('fk_soc' => 99, 'with_subdomains' => true, 'collect' => false),
);

MmimailTestRun::same(6, MmimailDomain::resolve('contact@calyclay.com', $declares),
	'calyclay.com → tiers 6');
MmimailTestRun::same(6, MmimailDomain::resolve('vente@calyclay.shop', $declares),
	'calyclay.shop → le MÊME tiers 6 : c\'est tout l\'objet du ticket');
MmimailTestRun::same(12, MmimailDomain::resolve('x@eoris.fr', $declares), 'eoris.fr → tiers 12');
MmimailTestRun::same(0, MmimailDomain::resolve('x@inconnu.fr', $declares), 'domaine non déclaré → 0');
MmimailTestRun::same(0, MmimailDomain::resolve('pas-une-adresse', $declares), 'adresse invalide → 0');
MmimailTestRun::same(0, MmimailDomain::resolve('x@calyclay.com', array()), 'aucune déclaration → 0');

MmimailTestRun::group('Domaines — les sous-domaines, et la règle la plus spécifique');

MmimailTestRun::same(6, MmimailDomain::resolve('x@mail.calyclay.com', $declares),
	'un sous-domaine suit le domaine déclaré quand with_subdomains');
MmimailTestRun::same(6, MmimailDomain::resolve('x@a.b.calyclay.com', $declares),
	'à toute profondeur');
MmimailTestRun::same(0, MmimailDomain::resolve('x@mail.eoris.fr', $declares),
	'mais PAS quand with_subdomains est faux');

// La règle la plus spécifique gagne : c'est ce qu'on attend partout ailleurs.
$specifique = array(
	'exemple.fr' => array('fk_soc' => 1, 'with_subdomains' => true, 'collect' => true),
	'mail.exemple.fr' => array('fk_soc' => 2, 'with_subdomains' => true, 'collect' => true),
);
MmimailTestRun::same(2, MmimailDomain::resolve('x@mail.exemple.fr', $specifique),
	'le sous-domaine déclaré l\'emporte sur le domaine parent');
MmimailTestRun::same(1, MmimailDomain::resolve('x@autre.exemple.fr', $specifique),
	'et le parent sert pour les autres sous-domaines');

MmimailTestRun::group('Domaines — rattacher n\'est pas indexer');

// Le drapeau « collect » sépare les deux usages : on veut parfois rattacher
// sans ouvrir l'indexation de tout un domaine.
MmimailTestRun::same(99, MmimailDomain::resolve('x@interne.fr', $declares, false),
	'pour le RATTACHEMENT, le domaine compte');
MmimailTestRun::same(0, MmimailDomain::resolve('x@interne.fr', $declares, true),
	'pour la COLLECTE, il est écarté car collect=0');
MmimailTestRun::same(6, MmimailDomain::resolve('x@calyclay.com', $declares, true),
	'tandis qu\'un domaine marqué collect passe les deux');

MmimailTestRun::group('Domaines — écriture et refus');

$admin = new User($db);
$admin->fetch(1);
$dom = new MmimailDomain($db);
MmimailDomain::resetCache();

// Un domaine public ne doit JAMAIS être déclaré : il attribuerait tous les
// messages d'un fournisseur de messagerie à un seul tiers.
foreach (array('gmail.com', 'hotmail.fr', 'yahoo.fr') as $public) {
	MmimailTestRun::same(-1, $dom->add($admin, $public, 1),
		'refusé car messagerie publique : '.$public);
	MmimailTestRun::ok(strpos($dom->error, 'publique') !== false,
		'et la raison est dite clairement');
}
MmimailTestRun::same(-1, $dom->add($admin, 'pas-un-domaine', 1), 'saisie inexploitable refusée');
MmimailTestRun::same(-1, $dom->add($admin, 'exemple-test-rm4098.fr', 0), 'tiers manquant refusé');
MmimailDomain::resetCache();
