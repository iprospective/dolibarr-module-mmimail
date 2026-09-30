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
| Socle : tables, comptes IMAP/SMTP, interrupteur de synchro | RM3325 | en revue |
| Synchronisation IMAP incrémentale | RM3326 | en cours |
| Extraction du texte | RM3327 | en revue (MR !1) |
| Adresses et rattachement aux fiches | RM3328 | en cours |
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

## Tests

```bash
php8.3 test/run-tests.php          # campagne complète, sans serveur
```

Vérification sur un vrai serveur (lecture seule, ne modifie aucun message) :

```bash
MMIMAIL_IMAP_PASSWORD=… php8.3 test/live/collect-sample.php \
    --host=mail.example.com --login=user@example.com --folder="INBOX/2023" --limit=10
```

Le mot de passe passe par l'environnement, jamais en argument : il resterait
sinon dans l'historique du shell et dans la liste des processus.
