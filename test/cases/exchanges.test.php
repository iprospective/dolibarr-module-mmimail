<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/test/cases/exchanges.test.php
 * \ingroup mmimail
 * \brief   Socle des échanges : fusion des canaux, tri, rendu (RM3332).
 */

global $db;

$root = dirname(dirname(dirname(__FILE__)));
require_once $root.'/class/mmiexchanges.class.php';

/**
 * Faux gestionnaire de hooks : joue le rôle des modules fournisseurs.
 */
class MmimailFakeHookManager
{
	/** @var array */
	public $resArray = array();
	/** @var array */
	public $rows = array();
	/** @var string */
	public $lastHook = '';

	/**
	 * Simule l'exécution d'un hook.
	 *
	 * @param  string $name       Nom du hook
	 * @param  array  $parameters Paramètres
	 * @param  object $object     Objet
	 * @param  string $action     Action
	 * @return int                0
	 */
	public function executeHooks($name, $parameters, &$object, &$action)
	{
		$this->lastHook = $name;
		$this->resArray = array('exchange_rows' => $this->rows);

		return 0;
	}
}

MmimailTestRun::group('Socle des échanges');

$hook = new MmimailFakeHookManager();
$hook->rows = array(
	array('date' => 1000, 'channel' => 'email', 'subject' => 'Ancien email', 'module' => 'mmimail'),
	array('date' => 3000, 'channel' => 'sms', 'subject' => 'SMS récent', 'module' => 'mmisms'),
	array('date' => 2000, 'channel' => 'call', 'subject' => 'Appel', 'module' => 'mmiwildx'),
);

$rows = MmiExchanges::exchange_rows('societe', 1, $hook);
MmimailTestRun::same('addExchangeRows', $hook->lastHook, 'le socle appelle bien le hook d\'extension');
MmimailTestRun::same(3, count($rows), 'les lignes de tous les modules sont réunies');
MmimailTestRun::same('SMS récent', $rows[0]['subject'], 'le plus récent est en tête, quel que soit le canal qui l\'a fourni');
MmimailTestRun::same('Ancien email', $rows[2]['subject'], 'le plus ancien ferme la liste');
MmimailTestRun::same('in', $rows[0]['direction'], 'les champs absents reçoivent une valeur par défaut');
MmimailTestRun::same('', $rows[0]['peer'], 'un correspondant non fourni ne casse pas l\'affichage');

$hook->rows[] = array('channel' => 'sms', 'subject' => 'Sans date');
$rows = MmiExchanges::exchange_rows('societe', 1, $hook);
MmimailTestRun::same(3, count($rows), 'une ligne sans date est écartée : elle n\'a pas de place dans un fil chronologique');

$rows = MmiExchanges::exchange_rows('societe', 1, $hook, array('limit' => 2, 'offset' => 0));
MmimailTestRun::same(2, count($rows), 'la pagination s\'applique après la fusion');

$rows = MmiExchanges::exchange_rows('societe', 1, null);
MmimailTestRun::same(0, count($rows), 'sans gestionnaire de hooks, la liste est vide — le socle n\'a aucun contenu propre');

MmimailTestRun::group('Rendu des échanges');

$hook->rows = array(array('date' => 1700000000, 'channel' => 'email', 'direction' => 'out',
	'peer' => 'Jean Dupont', 'subject' => 'Devis', 'excerpt' => 'Bonjour, voici le devis',
	'url' => '/x.php?id=1', 'badges' => '📎', 'location' => 'Bruno · Sent/2024', 'module' => 'mmimail'));
$html = MmiExchanges::render(MmiExchanges::exchange_rows('societe', 1, $hook));
MmimailTestRun::ok(strpos($html, 'Jean Dupont') !== false, 'le correspondant est affiché');
MmimailTestRun::ok(strpos($html, '/x.php?id=1') !== false, 'le lien de consultation est posé');
MmimailTestRun::ok(strpos($html, 'Sent/2024') !== false, 'l\'emplacement est affiché');
MmimailTestRun::ok(strpos($html, 'Bonjour, voici le devis') !== false, 'l\'extrait est affiché');

// L'échappement de Dolibarr rend les retours à la ligne en « \n » littéraux
// quand on ne le lui interdit pas : l'aperçu devenait illisible (signalé en
// recette). Un aperçu tient sur une ligne, sans marqueur parasite.
$hook->rows = array(array('date' => 1700000000, 'channel' => 'email',
	'excerpt' => "Bonjour,\n\nJe vous confirme la bonne réception du paiement.\nCordialement", 'subject' => 'Paiement'));
$html = MmiExchanges::render(MmiExchanges::exchange_rows('societe', 1, $hook));
MmimailTestRun::ok(strpos($html, '\n') === false, 'aucun « \n » littéral dans l\'aperçu');
MmimailTestRun::ok(strpos($html, 'Bonjour, Je vous confirme') !== false, 'les sauts de ligne deviennent des espaces dans l\'aperçu');

$hook->rows = array(array('date' => 1700000000, 'channel' => 'telex', 'subject' => 'Canal inconnu'));
$html = MmiExchanges::render(MmiExchanges::exchange_rows('societe', 1, $hook));
MmimailTestRun::ok(strpos($html, 'telex') !== false, 'un canal inconnu reste affiché plutôt que masqué');

$html = MmiExchanges::render(array());
MmimailTestRun::ok(strpos($html, 'Aucun échange') !== false || strpos($html, 'MMIExchangeNone') !== false, 'liste vide annoncée explicitement');
