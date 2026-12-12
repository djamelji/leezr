# DM-0 — Device Manager & Live Cockpit : état de l'existant et proposition d'architecture

> Auteur : Claude Code 2 (« LEEZR — CLAUDE 2 — DEVICE MANAGER / LIVE COCKPIT »), 2026-12-12.
> Branche `feature/device-manager-live-cockpit`, base `c1a56848`. Phase **lecture seule** : aucun code modifié.
> Statut : **proposition à valider** (ChatGPT pour le cadrage technique, propriétaire pour les décisions listées au §9). Aucun ADR n'est encore écrit dans `04-decisions.md` : la numérotation est à coordonner avec Claude Code 1 (§8).

## 0. En bref

- **Rien n'existe** côté appareils : pas d'entité, pas d'appairage, pas de jeton d'appareil, pas de heartbeat. Le mot « kiosk » ne désigne qu'une source de pointage Workforce.
- **Beaucoup est réutilisable** :
  - le modèle d'identité machine de l'API publique (ADR-871 : jeton opaque haché, rotation, révocation, pile de middlewares sans session) ;
  - le bus Live (outbox, séquence, déduplication, reprise après coupure, ADR-868) ;
  - le moteur de widgets Platform et ses contrôles de permission par widget (ADR-148/156/749) ;
  - le RBAC par manifestes, l'audit, les alertes, le heartbeat du scheduler, `AppQrCode.vue`.
- **Trois manques structurants** :
  1. le bus Live est **réservé aux entreprises** : `domain_events.company_id` est NOT NULL avec une clé étrangère, et l'autorisation des canaux passe par `auth:sanctum` (utilisateurs Company seulement). Il n'existe ni flux Platform rejouable, ni authentification de canal pour un appareil ou un utilisateur Platform.
  2. **aucun événement métier Platform n'est émis** pour une nouvelle entreprise, un abonnement ou une conversion d'essai (les notifications existent mais ne sont jamais envoyées). Seul le paiement encaissé a un point d'accroche.
  3. **plusieurs indicateurs financiers sont ambigus ou approximatifs** (§3.3). Les afficher tels quels sur un écran de direction violerait « aucune statistique fictive ».
- **Transport** : la cible documentée est le bus Live sur Reverb (ADR-889), le SSE est historique. Mais Reverb n'est activé nulle part et le profil par défaut est le polling (ADR-830). Le cockpit doit donc **fonctionner d'abord en polling sur un curseur**, puis passer à Reverb sans changer de contrat.

## 1. Existant audité

### 1.1 Temps réel : deux piles

| | SSE historique (ADR-125→434, 827-830) | Bus Live (ADR-868/884/889) |
|---|---|---|
| Rôle aujourd'hui | invalidation de caches, notifications, 3 sujets Platform (`automation.run.completed`, `security.alert`, `email.updated`) | événements métier Workforce, Intégrations, annonces |
| Stockage | Redis sorted set, purge à 120 s | table `domain_events` (uuid, `seq` par entreprise, rétention 7 j) + `event_consumptions` |
| Reprise après coupure | **aucune** (curseur = heure de connexion, pas d'identifiant d'événement) | **oui** : `GET /api/live/events?since=`, trou de séquence → resynchronisation, `resync_required` hors fenêtre |
| Déduplication | aucune | par uuid côté client (`liveClient.js`) |
| Portée Platform | oui (clé `leezr:realtime:platform`), sans limite de connexions | **non** (company_id obligatoire, audiences par adhésion) |
| Transport | SSE (tient un worker PHP-FPM par flux), désactivé par défaut (`REALTIME_DRIVER=null`) | Reverb si `BROADCAST_CONNECTION=reverb`, sinon polling 15 s. **Reverb non activé** (DEV ni ailleurs) |
| Statut | à retirer (ADR-889) | **cible** |

Autres constats :
- le kill switch SSE est écrit et affiché mais **jamais appliqué** ;
- côté Reverb, `allowed_origins` vaut `'*'` et la limitation de débit est désactivée : à durcir avant d'exposer un appareil sans surveillance ;
- la supervision de l'outbox (`OutboxSupervisionController`, ADR-880) n'expose que des compteurs, jamais de charge utile.

### 1.2 Authentification, RBAC, sécurité

- **Gardes** : `web` (Company) et `platform` (session). Sanctum ne connaît que `web`, et `personal_access_tokens` est inutilisé.
  - **Sanctum est à exclure pour les appareils** : tout jeton Sanctum résout un `$request->user()` sur les routes Company protégées par `auth:sanctum`.
- **Modèle à réutiliser : ADR-871.** On y trouve :
  - `ApiClient` et `ApiToken` : jeton opaque affiché une seule fois et stocké haché en SHA-256 ;
  - une rotation avec chevauchement et une révocation ;
  - un catalogue fermé de portées ;
  - le montage `api/v1` hors du groupe `api` : sans session, sans cookie, sans CSRF ;
  - une limitation de débit par identité et un journal d'accès.
