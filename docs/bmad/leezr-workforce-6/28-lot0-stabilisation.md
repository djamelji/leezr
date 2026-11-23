# Workforce 6.0 · 28 — Lot 0 : stabilisation de `leezr.test` (rapport de validation)

> 2026-11-23 · ADR-889 · local uniquement (aucun push, aucun déploiement, DEV et PROD non touchés).

## 1. Identification

| | |
|---|---|
| Serveur | Valet (nginx + PHP-FPM 8.3.30, 5 workers), `https://leezr.test` → `~/Sites.noindex/leezr` |
| Base | MySQL 9.6.0, base `leezr` |
| Dépôt | branche `dev`, HEAD avant lot `32a3356c` |
| Git avant lot | uniquement les changements préexistants de l'utilisateur (CLAUDE.md, typed-router, components.d, ux2-777, DMS-ARCHITECTURE, archives) + rapport 27 non suivi |

## 2. Sauvegarde, répétition, migration

| Étape | Résultat |
|---|---|
| Dump cohérent | `storage/app/recipe-clones/leezr-20261123T151219Z.sql` (`mysqldump --single-transaction --routines --triggers --hex-blob`), SHA-256 `daeca175…122c3`, vérifié `OK`, fin de dump présente |
| Restauration dans un clone distinct | `leezr_recipe_lot0` : 201 tables, nombre de lignes **identique** pour chacune (users 36, memberships 41, companies 23, employees 242, contracts 223, shifts 1 052, leaves 37, time entries 74, member documents 7, document requests 63) |
| Répétition sur le clone restauré | 8 migrations `DONE` (0,7 s) ; `system:sync` : `created 24`, `conflict 5` |
| Écarts attendus | tables système seulement : company_permissions 75→83, document_templates 29→30 (modèle d'avenant), market_rule_sets 33→36, migrations 355→363, notification_topics 39→46, platform_modules 51→52, platform_permissions 45→49, system_sync_baselines 0→681 ; 29 tables nouvelles |
| 5 conflits administrés | jobdomain logistique `default_roles` ; rôle Platform admin : `create_companies`, `override_company_commercial_terms`, `view_system_health`, `view_usage_monitoring`. Préexistants : aucun commit local ne touche ces clés ; valeurs administrées conservées (pas d'`--adopt`) |
| Récupération | migrations additives (tables vides, colonnes nullables ou défaut 0) ; en cas d'échec partiel : arrêt, inventaire, comparaison au dump avant toute restauration (jamais automatique) |
| `leezr` | `migrate --pretend` archivé (`pretend-leezr-20261123.sql`) ; 8 migrations `DONE` ; `system:sync` `created 24 / conflict 5` (rapport `system-sync-leezr-20261123.json`) ; `migrate:status` : 0 en attente |
| Données avant / après (201 tables) | mêmes écarts que le clone ; seule différence : `company_audit_logs` +1 = `auth.logout` société 1 à 15:13:08 (activité de session après le dump, pas la migration). Aucune donnée métier modifiée |

## 3. Corrections

| Problème | Correction | Fichiers |
|---|---|---|
| Endpoints historiques cassés par une migration absente | `SchemaGate` : préparation du schéma par fonctionnalité (prêt mis en cache 10 min, non prêt 30 s, avertissement journalisé une fois). `/live/config` répond `transport: unavailable, reason: schema_pending` (le client affiche « Dégradé », ne sonde pas `/live/events`) ; `/live/events`, `/workforce/cockpit`, `/workforce/requests`, `/assistant/status` répondent **503 « Mise à niveau en attente »** (code `schema_pending`) ; `/workforce/me` applique la règle intégrée de pointage, marquée `schema_pending` (aucune politique ne peut exister avant la migration). Vue RH et Demandes affichent ce message (ton info) au lieu d'« Une erreur est survenue ». | `app/Core/System/SchemaGate.php`, `LiveController`, `HrCockpitController`, `RequestsInboxController`, `AssistantController`, `TimePolicyResolver`, `cockpit.vue`, `requests/index.vue`, `lang/{fr,en}/system.php` |
| SQL brut dans les toasts | toute `QueryException` d'un appel `/api/*` répond « Une erreur technique est survenue. Référence : xxxxxxxx » + `reference` (identifiant de corrélation) ; l'exception complète reste journalisée. `APP_DEBUG` inchangé. | `bootstrap/app.php` |
| 429 / flux SSE en local | `.env` local : `REALTIME_DRIVER=null` (polling, prévu par ADR-829). `/live/config` annonce `sse` ; le runtime **n'ouvre plus d'EventSource** quand le serveur ne fait pas de SSE (plus de 204 ni de sondes de reprise) et passe directement au polling de navigation ; ce polling (30 s) est ignoré dans un onglet masqué. Écouteurs `online/offline` du client Live retirés à l'arrêt. | `.env` (local, non versionné), `runtime.js`, `liveClient.js`, `LiveController` |
| ApexCharts `translate(NaN, -10)` | `LzrApexChart` : plus d'événement `resize` global (il réveillait les graphes en démontage) ; redessin ciblé seulement si l'hôte est monté, attaché au document et de largeur > 0 ; redessins internes d'ApexCharts désactivés (`redrawOnParentResize/WindowResize: false`, le composant pilote seul) ; valeurs non numériques filtrées ; donut sans total positif / axe sans point non dessiné. `LzrGauge` : mêmes options. | `LzrApexChart.vue`, `LzrGauge.vue` |
| `/workforce/me` ×4 | une seule requête en vol partagée ; pas de nouvel appel < 2 s ; après un échec (hors 404) pas de nouvel appel pendant 30 s sauf forcé ; forcé après une action de pointage, un événement temps réel, un rafraîchissement explicite, un changement de société (remise à zéro par société). | `core/stores/workforce-clock.js`, `workforce/me.vue` |
| Journal de 1,1 Go partagé | archivé : `storage/logs/archive/laravel-20261123-before-lot0.log.gz` + `.sha256` (intégrité vérifiée par décompression) ; un fichier par contexte : `laravel.log` (local), `testing.log` (PHPUnit), `recipe-<base>.log` (clones : script de service et commandes de recette) | `config/logging.php` (`LOG_SINGLE_FILE`), `phpunit.xml`, `scripts/audit842-serve.sh`, `app/Console/Recipe/RecipeCommand.php` |

Test : `Adr889ProgressiveUpgradeTest` (schéma migré normal + `sse:false` ; tables supprimées → états explicites, jamais `SQLSTATE` ; erreur base → message générique avec référence).

## 4. Recette sur le vrai `leezr.test`

Compte Owner (société n° 1), compte Admin (Alice) et compte salarié (Bob), connexion par le mot de passe de test des seeders. Navigateur Chrome sans interface, console et réseau relevés.

| Écran | HTTP ≥ 400 | Console | NaN | Erreur visible |
|---|---|---|---|---|
| Accueil | 0 | 0 | 0 | non |
| Vue RH | 0 | 0 (1 erreur NaN au premier passage, avant le correctif final ; 0 ensuite) | 0 | non |
| Personnes | 0 | 0 | 0 | non |
| Planning | 0 | 0 | 0 | non |
| Temps & pointages | 0 | 0 | 0 | non |
| Demandes & validations | 0 | 0 | 0 | non |
| Contrats | 0 | 0 | 0 | non |
| Documents RH | 0 | 0 | 0 | non |
| Réglages RH (général, suivi du temps) | 0 | 0 | 0 | non |
| API & intégrations | 0 | 0 | 0 | non |
| Communication & reporting | 0 | 0 | 0 | non |
| Fiche collaborateur | 0 | 0 | 0 | non |
| Portail salarié — Bob (accueil, Mon espace, profil) | 0 | 0 | 0 | non |
| Portail — Alice (accueil, Mon espace, profil) | 0 | 0 | 0 | non |

- **ApexCharts** : 3 séries de stress (5 sorties de page à 300 ms → 4 s, 8 allers-retours accueil ↔ expéditions à 150 ms → 2,5 s, 5 redimensionnements 1440 → 390 px) : **0 erreur NaN**.
- **Temps réel** : 0 appel à `/api/realtime/stream` sur tous les parcours ; indicateur « Actualisé il y a 7 s » (ton avertissement), jamais « En direct ».
- **Plusieurs onglets** (1 visible, 2 masqués, 65 s) : visible : `/live/events` ×4, `/nav` ×2, `/my-companies` ×2 ; masqués : seulement `/notifications/unread-count` ×2 (contrôle de session, 30 s) et `/public/version` ×1.
- **Rechargement et navigation rapide** : 0 erreur.
- **Données** : 59 personnes, 52 fiches actives ; journal Laravel après la recette : 0 erreur, 0 avertissement.

## 5. Risques résiduels (non traités dans ce lot)

1. **Platform** : le client SSE de l'espace Platform s'ouvre encore ; avec `REALTIME_DRIVER=null` il reçoit 204 et passe en sondes de reprise espacées (30 s → 300 s). Non testé (pas d'opérateur Platform de recette sur `leezr`, compte Platform n° 1 interdit).
2. **Lectures en double, hors `/workforce/me`** : chargements doubles au montage de plusieurs pages (Personnes, Planning ×4 appels, Temps, Suivi du temps, `/me` et `/public/world` au démarrage). Préexistants, à traiter au lot 2/3.
3. **`favicon.ico` 404** : bloc `location = /favicon.ico` de la configuration nginx générée par Valet (sans racine de site) ; le fichier existe. Local uniquement, configuration globale Valet non modifiée.
4. **Compteur de notifications** dans les onglets masqués (30 s) : conservé, il sert aussi à détecter l'expiration de session.
5. **MariaDB** (DEV) : migrations non testées sur MariaDB.
6. **Compteurs Redis SSE** de `leezr.test` : clés résiduelles expirant seules (TTL 10 min) ; sans effet en mode polling.

## 6. Cible temps réel (documentée, non réalisée dans ce lot)

Deux mécanismes coexistent :
- **SSE historique** (ADR-125 → 431) : `/api/realtime/stream` (Company et Platform), invalidations de cache, notifications, audit ; tient un worker PHP par flux (incompatible avec Valet : 5 workers, nginx 60 s) ; plafonds `max_concurrent_streams`.
- **Bus Live** (ADR-868) : événements métier ordonnés par société, audience par droits, resynchronisation, présence ; transport Reverb (WebSocket) ou polling `/live/events`.

Cible proposée : **un seul transport, le bus Live sur Reverb** — migrer vers lui les invalidations, notifications et événements d'audit du SSE, puis retirer `RealtimeStreamController`, `ConnectionTracker` et `RealtimeClient` (Company puis Platform). Prérequis : infrastructure Reverb validée sur DEV (processus, TLS, proxy), décision de l'utilisateur. Jusque-là : polling en local (ce lot), configuration actuelle inchangée sur DEV et PROD.
