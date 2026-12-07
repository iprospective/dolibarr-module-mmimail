# MMIMail — index des emails et webmail dans Dolibarr

Module MMI (iProspective) qui indexe les emails d'un ou plusieurs comptes IMAP
dans Dolibarr **sans les déplacer et sans les marquer lus**, les rattache aux
tiers, contacts et objets (devis, commandes, factures), et fournit un webmail
intégré affichant ces rattachements.

Principe : **IMAP reste la source**. Dolibarr stocke les métadonnées, le texte
nettoyé du corps et un pointeur vers le message (compte, dossier, UIDVALIDITY,
UID). Les pièces jointes ne sont **jamais** copiées : elles sont relues en IMAP à
la demande.

Développé par iProspective pour un client, puis publié. Le cahier des charges et le
suivi de chantier restent dans le gestionnaire de projet interne (ticket RM3217).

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

## Mise à jour du module — resynchroniser le descripteur

Dolibarr n'écrit `MAIN_MODULE_MMIMAIL_TABS_*` et `MAIN_MODULE_MMIMAIL_HOOKS` qu'à
l'**activation** du module. Tout ce que le descripteur gagne ensuite — un onglet
renommé, une page déplacée, un contexte de hook — ne redescend jamais en base : le
module continue de tourner avec la configuration du jour de son activation, sans
que rien ne le signale.

C'est arrivé (RM3375) : les trois onglets pointaient vers `mmimail_tab.php`,
supprimée depuis son renommage en `exchanges.php`, et `..._HOOKS` valait `[]`
alors que le descripteur déclare trois contextes — donc ni la liste des échanges
ni la reprise des envois n'étaient appelées.

**Après tout déploiement qui touche `$this->tabs`, `$this->module_parts`, les
menus ou les droits :**

```bash
php8.3 scripts/mmimail_refresh_descriptor.php --check    # diagnostic, n'écrit rien
php8.3 scripts/mmimail_refresh_descriptor.php --apply    # resynchronise
```

`--check` sort en 1 s'il reste un écart : utilisable tel quel dans une procédure
de mise en production. Il couvre **les onglets, les hooks et les menus** — les
menus ont été ajoutés en RM3333, après qu'une entrée déclarée au descripteur est
restée absente de la base, laissant une page inaccessible sans que rien ne le
signale. Le contrôle vérifie aussi que la page de chaque onglet
**existe sur le disque** — un onglet dont la chaîne est correcte mais dont la
page a disparu mène l'utilisateur à une erreur, et c'est précisément ce qui
s'était produit.

⚠ Ne **pas** désactiver/réactiver le module pour obtenir le même résultat : la
désactivation supprime les permissions de `llx_user_rights`, et il faudrait
réattribuer à la main les accès aux boîtes de chaque commercial. Le script ne
touche que les constantes.

## Reprendre les emails de l'agenda (RM3347)

L'agenda Dolibarr (`llx_actioncomm`) a servi de dépôt aux emails envoyés par
l'ERP : **74 051 emails et 148 Mo de notes** accumulés depuis 2022. L'agenda doit
redevenir un agenda — il garde l'événement, sa date, son sujet et son lien vers
le devis ou la facture ; le contenu vit dans mmimail.

```bash
php8.3 scripts/mmimail_import_agenda.php --survey                  # état, n'écrit rien
php8.3 scripts/mmimail_import_agenda.php --import --all            # SIMULATION
php8.3 scripts/mmimail_import_agenda.php --import --all --write    # importe
php8.3 scripts/mmimail_import_agenda.php --purge-notes --all       # simulation
php8.3 scripts/mmimail_import_agenda.php --purge-notes --all --write
```

**Pourquoi l'import et pas l'appariement.** On a d'abord cherché à apparier
l'agenda et les boîtes par Message-ID : **aucun** des 74 051 identifiants ne s'y
retrouve, même en ignorant les chevrons. Les envois de l'ERP n'ont jamais été
déposés dans un dossier « Sent » collecté. Il n'y a donc rien à apparier et
aucun doublon à craindre. L'outil vérifie quand même l'appariement à chaque
passage : la mesure valait pour ce parc, à cette date, et un module d'envoi
reconfiguré changerait la réponse.

