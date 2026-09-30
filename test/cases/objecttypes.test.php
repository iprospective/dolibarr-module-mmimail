<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/test/cases/objecttypes.test.php
 * \ingroup mmimail
 * \brief   La table des objets porteurs d'un onglet « Échanges » (RM3377).
 *
 * Quinze entrées, donc quinze façons de se tromper : un fichier de classe
 * déplacé, un `prepare_head` mal orthographié, un identifiant d'onglet Dolibarr
 * inventé. Aucune ne produit d'erreur visible — l'onglet n'apparaît simplement
 * pas, ou il explose quand on clique. Ce fichier vérifie donc CHAQUE entrée
 * contre le cœur de Dolibarr, pas contre ce que j'ai cru.
 */

global $db, $user;

$root = dirname(dirname(dirname(__FILE__)));
require_once $root.'/class/mmiexchanges.class.php';
require_once $root.'/core/modules/modMMIMail.class.php';
require_once $root.'/lib/mmimail_descriptor.lib.php';

MmimailTestRun::group('Objets porteurs d\'un onglet Échanges');

$types = MmiExchanges::objectTypes();
MmimailTestRun::ok(count($types) >= 15, 'la table couvre au moins quinze types ('.count($types).')');

// Les types que le rattachement sait produire DOIVENT pouvoir être affichés :
// un email rattaché à un objet sans onglet est un email invisible.
require_once $root.'/class/mmimailtrackid.class.php';
$rattachables = array_unique(array_values(MmimailTrackid::prefixes()));
$sansOnglet = array_diff($rattachables, array_keys($types));
MmimailTestRun::same(array(), array_values($sansOnglet),
	'tout type que le rattachement produit porte un onglet');

// --- Chaque entrée, confrontée au cœur.
foreach ($types as $element => $def) {
	foreach (array('class', 'file', 'lib', 'head', 'picto', 'banner', 'label', 'tab') as $clef) {
		MmimailTestRun::ok(isset($def[$clef]) && $def[$clef] !== '',
			$element.' : la clé « '.$clef.' » est renseignée');
	}
	MmimailTestRun::ok(file_exists(DOL_DOCUMENT_ROOT.$def['file']),
		$element.' : le fichier de classe existe ('.$def['file'].')');
	MmimailTestRun::ok(file_exists(DOL_DOCUMENT_ROOT.$def['lib']),
		$element.' : la bibliothèque d\'en-tête existe ('.$def['lib'].')');

	require_once DOL_DOCUMENT_ROOT.$def['file'];
	MmimailTestRun::ok(class_exists($def['class']),
		$element.' : la classe '.$def['class'].' est chargeable');

	require_once DOL_DOCUMENT_ROOT.$def['lib'];
	MmimailTestRun::ok(function_exists($def['head']),
		$element.' : la fonction '.$def['head'].'() existe');
}

// --- Les paramètres de contrôle d'accès, confrontés à ce que fait le CŒUR.
//     Une erreur ici n'est pas visible : elle ouvre ou ferme l'accès au hasard.
//     Les valeurs attendues sont relevées dans les cartes de Dolibarr 19.
$attendusAcces = array(
	'societe'           => array('societe', '&societe', '', 'fk_soc'),
	'socpeople'         => array('contact', 'socpeople&societe', '', ''),
	'projet'            => array('projet', 'projet&project', '', 'fk_soc'),
	'propal'            => array('propal', '', '', 'fk_soc'),
	'commande'          => array('commande', '', '', 'fk_soc'),
	'facture'           => array('facture', '', '', 'fk_soc'),
	'order_supplier'    => array('fournisseur', 'commande_fournisseur', 'commande', 'fk_soc'),
	'invoice_supplier'  => array('fournisseur', 'facture_fourn', 'facture', 'fk_soc'),
	'supplier_proposal' => array('supplier_proposal', '', '', 'fk_soc'),
	'shipping'          => array('expedition', '', '', 'fk_soc'),
	'contrat'           => array('contrat', '', '', 'fk_soc'),
	'ticket'            => array('ticket', '', '', 'fk_soc'),
	'fichinter'         => array('ficheinter', 'fichinter', '', 'fk_soc'),
	'adherent'          => array('adherent', '', '', 'socid'),
	'user'              => array('user', 'user', 'user', 'fk_soc'),
);
foreach ($attendusAcces as $element => $attendu) {
	$def = MmiExchanges::objectType($element);
	MmimailTestRun::ok($def !== null, $element.' : le type existe dans la table');
	if ($def === null) {
		continue;
	}
	MmimailTestRun::same($attendu,
		array($def['feature'], $def['share'], $def['feature2'], $def['keyfield']),
		$element.' : les arguments de restrictedArea() sont ceux du cœur');
}
// Les trois pièges nommés dans le commentaire de la table sont testés pour de vrai.
MmimailTestRun::same('user', MmiExchanges::objectType('user')['feature2'],
	'la fiche utilisateur exige un SECOND niveau de droit (user/user)');
MmimailTestRun::same('facture', MmiExchanges::objectType('invoice_supplier')['feature2'],
	'la facture fournisseur passe par fournisseur/facture');
MmimailTestRun::same('socid', MmiExchanges::objectType('adherent')['keyfield'],
	'l\'adhérent se rattache par socid, pas fk_soc');

// --- L'identifiant d'onglet doit être un type que Dolibarr connaît, sinon
//     l'onglet est déclaré dans le vide et n'apparaît jamais.
$connus = array('thirdparty', 'contact', 'project', 'propal', 'order', 'invoice',
	'supplier_order', 'supplier_invoice', 'supplier_proposal', 'delivery',
	'contract', 'ticket', 'intervention', 'member', 'user', 'group', 'task',
	'product', 'stock', 'categories_x', 'bom', 'mrp', 'expensereport', 'holiday');
