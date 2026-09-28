# MMIMail — index des emails et webmail dans Dolibarr

Module MMI (iProspective) qui indexe les emails d'un ou plusieurs comptes IMAP
dans Dolibarr **sans les déplacer et sans les marquer lus**, les rattache aux
tiers, contacts et objets (devis, commandes, factures), et fournit un webmail
intégré affichant ces rattachements.

Principe : **IMAP reste la source**. Dolibarr stocke les métadonnées, le texte
nettoyé du corps et un pointeur vers le message (compte, dossier, UIDVALIDITY,
UID). Les pièces jointes ne sont **jamais** copiées : elles sont relues en IMAP à
la demande.

Chantier et cahier des charges : ticket Redmine **RM3217** (pisceen/dolibarr).

## État

| Lot | Ticket | État |
|---|---|---|
| Pilote : mesure du fonds et accès IMAP | RM3324 | à faire |
| Socle : tables, comptes IMAP/SMTP, interrupteur de synchro | RM3325 | en cours |
| Synchronisation IMAP incrémentale | RM3326 | à faire |
| Extraction du texte | RM3327 | à faire |
| Adresses et rattachement aux fiches | RM3328 | à faire |
| Rattachement aux objets (devis, commande, facture) | RM3329 | à faire |
| Réconciliation des emplacements | RM3330 | à faire |
| Droits par utilisateurs et groupes | RM3331 | à faire |
| Onglets, recherche, visionneuse | RM3332 | à faire |
| Webmail (lecture) | RM3333 | à faire |
| Webmail (actions) | RM3334 | à faire |
| Webmail (écriture, envoi SMTP) | RM3335 | à faire |
| Carnet d'adresses et calendrier | RM3336 | à faire |
| Règles de tri et signatures multiples | RM3337 | à faire |
| Archivage annuel | RM3338 | à faire |
| Reprise de l'historique, cron, supervision | RM3339 | à faire |
| Recette et mise en production | RM3340 | à faire |

## Prérequis

- Dolibarr 19.0
- PHP 8.1+ — la librairie IMAP utilisée est **Webklex php-imap**, livrée avec
  Dolibarr (`includes/webklex/php-imap`). L'extension PHP `imap` n'est pas
  utilisée : elle est retirée de PHP 8.4.

## Licence

GPL-3.0-or-later