**Ce que l'import reconstruit** : l'expéditeur et ses destinataires (adresses
normalisées), le sujet (celui de l'email, pas le libellé préfixé par Dolibarr),
le corps débarrassé de son HTML, la date, le **trackid lu dans le Message-ID**
— c'est lui qui rattache l'email à sa propale ou sa facture — et les
rattachements que portait l'événement (tiers, contact, projet, document).

Ces messages n'ont **aucun emplacement IMAP**, et c'est normal : ils n'existent
dans aucune boîte. La relecture de l'original et les pièces jointes ne sont donc
pas disponibles pour eux — seul le texte conservé par l'agenda l'est.

**La purge se défend toute seule**, et il faut la laisser faire :

- elle **refuse de tourner** s'il reste des emails non importés ;
- elle vérifie, note par note, que le message existe **avec un corps non vide** ;
- une note dont l'email n'est pas retrouvé n'est **jamais** touchée.

Pour une partie de ces 148 Mo, l'agenda est le seul exemplaire : une purge
permissive perdrait la donnée sans retour possible. C'est pour cela que les
trois temps sont séparés et que `--write` est toujours explicite.

**Les exemplaires fusionnés.** 556 événements de ce parc n'ont aucun message à
leur propre Message-ID, et leur contenu est pourtant bien repris : l'ERP a
renvoyé le même document quelques minutes plus tard (même devis, même
destinataire, trois minutes d'écart), et la collecte fusionne ces exemplaires.
Le relevé les compte **à part** — les ranger dans « à importer » donnait un
compteur qui ne tombait jamais à zéro, donc une purge bloquée à vie.

**Après la purge, l'espace n'est pas rendu tout de suite.** `llx_actioncomm`
reste à sa taille sur disque tant que la table n'est pas réorganisée :

```sql
OPTIMIZE TABLE llx_actioncomm;   -- VERROUILLE la table : en fenêtre de maintenance
```

À faire en connaissance de cause : sur ce parc la table pèse 1 Go, et
l'opération bloque l'agenda le temps qu'elle dure.

**Résultat mesuré sur l'environnement de dev (2026-10-05)** : 74 051 emails
repris (37 166 importés en deux passes, le reste déjà présent), 74 051 notes
vidées, **148,3 Mo libérés**, et **74 051 événements d'agenda intacts** — aucun
libellé perdu, 69 294 liens vers un document conservés. Le texte occupe 84 Mo
dans mmimail au lieu de 148 : le HTML des notes a été retiré.

## Le webmail (RM3333, lecture)

`mmimail_webmail.php` — trois zones sur une page : les dossiers, la liste du
dossier courant, le message ouvert. Accessible par le menu du module, droit
`message.read`.

**Chaque geste est un lien.** Pas de framework, pas d'appel asynchrone : l'URL
est partageable et le bouton « retour » du navigateur fonctionne. C'est ce qui
manque le plus souvent aux webmails intégrés.

**Tout se lit dans l'index.** Le serveur IMAP n'est sollicité que sur demande
explicite : relire un original, télécharger une pièce jointe, rafraîchir un
dossier. Une boîte injoignable n'empêche donc pas de consulter le courrier déjà
collecté — et ouvrir une page ne coûte aucune connexion.

**Rafraîchir un dossier** déclenche une passe de synchronisation *bornée* à ce
dossier et à 50 messages (`MMIMAIL_WEBMAIL_REFRESH_LIMIT`) : le geste sert à
voir le message qui vient d'arriver, pas à rattraper un retard de collecte. Une
page web qui lance une passe illimitée finit par expirer à moitié du travail.

**Les droits s'appliquent aux trois niveaux** — arborescence, liste, message. Un
filtre posé sur la seule liste laisserait deviner le reste en jouant sur l'URL ;
et un compte demandé sans y avoir droit est refusé, pas silencieusement ignoré.

### Sur la performance

Le ticket prévoyait une pagination par curseur pour éviter l'OFFSET profond.
Mesure faite avant d'écrire : l'OFFSET ne coûtait rien (180 ms à 70 000 comme à
0). Le coût venait du `LEFT JOIN` sur les emplacements et du `DISTINCT` qu'il
impose, qui force un tri de tout l'ensemble.

La sélection passe donc par `EXISTS` (`MmimailAcl::sqlFilterExists`) :

| cas | avant | après |
|---|---|---|
| liste générale, page 1 | 197 ms | **5 ms** |
| liste générale, page 1400 | — | 77 ms |
| un dossier | — | 9 ms |
| un dossier avec recherche | — | 26 ms |

Pas de pagination par curseur : elle aurait ajouté de la complexité pour un
problème qui ne se manifeste pas.

## Compatibilité des versions de Dolibarr (RM4056)

Le module tourne sur **19.0 et 24.0**. Vérifié le 2026-12-07, par la mesure et non
par principe :

```
scripts/mmimail_check_compat.sh upstream/24.0
```

Le script audite, contre une référence git de l'upstream et **sans rien
installer** : les 34 fonctions du cœur appelées, les 15 types d'objets du socle
Échanges (fichier, classe, bibliothèque d'onglets), les deux hooks dont dépend la
reprise des envois, les signatures sensibles, et les 9 colonnes de
`llx_actioncomm` que la reprise d'agenda lit. Il sort 1 s'il reste un défaut
bloquant, donc il s'emploie tel quel dans une procédure de migration.

À relancer à chaque montée de version : `… upstream/25.0`, et ainsi de suite.

### Ce que l'audit a trouvé

**Un vrai défaut, qui n'avait rien à voir avec la 24** : `mmimail_webmail.php`
appelait `verifCsrfToken()`, une fonction qui n'existe **nulle part** — ni en
19.0, ni en 24.0, ni dans le fork. Je l'avais supposée. Le premier utilisateur
authentifié qui aurait cliqué sur une action aurait eu une erreur fatale. La page
utilise maintenant le mécanisme réel du cœur : `define('CSRFCHECK_WITH_TOKEN', 1)`
avant son chargement fait vérifier le jeton par `main.inc.php`.

Un test (`test/cases/apicalls.test.php`) relève désormais **tous** les appels de
fonctions globales du module et vérifie que chacune est déclarée quelque part. Il
passe par `token_get_all()` et non par une expression régulière : une regex
attrapait `VALUES(` dans les requêtes SQL et `new MmimailAcl(`, avec 68 faux
positifs.

**Un faux positif instructif** : `restrictedArea()` a vu son 9e paramètre
renommé de `$mode` en `$nodie` entre 19.0 et 24.0, avec exactement la même
sémantique (`1` = rendre 0 au lieu d'arrêter le script), et un nouveau `$mode`
(`read`/`write`/`delete`) ajouté en 10e position. Nos appels à neuf arguments
restent donc justes. C'est pour ce genre de cas que le script distingue
**avertissement** et **défaut** : une signature qui bouge n'est pas forcément une
rupture, et seul un humain peut trancher.
