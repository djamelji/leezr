# Workforce 6.0 · 27 — Reprise en main : audit ciblé et plan correctif

> 2026-11-23 · lecture seule. Aucun code modifié, aucune migration, aucun push, aucun déploiement.
> Légende : **PROUVÉ** (constaté : commande, journal, navigateur), **SUPPOSÉ** (hypothèse à confirmer), **BLOQUANT** (empêche l'usage de `leezr.test`).

## 0. Constat de méthode

Les lots ADR-866 → 888 ont été développés et recettés sur des clones migrés (`leezr_audit842`, `leezr_recipe_ws6`) pendant que `leezr.test`, l'environnement réel, restait sur un schéma incompatible. Le code ajouté lit des tables nouvelles depuis des endpoints **existants et chargés partout** (`/live/config` au démarrage du SPA, `/workforce/me` dans la barre de pointage). Une migration absente ne casse donc pas seulement les nouveaux écrans : elle casse l'accueil, le portail salarié et la navigation. Les livraisons ont été annoncées sur la foi du clone : c'était une erreur.

## A. Cohérence technique (PROUVÉ sauf mention)

| Élément | État |
|---|---|
| Dépôt | `~/Sites.noindex/leezr` (Valet `~/sites` → `Sites.noindex`), branche `dev`, HEAD `32a3356c` |
| Commits locaux non poussés | 33 au-dessus de `origin/dev` (676cfb34, 2026-11-22) |
| Fichiers modifiés non commités | 24 : changements préexistants de l'utilisateur (CLAUDE.md, typed-router, components.d, ux2-777…) + `27-…` (ce document) |
| Stack | Laravel 12.50, PHP 8.3.30, Node 20, Vue 3.5.22, Vuetify 3.10.8, Vite 7.1.12, ApexCharts 3.54.1, vue3-apexcharts 1.5.3, laravel-echo 2.1.6 |
| `.env` de `leezr.test` | `APP_ENV=local`, `APP_DEBUG=true`, `DB_DATABASE=leezr`, `BROADCAST_CONNECTION=log` (pas de Reverb), `REALTIME_DRIVER=sse`, `REALTIME_MAX_CONCURRENT_STREAMS=1`, `QUEUE_CONNECTION=database`, `CACHE_STORE=file` |
| Caches | pas de config/route/event cachés (`bootstrap/cache` = packages, services) ; assets construits `public/build/manifest.json` 14:34, pas de `public/hot` |
| Base `leezr` | MySQL 9.6.0 ; 355 migrations appliquées (batch max 81) ; **8 en attente** (2026_12_21 → 2026_12_27) ; aucune table ou colonne de ces migrations présente (pas d'état partiel) |
| `system:sync` | jamais exécuté depuis ces versions sur `leezr` (droits, sujets, règles de marché, module Platform absents). Sur clone : `created 23`, `conflict 5` conservés |
| Serveur web local | Valet nginx + PHP-FPM : `pm.max_children = 5` ; `fastcgi_read_timeout` non défini → 60 s par défaut ; 328 coupures `upstream timed out` historiques sur `/api/realtime/stream` |
| Temps réel | **deux systèmes coexistent** : SSE historique (`RealtimeClient.js`, ADR-125, `/api/realtime/stream`) et bus Live (`liveClient.js`, ADR-868, `/api/live/config` + Reverb ou polling). Sur `leezr.test` : SSE actif, Live en échec 500 |
| Journal | `storage/logs/laravel.log` = **1,1 Go**, partagé par `leezr.test`, les clones de recette ET la suite PHPUnit (1,2 M lignes `testing.*`) : il ne permet plus de lire proprement l'environnement local |

## A/C. Incidents de l'accueil, un par un

Relevé navigateur (onglet Chrome de l'utilisateur, `https://leezr.test/home`, rechargement) : 25 appels `/api/`, dont `/api/live/config` 500 ×2, `/api/workforce/me` 500 ×4, `/api/realtime/stream` 503 ×1 puis 429 ×2. Sur la Vue RH : `/api/workforce/cockpit` et `/api/workforce/requests` 500.

| # | Endpoint | Cause exacte (journal + trace) | Migration requise | Statut |
|---|---|---|---|---|
| 1 | `GET /api/live/config` | `LiveController.php:25` → `LiveEvents::head()` (`LiveEvents.php:75`) → table `company_event_sequences` absente | 2026_12_22 (live core) | PROUVÉ · BLOQUANT (appelé à chaque démarrage du SPA) |
| 2 | `GET /api/workforce/me` | `EmployeeSelfController.php:56` → `TimePolicyResolver.php:42` → table `workforce_time_policy_assignments` absente | 2026_12_24 | PROUVÉ · BLOQUANT (endpoint EXISTANT, régression introduite par ADR-870 ; portail salarié et barre de pointage) |
| 3 | `GET /api/workforce/cockpit` | `HrCockpitReadModel.php:53` → colonne `lock_version` absente (`Unknown column 'lock_version'`) | 2026_12_22 (+ 21, 24, 27 lus ensuite) | PROUVÉ |
| 4 | `GET /api/workforce/requests` | `RequestsInboxController.php:65` → table `workforce_day_declarations` absente (puis expenses, swaps, amendments) | 2026_12_21/23/24/27 | PROUVÉ |
| 5 | `GET /api/assistant/status` | `AssistantService.php:34` → table `ai_assistant_settings` absente | 2026_12_26 | PROUVÉ |
| 6 | `/api/workforce/me` appelé 4 fois | `workforce-clock.js fetchProfile()` est appelé par 6 composants (barre, accueils, Mon espace) sans déduplication ni mise en cache de l'échec | — | PROUVÉ (défaut indépendant du schéma, amplifie les erreurs) |
| 7 | `GET /api/realtime/stream` 429 | `ConnectionTracker::connect` refuse au-delà de `REALTIME_MAX_CONCURRENT_STREAMS=1` (485 refus journalisés « limit exceeded », user 1 company 1). Redis au moment de l'audit : `count:streams = 1`, `streams:1:1 = 1` → un flux déjà tenu (onglet ouvert) ; tout 2ᵉ flux (2ᵉ onglet, rechargement avant libération — le serveur ne voit la déconnexion qu'à l'écriture suivante, battement 30 s) est refusé. nginx coupe le flux à 60 s alors qu'il est prévu pour 300 s → reconnexions répétées. Client : backoff présent (ADR-829), bascule en polling après N échecs, reprise 30 s→300 s | aucune | PROUVÉ (mécanisme) ; le nombre exact d'onglets de l'utilisateur au moment des 429 : SUPPOSÉ |
| 8 | `GET /api/realtime/stream` 503 | aucune ligne de l'application ne renvoie 503 sur ce chemin ; probablement nginx/FPM (5 workers, un flux tient un worker) | aucune | **SUPPOSÉ** — à instrumenter (journal d'accès nginx) |
| 9 | ApexCharts `translate(NaN, -10)` | widget **`shipments.overview` (« Synthèse expéditions », donut `LzrApexChart`)** — seul composant de l'accueil dont la grille a `padding.top = -10` (`LzrApexChart.vue:137`). Reproduit **aussi sur le clone migré** : 0 au premier chargement, 1 erreur à **chaque retour sur l'accueil** par navigation interne, sur un élément **détaché** du document (largeur 0). `LzrApexChart` émet un `resize` global débouncé (`LzrApexChart.vue:89`) ; une instance ApexCharts déjà démontée se redessine alors | aucune | PROUVÉ (widget, conditions, élément détaché) ; écouteur exact de l'instance démontée : SUPPOSÉ |
| 10 | Message SQL brut affiché à l'utilisateur | toast de l'accueil : `SQLSTATE[42S02] … select * from workforce_time_policy_assignments …` (APP_DEBUG=true + toasts qui affichent `e.data.message`) | — | PROUVÉ (local uniquement ; en PROD le message est générique) |

Hors `leezr.test` : les erreurs `start_date` et `There is no active transaction` du journal proviennent de mes scripts de recette `e2e:php` sur les clones (PROUVÉ par la trace `E2EPhpCommand.php:31`).

## B. Les huit migrations

Toutes additives ; aucune ne modifie ni ne supprime une donnée. `migrate --pretend` sur `leezr` : 131 instructions `create/alter`, générées sans erreur (lecture seule).

| Migration | Crée | Touche une table existante | Index / contraintes | Risque | `down()` |
|---|---|---|---|---|---|
| 2026_12_21_000001 amendments | `workforce_contract_amendments` | — | FK company/contract/employee (cascade), users (null) ; 2 index nommés explicitement (limite 64 caractères) | faible | drop |
| 2026_12_21_000002 current contract | — | `workforce_employment_contracts` : colonne VIRTUELLE `current_employee_key` + unique | index créé seulement sans doublon ; **doublons sur `leezr` : 0** (vérifié) | faible ; colonne virtuelle (pas de réécriture de données) | drop index + colonne |
| 2026_12_22 live core | `domain_events`, `company_event_sequences`, `event_consumptions` | `workforce_shifts` (1 052 lignes), `workforce_leave_requests` (37), `workforce_employees` (242) : `lock_version INT UNSIGNED DEFAULT 0` | uuid unique, (company, seq) unique | ALTER sur 3 tables, volumes faibles | drop colonnes + tables |
| 2026_12_23 shift swaps | `workforce_shift_swaps` | — | FK shifts/employees cascade | faible | drop |
| 2026_12_24 time policies | `workforce_time_policies`, `…_policy_assignments`, `workforce_time_entry_positions`, `workforce_day_declarations` | `workforce_work_locations` (14) : latitude, longitude, geo_radius_m, qr_secret (nullables) | uniques (company,name), (employee,date) | faible | drop |
| 2026_12_25 API & intégrations | 12 tables (`api_*`, `webhook_*`, `integration_*`) | — | dépend de `domain_events` (2026_12_22) | ordre requis | drop |
| 2026_12_26 IA | `ai_assistant_settings`, `ai_tool_calls`, `ai_drafts`, `ai_standing_orders` | — | company unique | faible | drop |
| 2026_12_27 extensions | `workforce_expenses`, `workforce_announcements`, `…_receipts`, `workforce_request_escalations` | — | uniques de déduplication | faible | drop |

- **Compatibilité** : MySQL 9.6 local, MariaDB sur DEV (mémoire projet) ; colonnes générées VIRTUELLES (MySQL interdit STORED avec FK cascade) ; JSON sans valeur par défaut ; noms d'index ≤ 64. Testé MySQL (clones) ; **MariaDB non testé** pour ce lot → à faire avant DEV.
- **Reprise sur échec** : le DDL MySQL n'est pas transactionnel ; les `Schema::create` ne sont pas gardés par `hasTable`. Un échec au milieu d'un fichier laisse des tables créées et la migration non enregistrée → relance impossible sans nettoyage. Seule reprise garantie : **restauration du dump**.
- **Datation** : migrations datées 2026-12-21 → 27 alors que la date du jour est 2026-11-23 (la branche `dev` utilise déjà des dates de décembre depuis 2026_12_18). Pas de collision avec `main`, `prod`, `release/workforce-v1` (aucune migration absente de `dev`). **Risque** : une migration créée aujourd'hui avec `make:migration` (2026_11_23_…) passerait AVANT elles sur une base neuve. Décision à prendre (convention).
- **`system:sync`** requis après migration : 8 droits company, 4 droits platform, 7 sujets de notification, 3 règles de marché, 1 module Platform, modèle d'avenant (ADR-885). 5 conflits administrés conservés (pas d'`--adopt`). `--dry-run` existe mais écrit puis annule dans une transaction : non lancé sur `leezr`.
- **Procédure testée sur clone** (`leezr_recipe_ws6`) : 8 migrations en 0,7 s, puis sync ; comparaison des comptes : seules les tables système changent (company_permissions 75→83, market_rule_sets 33→36, migrations 355→363, notification_topics 39→46, platform_modules 51→52, platform_permissions 45→49, system_sync_baselines 0→673), 29 tables créées.

## D. Audit du thème (PROUVÉ par mesure)

| Mesure (pages Company, 165 fichiers .vue) | Valeur |
|---|---|
| Fichiers avec `<style>` local | 46 |
| Couleurs hexadécimales en dur | 86 |
| `hsl(...)` calculés (planning, dont ajouts ADR-882/884) | 9 |
| `color-mix(...)` | 14 |
| `!important` | 41 |
| Attributs `style="…"` en ligne | 119 |
| Plus gros fichier | `workforce/planning/index.vue` : **7 444 lignes** (ingérable, mélange grille, mobile, modèles, couverture) |

**Composants réinventés (introduits par moi, ADR-874 → 888)** — six variantes de « tuiles indicateurs cliquables » écrites à la main : `.cockpit-kpi` (Vue RH), `.reg-tile` (Contrats), `.hr-overview__card` et `.tp-step` (Réglages RH), `.posts-tile` / `.posts-week` (Planning Postes), `.plan-post-card` (Par postes). La bibliothèque Leezr 5.0 (ADR-855) fournit déjà `AppStatStrip` (6 usages) et `AppKpiTile` ; aucune n'a été étendue, les variantes divergent en rayon, bordure, espacement, typographie. Les couleurs de poste du planning sont calculées en `hsl()` au lieu des couleurs du thème. Le libellé de surtitre varie selon les pages (« Workforce », « Documents et signatures », « Équipe »).

**Ce qui est sain** : layouts conformes à BMAD-UI-001 (`PageLayoutMetaTest`), `AppPageHeader`, `AppDrawer`, `AppDialog`, `AppStatusChip`, grilles `card-grid`, tokens Vuetify `rgb(var(--v-theme-…))` utilisés dans la plupart des ajouts → clair/sombre corrects (30 captures sans débordement sur clone).

**Règle à appliquer** : une tuile indicateur = `AppStatStrip` (étendu d'un mode sélectionnable), une carte = `VCard` + classes `lzr-card`, une couleur = token du thème ou couleur de modèle/poste déjà stockée, jamais une teinte calculée ; pas de nouveau `<style>` sans règle partagée dans `styles.scss`.

## E. Écrans Company — matrice

Référence : Company n° 1 (59 personnes = 53 fiches RH + 6 comptes sans fiche ; 52 fiches actives ; 38 avec contrat actif).

| Écran | Existait avant 6.0 | Ajouté par 6.0 (ADR) | Fonctionne sur clone | `leezr.test` aujourd'hui | Incohérences visuelles | Manque vs plan |
|---|---|---|---|---|---|---|
| Accueil | oui (V22, ADR-857) | widget Demandes (871), compteur « À traiter » | oui | 500 live/me + 429 + NaN | — | — |
| Vue RH | non (redirection annuaire) | cockpit (874) | oui | **500** | tuiles réinventées | suggestions IA réelles |
| Personnes | oui (ADR-858) | — | oui | OK | — | — |
| Fiche collaborateur | oui | avenants frise (867/883), politique de temps (870/875), sources uniques (875) | oui | **500** sur avenants / politique | deux titres résiduels | — |
| Planning | oui (4 modes, ADR-735) | Tous par défaut, grille, Par postes, tuiles Postes, échanges (869/876/882/884) | oui | grille OK ; échanges et temps réel KO | `hsl` calculés, fichier 7 444 l. | génération IA |
| Temps & pointages | oui | politiques A/B/C, déclarations (870) | oui | **500** partiels | — | borne, WhatsApp |
| Contrats (registre) | oui (ADR-822) | tuiles, avenants, document + signature (885) | oui | **500** (avenants) | tuiles réinventées | — |
| Documents RH | oui | sujets avenant (885) | oui | OK hors avenants | — | — |
| Congés | oui | — | oui | OK | — | — |
| Demandes & validations | non | boîte unique (869/881/887) | oui | **500** | — | motif de refus partout |
| Réglages RH | oui (ADR-639) | Général (886), Suivi du temps (870/886) | oui | **500** Suivi du temps | tuiles réinventées | — |
| API & intégrations | non | 871/879 | oui | **500** | — | OAuth, SFTP, partenaires |
| Communication & reporting | non | 873 | oui | **500** | — | justificatifs de frais |

« Personnes » et « Temps & présences » ne sont **pas** des nouveautés 6.0.

## F. Platform et Employee

| Surface | Constat |
|---|---|
| Platform V35 | règles de marché (880), bus d'événements (880 → `domain_events`), intégrations (871 → `api_*`) : dépendent des migrations → 500 sur `leezr.test` (PROUVÉ par le code : `OutboxSupervisionController`, `PlatformIntegrationsController`). Droits Platform non synchronisés (4 manquants). |
| Company V22 | menus déclarés par manifestes (`NavBuilder`) ; entrées Workforce gardées par permissions existantes ; « API & intégrations » sous Réglages › Automatisations (886). Droits nouveaux absents de `leezr` tant que `system:sync` n'a pas tourné → seuls les propriétaires (bypass) voient certaines entrées (SUPPOSÉ pour les autres rôles, à vérifier après sync). |
| Employee (Mon espace, `me.vue`, barre de pointage) | dépend de `/workforce/me` → **cassé pour tous les salariés** sur `leezr.test` (PROUVÉ, #2). « Mon aujourd'hui » (877), échanges (869), notes de frais / annonces (873) : clone uniquement. |
| Market / Company | règles de marché datées (880) et politiques de temps (870) : données présentes après migration + sync seulement. |

## G. Plan de réparation

Chaque lot se termine par : suite complète (et non ciblée), build, recette navigateur **sur `leezr.test`** (console et réseau relevés), captures avant/après, ADR. Un lot n'est « livré » que si `leezr.test` est sain.

### Lot 0 — Stabilisation de l'environnement (prérequis de tout)
- **Besoin** : incidents 1 à 10.
- **Étapes** : (1) dump vérifié de `leezr` + SHA-256 + restauration testée sur un clone ; (2) `migrate --pretend` archivé ; (3) `migrate` ; (4) `system:sync` (sans `--adopt`) ; (5) comparaison des comptes par table ; (6) relevé navigateur de l'accueil, Vue RH, Demandes, fiche, planning, Mon espace (console + réseau) ; (7) journal applicatif propre : rotation de l'actuel (archivé, pas supprimé) et canal de log distinct pour PHPUnit (`LOG_CHANNEL=null` ou fichier dédié) et pour les clones.
- **429 / 503** : aligner l'environnement local sur la stratégie temps réel décidée (voir décisions) ; dans tous les cas `fastcgi_read_timeout` ≥ durée de flux, ou flux SSE désactivé en local (`REALTIME_DRIVER=null` = polling, comportement prévu ADR-829) ; instrumentation nginx pour le 503.
- **ApexCharts** (`LzrApexChart.vue`) : ne jamais redessiner une instance démontée ou détachée — désarmer et détruire l'instance au démontage, ignorer le `resize` global quand l'hôte n'est plus dans le document ou mesure 0, ne monter qu'avec des séries numériques valides et afficher l'état vide sinon. Test : navigation accueil ↔ expéditions ×3 sans erreur (scénario de reproduction ci-dessus).
- **`/workforce/me`** : une seule requête en vol, réutilisée par les 6 consommateurs ; échec mémorisé jusqu'au prochain rafraîchissement explicite.
- **Fichiers** : `.env` local (décision), `LzrApexChart.vue`, `core/stores/workforce-clock.js`, `phpunit.xml`, `config/logging.php`.
- **Risques** : migration échouée → restauration du dump ; `system:sync` ne réécrit pas les conflits.
- **Acceptation** : 0 réponse 5xx et 0 erreur console sur les écrans listés, avec Owner, Admin (Alice), Employé (Bob).
- **Impact** : Platform, Company, Employee.

### Lot 1 — Cohérence du thème
- **Besoin** : section D.
- **Solution** : étendre `AppStatStrip` (mode sélectionnable, `aria-pressed`, tons du thème) et remplacer les six variantes ; supprimer les teintes `hsl()` (couleur du poste = couleur stockée ou palette du thème) ; surtitres issus de la famille de navigation ; inventaire des 86 hex / 41 `!important` des pages Company (corriger seulement ceux introduits sans raison) ; découpe de `planning/index.vue` en sous-composants (`_WeekGrid`, `_PostsGrid`, `_MobileDay`, `_TemplatesTab`) sans changer le comportement.
- **Tests** : PageLayoutMeta, captures clair/sombre/mobile avant/après, e2e planning existants.
- **Acceptation** : 0 tuile maison ; diff visuel validé par l'utilisateur sur 4 écrans témoins.

### Lot 2 — Cockpit et accueil Company
- Parcours Owner de bout en bout ; widgets opérationnels (états chargement / vide / erreur explicites, aucune valeur inventée) ; un seul système temps réel affiché (« En direct / Dégradé ») ; compteur « À traiter » = boîte de demandes.
- **Acceptation** : chiffres identiques entre accueil, Vue RH, Demandes et registre sur les données de la Company 1.

### Lot 3 — Planning
- Grille par salariés et par postes (déjà amorcée), édition directe, glisser-déposer, échanges, collaboration temps réel (deux managers) sur `leezr.test` ; aucune teinte calculée ; mobile « Mon jour ».
- **Prérequis** : Lot 0 (lock_version, live), Lot 1 (découpe du fichier).

### Lot 4 — Dossiers RH
- Fiche, contrats, avenants (document + signature via moteurs existants), documents, signatures ; une seule carte contrat ; périmètre et confidentialité de la rémunération vérifiés avec un manager d'équipe.

### Lot 5 — Opérations RH
- Pointages (politiques A/B/C), congés, demandes (motif de refus partout), validations, réglages ; recette avec Owner, RH, manager, salarié.

### Lot 6 — Platform et Employee
- Gouvernance Platform (règles de marché, bus, intégrations) avec un opérateur limité ; portail salarié mobile ; permissions après `system:sync` pour chaque rôle de la Company 1.

### Lot 7 — Recette finale
- Suite complète (résultat exact publié), build, recette navigateur sur `leezr.test` (console + réseau), isolation multi-tenant (2ᵉ société), temps réel (2 navigateurs), responsive, clair/sombre, comparaison avant/après.

## Procédure d'installation locale sécurisée (`leezr.test`)

1. Fermer les onglets `leezr.test` (libère les flux SSE et les workers FPM).
2. `mysqldump --single-transaction --routines --triggers --hex-blob leezr > storage/app/recipe-clones/leezr-<horodatage>.sql` puis `shasum -a 256`.
3. Restaurer ce dump dans un clone (`scripts/recipe/make-clone.sh`) et y rejouer 4–6 : la restauration est prouvée avant de toucher `leezr`.
4. `php artisan migrate --pretend > storage/app/recipe-clones/pretend-<horodatage>.sql` (archive du SQL).
5. `php artisan migrate`.
6. `php artisan system:sync` (sans `--adopt`) ; noter les conflits.
7. Comptes de lignes par table avant / après ; écarts attendus = ceux du clone (section B).
8. `pnpm build`, vider le cache applicatif (`php artisan optimize:clear`).
9. Recette navigateur (Lot 0, acceptation).
10. En cas d'échec à 5 ou 6 : restaurer le dump de l'étape 2 (seul retour arrière garanti).

## Décisions qui demandent l'accord de l'utilisateur

1. **GO migration `leezr`** selon la procédure ci-dessus.
2. **Stratégie temps réel** (BLOQUANT pour les 429) : (a) garder le SSE historique et le bus Live côte à côte ; (b) bus Live seul (Reverb) et retrait progressif du SSE ; (c) en local, polling seul (`REALTIME_DRIVER=null`) tant que Reverb n'est pas validé. Recommandation : (c) immédiatement en local, (b) comme cible, après validation de l'infrastructure DEV.
3. **Convention de datation des migrations** (dates futures de la branche `dev`) : conserver ou renuméroter avant la fusion vers `main` (renuméroter = risque sur les bases déjà migrées : DEV et clones).
4. **Journal** : archiver le `laravel.log` de 1,1 Go et isoler les logs de tests et de clones.
5. **Périmètre de refonte** : valider les lots 1 → 7 et leur ordre ; aucun nouvel écran avant la fin du Lot 1.
6. **MariaDB** : tester ces migrations sur MariaDB avant tout déploiement DEV.

## Règles de qualité appliquées désormais

Celles demandées (H.1 → H.10), plus : l'environnement de recette est `leezr.test` ; un clone ne sert qu'à répéter une opération risquée ; un endpoint existant ne doit jamais dépendre d'une table nouvelle sans que la migration soit appliquée dans le même lot ; une « suite verte » signifie une exécution complète, dont le résultat exact est cité.
