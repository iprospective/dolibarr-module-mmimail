<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/test/cases/publicdomains.test.php
 * \ingroup mmimail
 * \brief   Le dictionnaire des messageries grand public (RM4272).
 *
 * gmail.com, orange.fr… étaient proposés « à déclarer » pour un tiers dans la boîte
 * en direct : la liste figée dans le code n'y était pas consultée, et n'était pas
 * éditable. Elle devient un dictionnaire Dolibarr, prérempli.
 *
 * Ce qui est protégé :
 *   1. le dictionnaire est déclaré au module, sa table et son premier jeu sont livrés ;
 *   2. il fait foi : un domaine désactivé n'est plus « public », un domaine ajouté l'est ;
 *   3. les grandes messageries ne sont jamais proposées « à déclarer » dans la boîte en direct,
 *      ni proposées comme domaines de l'entreprise ;
 *   4. sans la table, la liste intégrée sert de repli.
 */

global $db, $user, $conf;

$root = dirname(dirname(dirname(__FILE__)));
require_once $root.'/class/mmimailmatcher.class.php';
require_once $root.'/class/mmimaildomain.class.php';
require_once $root.'/class/mmimaillive.class.php';
require_once $root.'/core/modules/modMMIMail.class.php';

$P = MAIN_DB_PREFIX;

MmimailTestRun::group('Messageries grand public : le dictionnaire');

$mod = new modMMIMail($db);
MmimailTestRun::same(array('c_mmimail_public_domain'), $mod->dictionaries['tabname'], 'le dictionnaire est déclaré au module');
MmimailTestRun::same(array('code,label'), $mod->dictionaries['tabfieldinsert'], 'on y saisit le domaine et le fournisseur');
MmimailTestRun::ok(!in_array('c_mmimail_public_domain', $mod->missingTables(), true), 'sa table existe sur cette base');
$data = file_get_contents($root.'/sql/data_mmimail_public_domain.sql');
MmimailTestRun::ok(substr_count($data, 'INSERT INTO llx_c_mmimail_public_domain') >= 70, 'le premier jeu compte au moins 70 domaines');
foreach (array('gmail.com', 'hotmail.com', 'free.fr', 'orange.fr', 'wanadoo.fr', 'outlook.fr', 'yahoo.fr', 'laposte.net', 'icloud.com', 'sfr.fr') as $d) {
	MmimailTestRun::ok(strpos($data, "('".$d."',") !== false, $d.' est dans le premier jeu');
}
MmimailTestRun::ok(!preg_match('/^--[^\n]*;/m', $data), 'aucun « ; » dans les commentaires (il casse le chargeur de Dolibarr)');
MmimailTestRun::ok(strpos(file_get_contents($root.'/sql/llx_c_mmimail_public_domain.key.sql'), 'UNIQUE INDEX') !== false,
	'un domaine unique : rejouer le premier jeu ne crée pas de doublon');

MmimailTestRun::group('Messageries grand public : le dictionnaire fait foi');

$dico = MmimailMatcher::publicDomainsFromDictionary(true);
MmimailTestRun::ok(is_array($dico) && in_array('gmail.com', $dico, true), 'il est lu');
MmimailTestRun::ok(MmimailMatcher::isPublicDomain('GMAIL.com'), 'gmail.com est public (casse indifférente)');
$tag = 'tstpd'.mt_rand(10000, 99999).'.example';
$db->query("INSERT INTO ".$P."c_mmimail_public_domain (code, label, active) VALUES ('".$tag."', 'Test', 1)");
MmimailTestRun::ok(MmimailMatcher::publicDomainsFromDictionary(true) && MmimailMatcher::isPublicDomain($tag), 'un domaine ajouté au dictionnaire devient public');
$db->query("UPDATE ".$P."c_mmimail_public_domain SET active = 0 WHERE code = '".$tag."'");
MmimailTestRun::ok(MmimailMatcher::publicDomainsFromDictionary(true) !== null && !MmimailMatcher::isPublicDomain($tag), 'désactivé, il ne l\'est plus');
$db->query("DELETE FROM ".$P."c_mmimail_public_domain WHERE code = '".$tag."'");
MmimailMatcher::publicDomainsFromDictionary(true);

MmimailTestRun::group('Messageries grand public : jamais proposées');

$inconnus = MmimailLive::unknownByDomain(array(array('from' => 'a@gmail.com'), array('from' => 'b@orange.fr'),
	array('from' => 'c@free.fr'), array('from' => 'd@prospect-'.$tag)));
MmimailTestRun::same(array('prospect-'.$tag), array_keys($inconnus), 'la boîte en direct ne propose que les vrais domaines d\'entreprise');
MmimailTestRun::same(-1, (new MmimailDomain($db))->add($user, 'hotmail.com', 1), 'et la déclaration d\'une grande messagerie reste refusée');
$sugg = (new MmimailDomain($db))->suggestOwnDomains();
MmimailTestRun::ok(!isset($sugg['gmail.com']) && !isset($sugg['orange.fr']), 'ni proposées comme domaines de l\'entreprise');

MmimailTestRun::group('Messageries grand public : repli');

MmimailTestRun::ok(in_array('gmail.com', MmimailMatcher::$public_domains, true) && count(MmimailMatcher::$public_domains) >= 70,
	'la liste intégrée reste complète pour une base sans dictionnaire');
$src = file_get_contents($root.'/class/mmimailmatcher.class.php');
MmimailTestRun::ok(strpos($src, '$list = ($dico === null) ? self::$public_domains : $dico;') !== false, 'elle ne sert que si la table manque');
