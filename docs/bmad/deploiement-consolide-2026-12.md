# Dossier de déploiement consolidé — décembre 2026 (préparation, ADR-964.5)

> Préparé le 2026-12-11 sur `dev`. `origin/main` = `d44a591e` (PROD actuelle).
>
> **Ce dossier n'autorise rien** : le push sur `main` et le déploiement PROD restent des décisions du propriétaire.

## 0. Trois portes distinctes

| Porte | Ce qu'elle signifie | Décideur | État |
|---|---|---|---|
| **GO technique** | Le code de `dev` est recetté, documenté et prêt à partir (tests, recettes, procédure, retour arrière) | Claude Code + ChatGPT | Prêt après le dernier PHPUnit vert |
| **Autorisation PROD** | Fusion `dev` → `main`, déploiement, réglages serveur listés au §4 | **Propriétaire** | À décider |
| **Ouverture commerciale** | Leezr vendu à de vrais clients, avec prélèvements LIVE | **Propriétaire** | Après le déploiement, la vérification PROD et l'audit « mois gratuit » |

## 1. Contenu livré (dev → main, environ 300 commits)

- **Workforce** : recette finale F01 à F07, discipline, catalogues d'absences, justificatifs de présence, congés. Workforce est en stabilisation (ADR-561).
- **Billing** : lots 3 à 6b, ADR-964.x et recette finale R01–R16 ; voir `billing-964-recette-finale-cloture.md`.
- **Deux P1 présents en PROD, corrigés sur dev** :
  - « mois gratuit » au renouvellement (6bd474a5) ;
  - Paie : récursion infinie de `nextActionOf`, page des périodes en erreur (96fae9bd).
- **Sécurité** :
  - clé Stripe LIVE refusée à l'exécution hors production (94effc01) ;
  - activation payante soumise au droit Facturation (d2d44685) ;
  - injection de formule bloquée sur tous les exports CSV (1f06252e, b7abc270) ;
  - HSTS progressif (b9ccbfbc).
- **Stockage canonique** (ADR-963) : registre alimenté, bascule **désactivée** en PROD (voir §4).

## 2. Migrations (31, toutes additives)

- Billing :
  - `2026_12_11_120000` à `150000` : source de prix, `renewal_key`, préavis de prix, motif de désactivation, motif de suspension ;
  - `2026_12_31_000100` à `000300` : remboursements ;
  - `2026_12_31_000700` à `001000` : paiement différé, intentions de dépense ;
  - `2027_01_02_000100` : `wallet_amount` ;
  - `2027_01_03_000100` : jours de rappel.
- Workforce : `2026_12_31_000050` à `000099` (expéditions, règles, congés, catalogues, justificatifs, discipline).
- Stockage : `2026_12_31_000400` à `000600` (registre des fichiers, exclusion du quota, passages de rapprochement).
- **Aucune suppression ni réécriture de données.** L'ancien code reste compatible avec le nouveau schéma, donc le retour arrière ne demande pas de `migrate:rollback`.

## 3. Avant le déploiement (lecture seule)

0. **SHA candidat figé** : le propriétaire choisit le commit exact de `dev` à fusionner. Ce commit, et lui seul, est déployé ; tout commit ultérieur suit un nouveau cycle.
   - Vérifier qu'aucun secret TEST ou LIVE n'est embarqué dans le dépôt à ce SHA (recherche `sk_`, `rk_`, `whsec_` hors tests et documentation).
1. **Sauvegarde** : `deploy_release.sh` fait une sauvegarde **vérifiée** avant `migrate` (gzip, structure SQL, marqueur de fin) et s'arrête si elle échoue. Recommandé en plus : un dump manuel horodaté.
2. **Stripe PROD** : l'endpoint `https://leezr.com/api/webhooks/payments/stripe` doit être abonné aux événements traités :
   - paiements : `payment_intent.succeeded`, `payment_intent.payment_failed` ;
   - enregistrement de carte : `setup_intent.succeeded`, `setup_intent.setup_failed` ;
   - remboursements : `charge.refunded`, `charge.refund.updated`, `refund.created`, `refund.updated`, `refund.failed` ;
   - litige : `charge.dispute.created` ;
   - SEPA : `mandate.updated` ;
   - moyens de paiement : `payment_method.detached`, `payment_method.deleted`, `payment_method.default_changed` ;
   - `checkout.session.completed`.
   - Vérifier aussi : le secret de signature est en place, et les clés LIVE ne sont présentes **qu'en production**.
3. **Planificateur et workers** (constat du 11/12) : la crontab web2 lance `schedule:run`, et `leezr-queue-default-web2` (systemd) est actif.
4. **Audit « mois gratuit »** : `php scripts/ops/billing-free-month-audit-readonly.php`. Il ne fait que des SELECT et n'affiche que des identifiants et des montants. **Son exécution est une décision du propriétaire.** Aucune régularisation automatique.

