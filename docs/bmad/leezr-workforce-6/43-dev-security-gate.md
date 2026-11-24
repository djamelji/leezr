# Workforce 6.0 · 43 — DEV security gate : identifiants des comptes automatiques et préflight de déploiement

> 2026-11-24 · local · **aucun push, aucun déploiement, aucune intervention DEV / PROD, aucune rotation réelle, aucune
> donnée métier modifiée.** Aucun secret, aucun hash dans ce document.

## 1. Cause exacte des réinitialisations

| Chemin | Déclenché par | Effet avant correctif |
|---|---|---|
| `PlatformSeeder` (appelé par `SystemSeeder`) | **chaque** `system:sync` / `db:seed --class=SystemSeeder`, donc **chaque déploiement** | `admin@leezr.com` : mot de passe réécrit avec la valeur publique de développement **à chaque exécution** si `APP_ENV` ∈ {local, testing} ; rôle `super_admin` rattaché à un compte existant qui ne l'avait pas |
| idem, comptes `dev@` / `prod@leezr.com` | même déclencheur, si `APP_ENV` ∈ {local, testing} **ou** si `LEEZR_SEED_TEST_ADMINS` est renseigné (**quel que soit `APP_ENV`**, donc aussi en DEV / PROD) | créés **ou réinitialisés** à la valeur publique, rôle `admin` rattaché |
| `DevSeeder` | `leezr:dev-bootstrap` sur base **vide** (premier déploiement DEV), `leezr:dev-reset`, `db:seed` en local | `admin@leezr.com` + 5 comptes de démonstration (`owner@`, `admin@`, `bob@`, `trial@`, `pending@leezr.test`) créés **ou réinitialisés** à la valeur publique (le dépôt est public) |
| `DevBootstrapSeeder` | chaque déploiement DEV sur base existante | aucun identifiant (vérifié) |
| `scripts/audit842-*` | recettes | refusés hors clone d'audit **marqué** (vérifié) |

Le 24/11, sur `leezr.test` (`APP_ENV=local`), la mise à niveau a ainsi ré-haché les 3 comptes Platform (la valeur effective était déjà la valeur publique). Si DEV a tourné en `local`/`testing` ou avec `LEEZR_SEED_TEST_ADMINS`, chaque déploiement y a remis ces comptes à la valeur publique (cohérent avec les comptes exposés constatés le 19/11).

## 2. Correctif (règle : une synchronisation ne remplace jamais les identifiants d'un compte existant, quel que soit `APP_ENV`)

- **`App\Core\System\SeedCredentials`** : `upsert()` ne modifie **jamais** `password`, `password_set_at`, 2FA ni `remember_token` d'un compte existant ; un compte **créé** reçoit soit la valeur d'un fichier `LEEZR_SEED_PASSWORD_FILE` (**environnement isolé seulement** : `testing`, ou `local` sur base locale socket / loopback ; refusée si publique ou < 12 caractères), soit un aléatoire fort (réinitialisable par « mot de passe oublié »). Liste de valeurs publiques refusées. Aucun secret codé en dur.
- **`PlatformSeeder`** : `admin@leezr.com` créé **une seule fois** (`LEEZR_PLATFORM_ADMIN_PASSWORD` si forte, sinon aléatoire) ; **plus aucune écriture** d'identifiant sur un compte existant ; le rôle n'est rattaché **qu'à la création** ; `dev@` / `prod@` **ne sont plus créés** par une synchronisation ; le drapeau `LEEZR_SEED_TEST_ADMINS` est retiré.
- **`DevSeeder`** : les 6 comptes passent par `SeedCredentials::upsert` (création sans valeur publique, existants intacts) ; rôle Platform rattaché à la création seulement.
- **`platform:provision-dev-accounts --password-file=<fichier>`** : provisionnement **explicite** des comptes de développement, **refusé hors environnement isolé**, mot de passe lu dans un fichier (jamais en ligne de commande, jamais affiché, refusé si public), comptes existants intacts sauf `--reset-existing` (isolé seulement).
- Aucun compte supprimé, aucun mot de passe réel réinitialisé.

## 3. Tests

