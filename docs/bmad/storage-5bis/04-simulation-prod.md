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

### Analyse (lecture seule, 2026-12-11)

| Élément | Constat |
|---|---|
| Pool PHP du site | `/etc/php/8.4/fpm/pool.d/web2.conf` : `user = web2`, `group = client1` |
| Parents | `web2/shared`, `shared/storage`, `storage/app` : `web2:client1 755` |
| `storage/app/private` et `private/documents` | `root:root 700`, créés le **2026-03-28 00:52** |
| `private/documents/seed` et ses 3 fichiers | `web2:client1 755` (les fichiers **existent** : ils sont seulement inaccessibles) |
| Autres entrées `root` dans `shared/storage` | 36 vues compilées (`framework/views`, déploiement du 08/12), `logs/queue-ai.log`, 8 rapports `system-sync-*.json` |
| Planificateur / workers | **tous sous `web2`** (processus vérifiés) : planificateur et relance du worker `default` = cron ISPConfig `/etc/cron.d/ispc_chrooted_web2` ; workers `ai` / `default` = unités systemd `User=web2`. (Correction : un premier relevé les attribuait à tort à `debian`.) |
| DEV (web3) | même schéma : `private` correct mais 258 journaux et 37 vues `root` |

**Origine.** Le déploiement (`deploy/deploy_release.sh`, exécuté en root) lance toutes les commandes artisan en root :
tout fichier ou dossier qu'elles CRÉENT dans le stockage partagé appartient à root. Le 2026-03-28, l'amorçage des
documents de démonstration (ADR-422, `migrate:fresh --seed` de l'époque) a créé `storage/app/private` et `documents`
en root avec le mode 700 que Laravel donne aux dossiers privés ; le correctif ADR-422 du même jour n'a rendu à `web2`
que le sous-dossier `seed`, pas ses parents. Chaque déploiement recrée en root des vues compilées et des journaux.

### Correction durable (commit `873d2e40`, DEV)

Étape `[7.6]` du déploiement, après la dernière commande artisan et **avant** la bascule : seules les entrées de
`shared/storage` appartenant à root sont rendues au propriétaire du vhost (`find -user root -o -group root -exec chown`)
— pas de chown général, modes inchangés (le disque privé reste 700 propriétaire seul), jamais 777, rien d'exposé
publiquement (aucun lien `public/storage`, ADR-401). Puis l'utilisateur du site doit lire **et** écrire le disque privé,
les journaux et les vues compilées, sinon le déploiement s'arrête avant la bascule. **Recette DEV** : 297 entrées
rendues à `web3`, 0 entrée root restante, contrôle passé, déploiement réussi.

Au prochain déploiement PROD (décision du propriétaire), cette étape corrige PROD d'elle-même ; aucune commande manuelle
n'est nécessaire. `bootstrap/cache` recevait `chmod -R a+rw` (préexistant : `config.php` et les routes, fichiers PHP exécutés, étaient
modifiables par tout compte de la machine) : resserré à `u=rwX,go=rX` (propriétaire = utilisateur du site, seul
écrivain), et ajouté au contrôle lecture/écriture d'avant bascule.

### Contrôles après correction (à intégrer au runbook)

1. `sudo -u web2 test -r -w -x shared/storage/app/private` (et `logs`, `framework/views`) — fait par le déploiement.
2. `find shared/storage -user root` → 0.
3. Les 3 documents existants : téléchargement 200 depuis l'application (avec un compte autorisé de la société).
4. Écriture : un dépôt réel d'une société de recette, puis son retrait (fichier conservé hors quota, ADR-771).
5. Workers : `systemctl status leezr-queue-ai-web2 leezr-queue-default-web2`, journaux écrits par `web2`.
6. Isolation : aucune URL publique ne sert `storage/app/private` (route PHP authentifiée seulement).

## Plan de déploiement proposé (décision du propriétaire)

1. Droits du stockage partagé : corrigés par l'étape `[7.6]` du déploiement lui-même (ci-dessus), contrôlés avant la bascule.
2. Déployer (migrations **additives** uniquement : `stored_files`, `company_storage_usage`, `quota_exclusion`,
   `storage_reconcile_runs`) ; `STORAGE_CANONICAL` reste à `false` en PROD (valeur par défaut hors staging) : l'ancienne
   mesure continue de gouverner le quota.
3. `php artisan storage:reconcile --scan` (prévisualisation) : contrôler les anomalies (attendu : les 3 fichiers
   existants à enregistrer, une fois les droits corrigés ; aucune référence sans fichier).
4. `php artisan storage:reconcile --apply` : durée estimée < 1 s (débit de hachage mesuré sur DEV : ~118 Mo/s ; volume
   PROD négligeable). Relancer `--apply` : 0 enregistrement (idempotence).
5. Activer le compteur : `STORAGE_CANONICAL=true` + `config:cache`.
6. Contrôles : écran Abonnement de la société, carte Stockage de la fiche Platform, supervision Opérations › Usage,
   mesure de la nuit à 03h30.
7. **Rollback** : `STORAGE_CANONICAL=false` + `config:cache` → l'ancienne mesure reprend immédiatement ; les tables
   additives restent sans effet.

Aucune écriture PROD, aucun `--apply` PROD, aucune modification de configuration PROD n'a été faite.
