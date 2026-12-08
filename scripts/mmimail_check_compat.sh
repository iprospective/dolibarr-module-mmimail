#!/usr/bin/env bash
# Copyright (C) 2026 MMI Mathieu Moulin iProspective <contact@iprospective.fr>
# SPDX-License-Identifier: GPL-3.0-or-later
#
# Vérifie que le module tourne sur une version donnée de Dolibarr, SANS avoir à
# l'installer (RM4056). L'audit se fait contre une référence git de l'upstream :
#
#   scripts/mmimail_check_compat.sh upstream/24.0
#   scripts/mmimail_check_compat.sh upstream/25.0   # à la prochaine migration
#
# Sort 0 si tout est compatible, 1 sinon — utilisable dans une procédure.
#
# Ce que ça vérifie, et pourquoi :
#   1. les fonctions du cœur appelées existent toujours — c'est ce qui a manqué
#      pour verifCsrfToken(), supposée et appelée nulle part existante ;
#   2. les 15 types d'objets du socle Échanges : fichier de classe, classe,
#      bibliothèque d'onglets et fonction d'onglets. Un chemin qui bouge casse
#      un onglet en silence ;
#   3. les hooks dont dépend la reprise des envois ;
#   4. les signatures des fonctions du cœur appelées avec beaucoup d'arguments,
#      où un paramètre inséré au milieu décale tout sans rien casser visiblement ;
#   5. les colonnes de llx_actioncomm que la reprise d'agenda lit et écrit.

set -u
REF="${1:-upstream/24.0}"
MODULE="$(cd "$(dirname "$0")/.." && pwd)"
ROOT="$(cd "$MODULE/../../.." && pwd)"
cd "$ROOT" || { echo "Racine Dolibarr introuvable depuis $MODULE"; exit 1; }

if ! git cat-file -e "$REF:htdocs/main.inc.php" 2>/dev/null; then
	echo "✗ référence git inconnue ou sans htdocs/ : $REF"
	echo "  (récupérer l'upstream d'abord : git fetch upstream)"
	exit 1
fi

DEFAUTS=0
AVERTS=0
echo "== Compatibilité du module mmimail avec $REF =="
echo

# ─────────────── 1. fonctions du cœur appelées par le module ────────────────
echo "-- Fonctions du cœur --"
FNS=$(grep -rhoE '\b(dol_[a-z_0-9]+|get(DolGlobal|Entity)[A-Za-z]*|isModEnabled|price2num|img_picto|load_fiche_titre|print_barre_liste|accessforbidden|restrictedArea|llxHeader|llxFooter|newToken|GETPOST[A-Z]*|setEventMessages?|complete_head_from_modules|dolGetButtonTitle|dol_escape_htmltag|dol_print_date|dol_now|dolEncrypt|dolDecrypt)\b' \
	"$MODULE" --include="*.php" 2>/dev/null | sort -u)
NB=0
for f in $FNS; do
	NB=$((NB + 1))
	if ! git grep -qE "function $f\b" "$REF" 2>/dev/null; then
		echo "  ✗ $f() : absente de $REF"
		DEFAUTS=$((DEFAUTS + 1))
	fi
done
echo "  $NB fonction(s) vérifiée(s)"

