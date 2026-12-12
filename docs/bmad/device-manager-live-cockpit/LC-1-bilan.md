# LC-1 — Bilan : registre d'indicateurs du Live Cockpit (ADR-967.6)

Date : 2026-12-12. Branche : `feature/device-manager-live-cockpit`, rebasée sur `dev`, non poussée. Cadrage : `LC-1-cadrage.md`. Mandat : `LC-1-mandat.md`.

## Résultats

| Contrôle | Résultat |
|---|---|
| Tests du registre (`Adr9676LiveCockpitMetricsTest`) | 7/7 |
| Recette navigateur (`tests/e2e/adr9676-live-cockpit.spec.js`) | 4/4 : rapprochement Billing, RBAC avec 3 opérateurs non super_admin, accès refusé, coût |
| Rapprochement | cockpit = source canonique = écran Billing existant (MRR 108,00 €, facturé HT 9,87 €, créances −2 462,56 € ; le solde négatif vient des données de démonstration et la source affiche la même valeur) |
| Coût SQL | 35 indicateurs calculés à froid en environ 60 ms, 157 requêtes |
| Latence API | p95 = 55 ms sur 20 appels (objectif : p95 inférieur à 1 s) |
| Build Vite | réussi |
| Modern Web Guidance | guide `responsive-table` appliqué (tableau nommé et accessible au clavier) ; formats `Intl` |

## Matrice des permissions (double filtre)

| Opérateur | `view_live_cockpit` | Indicateurs visibles |
|---|---|---|
| Super administrateur | oui | tous |
| Finance (`view_billing`) | oui | famille finance, et les indicateurs commerciaux issus de Billing (abonnements, entreprises payantes, essais) |
| Commercial (`view_companies`, `view_usage_monitoring`) | oui | entreprises, inscriptions, sessions récentes, présence humaine (non mesurée) |
| Technique (`view_system_health`, `view_alerts`, `realtime.metrics.view`, `view_devices`) | oui | planificateur, files, outbox, alertes, appareils |
| Sans `view_live_cockpit` | non | aucun : pas de menu, page en 403, API en 403 |

Un indicateur dont la permission source manque n'est **ni calculé ni mentionné**, que ce soit dans le catalogue ou dans les valeurs.

## État des corrections Billing (portées par Claude Code 1)