## 4. Réglages PROD — décisions du propriétaire

| Réglage | Proposition | Effet |
|---|---|---|
| `STORAGE_CANONICAL` | **laisser `false`** (défaut), puis rapprochement et activation contrôlée selon ADR-963 | L'ancienne mesure du quota décide et le registre est alimenté. La bascule viendra après 5bis-2 et un rapport de simulation PROD. |
| Droits du disque privé | à corriger **par le mécanisme de déploiement**, sous l'identité applicative `web2` (constat ADR-963 : `root` 700) | Sans cette correction, les dépôts et lectures de fichiers sont impossibles en PROD |
| `HSTS_MAX_AGE` | laisser 300 (défaut, production + HTTPS seulement) | Montée progressive, sans `includeSubDomains` avant l'inventaire des sous-domaines (runbook SSL §9.3) |
| HTTP → HTTPS (ISPConfig) | **vérifier** qu'elle est durablement active sur `leezr.com` / `www`, sans modification inutile | Runbook SSL |

## 5. Déploiement

1. Fusion `dev` → `main`, puis push. Le workflow `deploy.yml` (environnement « production », relecture requise) exécute `deploy/deploy_release.sh`.
2. Étapes du script :
   1. préflight ;
   2. sauvegarde vérifiée ;
   3. `migrate --force` ;
   4. `system:sync` ;
   5. caches ;
   6. **contrôle de santé avant la bascule** ;
   7. bascule atomique de `current` ;
   8. rechargement de PHP-FPM ;
   9. **redémarrage des workers** `leezr-queue-ai-web2` et `leezr-queue-default-web2`.
   - Un refus avant la bascule laisse la PROD intacte.
3. Le nouveau code s'applique aux jobs dès le redémarrage des workers, y compris le correctif « mois gratuit ».

## 6. Contrôles après le déploiement (lecture seule)

- `scheduler:heartbeat` est récent ; `schedule:list` contient les nouvelles tâches :
  - `billing:reconcile-spend-intents` (toutes les 5 min) ;
  - `billing:refunds-resume` (toutes les 10 min) ;
  - `billing:send-reminders` (08:00) ;
  - `storage:reconcile` (03:30) ;
  - `storage:reservations-recover` (toutes les 15 min) ;
  - `markets:social-model-sync` ;
  - `workforce:discipline-automation`.
- Aucune erreur `[billing]` ni `[stripe]` dans les journaux. Le journal `critical` ne contient **pas** « LIVE secret key refused » : en production, la clé LIVE est légitime.
- Webhook Stripe : un événement de test du tableau de bord est reçu (200) et dédupliqué.
- Pages : Facturation Company (4 onglets), Platform « Factures » et « Abonnements » (renouvellements bloqués), page des périodes de Paie (P1 corrigé).
- Le passage de `billing:renew` de la nuit suivante : aucune facture en double, `renewal_key` renseignée.

## 7. Retour arrière

- `deploy/rollback.sh /var/www/clients/client1/web2 <release>` (ou `--list` pour voir les releases) remet `current` sur la release précédente, recharge PHP-FPM et **redémarre les workers** (5fc315e3).
- Les migrations, additives, restent en place.
- Ne restaurer la sauvegarde vérifiée qu'en dernier recours (perte des écritures intervenues depuis).
- Stockage : `STORAGE_CANONICAL` reste `false`, donc rien à défaire.

## 8. Protection contre les prélèvements LIVE involontaires

- **Configuration Stripe effective** : la vérifier (mode, clés, secret webhook) **avant** que les workers et le planificateur reprennent sur le nouveau code. Les premiers renouvellements et relances partent du passage suivant de `billing:renew` et `billing:dunning` : relire leur liste prévisionnelle en lecture seule avant ce passage.
- Hors `production`, toute clé `sk_live_` / `rk_live_` est refusée **à l'enregistrement** (écran Platform) **et à l'exécution** (adaptateur Stripe). La provenance n'y change rien : configuration, base PROD copiée.
- Un test impose que tout appel à l'API Stripe passe par cette garde.
- DEV et recettes : Stripe TEST uniquement ; les clones de recette sont marqués.
- En PROD : les prélèvements réels démarrent avec les renouvellements et activations des clients réels. Avant l'**ouverture commerciale**, vérifier les prix publiés, les conditions de paiement différé et le mode de la politique de facturation.

## 9. Ajouts ADR-970 à ADR-972 (2026-12-12)

