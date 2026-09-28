<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/test/testcase.inc.php
 * \ingroup mmimail
 * \brief   Harnais de test minimal (aucune dépendance : PHPUnit n'est pas
 *          installé sur les instances du parc).
 */

/**
 * Compteurs et assertions de la campagne de test en cours.
 */
class MmimailTestRun
{
	/** @var int */
	public static $passed = 0;
	/** @var string[] */
	public static $failures = array();
	/** @var string */
	public static $current = '';

	/**
	 * Ouvre un groupe de tests.
	 *
	 * @param  string $name Nom du groupe
	 * @return void
	 */
	public static function group($name)
	{
		self::$current = $name;
		echo "\n== ".$name."\n";
	}

	/**
	 * Assertion booléenne.
	 *
	 * @param  bool   $condition Condition attendue vraie
	 * @param  string $label     Libellé du cas testé
	 * @return void
	 */
	public static function ok($condition, $label)
	{
		if ($condition) {
			self::$passed++;
			echo "  ok   ".$label."\n";
		} else {
			self::$failures[] = self::$current.' : '.$label;
			echo "  FAIL ".$label."\n";
		}
	}

	/**
	 * Assertion d'égalité stricte.
	 *
	 * @param  mixed  $expected Valeur attendue
	 * @param  mixed  $actual   Valeur obtenue
	 * @param  string $label    Libellé du cas testé
	 * @return void
	 */
	public static function same($expected, $actual, $label)
	{
		$condition = ($expected === $actual);
		if (!$condition) {
			$label .= ' (attendu '.var_export($expected, true).', obtenu '.var_export($actual, true).')';
		}
		self::ok($condition, $label);
	}

	/**
	 * Bilan de la campagne.
	 *
	 * @return int 0 si tout est vert, 1 sinon
	 */
	public static function summary()
	{
		echo "\n".self::$passed." test(s) OK, ".count(self::$failures)." échec(s)\n";
		foreach (self::$failures as $one) {
			echo "  - ".$one."\n";
		}

		return count(self::$failures) > 0 ? 1 : 0;
	}
}