| # | Écart | Indicateurs concernés | État |
|---|---|---|---|
| 1 | export Prometheus : colonnes inexistantes | aucun (le cockpit ne l'utilise pas) | **corrigé** sur dev (6d2c84ae, ADR-968.1) ; format modifié : un libellé `currency` par ligne |
| 2 | « depuis le 1er » alors que le calcul est glissant ; aucune période calendaire | `billing.collected_month` | **corrigé** (ADR-968.5) ; requalifié exact (ADR-967.7) |
| 3 | 9 définitions de l'impayé | `billing.unpaid`, `billing.receivables` | **corrigé** (ADR-968.3, `ReceivablesReadService`) ; requalifiés exacts |
| 4 | churn : les remplacements d'abonnement comptent comme résiliations | `subscriptions.churn_30d` | **corrigé** (ADR-968.7, journal des cycles de vie) ; exact, ou estimé si l'historique est partiel |
| 5 | conversion d'essai : un proxy | `trials.conversion_rate` | **corrigé** (ADR-968.8) ; exact, ou estimé si l'historique est partiel |
| 6 | le MRR scalaire additionne les devises | aucun (le cockpit lit `by_currency`) | **corrigé** (ADR-968.2) |
| 7 | cache du widget de risque à clé fixe ; `queueStats` sans les files Billing | `system.queue_pending` | **corrigé** (ADR-968) ; toutes les files |
| 8 | les essais échus sont comptés comme en cours | `trials.in_progress` | **corrigé** (ADR-968.6) ; requalifié exact |
| 9 | `last_login_at` n'est écrit qu'à la première connexion | aucun | **corrigé** (ADR-968) |

Les 9 écarts sont corrigés (dev `e18ec65a`). La requalification LC-1.1 est décrite dans ADR-967.7. Le catalogue ci-dessous reflète l'état LC-1 initial.

## Captures (`e2e-lc1/`)

- `01-finance-catalog.png` : opérateur finance, sans indicateur d'entreprise ni technique.
- `02-finance-collected-detail.png` : détail de l'encaissé (définition, période glissante, source, fraîcheur).
- `03-commercial-catalog.png` : opérateur commercial, sans aucun indicateur financier.
- `04-commercial-unavailable-reason.png` : filtre « Non mesuré » et motif de la présence humaine.
- `05-no-access.png` : opérateur sans `view_live_cockpit`, page en 403.

## Catalogue des mesures (généré depuis le registre)

| Indicateur | Clé | Famille | Qualité | Période | Permission source | Source | TTL |
|---|---|---|---|---|---|---|---|
| Entreprises (total) | `companies.total` | Commercial | Exact | Instantané | `view_companies` | Company (companies.status, created_at) | 60 s |
| Entreprises par statut | `companies.by_status` | Commercial | Exact | Instantané | `view_companies` | Company (companies.status, created_at) | 60 s |
| Entreprises actives | `companies.active` | Commercial | Exact | Instantané | `view_companies` | Company (companies.status, created_at) | 60 s |
| Entreprises suspendues | `companies.suspended` | Commercial | Exact | Instantané | `view_companies` | Company (companies.status, created_at) | 60 s |
| Nouvelles entreprises (7 jours) | `companies.new_7d` | Commercial | Exact | 7 derniers jours (glissant) | `view_companies` | Company (companies.status, created_at) | 60 s |
| Nouvelles entreprises (30 jours) | `companies.new_30d` | Commercial | Exact | 30 derniers jours (glissant) | `view_companies` | Company (companies.status, created_at) | 60 s |
| Entreprises payantes | `companies.paying` | Commercial | Exact | Instantané | `view_billing` | BillingMetricsCalculationService::recurringPortfolio (ADR-841) | 60 s |
| Abonnements actifs | `subscriptions.active` | Commercial | Exact | Instantané | `view_billing` | BillingMetricsCalculationService::recurringPortfolio (ADR-841) | 60 s |
| Abonnements en retard de paiement | `subscriptions.past_due` | Commercial | Exact | Instantané | `view_billing` | BillingMetricsCalculationService::recurringPortfolio (ADR-841) | 60 s |
| Essais se terminant sous 7 jours | `trials.ending_7d` | Commercial | Exact | 7 derniers jours (glissant) | `view_billing` | Subscription (is_current, trialing, trial_ends_at in the next 7 days) | 60 s |
| Essais en cours | `trials.in_progress` | Commercial | Non mesuré (billing_expired_trials_counted) | Instantané | `view_billing` | Subscription (trialing) | 3600 s |
| Taux de résiliation (30 jours) | `subscriptions.churn_30d` | Commercial | Non mesuré (billing_churn_counts_replacements) | 30 derniers jours (glissant) | `view_billing` | BillingMetricsCalculationService::calculate | 3600 s |
| Conversion des essais | `trials.conversion_rate` | Commercial | Non mesuré (billing_conversion_proxy) | 30 derniers jours (glissant) | `view_billing` | BillingMetricsCalculationService::trialConversionRate | 3600 s |
| Inscriptions démarrées (30 jours) | `signups.started_30d` | Commercial | Exact | 30 derniers jours (glissant) | `view_usage_monitoring` | OnboardingFunnelService::analytics(30) | 120 s |
| Inscriptions terminées (30 jours) | `signups.completed_30d` | Commercial | Exact | 30 derniers jours (glissant) | `view_usage_monitoring` | OnboardingFunnelService::analytics(30) | 120 s |
| Inscriptions activées (30 jours) | `signups.activated_30d` | Commercial | Estimé (signup_activation_snapshot) | 30 derniers jours (glissant) | `view_usage_monitoring` | OnboardingFunnelService::analytics(30) | 120 s |
| Revenu mensuel récurrent (MRR) | `billing.mrr` | Finance | Exact | Instantané | `view_billing` | BillingMetricsCalculationService::recurringPortfolio (ADR-841) | 60 s |
| Revenu annuel récurrent (ARR) | `billing.arr` | Finance | Exact | Instantané | `view_billing` | BillingMetricsCalculationService::recurringPortfolio (ADR-841) × 12 | 60 s |
| Historique du MRR (12 mois) | `billing.mrr_history` | Finance | Estimé (mrr_history_reconstructed) | 12 derniers mois | `view_billing` | BillingMetricsCalculationService::mrrHistory | 3600 s |
| Facturé HT (30 derniers jours) | `billing.invoiced_30d` | Finance | Exact | 30 derniers jours (glissant) | `view_billing` | FinanceReconciliationService::revenueBreakdown (REVENUE, HT) | 300 s |
| Remboursements (30 derniers jours) | `billing.refunds_30d` | Finance | Exact | 30 derniers jours (glissant) | `view_billing` | PlatformBillingWidgetsReadService::refundTotalsGlobal (REFUND) | 300 s |
| Encaissé TTC (30 derniers jours) | `billing.collected_30d` | Finance | Exact | 30 derniers jours (glissant) | `view_billing` | PlatformBillingWidgetsReadService::timeseriesDataset (CASH payment_received, TTC) | 300 s |
| Encaissé ce mois | `billing.collected_month` | Finance | Non mesuré (billing_no_calendar_period) | Depuis le 1er du mois | `view_billing` | — | 3600 s |
| Paiements échoués (7 jours) | `billing.failed_payments_7d` | Finance | Exact | 7 derniers jours (glissant) | `view_billing` | Payment (status failed, created in the last 7 days — rule of PlatformBillingWidgetsReadService risk) | 60 s |
| Créances clients | `billing.receivables` | Finance | Exact | Instantané | `view_billing` | FinanceReconciliationService::receivablesBreakdown (ledger AR, TTC) | 300 s |
| Impayés | `billing.unpaid` | Finance | Non mesuré (billing_unpaid_definitions) | Instantané | `view_billing` | — | 3600 s |
| Portefeuilles clients | `billing.wallet_total` | Finance | Non mesuré (billing_no_wallet_aggregate) | Instantané | `view_billing` | — | 3600 s |
| Comptes utilisateurs entreprises | `users.company_accounts` | Activité | Exact | Instantané | `view_company_users` | User (company user accounts) | 120 s |
| Comptes Platform | `users.platform_accounts` | Activité | Exact | Instantané | `manage_platform_users` | PlatformUser | 120 s |
| Sessions HTTP récentes (entreprises) | `sessions.company_5m` | Activité | Exact | 5 dernières minutes | `view_usage_monitoring` | sessions (distinct user_id, last_activity within 5 min) | 30 s |
| Sessions HTTP récentes (Platform) | `sessions.platform_5m` | Activité | Exact | 5 dernières minutes | `view_usage_monitoring` | sessions (distinct platform_user_id, last_activity within 5 min) | 30 s |
| Présence humaine | `users.human_presence` | Activité | Non mesuré (no_interaction_tracking) | Instantané | `view_usage_monitoring` | — | 3600 s |
| Planificateur | `system.scheduler` | Technique | Exact | Instantané | `view_system_health` | ScheduledTaskRegistry::globalHealth | 30 s |
| Tâches en attente (files default et ai) | `system.queue_default_ai_pending` | Technique | Exact | Instantané | `view_system_health` | ScheduledTaskRegistry::queueStats (queues default and ai only) | 30 s |
| Événements en attente de diffusion | `system.outbox_pending` | Technique | Exact | Instantané | `realtime.metrics.view` | OutboxSupervisionController::show (domain events not dispatched) | 30 s |
| Alertes Platform actives | `system.alerts_active` | Technique | Exact | Instantané | `view_alerts` | PlatformAlert::active | 30 s |
| Alertes critiques | `system.alerts_critical` | Technique | Exact | Instantané | `view_alerts` | PlatformAlert::active + critical | 30 s |
| Appareils | `devices.total` | Technique | Exact | Instantané | `view_devices` | DevicePresenceFilter::summary (active + suspended) | 30 s |
| Appareils en ligne | `devices.online` | Technique | Exact | Instantané | `view_devices` | DevicePresenceFilter::summary (ADR-967.3) | 30 s |
| Appareils instables | `devices.unstable` | Technique | Exact | Instantané | `view_devices` | DevicePresenceFilter::summary (ADR-967.3) | 30 s |
| Appareils hors ligne | `devices.offline` | Technique | Exact | Instantané | `view_devices` | DevicePresenceFilter::summary (ADR-967.3) | 30 s |
| Appareils suspendus | `devices.suspended` | Technique | Exact | Instantané | `view_devices` | DevicePresenceFilter::summary | 30 s |
