# v2 / 10 — Phase 0 : plan d'exécution de la sécurité (ADR-900 / 901, mise à jour ADR-914.2)

**Votre GO du 27/11** couvre les vérifications et corrections **locales** non destructives, avec tests sur clones.
- Il ne couvre ni rotation effective sur DEV / PROD, ni suppression de compte, ni changement d'accès distant, ni push, ni
  déploiement. Chacune de ces opérations demande un GO distinct (§ 0.7).
- Aucun secret, hash, clé privée ni adresse de serveur n'apparaît dans ce document.
- Source de base : `../../leezr-workforce-6/44-security-remediation-gate.md` (R0 à R9). Ce document le met à jour et le
  complète.

## 0.1 Inventaire des secrets et accès compromis (au 27/11, valeurs jamais affichées)
| # | Secret ou accès | Exposition | État vérifié le 27/11 | Nouveau ? |
|---|---|---|---|---|
| S1 | **Mot de passe SSH commun** : comptes de déploiement DEV et PROD, administrateur ISPConfig | historique public depuis le 19/04 ; **et encore dans le `HEAD` public de `dev` et de `main`**, dans 6 fichiers de documentation (`docs/audit-2026-10/03, 04, 06, 08`, `docs/bmad/04-decisions.md`, `docs/refactor-2026-10/registre-progression.md`). ADR-901 le croyait caviardé dans le `HEAD`. | PROD : changé le 20/11 (déclaré, refus de l'ancien **non vérifié**). DEV et ISPConfig : **probablement actifs**. **Caviardé en local** (§ 0.4), pas encore publié. | **oui** (le `HEAD` public) |
| S1b | **Même valeur que le mot de passe de la boîte de messagerie Platform** (SMTP et IMAP de l'adresse d'administration). Les documents publics le désignent comme le mot de passe SMTP / IMAP. | identique à S1 | probablement actif ; utilisé par l'envoi des e-mails et par la relève `email:fetch-inbox` (toutes les 15 s) | **oui** |
| S2 | **Clé CI unique** `VPS_SSH_KEY` (et `VPS_USER` / `VPS_HOST` / `VPS_PORT`) pour `dev` **et** `main` | dans les secrets GitHub du dépôt ; créée le 18/02, **jamais tournée** | **Le compte CI dispose de `sudo` sans mot de passe** sur le serveur qui héberge DEV et PROD : la clé vaut un accès root (commentaire de `ssl-ops.yml`). Dépôt **public**, 1 collaborateur, **aucune protection de branche** sur `main` ni `dev`. Environnements `production` et `staging` présents mais **sans règle de protection** et non utilisés par les workflows. | **oui** (`sudo`, branches) |
| S3 | Workflows qui exécutent des actions root à distance | `ssl-ops.yml` : tout push qui modifie `scripts/ssl-ops-dev.sh` exécute le script en root ; `fix-apache.yml` : workflow « TEMPORARY — DELETE after use », déclenchable à la main, en root | **`fix-apache.yml` supprimé en local** ; `ssl-ops` lié à l'environnement `staging` en local (§ 0.4) | **oui** |
| S4 | Authentification SSH par mot de passe réactivée par un fichier `sshd_config.d` | constaté le 20/11 | non revérifié (aucun accès distant dans ce mandat) | non |
| S5 | 2 clés SSH non identifiées sur le compte DEV | constaté le 20/11 | non revérifié | non |
| S6 | **Stripe (test)** : clé secrète **et secret de signature du webhook** publiés | historique (seeder, du 09/03 au 08/11) | à régénérer dans le tableau de bord Stripe | **oui** (le secret du webhook) |
| S7 | Comptes applicatifs au mot de passe public | DEV : 6 comptes (5 Company et 1 Platform) sur la copie du 19/11 ; PROD : OP-2bis non appliqué | procédure de verrouillage **prouvée sur clone** (§ 0.5) | non |
| S8 | Copies locales du secret S1 | `.claude/settings.local.json` (96 commandes ; ignoré seulement par l'ignore global) ; 2 transcriptions de session sur ce poste | `.gitignore` du dépôt complété (§ 0.4) ; purge après la rotation (R9) | mis à jour |
| S9 | Clé d'agent DEV (poste) | locale, réservée au compte DEV | non utilisée | non |

**Balayage complet** du `HEAD` et de l'historique, par familles :
- clés Stripe live, clés privées, jetons GitHub / AWS / Slack / Anthropic, `APP_KEY`, mots de passe `.env` : **0** ;
- clé et secret de webhook Stripe de test : seulement dans l'historique (S6).

## 0.2 Procédure contrôlée de rotation
Principe : jamais deux accès coupés à la fois.
- Chaque étape est vérifiée avant la suivante.
- Chaque étape distante est exécutée par vous ou l'administrateur root, **jamais avec un secret dans une session de
  l'agent**.

| Étape | Opération | Exécutant | Vérification | Retour arrière |
|---|---|---|---|---|
| R0 | Canal de secours : console de l'hébergeur et clé root testée ; une session root reste ouverte pendant toute la séquence | vous | connexion root par clé | — |
| R1 | Sauvegardes vérifiées : DEV et PROD (dump, empreinte, restauration sur un clone local) ; copie chiffrée de `sshd_config.d`, des `authorized_keys` et des `.env` partagés | vous, puis l'agent pour la restauration sur clone | « Dump completed » ; empreinte ; clone restauré | sert de point de retour |
| R2 | Compte SSH **DEV** : nouveau mot de passe fort ; retrait des 2 clés inconnues (S5) après identification | vous | ancien mot de passe refusé ; clé CI et clé agent acceptées ; DEV répond | remettre l'`authorized_keys` sauvegardé ; mot de passe via la console |
| **R2b** | **Boîte de messagerie Platform** : nouveau mot de passe (ISPConfig › messagerie), puis mise à jour de `LEEZR_SMTP_PASSWORD` / `LEEZR_IMAP_PASSWORD` dans le `.env` partagé **de chaque environnement** et dans Platform › Messagerie (réglages en base) | vous | envoi test OK ; `email:fetch-inbox` relève sans erreur ; ancien mot de passe refusé (IMAP) | remettre l'ancienne valeur dans les `.env` **n'est pas souhaitable** : on corrige plutôt la nouvelle valeur. Le temps d'interruption est borné par l'ordre (boîte, puis `.env`, puis réglages). |
| R3 | Compte SSH **PROD** : confirmer le refus de l'ancien mot de passe (sinon le changer) | vous | refus ; clé CI acceptée ; page de santé PROD = 200 | idem R2 |
| R4 | **ISPConfig** : nouveau mot de passe administrateur ; 2FA du panneau si disponible | vous | connexion avec le nouveau ; ancien refusé | réinitialisation par la console |
| R5 | **`sshd`** : `PasswordAuthentication no` et `KbdInteractiveAuthentication no` dans le fichier fautif ; `sshd -t` ; rechargement, session root ouverte | vous | connexion par mot de passe refusée pour tous ; clés acceptées | restaurer le fichier sauvegardé, `sshd -t`, recharger |
| R6 | **CI** : deux paires de clés distinctes (DEV, PROD) en secrets **d'environnement** (`staging`, `production`) ; reviewers obligatoires sur `production` ; protection des branches `main` et `dev` (pas de force-push, pas de suppression) ; **`sudo` du compte CI restreint aux commandes du déploiement** ; ancienne clé retirée **après** un déploiement réussi de chaque environnement | vous (secrets, règles, sudoers) ; workflows préparés en local (§ 0.4) | run DEV puis run PROD verts avec les nouvelles clés ; ancienne clé refusée ; `sudo -l` du compte CI limité | les secrets du dépôt restent valables tant qu'on ne les a pas supprimés (repli automatique) |
| R7 | **Stripe test** : régénérer la clé secrète et le secret du webhook | vous | l'API refuse l'ancienne clé ; un événement de test est vérifié avec le nouveau secret | — |
| R8 | **Comptes applicatifs DEV** : d'abord vous (réinitialisation par e-mail, 2FA) sur le compte Platform, puis le verrouillage des comptes de démonstration (`lock-demo-accounts.php`, à blanc puis `--apply --confirm-database=<base DEV>`) | vous, puis l'agent | préflight DEV : 0 compte exposé | un compte verrouillé se rouvre par une réinitialisation (on ne restaure jamais une valeur publique) ; sauvegarde R1 |
| R9 | Purge des copies locales (S8) ; publication du caviardage du `HEAD` (§ 0.4) ; purge de l'historique (`git filter-repo` puis force-push) **optionnelle**, puisque les secrets auront été tournés | l'agent (local) ; push et force-push sur GO distincts | 0 occurrence locale ; 0 occurrence dans le `HEAD` public | la purge d'historique est irréversible pour les clones tiers : à décider à part |

**Ordre recommandé**
- R0, R1, puis **R2 avec R2b**, puis R4, R5, R3, R6, R7, R8, R9.
- On commence par la messagerie et DEV, car leur mot de passe est **encore lisible en clair dans le `HEAD` public**.

## 0.3 Dépendances qui risquent d'être interrompues
| Dépendance | Étape qui la touche | Effet si mal ordonnée | Protection |
|---|---|---|---|
| Déploiement CI DEV et PROD | R2, R3, R5, R6 | déploiement bloqué | clé CI vérifiée à chaque étape ; aucun déploiement pendant la séquence ; ancienne clé retirée en dernier |
| Workflow `ssl-ops` (root sur DEV) | R6 (sudo restreint) | diagnostic SSL impossible | intégrer ses commandes à la liste `sudo` autorisée, ou l'exécuter par l'administrateur |
| **Envoi des e-mails Platform et relève IMAP** (notifications, invitations, boîte de support) | R2b | e-mails non envoyés, relève en erreur toutes les 15 s | ordre boîte → `.env` → réglages, en une fenêtre courte ; surveiller `email:fetch-inbox` |
| Panneau ISPConfig (certificats, cron, PHP) | R4 | blocage du panneau | console de l'hébergeur ; fenêtre calme |
| Vos accès personnels, l'accès de l'agent DEV | R2, R5 | perte d'accès | R0 ; session root ouverte |
| Webhook Stripe de test (DEV) | R7 | événements de test refusés | mettre à jour le secret sur DEV en même temps (aujourd'hui, pas de clé sur DEV) |
| Scripts locaux qui utilisent `sshpass` | R2 à R5 | ils ne fonctionnent plus | **voulu** ; purge en R9 |
| **Prochain push sur `dev`** (119 commits locaux en avance) | toute étape | **déploiement immédiat** de tout le lot | aucun push pendant la phase 0 ; le préflight du déploiement refusera DEV tant que R8 n'est pas fait (prouvé localement) |

## 0.4 Mesures de protection immédiates
**Faites en local (commit ADR-914.2, non publiées)**
1. **Caviardage des 6 fichiers** qui contenaient S1 dans le `HEAD` : 0 occurrence restante dans l'arbre de travail.
2. **Suppression de `fix-apache.yml`**, workflow root temporaire jamais retiré.
3. **`ssl-ops.yml`** lié à l'environnement `staging`, et **`deploy.yml`** lié à `staging` ou `production` selon la branche.
   - Les secrets du dépôt restent utilisés tant que les secrets d'environnement n'existent pas : c'est compatible et
     sans coupure.
   - Ensuite, vos reviewers sur `production` s'appliqueront.
4. `.claude/settings.local.json` ajouté au `.gitignore` du dépôt, en plus de l'ignore global.
5. **Garde du build de recette** (exigence § 5 de votre arbitrage) : voir `11-ouverture-phase-a.md` § 3.

**À faire dès que possible, par vous (GO distincts)**
1. **Changer les mots de passe DEV, ISPConfig et de la messagerie** : R0, R1, R2, R2b, R4. Ce sont les plus urgents, car
   la valeur est lisible publiquement.
2. **Protéger les branches `main` et `dev`**, et ajouter des reviewers obligatoires sur l'environnement `production`.
   L'opération est réversible et sans coupure.
3. **Publier le caviardage** : un commit de documentation seul, sur `origin/dev` et `origin/main`. **Attention** : tout
   push sur ces branches déclenche un déploiement. La procédure proposée part de `origin/dev` et de `origin/main` (pas de
   la branche locale), et applique le seul caviardage :
   - même code déployé ;
   - préflight exécuté par le script du commit poussé.

   C'est un GO de push et de déploiement à part entière.
4. R5 (`sshd`), puis R6.

## 0.5 Tests de vérification exécutés (27/11, local et clones)
| Test | Résultat |
|---|---|
| `DevSecurityGateSeedCredentialsTest` : une synchronisation ne change jamais les identifiants, aucune valeur publique, provisionnement isolé, refus du préflight | **4 sur 4 verts** |
| Préflight en lecture seule (`dev-preflight-readonly.php`) sur un **clone neuf de la copie des données DEV du 19/11** | **refusé**, comme attendu : 6 comptes au mot de passe public, `APP_ENV` / debug de poste local, 0 migration RC sur 11, pas de ClamAV, pas de planificateur |
| R8 sur ce clone : `lock-demo-accounts.php` à blanc (simulation verte, annulée), puis `--apply` | **6 comptes verrouillés**, 14 empreintes hors périmètre inchangées, 0 écart ; nouveau passage : 0 compte à verrouiller (idempotent) |
| Préflight après R8 | **0 compte exposé**. Seuls restent les refus liés à la configuration du poste local (attendus). |
| `artisan deploy:preflight --target=dev` sur le clone | refuse `APP_ENV=local` et le mode debug : « nothing was migrated nor synchronised » |
| Ordre dans `deploy_release.sh` | le préflight (étape 4.8, ligne 95) précède tout `sudo` (ligne 103) et toute écriture du `.env` partagé (ligne 158) ; syntaxe valide |
| Balayage des secrets (§ 0.1) | 1 secret actif dans le `HEAD` public, caviardé en local ; Stripe test dans l'historique seulement |
| Workflows modifiés | YAML valide |

Le clone temporaire `leezr_clone_sec0` a été **supprimé** après les tests (copie de données DEV). Aucune base réelle n'a
été modifiée.

## 0.6 Plan de retour arrière (global)
- **Point de retour** : les sauvegardes R1 (bases, `sshd_config.d`, `authorized_keys`, `.env`), restaurées sur clone
  **avant** toute rotation.
- **Accès** : la session root ouverte (R0) et la console de l'hébergeur permettent de rétablir tout fichier SSH.
- **CI** : tant que les secrets du dépôt ne sont pas supprimés, les workflows retombent sur eux. Pour revenir en arrière,
  il suffit de retirer `environment:`.
- **Changements locaux ADR-914.2** : un commit unique, réversible (`git revert`) tant qu'il n'est pas publié.
- **Ce qui ne se défait pas** :
  - la publication passée des secrets, d'où la rotation ;
  - une purge d'historique avec force-push, qui reste optionnelle et décidée à part.

## 0.7 GO distincts à me donner, ou actions à faire vous-même
| GO | Opération | Exécutant |
|---|---|---|
| GO-0.1 | Préflight en lecture seule sur DEV via la clé agent DEV | agent |
| GO-0.2 | R0, R1, R2, R2b, R4 (DEV, messagerie, ISPConfig) | vous |
| GO-0.3 | Protection des branches et reviewers sur `production` | vous (ou l'agent par l'API GitHub, sur GO) |
| GO-0.4 | Publication du caviardage (push d'un commit de documentation seul sur `dev` et `main` : **déclenche un déploiement**) | agent |
| GO-0.5 | R5, R3, R6 (`sshd`, PROD, clés CI distinctes, `sudo` restreint) | vous, avec les workflows déjà préparés |
| GO-0.6 | R7 (Stripe test) | vous |
| GO-0.7 | R8 sur DEV (après votre réinitialisation du compte Platform) | agent |
| GO-0.8 | R9 : purge locale ; purge d'historique optionnelle (force-push) | agent ; force-push à part |

**Sortie de la phase 0** : C1 vert, c'est-à-dire tous les critères suivants réunis.
- Anciens secrets refusés partout : SSH, ISPConfig, messagerie, Stripe test.
- Authentification SSH par mot de passe coupée.
- Clés CI distinctes et `sudo` restreint.
- Branches protégées.
- 0 occurrence dans le `HEAD` public.
- Préflight DEV vert.

C2 (déploiement) suit, sur GO.
