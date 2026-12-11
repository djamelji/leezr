# ADR-963 — Simulation PROD du stockage canonique (lecture seule) — 2026-12-11

Script : lecture des références métier des producteurs intégrés + `stat` des fichiers, dans une transaction MySQL
`READ ONLY` (toute écriture accidentelle est refusée par la base), envoyé par l'entrée standard (aucun fichier déposé sur
le serveur). Sortie : des nombres uniquement (aucun chemin, aucun nom de document, aucun contenu). Le même script exécuté
sur DEV retrouve exactement les compteurs canoniques déjà en place (Leezr Logistics 7 763 870 o ; total 8 650 008 o) :
il est fidèle au backfill réel.

## État de PROD

| Mesure | Valeur |
|---|---|
| Version PROD | release du 2026-12-08 (`d44a591`), dernière migration `2026_12_31_000040` : le registre (`000400`→`000600`) n'existe pas encore |
| Sources de références présentes | 12 (les tables plus récentes — DSN, etc. — n'existent pas encore en PROD) |
| Chemins référencés | 3 (société n° 1, `pro`, **suspendue**) |
| Fichiers lisibles | **0** |
| Ancienne mesure (quota actuel) | 3 946 o (somme des tailles déclarées) |
| Mesure canonique projetée | 0 o lisible |
| Références multiples / contradictoires / écarts de taille | 0 / 0 / 0 |
| Orphelins | non mesurables (voir défaut ci-dessous) |
| Sociétés qui dépasseraient leur quota | **aucune** |

## Défaut PROD trouvé (hors stockage canonique, préexistant)

`shared/storage/app/private` appartient à `root:root` en `drwx------`, alors que le pool PHP du site tourne sous `web2`.
L'application ne peut donc **ni lire ni écrire** le disque privé : les 3 documents référencés sont illisibles et tout
nouveau dépôt échouerait en PROD. Le registre canonique, une fois déployé, signalerait 3 `reference_without_file`.

Correction proposée (décision du propriétaire — modification PROD) : `chown -R web2:client1` et `chmod 750` sur
`shared/storage/app/private`, puis vérifier un dépôt et un téléchargement réels. **Non appliquée.**

## Plan de déploiement proposé (décision du propriétaire)

1. Corriger les droits de `storage/app/private` (ci-dessus) — prérequis.
2. Déployer (migrations **additives** uniquement : `stored_files`, `company_storage_usage`, `quota_exclusion`,
   `storage_reconcile_runs`) ; `STORAGE_CANONICAL` reste à `false` en PROD (valeur par défaut hors staging) : l'ancienne
   mesure continue de gouverner le quota.
3. `php artisan storage:reconcile --scan` (prévisualisation) : contrôler les anomalies (attendu : 3 références sans
   fichier si les fichiers ne sont pas retrouvés).
4. `php artisan storage:reconcile --apply` : durée estimée < 1 s (débit de hachage mesuré sur DEV : ~118 Mo/s ; volume
   PROD négligeable). Relancer `--apply` : 0 enregistrement (idempotence).
5. Activer le compteur : `STORAGE_CANONICAL=true` + `config:cache`.
6. Contrôles : écran Abonnement de la société, carte Stockage de la fiche Platform, supervision Opérations › Usage,
   mesure de la nuit à 03h30.
7. **Rollback** : `STORAGE_CANONICAL=false` + `config:cache` → l'ancienne mesure reprend immédiatement ; les tables
   additives restent sans effet.

Aucune écriture PROD, aucun `--apply` PROD, aucune modification de configuration PROD n'a été faite.