`DevSecurityGateSeedCredentialsTest` (4 tests, 43 assertions) :
1. `system:sync` en `testing`, `local`, `production`, puis `local` à nouveau : hachés, `updated_at`, rattachements rôle-utilisateur et permissions de rôle **strictement identiques** ; le mot de passe réel du propriétaire reste valide ; le rôle `super_admin` retiré n'est **pas** rendu ; un opérateur sans rôle n'en reçoit aucun ; la création initiale n'utilise jamais la valeur publique ; `dev@` / `prod@` jamais créés.
2. Environnement partagé : `LEEZR_PLATFORM_ADMIN_PASSWORD` publique ou courte refusée ; un compte de démonstration créé hors environnement isolé n'a pas la valeur publique ; un compte existant garde ses identifiants via `upsert`.
3. Provisionnement : refusé avec une valeur publique, en `production`, en `staging` ; accepté en isolé depuis un fichier ; second passage sans effet sur un compte existant.
4. Préflight (§5).

**Clone** (`leezr_recipe_rc`, MySQL) : 3 `system:sync` successifs (`local`, `local`, `production`) → sommes de contrôle de `platform_users`, `platform_role_user`, `platform_role_permission`, `users` **identiques** (avant le correctif, un passage en `local` modifiait `platform_users`).

Suite complète et build : §9.

## 4. Audit DEV (lecture seule)

