# LC-1 — Registre d'indicateurs du Live Cockpit : cadrage

> Statut : **proposition à valider par ChatGPT**. Aucun code n'est écrit. Base : la branche `feature/device-manager-live-cockpit` rebasée sur `dev` (55ffc2fe). Les sources ont été auditées le 2026-12-12 et chaque constat a une référence fichier:ligne. Décisions du propriétaire : audit DM-0, §11.

## 1. Business

Le propriétaire et l'équipe Platform veulent voir, sur un écran dédié, l'état réel de Leezr : commercial, financier, activité, technique. La règle première est qu'**aucun chiffre ne soit faux** :
- un indicateur affiche une valeur exacte selon une définition écrite ;
- ou bien il dit honnêtement qu'il est **estimé** ;
- ou bien il dit qu'il est **non mesuré**, sans jamais afficher 0 à la place.

LC-1 ne livre pas d'écran de cockpit, c'est LC-3. Il livre le **moteur** dont dépendront tous les écrans et appareils : quelles mesures existent, d'où elles viennent, qui peut les voir, et à quelle fraîcheur.

## 2. Domain

Un **indicateur** (metric) se décrit par les éléments suivants.

| Attribut | Rôle |
|---|---|
| `key` | identifiant stable, par exemple `billing.mrr` |
| `family` | commercial, financier, activité, technique |
| définition traduite | phrase exacte affichée à l'écran (aide `AppMetricHelp`, ADR-841) |
| source | le service existant qui calcule la valeur (classe::méthode) |
| permission | permission Platform **existante** de l'écran source |
| capacité d'appareil | pour LC-3 et LC-5 (un appareil n'affiche que ce que ses capacités couvrent) |
| unité | `count`, `money` (toujours **par devise**), `ratio`, `duration`, `state` |
| période | explicite : instantané, 7 j glissants, 30 j glissants, etc. Jamais « ce mois » si le calcul est glissant |
| statut | `canonical`, `estimated` (proxy connu, motif affiché), `unavailable` (non mesuré, motif affiché) |
| TTL | fraîcheur maximale acceptée |

**Règles du domaine**
- Les quatre notions monétaires restent **distinctes et jamais additionnées** : MRR (récurrent contractuel), facturé HT, encaissé, portefeuille.
- Un montant n'est jamais additionné entre devises : la valeur est un dictionnaire par devise.
- Un indicateur `unavailable` renvoie `value: null` et un motif, jamais 0.
- L'indicateur ne calcule rien lui-même quand un service canonique existe. Il **appelle** ce service.

## 3. Architecture proposée

- **Module Platform `platform.live_cockpit`**, et rien dans le Core : le Core ne contient aucun métier (ADR-562). Il comprend un manifeste, une permission d'accès `view_live_cockpit`, et le registre `CockpitMetricRegistry`. Ce registre est une **couche de mesures** : il ne crée pas un troisième registre de widgets.
  - Les widgets du dashboard (`WidgetManifest`) restent tels quels.
  - Plus tard, ils pourront lire les mêmes mesures. Ce n'est pas l'objet de LC-1.
- **Fournisseurs** : une classe par famille. Chacune appelle les services existants :
  - BMCS, PBWRS, `FinanceReconciliationService` ;
  - `OnboardingFunnelService` ;
  - `ScheduledTaskRegistry`, `SystemHealthService`, `OutboxSupervisionController` ;
  - `PlatformAlert`, `DevicePresenceFilter`.
- **API** : `GET /api/platform/cockpit/metrics?keys=…`.
  - L'accès exige `view_live_cockpit`, puis chaque indicateur est filtré par **sa** permission source avant tout calcul. Un indicateur non autorisé n'est ni calculé ni renvoyé.
  - Réponse : `{ key, status, value | by_currency, unit, period, as_of, reason? }`.
  - `GET /api/platform/cockpit/metrics/catalog` renvoie les définitions, les statuts et les motifs, sans valeurs.
- **Cache** : par indicateur et par devise, avec la clé `cockpit:metric:{key}:{period}`. Le TTL est déclaré par l'indicateur. `as_of` est toujours renvoyé : l'écran saura dire qu'une valeur est « périmée ».
- **Appareils** : les capacités d'appareil (`metrics.commercial`, `metrics.finance`, etc.) seront déclarées par l'application cockpit. Elles seront branchées en LC-3, quand l'application d'appareil existera. LC-1 prépare seulement le champ.

## 4. Inventaire V1 (confronté au code)