- **RBAC Platform**, à respecter :
  - les permissions sont déclarées dans les manifestes et synchronisées par `PlatformPermissionCatalog::sync()` ;
  - `super_admin` contourne toutes les vérifications ;
  - `EXPLICIT_GRANT_ONLY` liste les droits jamais accordés automatiquement ;
  - le middleware `platform.permission:a|b` vérifie les droits ;
  - la double authentification est exigée pour les opérations sensibles (ADR-838, `withVerifiedFactor`).
- **Codes courts** : le patron à copier est `OnboardingPortalService` : code aléatoire, hachage lié à l'identifiant, expiration, compteur d'essais, verrou, plafond quotidien.
- **QR** : `qrcode` (npm) et `resources/js/core/components/AppQrCode.vue`.
- **Audit** :
  - `AuditLogger::logPlatform()` journalise ;
  - **`actor_type` n'accepte que `admin|system|webhook`** : un acteur `device` exige une extension ;
  - les actions sont nommées `domaine.verbe_au_passé`.
- **Alertes** : `SecurityDetector` s'appuie sur un registre fermé (`AlertTypeRegistry`) ; il faudra de nouveaux types d'alerte.
- **Historique de connexion** : aucune table dédiée.

### 1.3 Modules, Data Extract, scheduler, UI, tests

- **Modules** :
  - découverte automatique de `app/Modules/**/*Module.php`, avec un manifeste (`ModuleManifest`) ;
  - clé `platform.*` et `sortOrder` unique ;
  - `navItems` doublés dans `routeNames` ;
  - `requires` doit pointer vers des modules réels ;
  - pour un module Platform, `module.active:` ne vérifie que l'interrupteur global : il est donc utilisable sur des routes d'appareil sans session Platform.
- **Data Extract** :
  - l'invariant porte sur les **tables** ;
  - une table Platform sans `company_id` et sans clé étrangère vers une table tenant **échappe à l'invariant** ;
  - toute référence à `companies` impose une classification (précédent : `not_exported`, `definitive/platform_internal`).
- **Scheduler** :
  - les tâches sont déclarées dans `routes/console.php` ;
  - toute nouvelle tâche doit être classée dans `ModuleAutomationInventoryTest` et déclarée dans `ScheduledTaskRegistry` avec sa traduction ;
  - `live:dispatch-pending` (toutes les minutes) est attribué à ce chantier.
- **UI** :
  - `PageLayoutMetaTest` impose `layout: 'platform'` à toute page `pages/platform/**`. Un écran cockpit plein écran **exige un ADR et une exception**, ou une route hors `pages/platform` ;
  - PWA : un seul manifeste (`start_url /home`) et **aucun service worker** (ADR-897).
- **Presets candidats** :
  - liste d'appareils : `VDataTableServer`, `TablePagination`, tiroir ;
  - fiche d'un appareil : `UserBioPanel` + onglets + `UserTabConnections` ;
  - appairage : `AddAuthenticatorAppDialog` + `AppQrCode` ;
  - cartes : `card-statistics`, `AppKpiTile`, `AppStatStrip` ;
  - historique : `molecules/timeline` ;
  - état du direct : `LiveIndicator`, `AppLivePanel` ;
  - plein écran : `DemoDialogFullscreen`.
- **Invariants qu'un nouveau module doit passer** : `ModuleManifestIntegrity`, `PlatformModuleNavContract`, `PageLayoutMeta`, `PageModuleAlignment`, `GlobalModuleRouteCoverage`, `NoOrphanRoute`, `ControllerSizeInvariant`, `FrontendApiRoutesContract`, `Adr912I18nInvariant`, `AccessPipelineInvariants`, `DataExtractCoverageInvariant`, `ModuleAutomationInventory`, `ScheduledTaskRegistryConsistency`.

## 2. Principes retenus

1. **Le Device Manager ne connaît pas le cockpit.** Il gère l'identité, l'appairage, les jetons, la présence, la configuration générique et l'affectation d'une « application » avec un profil. Le cockpit est une application cliente parmi d'autres (demain : borne de pointage, écran d'atelier, ESP32).
2. **Un appareil n'est jamais un utilisateur.** Ce n'est ni un `Authenticatable` du garde `platform`, ni un jeton Sanctum, et il ne passe jamais par `hasPermission()` (pas de contournement super_admin possible). Ses droits forment un **ensemble fermé de capacités**.
3. **Pas de privilège hérité implicitement.** À l'approbation, les capacités et les indicateurs accordés sont **plafonnés par les permissions de l'approbateur**. À chaque lecture, ils sont recoupés avec le catalogue courant.
4. **Un seul contrat d'événements, deux transports.** Curseur rejouable (polling) d'abord, Reverb ensuite. Pas de nouveau moteur, pas de SSE.
5. **Aucune statistique fictive.** Chaque indicateur affiché a une source canonique, une définition écrite et une permission. Un indicateur non mesurable s'affiche « non mesuré », jamais 0.
6. **Pas de donnée personnelle sur un écran mural** sans décision explicite (§9).

