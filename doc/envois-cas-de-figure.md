# Reprise des envois — tous les cas de figure (RM3346)

Ce document recense les situations qu'un envoi Dolibarr peut rencontrer quand
`MMIMAIL_TAKEOVER_SENDING` est actif, et ce que le module fait dans chacune.
Il a été écrit **après avoir mesuré** la configuration réelle, pas déduit du code.

## Le montage réel, mesuré le 2026-12-07

Ce que la lecture du seul code ne montre pas :

| Élément | Où il vit | Portée |
|---|---|---|
| Serveur IMAP de dépôt | `MULTISMTP_IMAP_CONF_SERVER` (+ `_PORT`, `_TLS`) | **globale** |
| Identifiant et mot de passe IMAP | `llx_user2smtp.imap_id` / `.imap_pw` | par utilisateur, **en clair** |
| Serveur SMTP | *rien* par utilisateur ; `MULTISMTP_SMTP_ENABLED = 0` | configuration globale Dolibarr |

Sur l'environnement de développement : 15 lignes dans `llx_user2smtp`, les 15 avec
un mot de passe IMAP, **aucune** avec un serveur. Un script qui n'aurait lu que la
table aurait conclu, à tort, que rien n'est configuré — c'est l'erreur que
`mmimail_import_multismtp.php` évitait d'emblée après cette mesure.

Conséquence : **aujourd'hui, les envois partent tous de la même adresse SMTP
globale**, et c'est multismtp qui les dépose, un par un, dans la boîte de leur
expéditeur. C'est précisément ce que RM3346 remplace.

## Axe A — qui envoie

| Cas | Situation | Comportement |
|---|---|---|
| A1 | Utilisateur connecté, compte mmimail actif | SMTP du compte, dépôt dans ses Envoyés |
| A2 | Utilisateur connecté, **aucun** compte | Configuration Dolibarr conservée, trace en journal. L'envoi part : on ne bloque pas un envoi pour un défaut de configuration |
| A3 | Aucun utilisateur (cron, API, paiement en ligne) | Compte de `MMIMAIL_DEFAULT_SEND_ACCOUNT` |
| A4 | A3 **et** la constante vaut 0 | Configuration Dolibarr conservée |

## Axe B — état de la reprise

| Cas | Situation | Comportement |
|---|---|---|
| B1 | `MMIMAIL_TAKEOVER_SENDING = 0` (valeur livrée) | Le module ne touche à **rien**. C'est l'état par défaut : installer le module ne change pas les envois du jour au lendemain |
| B2 | `= 1` | Reprise active |
| B3 | Module désactivé | Aucun hook ne s'exécute |

## Axe C — cohabitation avec multismtp

| Cas | Situation | Comportement |
|---|---|---|
| C1 | multismtp actif, `MULTISMTP_IMAP_ENABLED = 1` | **mmimail NE dépose PAS.** Deux `APPEND` pour un envoi donneraient deux exemplaires dans Envoyés, avec deux UID, donc deux messages distincts pour la collecte. Trace en journal, et la collecte rattrapera le message par son `Message-ID` |
| C2 | multismtp actif, dépôt désactivé | mmimail dépose seul |
| C3 | multismtp absent ou éteint | mmimail dépose seul |

C1 est l'état **actuel**. Le défaut qu'il évite serait silencieux : l'envoi part,
rien n'échoue, et l'utilisateur découvre les doublons dans son client.

## Axe D — l'envoi lui-même

| Cas | Situation | Comportement |
|---|---|---|
| D1 | Envoi réussi | Dépôt puis indexation |
| D2 | Échec SMTP (authentification, réseau) | **Rien n'est déposé ni indexé.** Dolibarr annonce l'échec ; le message n'est pas perdu, il reste dans le formulaire |
| D3 | Rejet pour taille (`552`) | Comme D2. Observé en production le 2026-11-25 : deux messages de plus de 20 Mo jamais partis |

## Axe E — le dépôt

| Cas | Situation | Comportement |
|---|---|---|
| E1 | `Envoyés/AAAA` existe | `APPEND` direct |
| E2 | Le sous-dossier de l'année manque | Créé, puis `APPEND` |
| E3 | IMAP injoignable | L'envoi **est déjà parti** : on ne le refait pas. Trace en journal, la collecte rattrapera |
| E4 | `APPEND` refusé (quota, droits) | Comme E3 |

La règle qui traverse E3 et E4 : **un dépôt raté ne fait jamais échouer un envoi
déjà parti.** L'inverse enverrait le message deux fois.

## Axe F — ce que l'agenda garde

| Cas | Situation | Comportement |
|---|---|---|
| F1 | Envoi repris, dépôt réussi | L'événement d'agenda garde date, sujet et lien vers l'objet ; son corps et ses pièces jointes sont retirés — le message est dans l'index et sur le serveur |
| F2 | Envoi repris, dépôt raté | L'événement garde **tout** : rien n'a été mis à l'abri, on ne vide pas |

## Ordre de bascule

1. `mmimail_import_multismtp.php --survey` — lire ce qui serait fait ;
2. `--import --write` — créer les comptes, **inactifs**, mots de passe chiffrés ;
3. vérifier et activer les comptes un par un, laisser la collecte tourner ;
4. `--disable-multismtp --write` — éteindre son SMTP et son dépôt ;
5. activer `MMIMAIL_TAKEOVER_SENDING` ;
6. envoyer depuis une fiche et vérifier dans le client de messagerie.

`llx_user2smtp` n'est **pas** supprimée : tant que l'étape 6 n'a pas réussi, elle
est la seule copie des mots de passe. multismtp n'est pas désinstallé non plus,
pour la même raison — une désinstallation emporterait sa table.

## Ce qui reste à prouver

Les trois derniers critères d'acceptation demandent un **envoi réel** : départ du
bon SMTP, apparition dans le bon dossier, vérification en IMAP et en base. Ils ne
peuvent pas être validés par les tests automatisés, qui ne joignent pas de serveur
SMTP. À faire en recette, après l'étape 5.
