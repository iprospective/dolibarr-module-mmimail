<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/test/cases/module.test.php
 * \ingroup mmimail
 * \brief   Descripteur du module : identité, droits, tâches planifiées (RM3325).
 */

global $db;

require_once dirname(dirname(dirname(__FILE__))).'/core/modules/modMMIMail.class.php';

MmimailTestRun::group('Descripteur du module');

$module = new modMMIMail($db);

MmimailTestRun::same('mmimail', $module->rights_class, 'classe de droits');
MmimailTestRun::same(437827, $module->numero, 'numéro de module');
MmimailTestRun::ok(count($module->rights) === 5, 'cinq permissions déclarées');

$codes = array();
foreach ($module->rights as $right) {
	$codes[] = $right[4].'.'.$right[5];
}
foreach (array('message.read', 'message.readall', 'webmail.use', 'archive.run', 'account.admin') as $expected) {
	MmimailTestRun::ok(in_array($expected, $codes, true), 'permission '.$expected.' présente');
}

$ids = array();
foreach ($module->rights as $right) {
	$ids[] = $right[0];
}
MmimailTestRun::same(count($ids), count(array_unique($ids)), 'identifiants de permissions uniques');

MmimailTestRun::ok(count($module->cronjobs) === 2, 'deux tâches planifiées déclarées');
foreach ($module->cronjobs as $job) {
	MmimailTestRun::same(0, $job['status'], 'la tâche « '.$job['label'].' » est livrée désactivée');
}

MmimailTestRun::group('Fichiers SQL du module');

$sqldir = dirname(dirname(dirname(__FILE__))).'/sql/';
$tables = array('account', 'acl', 'address', 'address_link', 'message', 'recipient',
	'body', 'attachment', 'location', 'message_link', 'folderstate');
foreach ($tables as $table) {
	MmimailTestRun::ok(file_exists($sqldir.'llx_mmimail_'.$table.'.sql'), 'script de création de llx_mmimail_'.$table);
}

// Le corps des messages ne doit PAS porter d'index FULLTEXT à l'installation :
// il se crée après la reprise de l'historique, sinon la reprise est deux fois plus lente.
$body = preg_replace('/^--.*$/m', '', file_get_contents($sqldir.'llx_mmimail_body.sql'));
MmimailTestRun::ok(stripos($body, 'FULLTEXT') === false, 'aucun index FULLTEXT posé à l\'installation');

foreach (glob($sqldir.'*.sql') as $file) {
	$content = file_get_contents($file);
	MmimailTestRun::ok(strpos($content, MAIN_DB_PREFIX == 'llx_' ? 'llx_' : 'llx_') !== false, 'préfixe llx_ conservé dans '.basename($file));
}