## 3. Architecture proposée

### 3.1 Découpage

| Couche | Emplacement proposé | Contenu |
|---|---|---|
| Infrastructure d'appareils | `app/Core/Devices/` (infrastructure générique sans métier, comme `app/Core/Live`) | modèles, service d'appairage, émission et rotation des jetons, middleware `device.auth:{capacité}`, présence, contrat `DeviceApplication` (une application déclare ses capacités et son schéma de profil) |
| Module `platform.devices` | `app/Modules/Platform/Devices/` | manifeste (permissions, navigation), contrôleurs Platform (liste, fiche, approbation, révocation, historique), contrôleurs côté appareil (`/api/device/*`) |
| Module `platform.live_cockpit` (`requires: platform.devices`) | `app/Modules/Platform/LiveCockpit/` | registre d'indicateurs, flux d'événements Platform, profils d'affichage, API du cockpit pour appareil et pour utilisateur Platform |
| Frontend | `pages/platform/devices/[tab].vue` + `_Sub.vue` ; `pages/platform/cockpit/[tab].vue` (profils, aperçu) ; écran d'appareil hors `pages/platform` (§3.6) | presets Vuexy uniquement |

> Point d'architecture à valider : placer l'infrastructure dans `app/Core/Devices` respecte ADR-562 (aucun métier, aucun `app/Core/{Vertical}`). C'est une **modification du Core**, donc annoncée à Claude Code 1 avant écriture.

### 3.2 Données (DM-1)

Préfixe `platform_`, **sans `company_id`** en V1 : hors invariant Data Extract. Une déclinaison Company, prévue plus tard, ajoutera son propre périmètre et son fournisseur Data Extract.

| Table | Contenu principal |
|---|---|
| `platform_devices` | ulid, nom, type (`web`, `android`, `embedded`), statut (`pending`, `active`, `suspended`, `revoked`), `application_key`, `profile_id` nullable, `config_overrides` json, `config_version`, capacités accordées (json, catalogue fermé), `approved_by`, `approved_at`, `last_seen_at`, `last_ip`, `app_version`, `platform_info` json (modèle, OS, écran), `revoked_at`, `revoked_by`, `revoke_reason` |
| `platform_device_pairings` | `device_code_hash`, `user_code_hash`, `expires_at`, `interval`, `attempts`, statut (`pending`, `approved`, `denied`, `expired`, `consumed`), `approved_by`, informations déclarées par l'appareil, IP de la demande |
| `platform_device_tokens` | `device_id`, type (`access`, `refresh`), `token_hash`, `prefix`, `family_id`, `expires_at`, `used_at`, `revoked_at`, `last_used_at`, `last_ip` |
| `platform_device_sessions` | historique des connexions : début, fin, IP, version, motif de fin (révocation, expiration, déconnexion). Les heartbeats ne sont **pas** stockés un par un : `last_seen_at` est mis à jour discrètement, au plus une écriture par intervalle |

Les actions d'administration (approbation, refus, révocation, changement de profil) vont dans `platform_audit_logs`. Les événements techniques de l'appareil vont dans `platform_device_sessions`, et les anomalies dans les alertes existantes.

### 3.3 Appairage et authentification (DM-2), sur le modèle de RFC 8628 (Device Authorization Grant)

1. L'appareil appelle `POST /api/device/pair/start` (anonyme, limité par IP).
2. Le serveur renvoie :
   - `device_code` : secret long, gardé par l'appareil ;
   - `user_code` : 8 caractères sans ambiguïté, du type `BCDF-GHJK` ;
   - `verification_uri` ;
   - `expires_in` : 10 min ;
   - `interval` : 5 s.
3. L'écran de l'appareil affiche le code et un **QR qui ne contient que l'URL de vérification avec le `user_code`**. Ce code est éphémère, à usage unique et **inutilisable sans un utilisateur Platform authentifié** : le QR ne contient ni jeton permanent ni secret.
4. Un utilisateur Platform qui détient `manage_devices` ouvre l'URL (connexion + double authentification exigées). Il voit les informations déclarées par l'appareil, choisit un nom, une application, un profil et les capacités (plafonnées par ses propres droits), puis approuve ou refuse. Une **preuve fraîche de second facteur** est demandée (ADR-838). L'action est auditée.
5. L'appareil interroge `POST /api/device/pair/token` avec son `device_code`. Il reçoit `authorization_pending`, `slow_down`, `access_denied` ou `expired_token`, puis, une fois approuvé :
   - un **jeton d'accès court** (15 min) ;
   - un **jeton de rafraîchissement rotatif**, à usage unique.