# ───────────────── 2. les types d'objets du socle Échanges ──────────────────
echo
echo "-- Types d'objets (onglets Échanges) --"
TYPES=$(php8.3 -dxdebug.mode=off -r '
define("NOREQUIRESOC","1");define("NOLOGIN","1");define("NOREQUIREMENU","1");
define("NOREQUIREHTML","1");define("NOREQUIREAJAX","1");define("NOSESSION","1");
$_SERVER["HTTP_HOST"]="localhost";
require "'"$ROOT"'/htdocs/master.inc.php";
require_once "'"$MODULE"'/class/mmiexchanges.class.php";
foreach (MmiExchanges::objectTypes() as $el => $d) {
	printf("%s|%s|%s|%s\n", $el, $d["class"] ?? "", $d["file"] ?? "", $d["lib"] ?? "");
}' 2>/dev/null | grep -E '\|')
NBT=0
while IFS='|' read -r el cls file lib; do
	[ -z "${el:-}" ] && continue
	NBT=$((NBT + 1))
	pb=""
	f="htdocs/${file#/}"
	l="htdocs/${lib#/}"
	[ -n "$file" ] && ! git cat-file -e "$REF:$f" 2>/dev/null && pb="$pb fichier($file)"
	[ -n "$lib" ] && ! git cat-file -e "$REF:$l" 2>/dev/null && pb="$pb lib($lib)"
	if [ -n "$cls" ] && [ -n "$file" ] && git cat-file -e "$REF:$f" 2>/dev/null; then
		git show "$REF:$f" 2>/dev/null | grep -qiE "^(final )?(abstract )?class $cls\b" || pb="$pb classe($cls)"
	fi
	if [ -n "$pb" ]; then
		echo "  ✗ $el :$pb"
		DEFAUTS=$((DEFAUTS + 1))
	fi
done <<< "$TYPES"
echo "  $NBT type(s) vérifié(s)"

# ──────────────────────────────── 3. hooks ──────────────────────────────────
echo
echo "-- Hooks --"
for h in sendMail sendMailAfter; do
	if git grep -q "executeHooks('$h'" "$REF" -- htdocs/core/class/CMailFile.class.php 2>/dev/null; then
		echo "  ✓ $h"
	else
		echo "  ✗ $h : le cœur ne l'appelle plus — la reprise des envois ne marcherait pas"
		DEFAUTS=$((DEFAUTS + 1))
	fi
done

# ───────────────────────────── 4. signatures ────────────────────────────────
echo
echo "-- Signatures sensibles --"
verifie_signature() {
	local nom="$1" fichier="$2"
	local ici la
	ici=$(grep -hm1 "^function $nom(" "$ROOT/htdocs/$fichier" 2>/dev/null | tr -d ' ')
	la=$(git show "$REF:htdocs/$fichier" 2>/dev/null | grep -m1 "^function $nom(" | tr -d ' ')
	if [ -z "$la" ]; then
		echo "  ✗ $nom() : introuvable dans $REF"
		DEFAUTS=$((DEFAUTS + 1))
	elif [ "$ici" != "$la" ]; then
		# Un AVERTISSEMENT, pas un défaut : une signature qui bouge n'est pas
		# forcément une rupture pour nous. Cas réel rencontré le 2026-12-07 —
		# restrictedArea() a vu son 9e paramètre renommé de $mode en $nodie, avec
		# EXACTEMENT la même sémantique (1 = rendre 0 au lieu d'arrêter), et un
		# nouveau $mode (read/write/delete) ajouté en 10e. Nos appels passant 9
		# arguments restent donc justes. Seul un humain peut trancher cela, d'où
		# l'affichage des deux signatures en entier.
		echo "  ⚠ $nom() : signature différente — à RELIRE (pas forcément une rupture)"
		echo "      ici   : $ici"
		echo "      $REF : $la"
		AVERTS=$((AVERTS + 1))
	else
		echo "  ✓ $nom()"
	fi
}
verifie_signature restrictedArea core/lib/security.lib.php
verifie_signature complete_head_from_modules core/lib/functions.lib.php

# ───────────── 4b. le code respecte-t-il le phpmin ANNONCÉ ? ────────────────
#
# Le descripteur annonce une version minimale de PHP. Rien ne garantissait que le
# code la respecte : une syntaxe ou une fonction plus récente s'y glisse sans
# bruit, et le module casse chez qui tourne encore sur l'ancienne version.
#
# Le cas réel : l'ERP iProspective sert Dolibarr en PHP 7.4 (socket compta-74)
# alors que le PHP en ligne de commande de la même machine est en 8.5. Un
# `php -v` dans un terminal ne dit donc RIEN de ce qui exécute l'application —
# c'est l'erreur que j'ai commise le 2026-12-08.
echo
echo "-- Respect du phpmin annoncé --"
PHPMIN=$(grep -m1 'phpmin' "$MODULE/core/modules/modMMIMail.class.php" 2>/dev/null \
	| grep -oE '[0-9]+, *[0-9]+' | tr -d ' ' | tr ',' '.')
if [ -z "$PHPMIN" ]; then
	echo "  ⚠ phpmin introuvable dans le descripteur"
	AVERTS=$((AVERTS + 1))
else
	echo "  annoncé : PHP $PHPMIN"
	BIN="php${PHPMIN}"
	if command -v "$BIN" >/dev/null 2>&1; then
		KO=0
		NB=0
		for f in $(find "$MODULE" -name '*.php' -not -path '*/test/fixtures/*' | sort); do
			NB=$((NB + 1))
			if ! "$BIN" -l "$f" 2>&1 | grep -q 'No syntax errors'; then
				echo "  ✗ $(basename "$f") : syntaxe refusée par PHP $PHPMIN"
				DEFAUTS=$((DEFAUTS + 1))
				KO=$((KO + 1))
			fi
		done
		echo "  $NB fichier(s) analysé(s) par PHP $PHPMIN, $KO en défaut"
	else
		echo "  ⚠ php$PHPMIN absent de cette machine : syntaxe non vérifiable ici"
		AVERTS=$((AVERTS + 1))
	fi
	# Les fonctions, que le lint ne voit pas : il les accepte et elles manquent
	# à l'exécution.
	TROUVE=0
	for fn in str_contains str_starts_with str_ends_with array_is_list enum_exists \
		array_key_first_php8 fdiv get_debug_type; do
		N=$(grep -rho "\b${fn}(" "$MODULE" --include='*.php' 2>/dev/null | wc -l)
		if [ "$N" -gt 0 ]; then
			echo "  ✗ $fn() : $N appel(s) — fonction absente de PHP $PHPMIN"
			DEFAUTS=$((DEFAUTS + 1))
			TROUVE=1
		fi
	done
	[ "$TROUVE" -eq 0 ] && echo "  aucune fonction postérieure à PHP $PHPMIN"
fi

# ──────────────────── 5. colonnes de llx_actioncomm ─────────────────────────
echo
echo "-- Colonnes de llx_actioncomm (reprise d'agenda) --"
for c in email_msgid email_from email_to email_tocc note label datep elementtype fk_element; do
	if git show "$REF:htdocs/install/mysql/tables/llx_actioncomm.sql" 2>/dev/null | grep -qE "\b$c\b"; then
		:
	else
		echo "  ✗ $c : absente en $REF"
		DEFAUTS=$((DEFAUTS + 1))
	fi
done
echo "  9 colonne(s) vérifiée(s)"

echo
if [ "$DEFAUTS" -eq 0 ] && [ "$AVERTS" -eq 0 ]; then
	echo "✓ aucun défaut : le module est compatible $REF"
	exit 0
fi
if [ "$DEFAUTS" -eq 0 ]; then
	echo "✓ aucun défaut bloquant, mais $AVERTS signature(s) à relire avant de migrer sur $REF"
	exit 0
fi
echo "✗ $DEFAUTS défaut(s) à traiter avant de migrer sur $REF ($AVERTS avertissement(s))"
exit 1
