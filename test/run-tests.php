<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/test/run-tests.php
 * \ingroup mmimail
 * \brief   Lance toute la campagne de tests du module.
 *
 * Usage : php8.3 test/run-tests.php
 * Sortie : 0 si tout est vert, 1 sinon.
 */

require_once dirname(__FILE__).'/bootstrap.inc.php';

foreach (glob(dirname(__FILE__).'/cases/*.test.php') as $case) {
	require_once $case;
}

exit(MmimailTestRun::summary());