6. Rafraîchissement : chaque usage émet une nouvelle paire. La **réutilisation d'un jeton déjà consommé révoque toute la famille** et lève une alerte de sécurité.
7. Révocation à distance : `revoked_at` invalide immédiatement l'accès, le rafraîchissement et l'autorisation des canaux. Un événement `device.revoked` est poussé et l'appareil efface ses secrets.
8. Les routes `api/device/*` sont montées comme `api/v1` : sans session, sans cookie, sans CSRF. Elles portent :
   - le middleware `device.auth:{capacité}` ;
   - `module.active:platform.devices` ;
   - des limiteurs nommés (ADR-809.1/830).
9. Les **tentatives de code incorrectes** sont plafonnées, verrouillées et signalées par `SecurityDetector` (nouveaux types d'alerte).

Stockage des secrets côté client, **à valider** :
- application Android : Keystore ;
- PWA : jeton d'accès en mémoire et rafraîchissement en IndexedDB, avec une CSP stricte sur la page de l'appareil ;
- variante plus sûre pour le web : rafraîchissement en cookie `HttpOnly`, `Secure`, `SameSite=Strict`, limité au chemin `/api/device/token`.

### 3.4 Supervision et configuration (DM-1/DM-4)

- **Heartbeat** : `POST /api/device/heartbeat` toutes les 30 s. Il transmet la version de l'application, l'état de l'écran, la batterie si disponible, l'état du transport et le dernier `seq` reçu.
- **Présence** :
  - en ligne si `last_seen_at` < 90 s ;
  - instable entre 90 s et 5 min ;
  - hors ligne au-delà ;
  - la définition est documentée et testée.
- **Anomalies** : une tâche planifiée `devices:evaluate-presence` (classée « platform_or_core ») ouvre et ferme des `PlatformAlert`. Les cas visés : appareil actif hors ligne au-delà d'un seuil, version obsolète, échecs répétés.
- **Configuration à distance** :
  - `GET /api/device/config` avec ETag sur `config_version` ;
  - le profil de l'application est fusionné avec les surcharges propres à l'appareil ;
  - un événement `device.config_changed` déclenche la relecture.

### 3.5 Live Cockpit : indicateurs (LC-1)

Le **registre d'indicateurs** `CockpitMetricRegistry` réutilise les services existants, sans dupliquer les calculs. Chaque entrée déclare :
- une clé ;
- une définition traduite ;
- une source (classe et méthode) ;
- une permission Platform ;
- une capacité d'appareil ;
- une fraîcheur (TTL) ;
- une unité ;
- un statut : `canonique`, `estimé`, `indisponible`.

**Sources canoniques retenues**

| Famille | Indicateur | Source existante | Permission |
|---|---|---|---|
| Commercial | entreprises (total, actives, suspendues), nouvelles sur 7 et 30 j | `PlatformCompaniesOverviewWidget` (`companies.status`, `created_at`) | `view_companies` |
| Commercial | inscriptions (démarrées, terminées, activées) | `OnboardingFunnelService::analytics` | `view_usage_monitoring` |
| Commercial | essais en cours et essais qui se terminent | `subscriptions` `trialing` | `view_companies` (incohérence avec Billing, à trancher) |
| Commercial | abonnements actifs | `BillingMetricsCalculationService` (BMCS) | `view_billing` |
| Financier | **MRR / ARR** | BMCS:17-69, définition ADR-841 (hors essais, portefeuille et taxes, par devise) | `view_billing` |
| Financier | **facturé** (HT, écritures `invoice_issued` sur le compte REVENUE) | `PlatformBillingWidgetsReadService` | `view_billing` |
| Financier | **encaissé** (écritures `payment_received` sur le compte CASH) | idem (aujourd'hui en tendance seulement, pas en total) | `view_billing` |
| Financier | paiements échoués sur 7 j, créances (compte AR), avoirs | idem | `view_billing` |
| Activité | événements significatifs | flux Live Platform (§3.6) | par type d'événement |
| Technique | scheduler, files, outbox, temps réel, alertes | `ScheduledTaskRegistry::globalHealth`, `SystemHealthService`, `OutboxSupervisionController`, `PlatformAlert` | `view_system_health`, `realtime.metrics.view`, `view_alerts` |
| Technique | état des appareils | Device Manager | `view_devices` |

Les quatre notions monétaires sont présentées **séparément, jamais additionnées** : MRR (récurrent contractuel), facturé, encaissé, mouvements internes de portefeuille.

**Défauts existants à corriger ou qualifier avant affichage.** Ils relèvent du domaine Billing : ce sont des correctifs du propriétaire du module, pas du cockpit. Ils sont à arbitrer et à annoncer.

1. `billing.revenue_mtd` calcule sur **30 jours glissants** alors que l'écran affiche « depuis le 1er ». Le composant `CockpitCollected.vue` montre en réalité du **facturé**, pas de l'encaissé.
2. **Trois définitions d'impayé** coexistent (widget, bandeau d'attention, page de relance).
3. **Le churn est un proxy** : il repose sur `updated_at` des abonnements annulés, faute de colonne `cancelled_at`. La **conversion d'essai est aussi un proxy**, faute d'horodatage de conversion.
4. **L'historique du MRR est reconstruit** à partir des abonnements actuels (aucun instantané) : il reste affiché « Estimé ».
5. Le cache du widget de risque a une **clé fixe de 10 min**, et `queueStats` ignore les files `billing` et `billing-slow`.
6. **Les objectifs n'existent pas** (aucune table, aucun réglage). Proposition : `platform_cockpit_goals` (indicateur, période, cible, auteur), gouverné par une permission dédiée. **Décision propriétaire.**
7. **Utilisateurs connectés** : la seule mesure existante (`ConnectionTracker`) compte les flux SSE Company, et vaut 0 en polling. Elle ne mesure pas la présence. Proposition : définir « actif sur 5 min » à partir de `sessions.last_activity` (Company et Platform séparés). Tant que ce n'est pas fait, afficher « non mesuré ».

### 3.6 Événements Live (LC-2)

**Flux Platform dédié** plutôt qu'une modification de `domain_events`. Une colonne `company_id` nullable toucherait le cœur de l'outbox Company, ses séquences et ses audiences.

**Table `platform_live_events`**, qui est le journal de diffusion et non une source de vérité :
- uuid ;
- `seq` global monotone ;
- `type` ;
- `priority` : info, success, celebration, warning, critical ;
- `dedup_key` unique (ex. `payment:{id}:succeeded`) ;
- `occurred_at` ;
- `payload` minimal, **sans donnée personnelle** ;
- `required_permission`.

**Producteurs**, au plus près des points existants, toujours après commit :

| Événement | Point d'accroche |
|---|---|
| paiement reçu | `PlatformPaymentCollectedNotifier`, déjà branché sur `Payment::saved` |
| nouvelle entreprise | `RegisterCompanyUseCase`, après commit |
| abonnement activé | point d'activation à identifier dans Billing |
| conversion d'essai | `BillingRenewCommand` |
| incident | `PlatformAlertObserver`, `security.alert`, `scheduler_task_failed` |
| objectif atteint | évaluation après rafraîchissement d'un indicateur |

Chaque producteur ajouté dans Billing ou Companies est une ligne qui émet un événement Laravel. Le module cockpit écoute. Les modules métier ne dépendent pas du cockpit.

**Distribution**, qui réutilise le patron `LiveDispatcher` :
- curseur `GET /api/device/live/events?since=` (et son équivalent Platform), filtré par capacité ou permission ;
- `resync_required` hors rétention ;
- Reverb, quand il sera activé :
  - canal privé `platform.cockpit.{priorité}` ;
  - canal `device.{ulid}` ;
  - autorisation par un point d'entrée dédié aux appareils (`device.auth`) et un autre pour les utilisateurs Platform. Ce sont deux routes nouvelles, et `Broadcast::routes` n'accepte aujourd'hui que Sanctum.

**Pas de rejeu des célébrations** :
- l'appareil conserve durablement le dernier `seq` célébré ;
- à la reconnexion, les événements manqués entrent dans le fil d'activité **sans effet** ;
- seuls ceux dont `occurred_at` date de moins de 2 min et dont le `seq` dépasse le dernier célébré peuvent déclencher une animation.

**Limitation** :
- déduplication par `dedup_key` côté serveur et par uuid côté client ;
- au plus N célébrations par minute ;
- regroupement (« 3 paiements reçus ») ;
- priorité critique toujours affichée, jamais regroupée.

**Accessibilité** :
- mode silencieux par profil et par appareil ;
- `prefers-reduced-motion` : remplacement des animations par une mise en évidence statique ;
- son seulement après une interaction initiale ou dans l'application Android (politique d'autoplay des navigateurs).