| Point | État |
|---|---|
| Identité, `APP_ENV`, `APP_DEBUG`, pilote Laravel, version MariaDB, comptes automatiques, migrations en attente, sauvegardes serveur, workers / tâches planifiées, ClamAV | **Non vérifié** : l'accès au serveur exige le mot de passe SSH, dont l'usage requiert une autorisation explicite non donnée dans ce mandat |
| Déclencheurs GitHub | **Vérifié** (lecture) : **0 webhook** ; workflow « Build & Deploy » sur **push vers `dev` et `main`** (un push = un déploiement) ; dernier déploiement DEV réussi : ADR-864 ; le workflow exécute le `deploy/deploy_release.sh` **du commit poussé** (le préflight s'appliquera dès le prochain déploiement) |
| Données DEV disponibles localement | copie du 19/11 (`leezr_clone_devremote_20261119`, MariaDB → importée en MySQL) : préflight en conditions DEV (`APP_ENV=staging`, debug off) → **REFUSÉ, 6 comptes** acceptent la valeur publique (ci-dessous) |

## 5. Préflight de déploiement

**`php artisan deploy:preflight --target=dev|prod --expect-database=<db>`** (lecture seule) refuse :
cible non déclarée ou incohérente (`prod` exige `APP_ENV=production` ; `dev` refuse `production`) ; `APP_ENV` = `local` / `testing` ; `APP_DEBUG` actif ; `LEEZR_SEED_TEST_ADMINS` renseigné ; `LEEZR_PLATFORM_ADMIN_PASSWORD` publique ; antivirus `simulated` ; base différente de celle attendue ; **tout compte Platform ou de démonstration qui accepte encore une valeur publique** (vérification bcrypt, **e-mails seulement**).

**`deploy/deploy_release.sh`** : étape **[4.8] préflight** avant toute sauvegarde ou migration, dans **les deux branches** ; la **sauvegarde vérifiée** (`mysqldump` → gzip → `gzip -t` → `CREATE TABLE` ≥ 1 → « Dump completed ») est désormais une fonction commune **appelée aussi en DEV** (avant : PROD seulement) ; lecture des clés `.env` durcie (une clé absente ne termine plus le script en silence : contrôle explicite). `set -euo pipefail` global : un échec de préflight, de sauvegarde, de migration ou de `notifications:check-topics` arrête le déploiement **avant la bascule** (l'ancienne release reste servie).
Testé hors serveur : fonction de sauvegarde extraite et exécutée contre un clone local (succès vérifié ; base inexistante → `ERROR … ABORT`, code 1 ; identifiants absents → `ERROR … ABORT`, code 1).

## 6. Comptes nécessitant une rotation (état connu : copie DEV du 19/11 — à reconfirmer par le préflight sur DEV)

| Compte | Type | Dépendances |
|---|---|---|
| `admin@leezr.com` | Platform, propriétaire (super_admin) | **accès administrateur légitime à préserver** |
| `owner@leezr.test`, `admin@leezr.test`, `bob@leezr.test`, `trial@leezr.test`, `pending@leezr.test` | Company, démonstration | recettes DEV ; aucune intégration API ne dépend d'un mot de passe (les comptes de service ont leurs propres jetons) |

## 7. Procédure de rotation préparée (**non exécutée** — GO explicite requis)

1. Sauvegarde vérifiée de la base DEV (même procédure que §5).
2. **Propriétaire d'abord** (éviter le verrouillage) : le propriétaire définit un mot de passe privé pour `admin@leezr.com` par « mot de passe oublié » (lien vers sa boîte réelle) et active la 2FA ; vérification de connexion **par le propriétaire**.
3. Comptes de démonstration : `docs/bmad/leezr-4-0/incident-833/lock-demo-accounts.php` (déjà testé sur clone) — à blanc d'abord, puis `--apply --confirm-database=<base DEV>` : mot de passe aléatoire **jamais affiché**, `remember_token` vidé, sessions, jetons Sanctum et jetons de réinitialisation supprimés ; refus automatique si un compte n'a plus la valeur publique.
4. Vérifications : `verify-old-password-dead.sh` ; journal d'audit `auth.login` des comptes concernés depuis l'exposition (2026-04-19) pour détecter des connexions inattendues ; `deploy:preflight` → plus aucun compte exposé.
5. Recettes DEV : comptes de recette dédiés, mots de passe en fichiers hors dépôt.

## 8. Sauvegardes

| Emplacement | État |
|---|---|
| `leezr` local | `~/leezr-backups/leezr-test-rc-20261124T151729Z/leezr.sql` (SHA-256 vérifié, **restauration prouvée** dans `leezr_clone_restorecheck_rc`) + `storage/app/upgrade-backups/leezr-20261124T151746Z.sql` |
| DEV (serveur) | sauvegardes du 19/11 (`shared/backups/pre-rc2_*`) et copie poste `~/leezr-backups/dev-20261119T161942Z/` — **état actuel non vérifié** ; désormais **chaque déploiement DEV sauvegarde et vérifie** avant de migrer |

## 9. Résultats

PHP complet : **5 054 réussis, 0 échec, 13 ignorés** (après adaptation de `PlatformRolesCrudTest`, qui s'appuyait sur la création automatique de dev@ / prod@ supprimée) ; tests du gate 4 / 4 ; build vert ; `bash -n deploy/deploy_release.sh` OK.

## 10. Risques restants

- État réel de DEV inconnu (`APP_ENV`, `APP_DEBUG`, comptes) : le préflight le révélera **et bloquera** le déploiement tant qu'un compte exposé ou une configuration dangereuse subsiste.
- Le mot de passe SSH partagé DEV / PROD / ISPConfig reste dans l'historique public du dépôt (ADR-663, ouvert).
- OP-2bis PROD (comptes au mot de passe public) toujours non appliqué.
- Le rôle `admin` Platform reçoit les nouvelles permissions du catalogue non marquées « explicites » (politique ADR-852 existante) — aucun nouveau droit sensible n'y entre (les droits RC sont exclus).
- Les comptes de démonstration créés désormais ont un mot de passe aléatoire : les développeurs locaux définissent `LEEZR_SEED_PASSWORD_FILE` ou utilisent `platform:provision-dev-accounts`.

## 11. Procédure de déploiement DEV révisée (sur GO distinct)

1. GO rotation → §7 (propriétaire, puis comptes de démonstration) ; `APP_ENV` DEV ≠ local / testing et `APP_DEBUG=false` (corriger le `.env` partagé si besoin, sur GO).
2. Sur le serveur, à blanc : `php artisan deploy:preflight --target=dev --expect-database=<base DEV>` avec le code de la RC → **OK** exigé.
3. Push de `dev` → workflow : préflight [4.8] → sauvegarde vérifiée → `migrate` (11 migrations) → `leezr:dev-bootstrap` → `system:sync` → `notifications:check-topics` → bascule.
4. Après : `migrate:status` (0), `notifications:check-topics` (47 / 47), `documents:scanner-check`, recette DEV (doc 40 §12).
5. **Rollback** (préparé, non déclenché) : `deploy/rollback.sh <release précédente>` **avec cible explicite** ; migrations additives (rollback du code suffisant) ; restauration de la sauvegarde [4.9] du déploiement en cas de besoin.

## 12. Verdict

**NO-GO DEV en l'état** tant que : (a) la rotation des comptes exposés n'est pas faite (GO distinct), (b) `APP_ENV` / `APP_DEBUG` de DEV ne sont pas vérifiés. Ces deux points sont désormais **garantis par le préflight**, qui refusera le déploiement sinon. **GO technique** pour la consolidation Git du correctif.