| Indicateur | Source | Permission | Statut V1 | Motif ou remarque |
|---|---|---|---|---|
| entreprises actives / suspendues | `companies.status` (widget Companies) | `view_companies` | canonical | |
| entreprises au total | id. | `view_companies` | canonical | **définition à fixer** : toutes (widget) ou actives + suspendues (liste) |
| nouvelles entreprises 7 j / 30 j | `created_at` | `view_companies` | canonical | même fenêtre glissante pour les deux (aujourd'hui, 7 j est en jours calendaires et 30 j en heures glissantes) |
| inscriptions démarrées / terminées (30 j) | `OnboardingFunnelService::analytics` | `view_usage_monitoring` | canonical | inscription publique uniquement |
| inscriptions activées | id. | `view_usage_monitoring` | estimated | état de l'abonnement au moment de la lecture, sans horodatage d'activation |
| essais en cours | `subscriptions` trialing | `view_billing` | estimated | inclut les essais échus que `billing:expire-trials` n'a pas encore basculés |
| essais qui se terminent dans les 7 j | `trial_ends_at` | `view_billing` | canonical | |
| abonnements actifs | BMCS `recurringPortfolio` | `view_billing` | canonical | actifs seuls ; `past_due` affiché à part |
| MRR / ARR | BMCS `recurringPortfolio().by_currency` (ADR-841) | `view_billing` | canonical | **par devise uniquement** ; hors essais, portefeuille et taxes ; `past_due` inclus, comme le prévoit ADR-841 |
| historique du MRR | BMCS (reconstruction) | `view_billing` | estimated | reconstruit à partir des abonnements actuels, sans aucun instantané |
| churn, conversion d'essai | BMCS | `view_billing` | estimated | proxys : `updated_at`, et les remplacements d'abonnement comptent comme résiliations (signalé à Claude Code 1) |
| facturé HT 30 j glissants, avoirs | PBWRS / `FinanceReconciliationService::revenueBreakdown` | `view_billing` | canonical | par devise ; libellé « 30 derniers jours », jamais « depuis le 1er » |
| encaissé 30 j glissants | écritures CASH `payment_received` (somme du dataset `cashflow_trend`) | `view_billing` | canonical | TTC |
| encaissé aujourd'hui / mois / année | — | `view_billing` | unavailable | aucune période calendaire côté Billing (Claude Code 1) |
| paiements échoués 7 j | PBWRS `risk` | `view_billing` | canonical | |
| créances (compte AR) | PBWRS `arOutstandingGlobal` / `receivablesBreakdown` | `view_billing` | canonical | TTC, par devise |
| impayés | — | `view_billing` | unavailable | 9 définitions coexistent ; Claude Code 1 tranche |
| portefeuille (agrégat Platform) | — | `view_billing` | unavailable | aucun agrégat existant (Billing) |
| comptes utilisateurs (Company, Platform) | modèles `User` et `PlatformUser` | `view_company_users`, `manage_platform_users` | canonical | |
| sessions HTTP actives sur 5 min | `sessions.last_activity` (Company et Platform séparés) | `view_usage_monitoring` | estimated | le polling automatique entretient la session, donc ce n'est pas une présence humaine |
| présence humaine | — | — | unavailable | aucun suivi fiable des interactions |
| santé du scheduler | `ScheduledTaskRegistry::globalHealth` | `view_system_health` | canonical | |
| files d'attente | `queueStats` | `view_system_health` | estimated | ignore les files `billing` et `billing-slow` (signalé) |
| outbox, temps réel | `OutboxSupervisionController`, `PlatformRealtimeMonitoringReadService` | `realtime.metrics.view` | canonical | |
| alertes Platform actives et critiques | `PlatformAlert` | `view_alerts` | canonical | |
| appareils en ligne / instables / hors ligne / suspendus | `DevicePresenceFilter::summary` | `view_devices` | canonical | **correctif dans mon propre module** : le résumé doit passer à `unknown` quand la supervision n'est pas fiable, comme la présence de chaque appareil |
| objectifs | — | — | hors LC-1 | reportés (décision du propriétaire) |

## 5. Décisions et questions soumises à ChatGPT

1. Couche de mesures distincte de `WidgetManifest`, sans nouveau registre de widgets : d'accord ?
2. Permission d'accès `view_live_cockpit`, plus la permission source de chaque indicateur (double filtre) : d'accord, ou la permission source suffit-elle ?
3. Le total des entreprises : toutes, ou actives + suspendues ? Je propose actives + suspendues, comme la liste, avec un libellé explicite.
4. L'encaissé en glissant (30 j) dès LC-1, en attendant les périodes calendaires de Billing : acceptable ?
5. Un écran Platform « Indicateurs » en lecture seule dès LC-1 (catalogue : définition, statut, motif, valeur selon les droits) : utile pour la recette, ou réservé à LC-3 ?

## 6. Recette prévue (critères d'acceptation)

- **Tests**, pour chaque indicateur :
  - égalité avec la source existante sur des données seedées ;
  - `unavailable` renvoie `null` et non 0 ;
  - un indicateur non autorisé n'est ni calculé ni renvoyé ;
  - aucune somme entre devises ;
  - TTL et `as_of`.
- **MySQL** : exécution par `scripts/test-mysql.sh`.
- **Recette réelle** : sur le clone marqué, rapprochement des valeurs avec les écrans Billing et Companies existants, au navigateur, par un opérateur non super_admin aux droits partiels.
- **Documentation** : ADR, puis mise à jour de `docs/bmad`.