### 3.7 Profils et écran (LC-3/LC-4)

**Profils** : `platform_cockpit_profiles` (Direction, Finance, Commercial, Technique, personnalisés). Chaque profil porte :
- des widgets ordonnés ;
- une rotation et sa durée ;
- les types d'événements et leurs effets ;
- les sons ;
- le thème et le mode nuit (plage horaire) ;
- l'orientation et la luminosité (indication, appliquée seulement par l'application native).

Un profil ne peut référencer que des indicateurs du registre. Un appareil reçoit ce qui est à la fois dans son profil, dans ses capacités et dans le catalogue courant.

**Réutilisation du moteur de widgets** : les composants de widget et le contrat `datasetKey` + `transform` sont repris. En revanche, la table de mise en page (un layout par utilisateur) n'est **pas** réutilisée. Un profil est un objet partagé : sa table est propre.

**Écran d'appareil** : route hors `pages/platform` (ex. `pages/display/index.vue`, `layout: 'blank'`) avec un client dédié sans session Platform. Il faudra :
- un ADR ;
- une mise à jour de `PageLayoutMetaTest` si besoin ;
- un **manifeste PWA séparé** de portée `/display/`.

L'aperçu dans Platform réutilise le même composant, dans le layout `platform`.

### 3.8 Matériel (LC-5/LC-7)