foreach ($types as $element => $def) {
	MmimailTestRun::ok(in_array($def['tab'], $connus, true),
		$element.' : « '.$def['tab'].' » est un type d\'onglet reconnu par Dolibarr');
}

// --- Le descripteur déclare bien un onglet par type, et depuis la MÊME table.
$module = new modMMIMail($db);
$attendus = mmimailExpectedTabs($module);
MmimailTestRun::same(count($types), count($attendus),
	'le descripteur déclare exactement un onglet par type de la table');
foreach ($types as $element => $def) {
	$trouve = false;
	foreach ($attendus as $tab) {
		if (strpos($tab, 'objecttype='.$element.'&') !== false) {
			$trouve = true;
			MmimailTestRun::ok(strpos($tab, $def['tab'].':+mmimail:') === 0,
				$element.' : l\'onglet est accroché au bon type de fiche');
			MmimailTestRun::ok(strpos($tab, 'MMIExchangeTabTitle') !== false,
				$element.' : l\'onglet porte le libellé « Échanges »');
			break;
		}
	}
	MmimailTestRun::ok($trouve, $element.' : le descripteur déclare son onglet');
}
// Toutes les cibles pointent la page qui existe.
foreach ($attendus as $tab) {
	MmimailTestRun::same('/mmimail/exchanges.php', mmimailTabTarget($tab),
		'l\'onglet mène à exchanges.php');
}

// --- objectType() : la porte d'entrée de la page.
MmimailTestRun::ok(MmiExchanges::objectType('propal') !== null, 'propal est reconnu');
MmimailTestRun::ok(MmiExchanges::objectType('inexistant') === null,
	'un type inconnu est refusé — la page doit répondre accessforbidden');
MmimailTestRun::ok(MmiExchanges::objectType('') === null, 'un type vide est refusé');

MmimailTestRun::group('Rendu unique des échanges');

// Le rendu est LE même pour les deux entrées : seules les colonnes changent.
$row = array(
	'date' => dol_now(), 'channel' => 'email', 'direction' => 'in',
	'peer' => '<a href="/x">Alice</a>', 'subject' => 'Sujet de test',
	'excerpt' => "ligne une\nligne deux", 'url' => '/voir?id=1',
	'badges' => '📎', 'links' => '<a href="/p">PROV1</a>',
	'location' => 'INBOX', 'size' => '1.2 Mo',
);
$tab = MmiExchanges::render(array($row), array('columns' => MmiExchanges::COLUMNS_TAB));
$list = MmiExchanges::render(array($row), array('columns' => MmiExchanges::COLUMNS_LIST));

MmimailTestRun::ok(strpos($tab, 'Sujet de test') !== false, 'onglet : le sujet est rendu');
MmimailTestRun::ok(strpos($list, 'Sujet de test') !== false, 'liste : le sujet est rendu');
MmimailTestRun::ok(strpos($tab, '1.2 Mo') === false,
	'onglet : pas de colonne taille — elle n\'y a pas de sens');
MmimailTestRun::ok(strpos($list, '1.2 Mo') !== false, 'liste : la taille est rendue');
MmimailTestRun::ok(strpos($list, 'MMIExchangeChannel') === false,
	'liste : pas de colonne canal — tout y est du courriel');
MmimailTestRun::ok(strpos($tab, '📎') !== false && strpos($list, '📎') !== false,
	'la pastille de pièce jointe est rendue des deux côtés');
MmimailTestRun::ok(strpos($tab, 'ligne une ligne deux') !== false,
	'l\'aperçu est compacté sur une ligne, pas coupé sur un blanc');
MmimailTestRun::ok(strpos($tab, '\\n') === false,
	'et aucun « \\n » littéral ne subsiste (le défaut signalé sur l\'aperçu)');

// Les deux rendus comptent leurs colonnes juste — un colspan faux casse le
// tableau quand la liste est vide.
$vide_tab = MmiExchanges::render(array(), array('columns' => MmiExchanges::COLUMNS_TAB));
$vide_list = MmiExchanges::render(array(), array('columns' => MmiExchanges::COLUMNS_LIST));
MmimailTestRun::ok(strpos($vide_tab, 'colspan="'.count(MmiExchanges::COLUMNS_TAB).'"') !== false,
	'onglet vide : le colspan couvre toutes les colonnes');
MmimailTestRun::ok(strpos($vide_list, 'colspan="'.count(MmiExchanges::COLUMNS_LIST).'"') !== false,
	'liste vide : idem');

// Un appel sans options ne doit pas produire un tableau sans colonne.
$defaut = MmiExchanges::render(array($row));
MmimailTestRun::ok(strpos($defaut, '<th>') !== false, 'sans options, le rendu garde des colonnes');
$bidon = MmiExchanges::render(array($row), array('columns' => array('inexistante')));
MmimailTestRun::ok(strpos($bidon, 'Sujet de test') !== false,
	'une colonne inconnue ne vide pas le tableau : on retombe sur les colonnes de l\'onglet');

// Une ligne incomplète (un autre module qui remplit mal) ne doit pas lever.
$maigre = MmiExchanges::render(array(array('channel' => 'sms')));
MmimailTestRun::ok(strpos($maigre, '<tr class="oddeven">') !== false,
	'une ligne incomplète est rendue sans erreur — un autre canal peut être avare');
