<?php
/* Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

/**
 * \file    htdocs/custom/mmimail/scripts/mmimail_refresh_descriptor.php
 * \ingroup mmimail
 * \brief   Resynchronise onglets et hooks du descripteur dans la base (RM3375).
 *
 * Dolibarr n'écrit `MAIN_MODULE_<MOD>_TABS_*` et `MAIN_MODULE_<MOD>_HOOKS` qu'à
 * l'ACTIVATION du module. Tout ce que le descripteur gagne ensuite — un onglet
 * renommé, une page déplacée, un contexte de hook — ne redescend jamais en base.
 * Le module continue de tourner avec la configuration du jour de son activation,
 * sans que rien ne le dise.
 *
 * C'est arrivé ici : les trois onglets pointaient vers `mmimail_tab.php`, page
 * supprimée depuis son renommage en `exchanges.php`, et `..._HOOKS` valait `[]`
 * alors que le descripteur déclare trois contextes — donc ni la liste des
 * échanges ni la reprise des envois n'étaient appelées.
 *
 * Pourquoi ne PAS désactiver/réactiver le module : la désactivation supprime les
 * permissions de `llx_user_rights`. Il faudrait réattribuer à la main les accès
 * aux boîtes de chaque commercial — une perte de configuration pour un simple
 * rafraîchissement. Les quatre méthodes utilisées ici sont publiques et ne
 * touchent QUE les constantes : ni les tables, ni les données, ni les droits.
 *
 * Usage :
 *   php8.3 scripts/mmimail_refresh_descriptor.php --check    # dit l'écart, n'écrit rien
 *   php8.3 scripts/mmimail_refresh_descriptor.php --apply    # resynchronise
 *
 * Couvre les onglets, les module_parts (hooks) et les MENUS. Les menus ont été
 * ajoutés en RM3333 : le piège de RM3375 avait un troisième endroit, et le menu
 * du webmail manquait en base sans que rien ne le signale.
 *
 * Sortie : 0 si la base est conforme (ou l'a été rendue), 1 s'il reste un écart
 * — utilisable tel quel dans une procédure de mise à jour.
 */

if (PHP_SAPI !== 'cli') {
	die("Ce script ne s'exécute qu'en ligne de commande.\n");
}

define('NOREQUIRESOC', '1');
define('NOREQUIRETRAN', '1');
define('NOLOGIN', '1');
define('NOREQUIREMENU', '1');
define('NOREQUIREHTML', '1');
define('NOREQUIREAJAX', '1');
define('NOSESSION', '1');

$script_dir = dirname(__FILE__);
require_once $script_dir.'/../../../master.inc.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
require_once $script_dir.'/../core/modules/modMMIMail.class.php';
require_once $script_dir.'/../lib/mmimail_descriptor.lib.php';

global $db, $conf;

$opts = getopt('', array('check', 'apply'));
$check = isset($opts['check']);
$apply = isset($opts['apply']);
if (!$check && !$apply) {
	die("Préciser --check (diagnostic) ou --apply (resynchronisation).\n");
}

if (empty($conf->global->MAIN_MODULE_MMIMAIL)) {
	die("Le module mmimail n'est pas activé : rien à resynchroniser.\n");
}

$module = new modMMIMail($db);

$before = mmimailDescriptorDiff($db, $module, (int) $conf->entity);
mmimailDescriptorPrint($before, 'État actuel');

if (!$apply) {
	exit(empty($before['drift']) ? 0 : 1);
}

if (empty($before['drift'])) {
	print "\nRien à faire : la base est déjà conforme au descripteur.\n";
	exit(0);
}

// L'ordre compte : on retire l'ancien AVANT de réinsérer, sinon `insert_tabs`
// ajoute à la suite et la page morte survit à côté de la bonne.
$err = 0;
$err += (int) $module->delete_tabs();
$err += (int) $module->insert_tabs();
$err += (int) $module->delete_module_parts();
$err += (int) $module->insert_module_parts();
// Les MENUS aussi (RM3333) : une entrée ajoutée au descripteur après
// l'activation n'apparaît jamais, et la page reste inaccessible alors qu'elle
// existe. `delete_menus` ne touche que les entrées de ce module.
$err += (int) $module->delete_menus();
$err += (int) $module->insert_menus();

if ($err) {
	print "\n✗ ".$err." erreur(s) pendant la resynchronisation : ".$module->error."\n";
	exit(1);
}

// Relecture : une écriture acceptée n'est pas une écriture appliquée. Les
// constantes sont mises en cache dans $conf pour la durée du processus, donc on
// interroge la base, pas $conf.
$after = mmimailDescriptorDiff($db, $module, (int) $conf->entity);
print "\n";
mmimailDescriptorPrint($after, 'Après resynchronisation');

if (!empty($after['drift'])) {
	print "\n✗ un écart subsiste — inspecter llx_const (MAIN_MODULE_MMIMAIL%).\n";
	exit(1);
}
print "\n✓ base conforme au descripteur. Les droits attribués n'ont pas été touchés.\n";
exit(0);