- **A. PWA** : wake lock d'écran, plein écran, reconnexion, mode hors ligne minimal (dernier état affiché comme « périmé depuis… »). La question du service worker sera tranchée en LC-5 (ADR-897 l'a écarté pour le portail salarié).
- **B. Samsung Galaxy XCover 5** : comparaison à documenter en LC-7.
  - PWA en mode épinglé ;
  - **Trusted Web Activity** (APK signé autour de la PWA, coût faible) ;
  - Capacitor (accès au Keystore, à la luminosité, au son sans interaction) ;
  - natif.
  - Recommandation provisoire : PWA validée d'abord, puis Capacitor si luminosité, Keystore et mode kiosque (Lock Task, qui demande un provisionnement « device owner ») sont exigés.
- **C. ESP32** : **aucun firmware**. Le flux RFC 8628 est conçu pour les appareils à saisie limitée. Une route compacte `GET /api/device/cockpit/snapshot` (JSON court, ETag) et le polling suffisent. OTA et épinglage de certificat viendront après validation du matériel.

## 4. Sécurité : synthèse

- **QR et code courts** : éphémères, à usage unique, hachés en base, essais plafonnés, approbation authentifiée avec second facteur.
- **Jetons** : opaques, hachés, d'accès court, de rafraîchissement rotatif avec détection de réutilisation, révocables par appareil et par famille.
- **Droits** :
  - aucun accès aux routes Platform ou Company : garde séparé, routes séparées, pas de Sanctum ;
  - capacités fermées, plafonnées par l'approbateur.
- **Audit** : acteur `device` ajouté à `AuditLogger` pour les actions de l'appareil ; acteur `admin` pour les décisions humaines.
- **Reverb** : `allowed_origins` restreint et limitation de débit activée avant toute exposition.
- **Contenu** : aucune donnée personnelle ni montant individuel identifiant une entreprise sans décision du propriétaire.

## 5. Roadmap proposée

| Phase | Contenu | Dépend de | Critères d'acceptation | Recette |
|---|---|---|---|---|
| **DM-0** | audit et architecture (ce document) | — | validé par ChatGPT, décisions du propriétaire prises (§9) | relecture |
| **DM-1** | `app/Core/Devices`, tables, module `platform.devices` (permissions `view_devices`, `manage_devices` en `EXPLICIT_GRANT_ONLY`), heartbeat, présence, historique, acteur d'audit `device` | DM-0 ; annonce à Claude Code 1 (Core, migrations, manifeste, AuditLogger) | invariants du §1.3 verts ; un appareil ne peut appeler aucune route Platform ou Company (tests de refus) ; présence calculée et testée | tests Feature + base `leezr_live_cockpit` |
| **DM-2** | appairage RFC 8628, jetons et rotation, révocation, alertes de sécurité | DM-1 | QR sans secret (test) ; code expiré, réutilisé ou erroné refusé ; réutilisation du rafraîchissement → famille révoquée + alerte ; approbation exige `manage_devices` + second facteur ; capacités ⊆ droits de l'approbateur | tests + appairage réel avec un 2ᵉ navigateur |
| **DM-3** | écrans Platform : liste, fiche, approbation, révocation, historique | DM-2 ; Modern Web Guidance consulté | opérateur limité (non super_admin) voit et agit exactement selon ses droits | navigateur, opérateur limité sur la base de travail |
| **DM-4** | configuration à distance, ETag, `device.config_changed`, contrat `DeviceApplication` | DM-1 | changement de configuration appliqué sans réappairage | 2 appareils simulés |
| **LC-1** | registre d'indicateurs, définitions, correctifs ou qualifications du §3.5 (avec le propriétaire du Billing) | DM-0 ; arbitrages du §9 | chaque indicateur a source, définition, permission et test ; aucun 0 pour « non mesuré » ; les quatre notions monétaires restent distinctes | tests sur données seedées, rapprochement avec les écrans Billing |
| **LC-2** | `platform_live_events`, producteurs, curseur, déduplication, limitation | LC-1 ; annonce (producteurs dans Billing et Companies) | coupure puis reconnexion sans célébration rejouée ; doublon ignoré ; événement non autorisé jamais livré | tests + recette deux clients |
| **LC-3** | écran cockpit (PWA, polling), aperçu Platform | LC-1, LC-2, DM-2 | `prefers-reduced-motion`, mode silencieux, état « périmé » honnête, 0 erreur JS | navigateur + appareil appairé |
| **LC-4** | profils, widgets, rotation, sons, mode nuit, affectation | LC-3, DM-4 | deux appareils, deux profils différents, sans redéploiement | recette visuelle |
| **LC-5** | manifeste `/display/`, wake lock, plein écran, service worker éventuel, Reverb si l'infrastructure est validée | LC-3 ; décision sur l'infrastructure Reverb | bascule polling ↔ Reverb sans changement de contrat | 24 h d'écran allumé, coupures réseau |
| **LC-6** | sécurité (revue, limitation de débit, Reverb durci), performance (coût des requêtes de KPI, cache), recette complète | LC-1→5 | revue sécurité sans point bloquant ; latence et charge mesurées | rapport de recette |
| **LC-7** | XCover 5 (comparatif PWA, TWA, Capacitor, natif ; APK signé), étude ESP32 sans firmware | LC-5 ; matériel validé | décision documentée ; APK installé sur l'appareil réel | sur l'appareil |