- **Migration additive** : `2027_01_12_000300_adr971_create_billing_disputes`, qui crée 3 tables neuves. Aucune table existante n'est touchée.
- **Webhook Stripe — action d'exploitation, à décider par le propriétaire** : l'endpoint doit aussi recevoir `charge.dispute.updated`, `charge.dispute.funds_withdrawn`, `charge.dispute.funds_reinstated` et `charge.dispute.closed`. Sans eux, seul l'ouverture du litige est enregistrée.
- **Scheduler — contrôle obligatoire avant l'ouverture commerciale** : constater en PROD une exécution réelle, c'est-à-dire un battement de cœur récent, `phase = active` sur la sonde et le cockpit, et une exécution récente des tâches métier. Un scheduler `never_started` ou `stale` bloque l'ouverture.
- **CI de tests** (`.github/workflows/tests.yml`) : elle ne déploie rien, ni directement ni indirectement.
  - Aucun `workflow_run` ni `repository_dispatch`, aucun secret, permissions `contents: read`.
  - `deploy.yml` est inchangé et ne dépend d'aucun résultat de tests.
  - **Exigence future** : rendre la CI obligatoire avant toute fusion et tout déploiement, par une protection de branche. C'est une décision du propriétaire, non appliquée.
- **Réconciliation des litiges** : la commande `billing:disputes-reconcile` est manuelle et n'est jamais planifiée. En dehors de la production, elle refuse toute clé LIVE.

## 10. Ajouts ADR-973 — topologie des files (2026-12-12)

- **Nouveau worker systemd** `leezr-queue-exports-{web2|web3}`, créé et activé par `deploy_release.sh` [6.6/9] : connexion `database-exports`, file `exports`. Sans lui, les extractions de données des sociétés restent en attente. À vérifier après le déploiement : `systemctl is-active leezr-queue-exports-<env>` et le journal `storage/logs/queue-exports.log`.
- **Le worker IA change de ligne de commande** (même unité `leezr-queue-ai-<env>`) : `queue:work database-long --queue=ai,long --timeout=300`, avec `TimeoutStopSec=330`. Il traite désormais aussi les tâches planifiées lancées à la demande (file `long`).
- **Arrêt gracieux** : les workers IA/long et exports redémarrent en `--no-block`. Un job en cours se termine ; le déploiement ne l'attend pas.
- **Variables d'environnement facultatives** : `DB_QUEUE_LONG_RETRY_AFTER` (420 par défaut) et `DB_QUEUE_EXPORTS_RETRY_AFTER` (2100 par défaut). Ne pas les abaisser sous le timeout du profil plus 15 s : `Adr973QueueTopologyTest` le refuse avec la configuration effective.
- **Jobs déjà en file : contrôle bloquant avant la bascule.**
  - Dans `deploy_release.sh` [8/9], `php artisan queue:topology --pre-deploy` refuse la bascule tant qu'un job attend encore sur une file vers laquelle sa classe n'est plus routée (export ou tâche lancée à la main sur `default`, issu de la release précédente), ou sur une file non déclarée. La release courante et les unités ne sont pas touchées.
  - Procédure : laisser le worker `default` courant les traiter (`php artisan queue:topology --pre-deploy` pour suivre), puis relancer le déploiement. Ne jamais purger la file ni réécrire un payload.
  - Les unités de worker ne sont installées qu'après la bascule [9.5/9].
- **Retour arrière vers une release antérieure à l'ADR-973.**
  - `rollback.sh` remet l'unité IA à sa commande d'avant l'ADR-973. Il signale les jobs `exports` et `long` en attente, puis arrête et désactive le worker exports.
  - Ces jobs restent dans la table et repartent au redéploiement de l'ADR-973 ; c'est la voie recommandée.
  - Pour les traiter sans redéployer : depuis la release la plus récente (qui connaît ces connexions), `php artisan queue:work database-exports --queue=exports --stop-when-empty --timeout=1800`, puis `php artisan queue:work database-long --queue=long --stop-when-empty --timeout=300`. Ces commandes sont lancées à la main, une seule à la fois, par l'exploitant.
- **Fenêtre de bascule** : entre le contrôle [8/9] et la bascule, l'ancien code web peut encore, pendant quelques secondes, avoir dispatché un job sur son ancienne file. Après la bascule, le contrôle est relancé à titre de signalement (WARN dans `deploy.log`, jamais de purge). Le worker `default` traite ce job comme avant l'ADR-973, avec l'ancien risque, une seule fois. Pour l'exclure totalement, déployer en dehors de toute demande d'extraction ou de lancement manuel de tâche (procédure d'exploitation, pas de mode maintenance imposé).
- **Garanties IA (limites)** :
  - La marque « opération terminée » est conservée 3 × `retry_after` du profil long (21 min par défaut). Elle protège les relivraisons dans cette fenêtre, pas indéfiniment.
  - Le résultat est enregistré pendant l'analyse, et la marque est posée juste après : un arrêt entre les deux laisse rejouer l'analyse, qui est alors comptée honnêtement comme un deuxième appel réel.
  - Aucune exécution externe exactement unique n'est promise.
- **Diagnostic** : `php artisan queue:topology [--json]` affiche la topologie effective (lecture seule).