DM-1 et LC-1 peuvent avancer en parallèle. LC-1 est surtout de la définition et des tests, peu de code transversal.

## 6. Ce qui ne sera pas fait

- Pas de nouveau moteur temps réel, pas d'extension du SSE historique.
- Pas de session Platform ni de jeton Sanctum pour un appareil.
- Pas de modification de `domain_events` ni de `liveClient.js` Company.
- Pas de firmware, pas de PROD, pas de DNS réel, pas de push `main`.
- Pas de correction silencieuse des définitions Billing : elles sont arbitrées et annoncées.

## 7. Modern Web Guidance

Le plugin `modern-web-guidance@googlechrome` est disponible dans cette session. **Il n'a pas été consulté en DM-0**, qui ne contient aucun code frontend. Il le sera avant DM-3 et LC-3. Sujets attendus :
- Screen Wake Lock ;
- Fullscreen ;
- `prefers-reduced-motion` ;
- politique d'autoplay audio ;
- Page Visibility ;
- manifeste et portée PWA ;
- stockage des secrets côté client ;
- dialogues ;
- accessibilité.

## 8. Coordination avec Claude Code 1 (à annoncer avant toute écriture)

| Composant transversal | Modification envisagée | Phase |
|---|---|---|
| Core | nouveau dossier `app/Core/Devices` | DM-1 |
| `AuditLogger::PLATFORM_ACTOR_TYPES` | ajout de `device` | DM-1 |
| Migrations | tables `platform_devices*` ; `platform_live_events`, `platform_cockpit_profiles`, `platform_cockpit_goals` | DM-1, LC-2, LC-4 |
| Manifestes | `platform.devices`, `platform.live_cockpit` (clé `dataExtract` vide, tables sans `company_id`) | DM-1, LC-1 |
| Routes | `routes/device.php` monté dans `bootstrap/app.php` (comme `api/v1`) ; groupes dans `routes/platform.php` ; autorisation de canaux pour appareils et pour Platform | DM-1, LC-2 |
| Sécurité | nouveaux types dans `AlertTypeRegistry` | DM-2 |
| Scheduler | `devices:evaluate-presence` + `ScheduledTaskRegistry` + inventaire | DM-1 |
| Billing / Companies | émission d'événements après commit ; correctifs de définitions (§3.5) | LC-1, LC-2 |
| Tests d'invariants | `PageLayoutMetaTest` (écran `/display`) | LC-3 |
| Dépendances | aucune nouvelle en DM ; éventuellement Capacitor en LC-7 | LC-7 |
| Numérotation des ADR | Claude Code 1 utilise ADR-966.x. Proposition : réserver une plage dédiée (ex. ADR-970 à 979) au chantier | maintenant |

## 9. Décisions à prendre

**Propriétaire**
1. **Objectifs commerciaux et financiers** : faut-il créer le concept, et qui les fixe ?
2. **Noms d'entreprises sur un écran mural** (« Nouvelle entreprise : X », « Paiement reçu de X ») : nominatif, anonymisé (« une entreprise de Transport, Île-de-France ») ou au choix du profil ?
3. **Infrastructure Reverb sur DEV** (proxy, systemd, limites) : quand ? Sans elle, le cockpit fonctionne en polling (latence de 5 à 15 s).
4. **Correctifs des définitions Billing** (§3.5) : qui les porte, Claude Code 1 ou ce chantier avec annonce ?
5. **Android** : distribution maîtrisée (APK signé installé à la main, ou outil de gestion de flotte pour le mode kiosque) ?

**Questions techniques soumises à ChatGPT**
1. Infrastructure d'appareils dans `app/Core/Devices` ou entièrement dans le module `platform.devices` ?
2. Flux Platform dédié (`platform_live_events`) plutôt qu'un `company_id` nullable dans `domain_events` ?
3. Stockage du jeton de rafraîchissement côté PWA : IndexedDB avec CSP stricte, ou cookie `HttpOnly` limité à un chemin ?
4. Écran d'appareil : route `/display` en layout `blank` hors `pages/platform`, avec un ADR ?
5. Définition de la présence des utilisateurs (« actif sur 5 min » via `sessions.last_activity`).

## 10. Revue ChatGPT (2026-12-12) et corrections retenues

Verdict : **architecture validée sous réserves** ; DM-1A en « GO conditionnel » après coordination avec Claude Code 1. Chaque point a été confronté au code avant d'être retenu.

| # | Point soulevé | Confrontation | Retenu |
|---|---|---|---|
| Q1 | `app/Core/Devices` + modules Platform (puis Company) | conforme à ADR-562 si le Core ne dépend d'aucun module | **oui** : le Core expose des contrats ; la portée d'appartenance (`owner_scope`) est définie dès DM-1A, même si seule la portée Platform est implémentée |
| Q2 | séquence globale : trous après filtrage, ordre d'attribution différent de l'ordre des commits | le bus Company (`LiveEvents::record`) garde le verrou de séquence jusqu'au commit, donc l'ordre est sûr, mais une séquence **globale** tenue pendant les transactions métier sérialiserait toute la Platform | **oui** : écriture **après commit**, dans une transaction courte qui attribue la séquence sous verrou ; curseur opaque côté serveur ; **pas de détection de trou** sur un flux filtré (`has_more` + `resync_required`) ; un événement perdu entre le commit et l'écriture est rattrapé par `dedup_key` et un balayage de réconciliation |
| Q2 | Reverb : diffuser une simple notification, pas le contenu | évite toute fuite après révocation ou changement de droits | **oui** : signal `events.available`, puis lecture par l'API autorisée |
| Q3 | rafraîchissement PWA en cookie `HttpOnly` | correct (un secret lisible par JavaScript ne résiste pas à une XSS) | **oui** : cookie `HttpOnly`, `Secure`, `SameSite=Strict`, contrôle `Origin`, anti-CSRF sur le renouvellement, rotation atomique, test de rafraîchissement concurrent ; Keystore pour Android ; mécanisme propre pour l'ESP32 |
| Q4 | `/display` indépendant | — | **oui** : ADR, exception ciblée dans `PageLayoutMetaTest`, tests de refus des routes d'administration, aucun secret dans l'URL, aucun contenu en cache après révocation |
| Q5 | `sessions.last_activity` ne mesure pas une présence humaine | exact : le polling automatique renouvelle l'activité HTTP | **oui** : deux indicateurs distincts (sessions HTTP récentes / utilisateurs réellement actifs) ; présence humaine « non mesurée » tant qu'aucun suivi fiable d'interaction n'existe |
| A | révocation et connexions WebSocket déjà ouvertes | une révocation en base ne ferme pas une socket | **oui** : aucune donnée métier sur les canaux (cf. Q2) ; déconnexion à prouver en LC-5 |
| B | approbateur qui perd ses droits ou quitte l'équipe | non traité dans DM-0 | **oui** : réévaluation des capacités à chaque changement de rôle ou désactivation de l'approbateur (suspension de l'appareil en attente de réapprobation), et contrôle périodique |
| C | confirmation physique du code | RFC 8628 §5.4 (appairage à distance frauduleux) | **oui** : l'administrateur saisit ou confirme le code **lu sur l'appareil** ; le QR pré-remplit seulement |
| D | contraintes, index, rétention, atomicité | — | **oui** : unicités (`token_hash`, `user_code_hash` actif, `dedup_key`), purge des appairages expirés, rétention des sessions et des jetons, consommation du code et rotation en `UPDATE … WHERE` conditionnel ; politique de rétention écrite même hors invariant tenant |
| E | seuils de présence configurables ; « supervision indisponible » ≠ « hors ligne » | si le scheduler est mort, l'absence de heartbeat ne prouve rien | **oui** : seuils en configuration ; état `unknown` quand le scheduler ou l'évaluateur est en défaut |
| F | contrat `DeviceApplication` | — | **oui** : clé, capacités, schéma de configuration, validation ; aucune permission ajoutée hors catalogue, aucun code exécuté depuis la configuration |
| Roadmap | DM-1A (fondations) → DM-2 (appairage) → DM-1B (heartbeat, présence) → DM-3 → DM-4 → LC-1… | plus testable, et LC-1 attend les arbitrages Billing | **oui** |

Les cinq décisions du propriétaire (§9) restent **ouvertes** ; les orientations de ChatGPT ne valent pas décision.

## 11. Décisions du propriétaire (2026-12-12)

- **§9.1 Objectifs** : **reportés**. LC-1 se limite aux indicateurs mesurés. L'événement « objectif atteint » attendra une phase dédiée (largeur avant profondeur, ADR-566).
- **§9.4 Correctifs des définitions Billing** : **portés par Claude Code 1**, propriétaire du module Billing. Le cockpit ne modifie pas Billing : il affiche les indicateurs concernés comme `estimé` ou `indisponible`, avec leur définition exacte, et transmet la liste des écarts à Claude Code 1.
- §9.2 (noms d'entreprises sur un écran mural), §9.3 (Reverb sur DEV) et §9.5 (distribution Android) restent ouverts. Ils ne bloquent pas LC-1.
