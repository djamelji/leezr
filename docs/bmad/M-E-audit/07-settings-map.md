# M-E deliverable 7: settings map (axis 5)

> Read-only audit. Reference SHA `8d0c29e1`, working tree `~/Sites/leezr`, 2026-12-14. No code, configuration or data
> was changed; no `.env` file was read.
> Labels: **[F]** fact read in the code (path:line); **[H]** hypothesis (inferred, not reproduced end to end);
> **[R]** recommendation. Priorities: P0 security / integrity / money / critical blocker; P1 needed feature, blocking
> journey, commercial or regulatory incoherence; P2 simplification, duplicate, dead setting; P3 optional.
> Abbreviations: **RC** = `routes/company.php`, **RP** = `routes/platform.php`, **WRR** =
> `app/Core/Workforce/Services/WorkforceRuleResolver.php`, **WTS** = `resources/js/pages/company/workforce/_WorkingTimeSetup.vue`,
> **CP** = table `company_policies` (generic dated store, migration `2026_05_03_000002`).
> Navigation of the settings (where the entries sit in menus) is in `06-target-navigation.md`. Roles and requirements
> concepts are in `05-company-roles-cartography.md`; this file does not repeat them.

**Owner decisions respected:** Markets in Platform › Paramètres (ADR-962.63); Platform billing settings behind the
Facturation « Paramètres » button (ADR-962.57); one Company Settings hub (DP-2 = a); configuration lives inside the
module concerned (no settings-only module); DP-3 « leave counting follows legally validated rules only, never a UX
choice » (`docs/bmad/04-decisions.md:31709`); DP-16 automations/integrations hidden; ADR-960 `regulatory.auto_apply`
(off in production until the owner turns it on, `config/regulatory.php:6`).

---

## 0. Summary

| Level | Settings inventoried (distinct editable keys/attributes) | Where | Main governance |
|---|---|---|---|
| Platform | ≈ 180 | Paramètres (10 tabs), Facturation › Paramètres, Messagerie, Opérations › IA / Automatisations, Catalogue (plans, modules), Live Cockpit | Permission per tab; several technical knobs and credentials |
| Market | ≈ 55 (incl. 30 dated rule keys) | Paramètres › International › Marchés › market page | Dated rules: proposal → four-eyes → legal review; other attributes free edit |
| JobDomain | ≈ 40 (+ 4 legacy fields locked, 8 overlay fields API-only) | Catalogue › Métiers › JobDomain page (5 spaces) | Versioned presets, draft → publish; contract templates legal workflow |
| Company | ≈ 173 (HR settings centre and HR pages 118; other Company pages ≈ 55) | Réglages hub (17 entries) and the pages it opens | Permission per module (`workforce.manage`, `settings.manage`, `documents.configure`, …) |
| Module-level | ≈ 8 (7 setup contracts, 1 data mapping, 1 settings panel) | Fonctionnalités › module › Configurer (`company/modules/[key].vue`) | `modules.manage` (+ `roles.manage` for the access step) |
| User preferences | ≈ 12 Company user + 2 Platform operator | Mon compte (Company `account-settings/[tab]`, Platform `account/[tab]`), header theme switcher | own account; theme gated by `theme.manage` |
| **Total** | **≈ 468** | | |

Counts are of distinct keys an operator, manager or user can change through a UI or a live API; a « collection »
(e.g. departments) counts once per editable attribute group. Method: three read-only sweeps (Platform/Market/JobDomain;
Company HR; Company core + user), each claim re-anchored on file:line, and the riskiest claims re-read by hand (§7).

**Findings:** 54 (P0: 0 confirmed + 1 candidate, P1 15, P2 25, P3 13) — §6. Assistant: §7. Top 10: §8.

**Answer to « can a company owner use the product without understanding Leezr's internal architecture? »: not yet**
(§5). The defaults are often smart (Market and convention values pre-filled, legal floors enforced), but the
owner meets internal notions: « Mode de calcul des exigences (rôle ou poste) », « Méthode de décompte c4 / legacy »,
role vs position, catalogue vs requirements, « Configurer » with nothing to configure, module names in English, and
the convention three levels deep.

---

## 1. Platform level

### 1.1 `platform_settings` singleton (`app/Platform/Models/PlatformSetting.php:10`, JSON columns, defaults in PHP payloads)

| Group (keys) | Where (UI) | Stored | Who (permission, route) | Default · smart? | Consumers | Notes |
|---|---|---|---|---|---|---|
| general (1: `app_name`) | Paramètres › Général `_SettingsGeneral.vue:43` | `platform_settings.general` (`2026_02_20_200001`) | `manage_theme_settings`, PUT /general-settings RP:273 | « Leezr » (`GeneralSettingsController.php:19`) | `EmailService.php:247`, `AudienceController.php:69` | – |
| theme (9: theme, skin, primary_color, primary_darken_color, layout, nav_collapsed, semi_dark, navbar_blur, content_width) | Paramètres › Thème `_SettingsTheme.vue:238-357` | `.theme` (`2026_02_17_100001`) | `manage_theme_settings`, RP:279 | `ThemePayload.php:23-49` | `PublicThemeController.php:27`, `InvoicePdfRenderer.php:46`, `EmailService.php:250` | Cosmetic; primary colour reused for e-mail branding. |
| typography (7 + font families/uploads) | inside Thème `_SettingsTheme.vue:396` → `_SettingsTypography.vue:300-481` | `.typography`, `platform_font_families`, `platform_fonts` | `manage_theme_settings`, RP:285-289 | `TypographyPayload.php:21-31` | `InvoicePdfRenderer.php:31` | Google Fonts = external dependency. |
| session (5: idle_timeout, warning_threshold, heartbeat_interval, remember_me_enabled, remember_me_duration) | Paramètres › Sessions `_SettingsSession.vue:115-180` | `.session` | `manage_session_settings`, RP:295 | 120 / 5 / 10 / false / 43200 min (`SessionSettingsPayload.php:21-29`) | `SessionGovernance.php:44`, `PlatformAuthController.php:129`, `AuthController.php:40` | **Technical**; one value for Platform **and** Company users. `remember_me_*`: no reader found [H] (F-P05). |
| maintenance (7) | Paramètres › Maintenance `_SettingsMaintenance.vue:147-247` | `.maintenance` | `manage_maintenance`, RP:307 | off (`MaintenanceSettingsPayload.php:23-33`) | `MaintenanceMode.php:14,33` | Whole-app kill switch, no confirmation step. |
| world (5: country, currency, locale, timezone, dial_code) | **no UI** (i18n key only) | `.world` | `manage_theme_settings`, PUT /world-settings RP:301 | US/USD/en-US (`WorldSettingsPayload.php:24-33`) | **none**: values are read from the default Market (`WorldSettingsPayload.php:38-48`) | **Dead write**, duplicate of Market `is_default` (F-P04). |
| billing.driver / config | no UI | `.billing` | `manage_billing`, PUT /billing/config RP:423 | `'null'` | `PaymentGatewayManager.php:27` | `BillingConfigCrudService::updateConfig` replaces the whole column (`BillingConfigCrudService.php:17-22`) and drops `billing.policies` written by `updatePolicies` (:24-31) [F]; no UI caller, latent (F-P06). |
| billing.policies (5: payment_required, annual_only, vat_enabled, vat_rate, max_payment_methods) | Facturation › Paramètres `_SettingsBilling.vue:779` (only max_payment_methods has an input) | `.billing.policies` | `manage_billing`, RP:425 | max 4 | `CompanyPaymentMethodController.php:40-42` | vat_enabled, vat_rate, payment_required, annual_only: no reader [H] (F-P05). 4th VAT source (F-P01). |
| ai (driver, timeout), ai.routing (3) | Opérations › IA `ai/_AiSettingsTab.vue:76,86`, `_AiRoutingTab.vue:133` | `.ai` | `manage_ai`, RP:503,508 | env `AI_DRIVER` (`config/ai.php:15`) | driver: `AiGatewayManager.php:25` | timeout displayed only; routing ignored by `AiGatewayManager::adapterForCapability` (:77-95) [H dead] (F-P05). |
| email SMTP (5) + IMAP (6) + identity (3) | Messagerie › Paramètres `email/_EmailSettingsTab.vue:311-473, 575-590` | `.email` (passwords encrypted, `PlatformSetting.php:93-108`) | `manage_email`, RP:916, 923 | `config('mail.*')`, IMAP 993/ssl | `EmailService.php:149-197`, `ImapFetcher.php:24-75` | **Credentials as settings** (technical, acceptable for an operator with 2FA). Identity save writes a column that `PlatformUser` does not fill (`PlatformUser.php:23`, `EmailSettingsController.php:173`) → silently dropped [H] (F-P07). |
| dsn (5 Net-Entreprises credentials) | no UI, no route | `.dsn` (encrypted) | out of band [H] | null | `DsnCredentialService.php:35` | Infrastructure credential; DSN out of first scope (DP-7). |

### 1.2 Other Platform settings

| Setting family | Where | Stored | Who | Default · smart? | Consumers | Notes |
|---|---|---|---|---|---|---|
| Billing policy (36 keys: numbering, tax mode and default rate, timing, trial, notices, SEPA, wallet, approval, dunning, deferred payment) | Facturation › « Paramètres » button (`billing/[tab].vue:54,134`) → `settings/_SettingsBilling.vue:291-868` | `platform_billing_policies` (`2026_02_27_100001` + 13 add-ons) | `manage_billing`, PUT /billing/billing-policy RP:429 | migration defaults (INV/1/30, tax `none`/0, dunning 3/3/suspend/[1,3,7]) | `TaxResolver.php:44,61`, dunning and invoicing engines | Legal invoice numbering `invoice_next_number` freely editable (F-P02); deferred-payment keys API only; 2 keys sent without input. |
| Payment modules (install, activate, credentials) and payment method rules (8 incl. market) | embedded in `_SettingsBilling.vue:897,901` | `platform_payment_modules`, `platform_payment_method_rules` | `manage_billing`, RP:463-473 | – | gateway manager | Provider keys exposed (technical). |
| AI providers (install, activate, credentials, order) | Opérations › IA `ai/_AiProvidersTab.vue:269` | `platform_ai_modules` | `manage_ai`, RP:504-507 | seeded from env | `AiGatewayManager.php:33,80` | Technical. |
| Feature flags (key, description, enabled_globally, company_overrides) | Paramètres › Fonctions expérimentales `_SettingsFeatureFlags.vue:125,178-197` | `feature_flags` (`2026_04_29_015636`) | **`manage_theme_settings`** (`settings/[tab].vue:44`, RP:312) | off | **none at runtime**: `FeatureFlagService` is used only by the two flag controllers; `useFeatureFlag.js` is imported by no page [F] | Useless today and wrongly gated (F-P03). |
| Notification topics (label, icon, severity, default_channels, order, active) | Paramètres › Sujets de notification `_SettingsNotifications.vue:221-285` | `notification_topics` | `manage_notifications`, RP:708-709 | code registry (`NotificationTopicRegistry.php:147-153`) | `NotificationDispatcher.php:51,95` | Live. |
| E-mail orchestration rules (8) and templates | Messagerie › Orchestration / Modèles `_EmailOrchestrationTab.vue:324-410` | `email_orchestration_rules`, `email_templates` | `manage_email`, RP:926-936 | – | **none**: `EmailOrchestrator::shouldSend/rulesForEvent` never called [H] | Same question « what is sent » as topics, and dead (F-P08). |
| Scheduled task on/off | Opérations › Automatisations, RP:881 | `scheduled_task_states.is_enabled` | `manage_automations` | true | `RunScheduledTaskJob.php:44` | Technical. |
| Realtime kill switch | Opérations › Temps réel, RP:652 | cache only, 1 day | `realtime.governance` | – | realtime | Technical. |
| Languages (5) / Translations | Paramètres › Langues `_TabLanguages.vue:121-265` / Traductions `_TabTranslations.vue:167-238` | `languages`, `translation_bundles`, `translation_overrides` | `manage_markets` (languages, no own right) / `manage_translations` | – | i18n | Languages also edited per market (F-P09). |
| FX rates | Paramètres › Taux de change `_TabFxRates.vue:61` (refresh only) | `fx_rates` | `manage_markets` | job `FxRateFetchJob.php:44` | **none outside the tab** [H] | Not a setting; possibly unused data (F-P05). |
| Live Cockpit display profiles (11 groups) | Live Cockpit › Profils | `platform_cockpit_profiles` | `manage_devices`, RP:688-692 | `CockpitDisplaySettings.php:99-113` | display shell | Presentation. |
| Plans (11) | Catalogue › Plans › `plans/[key].vue` | `plans` | `manage_plans`, RP:195-196 | – | billing, entitlements | Commercial (see `03` CM-09). |
| Module commercial config (≈ 15: listed, sellable, pricing, min plan, `compatible_jobdomains_override`…) | Catalogue › Modules › `modules/[key]` | `platform_modules` | `manage_modules`, RP:251 | registry | `EntitlementResolver`, catalogue | `compatible_jobdomains_override` also written by JobDomain composition (F-J02). Malformed pricing: `03` CM-05. |
| Environment-only | `config/governance.php:6` (`four_eyes`), `config/regulatory.php:6` (`auto_apply`), `config/jobdomains.php:14,16` | env | ops | four_eyes on; auto_apply on outside production | rule workflows | Not UI settings; listed because they change regulatory behaviour. |

---

## 2. Market level (`platform/markets/[key].vue`, page right: any of manage_markets / view_markets / publish_market_rules, l.15)

| Setting | Where | Stored | Who | Default | Consumers | Governance |
|---|---|---|---|---|---|---|
| Identity (9: name, currency, locale, timezone, dial_code, order, active, flag code/SVG) | Général `[key].vue:334-484` | `markets` | `manage_markets`, RP:548 | `MarketRegistry.php:30-70` | `WorldSettingsPayload.php:40`, `InvoiceIssuer.php:399-401` | Free edit. |
| `recovery_window_days` | `[key].vue:400` | `markets.recovery_window_days` | `manage_markets` | null → 30 | `ContractClosureService.php:28` | Retention duration, free 1-365 (F-M05). |
| `is_default` | list `_TabMarkets.vue:164` | `markets.is_default` | `manage_markets`, RP:550 | registry | platform locale/currency | Replaces the dead `world` settings. |
| `language_keys` | Langues tab `[key].vue:187-207` | `market_language` | `manage_markets` | – | – | Also global Langues (F-P09). |
| **`vat_rate_bps`, `is_eu`** | **not editable** | `markets` | code only | FR 2000 (`MarketRegistry.php:37,62`) | `TaxResolver.php:39-40`, `PricingEngine.php:418` | Code. |
| Geography: admitted timezones, subdivisions | Règles › Géographie `_MarketGeography.vue:26-187` | `markets.admitted_timezones`, `market_subdivisions` | `manage_markets`, RP:562-565 | – | `Market.php:43`, `WRR::subdivisionFor` :354 | In-use subdivision protected. |
| **Legal statuses (7 incl. `vat_rate`)** | Statuts juridiques `[key].vue:686-738` | `legal_statuses` | `manage_markets`, RP:568-571 | UI 20 % | `InvoiceIssuer.php:375,404-405` | **Free edit of a VAT %, second VAT source** (F-P01). |
| **Dated rules (30 keys: legal weekly hours, daily/weekly maxima, rest minima, `min_wage_hourly_cents`, `annual_leave_days`, overtime scales, night/Sunday/holiday premiums, absence floors, discipline delays and sanctions, `time.*`)** | Règles `_MarketRules.vue:601-648` | `market_rule_proposals` → `market_rule_sets` | propose `manage_markets` (RP:559); approve `publish_market_rules` (RP:538-539, author excluded when four-eyes, `MarketRulesController.php:176-179`); legal review `review_market_rules_legal` (RP:525; reviewer ≠ author/importer, `RuleLegalReviewService.php:133-136`) | from law import / social model / proposals; value typed as **raw JSON** | `MarketRuleSet::applicable` used by `WRR.php:472`, `TimeCountingEngine.php:161`, `PopulationInference.php:142` | Good workflow, **with three bypasses** (F-M01, F-M02, F-M03). |
| **Public holidays** | **no UI, no route** | `market_public_holidays` | seeder only (`MarketPublicHolidaySeeder.php:9-13`) | FR L3133-1 | `PublicHolidays.php:22`, leave deduction, planning compliance | Regulatory value with no governed update path (F-M04). |
| Translation overrides per market | Paramètres › Traductions `_TabTranslations.vue:238` | `translation_overrides` | `manage_translations`, RP:607 | – | i18n | – |
| Convention categories; convention rule legal review | `jobdomains/_ConventionLegal.vue:92,116` | `convention_collective_rules.review_status/reviewed_value` | `manage_markets|publish_market_rules`; review `review_market_rules_legal` (RP:526) | to_review | convention layers of WRR | Values come from sync; review only. |

---

## 3. JobDomain level (`platform/jobdomains/[id]/[tab].vue`, 5 spaces l.59-65; writes `manage_jobdomains`, RP:718-831)

| Setting | Where | Stored | Default · smart? | Consumers | Notes |
|---|---|---|---|---|---|
| Identity: label, description, sector, terminology (employee, position, team, site) | Modules › Général `[tab].vue:723-761` | `jobdomains` | registry | UI vocabulary | – |
| `convention_refs` (market → convention) | `[tab].vue:972` | `jobdomains.convention_refs` | null | convention proposal at signup | checked against the market. |
| `experience` (group_order, entry_points) | `[tab].vue:795-814` | `jobdomains.experience` | null | [H] home/nav | Candidate input for the setup assistant (§6). |
| `is_active`, `signup_available` | `[tab].vue:895-913` | `jobdomains` | signup only `logistique` (`JobdomainRegistry.php:429`) | `Jobdomain.php:15` | ADR-818 / DP-8. |
| `allow_custom_fields` | API only | `jobdomains` | false | `jobdomain.store.js:41` | – |
| Composition: compatible, start (`default_modules`), recommended | Modules `[tab].vue:285` | `jobdomains.*_modules` + `platform_modules.compatible_jobdomains_override` (`JobdomainComposition.php:97-103`) | registry | `JobdomainGate.php:57` | Written from two places (F-J02). |
| `default_fields/roles/documents`, `workforce_presets` | read-only (422 unless `jobdomains.legacy_editing`, `JobdomainController.php:135-146`) | `jobdomains` | registry | `JobdomainGate.php:75,93` | Legacy, replaced by versioned presets. |
| Company creation fields (visible, required, markets, default value) | Dossier `_JobdomainCompanyFields.vue:94,111` | `jobdomain_company_fields` | inherit | `CompanyCreationFields.php:31,73,198` | Feeds signup. |
| Functions and departments (key, title, level, activities, category, coefficient, sub-sector, staff group, `access_role`, requirements) | Fonctions métier `_JobdomainFunctions.vue:61,74` | `JobdomainFunctions.php` | – | presets; `access_role` copied, never read (`05` D5) | Draft → publish. |
| Contract templates per function | Contrats `_JobdomainContractDialog.vue:42-88` | contract templates `metadata.legal_status` | `example_unvalidated` | `ContractTemplateService.php:357-358` (publish needs `validated`) | Legal workflow; body edit resets status. Good. |
| Activity codes per market, convention associations, preset links (convention, subdivision, categories, dates) | Règles `_JobdomainConventions.vue:69-94`, `_JobdomainActivities.vue:43,55` | `jobdomains.activity_codes`, `jobdomain_convention_associations`, `jobdomain_preset_links` | – | convention discovery, preset applier | Justification required. |
| Presets (catalog, rbac, requirements, planning, organisation) | `_JobdomainPresetTab.vue:37,51`; Catalogue › Presets; `organization-presets/[id]` | presets tables (`2026_11_23_000001`) | – | `VersionedCompanyInitializer.php:155-195` | Versioned; three entry points (`06` N-19). |
| Market overlays (8: override/remove × modules, fields, documents, roles) | **no page** (store only `jobdomains.store.js:58,65`) | `jobdomain_market_overlays` | null | `JobdomainPresetResolver.php:37,51` | API-only (F-J03). |

Not settable from Platform at all (`04` §4): `population_capability`, `archetypes`, `landing_route`, `nav_profile` (code
only, `JobdomainRegistry::capability()` l.374-377); `CORE_BILLING_FIELDS` merged only for code-defined JobDomains
(`04` U-29).

---

## 4. Company level, module level and user preferences

### 4.1 Company profile, legal identity, billing identity

| Setting | Where | Stored | Who | Default · smart? | Consumers | Notes |
|---|---|---|---|---|---|---|
| Nom de l'entreprise | Réglages › Profil `_CompanyProfileOverview.vue:213` | `companies.name` | `settings.manage`, PUT /company RC:228 | signup | everywhere | – |
| Téléphone, adresse (5), adresse de facturation (5) + e-mail de facturation, « identique » (not stored, :120,137) | :228-420 | field engine `field_values` (company_*, billing_*) | `settings.manage` | **SIRET lookup at signup** fills legal name, address, NAF (`register/index.vue:449-456`); billing e-mail = account e-mail (`RegisterCompanyUseCase.php:35-38`) | `InvoiceIssuer.php:381-409`, `BillingIdentity.php:15`, `CompanyLegalIdentity.php` | Billing identity lives only here (good: one place). |
| Infos administratives: siret, naf_code, vat_number, legal_name, legal_form (+ any company field) | DynamicFormRenderer ≈ :430 | field engine | `settings.manage` | CORE_BILLING_FIELDS for code-defined JobDomains only (`04` U-29) | contracts, DSN, invoices | **legal_form duplicated** with `companies.legal_status_key` (signup only; `PUT /company/legal-structure` RC:233 has no UI caller, `settings.store.js:177`) (F-C10). Legacy `companies.siret/naf_code/address_*` still read by `EstablishmentService.php:65-67`. |
| Logo | **none** | – | – | – | – | No company logo setting anywhere (F-C21b). |
| JobDomain | `PUT /company/jobdomain` exists, no UI caller (`jobdomain.store.js:63`) | `companies.jobdomain_key` | – | signup | gates | One JobDomain per company (directive); the orphan endpoint should go (F-C11). |

### 4.2 HR settings centre (`company/workforce/settings/[tab].vue`, page `workforce.view`, edit `workforce.manage` :30; tabs from `WorkforceSettingsController.php:37-48`)

| Tab | Settings (count) | Stored | Write API (permission) | Default · smart? | Consumers | Notes |
|---|---|---|---|---|---|---|
| Général | Premier jour de la semaine: Auto / Lundi / Dimanche (1) `[tab].vue:250-266` | `companies.week_start_day` (`2026_10_29_140000`) | PUT config/week-start RC:972 (`workforce.manage`), `WorkforceConfigController.php:36-46` (0-6) | null → `WeekStartResolver.php:20-41` (Market list US/CA = Sunday, else Monday) **smart** | `ShiftQueryController.php:53`, planning `index.vue:151-158`, leave calendar `leave/[[tab]].vue:686`, `ApplyWeekTemplateUseCase` | **Second editor** of the same column in Temps de travail (F-C01). Also a synthesis of cards and the « Assistant » button (:273). |
| Temps de travail (rhythm, rest, hours, behaviour) | 16 in WTS: jours travaillés/semaine, jours fixes, durée hebdo de référence, **premier jour (0-6)**, repos quotidien/hebdo min, jours consécutifs max, jours de repos/semaine, repos consécutifs, durée cible d'un poste, durée cible de pause, début/fin nuit, comportement jours consécutifs; + 2 break keys in the service map without UI (`WorkingTimeSetupService.php:25-42`) | CP keys (source `admin_manual`, `WRR.php:618-619`) | PUT working-time-setup RC:959 (`workforce.manage`) | **Market and convention values shown as placeholders/defaults** (`WRR.php:432-435`); legal min/max **clamped only when the Market value carries a reference** (`WRR.php:595-602`); `PUBLIC_ORDER` blocks writes (:583-588) | `GenerateTimesheetUseCase.php:117`, `ComputePayrollUseCase.php:109`, `PlanningComplianceEngine.php:181,414,422,514,524,593`, `ShiftRuleValidator.php:170,190,226`, `PaidLeaveRules.php:85-94` | `weekly_hours_reference` is nature `config`: **no legal bound** (`WRR.php:69`) (F-C03). `shift_target_hours`: no consumer (F-C08). |
| Temps de travail › Réglages détaillés | 10: durée quotidienne max, hebdo max, seuil HS quotidien, pause max, nb max de pauses, pause au plus tôt/tard, pause incluse, pause payée, fractionnable (`_WorkforceRulesSection.vue:38,103-110`, free numeric text) | CP | PUT config/work-time/{rule} RC:889, config/breaks/{rule} RC:887 | Market | `RegulatoryContext.php:120`, `ShiftRuleValidator.php:140` (weekly max uses **ISO Monday**, :137-141), `GenerateTimesheetUseCase.php:120-148` | Overtime daily threshold: no bound, two CP keys (`overtime_daily_threshold_hours` + legacy `overtime_daily_threshold`) (F-C05). 6 break keys with no consumer (F-C08). `break_included_in_worktime` and `break_paid` map to the same convention key (`WRR.php:58-59`). |
| Convention | Convention collective (+ « aucune », « autre » with justification) WTS:174-259; sous-secteur `_ConventionChangesSection.vue:131-136`; decisions on convention changes, align, revert | `companies.default_convention_collective_id`, `convention_confirmed_at/by`, `convention_justification`, `convention_basis`, `convention_scope`; `convention_change_impacts` | POST working-time-setup/convention RC:960; PUT convention-setup RC:966; RC:967-971 (`workforce.manage`) | **smart**: single match from the activity code preselected, still to confirm (WTS:37); set at signup by `CompanyConventionSetup::atCreation` | every convention layer of WRR, `PaidLeaveRules`, `CountingRules` | Also set in onboarding (WTS all sections) and **per establishment** (convention + sub-sector) (F-C02). Three levels deep in navigation (`06` N-08). |
| Suivi du temps › politiques | 21 per policy: nom, mode A/B/C/D, substitution, demi-journée, actes, canaux, géolocalisation + justification, validation, délai de correction, 6 tolérances/rappels (min), rappel activé, par défaut, affectation poste/régime/collaborateur; + `flag_unplanned_work`, `geo_radius_m` API only | `workforce_time_policies` (`2026_12_24_000001` + add-ons) | RC:904-907 (`workforce.manage`), validation `TimePolicyController.php:178-192` | mode A, web+mobile, geo off, validation manager, 7 days (UI and `DayDeclarationService.php:42`; migration null), presence product defaults (`PresenceRules.php:27-36`) | `TimeClockGate.php:67,95`, `DayDeclarationService.php:37` | Mode C requires a Market substitute (good). Presence tolerances also fall back to a CP layer with no UI (`PresenceRules.php:63-75`). |
| Suivi du temps › actes | types (nom, unité, actif), tarifs (portée, montant, date, motif) | `workforce_act_types`, `workforce_act_rates` | RC:918-920 (`manage`; rates also `compensation_manage`) | JobDomain presets (`source=jobdomain_preset`) | acts payroll | Rate not checked against the minimum wage [H]. |
| Suivi du temps › méthode de décompte | « c4 / legacy » + date + motif `_CountingMethodSection.vue:101-115` | CP `counting_engine` (`CountingSwitch.php:18,80`) | POST counting/switch RC:953 | `legacy` | `ComputePayrollUseCase.php:115,230` | **An engine migration switch exposed to the company** (F-C09). |
| Contrats | no own setting: employer identity read from the profile (`WorkforceSettingsController.php:63-77`), templates listed with a link (`_ContractSettingsSection.vue:30-36,198-207`); exit-documents family `DocumentTemplateFamilyCard` (`[tab].vue:345-349`) | template families | RC:788-792 | reference template « to review » | documents | Mostly a relay page (F-C12). |
| Signature | mode, niveau, ordre, validité (1-365), relance (jours), notifications, copie au salarié; `provider` API only | `workforce_signature_settings` (`2026_10_30_100005`, `_140000`) | PUT workforce/signature/settings RC:1402 (`workforce_signature.admin`) | **smart** mode (`SignatureFormatCatalog::defaultMode`), simple, sequential, 30 | `CreateSignatureRequestUseCase.php:95,107`, `SendSignatureRequestUseCase.php:82` | `reminder_days`: no consumer (F-C08). Tab shown only from Réglages (`[tab].vue:121`). |

### 4.3 Other Company HR settings (outside the centre)

| Setting family | Where | Stored | Who | Default · smart? | Consumers | Notes |
|---|---|---|---|---|---|---|
| Absence types (27: code, nom, description, mode d'acquisition, droit annuel, validation, payé, 10 policy fields, acquisition à partir de, report/limite, solde max, report max, ordre, base CP ouvrables/ouvrés + droit hérité/propre, revue du catalogue Market, activer/archiver) | Absences › tab `config` (only while active, `leave/[[tab]].vue:702`; form :1769-1936; `_AbsencePolicyFields.vue:27-125`; `_PaidLeaveBasis.vue`) | `workforce_leave_types` (+ `2026_12_31_000012`, `_000070`) | `workforce.leave_manage`, RC:1133-1146 | Market statutory types (identity, accrual, max/carry locked, `LeaveTypeController.php:91-98`); policy **proposals** (:521-526); justification clamped to Market floor (:199-211); paid-leave basis adoption refuses less favourable values (`PaidLeaveSetupService.php:59-68`) | `AbsenceFileService.php:83-94,201`, `LeaveNotice.php:48`, `LeavePeriodClosingService.php:59-65` | **A company-created type has no legal floor** (`LeaveTypeController.php:20`: `min:0`) (F-C04). `max_balance`: no consumer, and edits on system types return 422 (F-C08). |
| Discipline scale (enable per code, label, four-eyes), automation (enabled, draft warning, rules: natures, threshold, window, date), letters | Discipline › settings tab `discipline/[[tab]].vue:265-292`, `DisciplineAutomationCard.vue:92-230` | `workforce_discipline_settings`, `workforce_discipline_rules` | `workforce_discipline.settings`, RC:830-835 | **smart**: codes only from the validated Market catalogue, all disabled until confirmed (`DisciplineCaseController.php:139-145`) | `DisciplineDecisionService.php:54,313`, `DisciplineAutomation.php:52,118` | Good regulatory governance. |
| Referral programme (mode, postes ouverts, notifier, récompense, validité lien, conservation) | Parrainages › settings tab `referrals/[[tab]].vue:234-279` | `workforce_referral_settings` | `workforce_referral.manage`, RC:686 | both / – / on / – / 30 / 180 | `ReferralService.php:70,113,214,291,385` | Retention days = a GDPR duration [H]. |
| Organisation: profil + preset; services; postes (intitulé, service, niveau, description, **taux horaire par défaut**, activités, exigences); établissements (nom, SIRET, subdivision, fuseau, adresse, principal, **convention + activité + justification**, sous-secteur); lieux (nom, type, client, adresse, établissement, fuseau, actif; lat/lng/rayon; QR) | `organization/[tab].vue:866-974`, `positions/[id]`, `_OrganizationEstablishments.vue:212-284`, `_OrganizationLocations.vue:168-178`, `planning/_LocationDrawer.vue:83-132` | `companies.org_profile_key`, `workforce_departments`, `workforce_job_roles`, `establishments`, `workforce_work_locations` | `workforce.manage` (locations `planning_manage`), RC:854-985, 1171-1172 | JobDomain presets (org profile); establishment timezone = Market timezone (`EstablishmentService.php:68`) | `Employee.php:241-257` (pay fallback), `RegulatoryContext.php:89`, `WRR::subdivisionFor` | **Position hourly rate not clamped to `min_wage_hourly_cents`** (`RuleDefinitionRegistry.php:28` exists) (F-C06). Location geo fields: drawer never opened (`planning/index.vue:2852,2857` uncalled) [H] → site geolocation not configurable (F-C13). Three timezone levels (Market, establishment, location). |
| Planning library (schedule templates incl. **pause 0-480**, week templates, task types, JobDomain preset import, coverage categories and needs) | `planning/library.vue` → `index.vue` library mode; `_TemplateLibrary.vue:40-903`; `_CoverageDrawer.vue:72-240` | planning tables | `planning_manage` / `coverage_manage`, RC:1177-1218 | JobDomain presets via import (smart); **template pause default 0** (`index.vue:2376,2693`) | planning | Break default ignores the resolved break rule (`WRR::breakTargetMinutes` :208) (F-C14). |
| Payroll | **no settings page**; DSN « réponses de l'organisme » are authority answers, not settings (`dsn/[id].vue:23,471`) | – | – | – | – | `payroll/_CountingPanel.vue:77` links to Suivi du temps (counting method). |

### 4.4 Company documents, requirements, catalogues, roles

| Setting | Where | Stored | Who | Default · smart? | Consumers | Notes |
|---|---|---|---|---|---|---|
| Fields: activer, « obligatoire pour tout le monde », créer/modifier un champ | Catalogues › Champs `catalogs/[tab].vue:88,160-222` | `field_activations.enabled/required_override`, `field_definitions` | `settings.manage`, RC:238-251 | JobDomain/preset activations; required_override false | `FieldValidationService.php:85`, `FieldResolverService.php:137`, `CompanyRequirementResolver.php:46` | Field `code` auto-generated, hidden (good). Delete API with no UI. |
| Documents: activer, « requis pour tous », ordre, créer/modifier/archiver un type | Catalogues › Documents :90-519 | `document_type_activations.*`, custom types | `documents.configure`, RC:388-408 | presets; never required at creation (ADR-820) | requirement resolvers | – |
| « Mode de calcul des exigences » (rôle / poste) | Informations & documents demandés `_RequirementAuthority.vue:20` | `company_document_settings.requirements_authority` | `settings.manage`, RC:698 | `role` (`2026_12_08_000002`); **`position` for versioned creations** (`VersionedCompanyInitializer.php:190-192`) | `RequirementAuthority.php:26`, `CompanyCatalogReadModel.php:190` | **An internal engine switch shown to the owner** (F-C07, with `05` D3). |
| Requirements per position / everyone (required, optional, waived, stage); recommended (adopt); module proposals; position `reprise` | `_RequirementsEditor.vue:143`, `_RecommendedRequirements.vue`, `_ModuleProposals.vue`, `positions/[id]/[[tab]].vue:127-144` | `requirements` (`2026_11_22_000001`) | `settings.manage`/`documents.configure`, RC:689-709, 878 | JobDomain recommended requirements | resolvers (under position authority) | Code admits « two "everyone" settings exist » (`_RequirementsEditor.vue:209-224`). |
| Role: nom, gestion/opérationnel, permissions, **champs par rôle** (visible, requis, ordre, groupe); `doc_config` API only; capabilities per module; pending access | Rôles & autorisations `_RolesManager.vue:406-585`, `_RoleCapabilities.vue` | `company_roles` (+ `field_config`, `doc_config`) | `roles.manage`, RC:262-281 | JobDomain roles on the historical path (`JobdomainGate.php:257-311`) | authorisation; field/doc overlays (legacy) | See `05` D2/D3/D7. |
| Documents › Relances & renouvellements: renouvellement auto + jours avant, relance auto + **jours après la demande**, 7 IA/OCR options | `_DocumentsSettings.vue:244-453` | `company_document_settings` (`2026_03_25_041840`, `_151628`), `ai_features` | `documents.configure`, RC:394 | true/30/true/7; `ai_features` null → platform defaults (`DocumentAiModule.php:27-48`) | `DocumentLifecycleOrchestrator.php:98-120` | **`remind_after_days` has no reader** (only extract `DocumentDetailsExtract.php:41`) — reminders follow `reminderPolicy()` (`CompanyDocumentSetting.php:44-54`) (F-C08). **UI shows `auto_reject_type_mismatch=false` while the backend default is true** (`_DocumentsSettings.vue:120` vs `DocumentAiModule.php:29,45`) (F-C15). `reminder_policy` and `module_obligation_scope` have no UI (console only, `FieldRulesAuditCommand.php:46`). |
| Document and contract templates (edit, publish, archive, version, default) | Documents › templates `_ContractTemplatesView.vue` | contract templates | `workforce_contract.manage_templates`, RC≈1370-1377 | reference templates « to review » | generation | Legal status inherited from Platform workflow. |

### 4.5 Modules, billing, hidden integrations

| Setting | Where | Stored | Who | Default | Consumers | Notes |
|---|---|---|---|---|---|---|
| Activate / deactivate / schedule a module | Fonctionnalités `modules/index.vue` | `company_modules` | `modules.manage`, RC:554-566 (+ `billing.manage` for settlement) | JobDomain defaults | entitlements | `03` CM-*. |
| **Module setup contracts** (ADR-803): workforce (access, working_time), leave (access, leave_types read-only), planning (access), contract (access, templates), signature (access, settings read-only), documents (access), shipments (access, data need `driver_identifier`) | `company/modules/[key].vue:170` (ModuleSetupWizard), steps `core/registries/moduleSetupSteps.js:6-12` | `company_module_setups` (status, completed_steps, revision, settings fingerprint `2026_12_05_000001`), `CompanyModuleFieldMapping` | `modules.manage` (+ `roles.manage`), RC:577-587 | `to_configure` | `WorkforceSetupReadiness.php:18-25` (access decided, convention confirmed, weekly reference resolved) | Good mechanism; reused in §6. |
| Settings panels | `settingsPanelRegistry.js:10-12`: **one** panel, ThemeRoleVisibility (`core.theme`) | – | `roles.manage` | – | – | Core modules are hidden from the catalogue (`modules/index.vue:40`) → panel unreachable [H] (F-C16). |
| « Configurer » with nothing to configure | `modules/index.vue:961-968` → `[key].vue:237-247` | – | – | – | – | 7 active add-ons (payroll, incidents, discipline, referral, 3 logistics) (F-C17; `08c` J-15). |
| `company_modules.config_json` | no editor (`[key].vue:252` comment) | – | – | – | – | Dead column (F-C08). |
| Plan change, interval, payment methods, default card, preferred debit day, closure, export | Abonnement `billing/[tab].vue`, `_BillingPlan.vue:273,881`, `_BillingPaymentMethods.vue:723,953` | subscriptions, `company_payment_profiles.preferred_debit_day` | `billing.manage` / `manage-structure`, RC:122-201 | – | billing | `billing_anchor_day` API with no UI (RC:201). |
| Integrations (API clients + scopes, webhooks + events, connections, AI assistant cap, journal) and workflows (name, max executions/day, cooldown, enabled) | hidden pages (DP-16) | integrations / workflow tables | `integrations.manage`, `automations.manage`, RC:656-666, 1426-1456 | – | – | Purely technical (raw routes, request ids, secrets) (F-C18). |

### 4.6 User preferences

| Setting | Where | Stored | Who | Default | Consumers | Notes |
|---|---|---|---|---|---|---|
| Prénom, nom, e-mail (disabled in UI, accepted by API), avatar | Mon compte › Compte `AccountSettingsAccount.vue:130-287` | `users` | self, PUT /profile RC:345-349 | – | identity | Locked once a contract exists (`ContractualIdentityLock.php:32`); name duplicated with the HR record (`08c` J-08). |
| Person fields (28 `company_user` definitions) | :309 | field engine (CONTEXT_SELF) | self | – | HR | After a contract only phone, address, emergency contact stay editable (`ContractualIdentityLock.php:27-30`) — yet the form demands required HR fields (`08d` J-02). |
| Mot de passe, 2FA | Sécurité `AccountSettingsSecurity.vue:95-254` | `users` | self, RC:113-116, 348 | – | auth | No session/device management UI. |
| Notification preferences (7 categories × in-app/e-mail; security in-app locked) | Notifications `NotificationPreferences.vue:107,124` | `notification_preferences` (one row per topic) | self, RC:110; categories gated by permission (`NotificationTopicRegistry.php:23-59`) | topic `default_channels` (26 in-app+e-mail, 48 in-app) | `NotificationDispatcher` | – |
| Theme (light/dark/system) | header switcher (`theme.view`) | `users.theme_preference` (`2026_02_28_200001`) | **`theme.manage`** (RC:72) | system | front | A personal preference gated by company RBAC; `theme.view` without `theme.manage` sees a switcher that cannot save [H] (F-U02). |
| Language | browser cookie only (`@core/initCore.js:9-23`, `X-Locale`) | none | self | browser | UI; e-mails use the **market** locale (`User.php:181`) | UI and e-mail language can differ; no stored preference (F-U01). |
| Platform operator: account, security, notification channels per topic | `platform/account/[tab]` | `platform_users`, `platform_notification_preferences` | self (RP:100-101, no permission, exempt from 2FA) | topic default | dispatcher | – |

---

## 5. Can a company owner use the product without understanding Leezr's architecture?

**Answer: partially; not yet for setup.** Evidence:

| Owner meets… | Internal notion leaking | Evidence |
|---|---|---|
| « Mode de calcul des exigences : rôle / poste » | the two requirement engines | `_RequirementAuthority.vue:20`; `05` D3 |
| « Méthode de décompte : c4 / legacy » | an engine migration switch | `_CountingMethodSection.vue:101-115` |
| « Rôle dans Leezr » and « Postes » with the same names | RBAC vs JobRole | `05` D1; `08c` J-12 |
| « Configurer » → « Ce module n'a aucun paramètre configurable » | module = setting unit | `modules/[key].vue:237-247`; `08c` J-15 |
| Module groups « Workforce Leave », « Workforce Documents » in the role editor | module keys | `08c` J-13 |
| The convention under Réglages › Organisation & RH › Paramètres RH › Convention | module page structure | `settings/[tab].vue:320-334`; `06` N-08 |
| Absence types only visible from Réglages | operational page vs settings tab | `leave/[[tab]].vue:702` |
| Two week-start selectors with different choices | two components on one column | F-C01 |
| Catalogues vs Informations & documents demandés vs Champs par rôle | three obligation engines | §4.4; `_RequirementsEditor.vue:209-224` |

What already works for a non-expert [F]: SIRET lookup at signup; convention single-match proposal; Market and convention
values pre-filled with their legal reference; legal floors enforced for rest, maxima (when referenced), justification
policy, discipline scale, paid-leave basis; hub search and « à compléter » status probes
(`company/settings/index.vue:63-86`); module readiness checks.

---

## 6. Findings

Codes: F-P* Platform, F-M* Market, F-J* JobDomain, F-C* Company, F-U* user. Types: USELESS, DUP (redundant), CONTRA
(contradictory), MISPLACED, TECH (technical exposed), DEFAULT (needs a smart default), AUTO (automatable), REG
(regulatory value that must not be free).

### P0

| Id | Type | Finding | Evidence | Proposal |
|---|---|---|---|---|
| F-C03b (**P0 candidate**, [H]) | REG/CONTRA (money) | The weekly overtime threshold of a timesheet takes the contract hours, then **overrides them** with the resolved `weekly_hours_reference` (company → convention → Market 35 h), which is never null in FR. A part-time contract (e.g. 24 h) would get a 35 h weekly threshold, so complementary hours (24-35 h) would not be flagged. This contradicts « the contract prevails » (`WorkingTimeSetupService.php:238`). | `GenerateTimesheetUseCase.php:104-117` (read by hand); contract is not a resolver layer (`WRR.php:280-283`) | Isolated characterisation test (part-time contract, 30 h week) before any classification; if confirmed: P0 with a one-line fix (contract hours first for part-time; reference only as fallback). |

### P1

| Id | Type | Finding | Evidence | Proposal |
|---|---|---|---|---|
| F-M01 | REG | `MarketRuleSet::applicable()` returns the version in force **without filtering on review status**; a `to_review` version applies at its date; consumers only receive the status. | `MarketRuleSet.php:43-54` (read by hand); `WRR.php:483` | Owner/legal decision: apply only validated versions (or explicit « non validé » display on every consumer screen). Overlaps ADR-914 « 0 of 37 French rules legally reviewed ». |
| F-M02 | REG | **Law import creates live rule versions with `manage_markets` only**, bypassing proposal and four-eyes. | `MarketLawSync.php:120-121`, RP:558 | Route the import through proposals (or require `publish_market_rules` + second operator). |
| F-M03 | REG | Daily social-model sync **rewrites an existing version's value in place** (resets to to_review) when `auto_apply` is on (default outside production). | `SocialModelSync.php:120`; `config/regulatory.php:6`; `routes/console.php:22` | New dated version instead of in-place edit (versions are « never edited in place », controller docblock l.15). |
| F-P01 | REG/CONTRA | **VAT has four sources**: `markets.vat_rate_bps` (code only, used by the tax calculation), `legal_statuses.vat_rate` (**free edit**, invoice snapshot), `platform_billing_policies.default_tax_rate_bps` (fallback, free), `platform_settings.billing.policies.vat_rate` (dead). Invoice snapshot and computed tax can disagree [H]. | `TaxResolver.php:39-44,61`; `InvoiceIssuer.php:375,404-405`; `[key].vue:686-738` | One VAT source per Market (dated rule), legal status keeps only « VAT applicable yes/no »; remove the dead key. |
| F-P02 | REG | Legal invoice numbering (`invoice_next_number`, `credit_note_next_number`, prefixes) freely editable; a decrease would break the legal continuity of numbering. | `_SettingsBilling.vue:291-346`; `PlatformBillingPolicyController.php:48-105` | Allow only increase, with audit reason; or lock once an invoice exists. |
| F-C02 | DUP/MISPLACED | **Convention set in three places**: HR settings › Convention, onboarding (WTS all sections), establishment (convention + activity + justification; sub-sector duplicated with the company). Navigation: three levels deep. | WTS:174-259; `onboarding.vue` worktime step; `_OrganizationEstablishments.vue:251-277`; `06` N-08 | One « Cadre légal » entry in Réglages › Entreprise/Temps de travail: company convention with per-establishment exceptions shown in the same list; onboarding keeps reusing the same component (ADR-802). |
| F-C03 | REG | `weekly_hours_reference` is nature `config`: free, no legal bound; consumed by timesheets and payroll. | `WRR.php:69`; `GenerateTimesheetUseCase.php:117`; `ComputePayrollUseCase.php:109` | Read-only by default (convention/Market), company override only with justification and never below the legal value for full-time; see F-C03b. |
| F-C04 | REG | A **company-created absence type** with category paid leave has **no legal floor** (`annual_entitlement_hundredths` `min:0`); floors exist only on Market types and on the paid-leave adoption. Contradicts DP-3. | `LeaveTypeController.php:16-24` (read by hand), :87-98 | Category « congés payés » only via the Market/convention type; custom types limited to non-statutory categories. |
| F-C06 | REG | Position default hourly rate (pay fallback) accepts any value ≥ 0, though `min_wage_hourly_cents` is a Market rule. Same for act rates [H]. | `organization/[tab].vue:974`; `JobRoleController.php:37-42`; `RuleDefinitionRegistry.php:28`; `Employee.php:241-257` | Validate against the Market minimum at the effective date (warning or refusal, owner/legal choice). |
| F-C07 | TECH | « Mode de calcul des exigences (rôle / poste) » exposed to the owner. | `_RequirementAuthority.vue:20`; `05` D3, §6 | Hide after migration to position authority (`05` §6); never ask a company. |
| F-C10 | DUP | Required fields / documents set in 4 places (catalogue « pour tous », requirements « everyone », role `field_config`/`doc_config`, module/JobDomain obligations). | §4.4; `_RequirementsEditor.vue:209-224`; `05` D2/D3 | One « Informations & documents demandés » (`06` NAV-B, `05` §5). |
| F-C19 | MISPLACED | The setup assistant (`onboarding.vue`) is reachable only by search and two buttons; the hub does not guide a new company. | `06` N-24 | §7 assistant. |
| F-C20 | DEFAULT | Non-logistics JobDomains get no roles, fields, documents, presets (`04` §5) and no legal identity fields (`04` U-29): settings start empty where a Market default should exist. | `04` §5 | Legal base injected by Market/Core, not JobDomain (as `04` recommends); assistant asks what cannot be inferred. |
| F-U03 | CONTRA | Employee self-service form edits HR-owned fields then fails (requirement deadlock). | `08d` J-02; `ContractualIdentityLock.php:27-32` | « Mon dossier » read-only + correction request (`06` #50). |
| F-M04 | REG | Public holidays editable only by seeder (no governed update, no local regimes beyond the seed). | `MarketPublicHolidaySeeder.php:9-13`; no route | Dated Market data under the same proposal/review workflow as rules. |

### P2

| Id | Type | Finding | Evidence | Proposal |
|---|---|---|---|---|
| F-C01 | DUP/CONTRA | Week start edited in **two tabs of one page** (Général: auto/lundi/dimanche; Temps de travail: 0-6) and in onboarding; a value 2-6 saved in one has no option in the other. Weekly maximum uses a hard-coded ISO Monday week; the regulatory week is a Market rule (`weekly_reference_period`). Three week definitions. | `[tab].vue:250-266`; WTS:337-342; `ShiftRuleValidator.php:137-141`; `WorkTimeComplianceChecker.php:155-166` | Keep one selector (Durées & repos); hide it when the Market fixes the legal week; validator uses the resolved week. Move the US/CA list (`WeekStartResolver.php:17-18`) to a Market attribute. |
| F-C05 | DUP | Overtime daily threshold: two CP keys (`overtime_daily_threshold_hours`, legacy `overtime_daily_threshold`), no bound. | `GenerateTimesheetUseCase.php:120-124`; `WRR.php:75` | One key, migrated; bound by convention. |
| F-C08 | USELESS | Settings with no consumer: `shift_target_hours`, `break_max_minutes`, `break_max_count`, `break_earliest_after_minutes`, `break_latest_before_minutes`, `break_paid`, `break_splittable`, `break_enforcement` (no UI either), leave `max_balance`, signature `reminder_days`, documents `remind_after_days`, `company_modules.config_json`. | §4.2-4.5 (each line cites the store and the absence of reader) | Remove from UI or wire; never show an inert setting. |
| F-C09 | TECH | « c4 / legacy » counting engine switch in Suivi du temps. | `_CountingMethodSection.vue:101-115`; `CountingSwitch.php:25` | Platform-driven migration per company; company sees only the effective date. |
| F-C11 | USELESS | Orphan APIs: `PUT /company/legal-structure`, `PUT /company/jobdomain`, `PUT /billing/subscription/billing-day`, role `doc_config`, `/profile/disclosures`, `DELETE /company/field-definitions`. | RC:233, 201, 346-347, 251; `jobdomain.store.js:63` | Remove or give a UI (JobDomain change must stay impossible: one JobDomain per company). |
| F-C12 | USELESS | HR settings « Contrats » tab holds no own setting (relay to profile and templates). | `_ContractSettingsSection.vue:30-36,198-207` | Merge into « Modèles & contrats » (`06` #41). |
| F-C13 | DEFAULT/USELESS | Location latitude/longitude/radius drawer never opened → site-zone geolocation cannot be configured from the UI; `geo_radius_m` on the policy is API-only. | `planning/index.vue:2852,2857`; `TimePolicyController.php:181`; `TimeClockGate.php:95` | Geocode the address automatically (smart default) and expose only the radius. |
| F-C14 | DEFAULT | Planning template pause defaults to 0 instead of the resolved break rule. | `index.vue:2376,2693`; `WRR.php:208` | Pre-fill from `breakTargetMinutes`. |
| F-C15 | CONTRA | Documents AI « auto-reject on type mismatch »: UI default false, backend default true. | `_DocumentsSettings.vue:120`; `DocumentAiModule.php:29,45` | One default, served by the API. |
| F-C17 | USELESS | « Configurer » shown for 7 modules without settings. | `modules/index.vue:961-968`; `08c` J-15 | Show it only with a setup contract or panel; otherwise link to the module's hub entry (discipline, referral). |
| F-C18 | TECH | Hidden integrations/workflows pages expose raw routes, request ids, secrets, cooldowns. | `integrations/index.vue:289,447-454` | Keep hidden (DP-16); refuse at guard level too [owner]. |
| F-C21 | DEFAULT | Leave/time `correction_delay_days`: migration null, UI and code 7 (two places for one default). | `2026_12_24_000001`; `DayDeclarationService.php:42` | One server default. |
| F-C22 | DUP | Organisation profile/preset settable in Organisation and in onboarding (acceptable reuse) but presence tolerances also fall back to a CP layer with no UI. | `PresenceRules.php:63-75` | Remove the hidden layer or show it. |
| F-C23 | AUTO | `work_days_per_week` / `fixed_work_days` null by default, yet they drive the ouvrés/ouvrables conversion. | `PaidLeaveRules.php:82-94` | Infer from planning templates / contract schedule; ask once in the assistant. |
| F-C24 | AUTO | `max_consecutive_work_days` null while the legal planning limit is resolved. | `WRR.php:96,117` | Default to the legal limit; one key. |
| F-C25 | MISPLACED | Absence types, discipline scale, referral programme, document templates/settings are tabs offered only from Réglages. | `06` N-01 | « Paramètres » header buttons (`06` NAV-D). |
| F-P03 | USELESS/TECH | Feature flags have no runtime reader and are gated by `manage_theme_settings`. | `settings/[tab].vue:44`; RP:312; grep: only flag controllers use `FeatureFlagService` | Own permission, or remove the tab until a flag is consumed. |
| F-P04 | USELESS/DUP | `world` settings: write route, no UI, no reader; duplicate of default Market. | `WorldSettingsController.php:34`; `WorldSettingsPayload.php:38-48` | Remove. |
| F-P05 | USELESS | Dead platform knobs: `session.remember_me_*` [H], `billing.policies` vat/payment_required/annual_only, AI timeout and routing, FX rates [H]. | §1.1-1.2 | Remove or wire. |
| F-P06 | CONTRA (latent) | `/billing/config` write wipes `billing.policies`. | `BillingConfigCrudService.php:17-31` (read by hand) | Merge instead of replace; no UI caller today. |
| F-P07 | USELESS | Platform e-mail identity save silently dropped [H]. | `EmailSettingsController.php:173`; `PlatformUser.php:23` | Store on platform settings. |
| F-P08 | DUP/USELESS | Notification topics (live) vs e-mail orchestration rules (dead) vs templates (preview only) [H]. | `NotificationDispatcher.php:51,95`; `EmailOrchestrator` uncalled | One « what is sent » screen (`06` #4); retire or wire orchestration. |
| F-J02 | DUP | `compatible_jobdomains_override` written by module config and by JobDomain composition. | RP:251, 756; `JobdomainComposition.php:97-103` | One writer (JobDomain composition). |
| F-M05 | REG | `recovery_window_days` (contract-closure data window) freely editable 1-365 per Market. | `[key].vue:400`; `ContractClosureService.php:28` | Dated rule with legal reference. |
| F-U01 | CONTRA | No stored language: UI from a browser cookie, e-mails from the market locale. | `initCore.js:9-23`; `User.php:181` | Store the user's language; default from Market. |

### P3

| Id | Type | Finding | Evidence | Proposal |
|---|---|---|---|---|
| F-P09 | DUP | Languages edited globally and per market (same permission). | `_TabLanguages.vue`; `[key].vue:187-207` | Market page shows, global tab edits. |
| F-P10 | TECH | Session settings shared by Platform and Company users; maintenance switch without confirmation. | `SessionGovernance.php:44`; `_SettingsMaintenance.vue` | Confirmation dialog; separate scopes later. |
| F-P11 | TECH | SMTP/IMAP, AI and payment provider credentials as UI settings. | §1.1-1.2 | Acceptable for 2FA operators; prefer secrets store when available. |
| F-J03 | USELESS | Market overlays API-only. | `jobdomains.store.js:58,65` | UI or remove. |
| F-J04 | TECH | Market rule values typed as raw JSON. | `_MarketRules.vue`; i18n « Valeur (JSON, même structure) » | Typed form per rule definition (`RuleDefinitionRegistry`). |
| F-C16 | USELESS | ThemeRoleVisibility panel unreachable [H]. | `settingsPanelRegistry.js:10-12`; `modules/index.vue:40` | Move to Rôles & accès. |
| F-C21b | DEFAULT | No company logo setting (documents, invoices, e-mails use platform branding). | grep, §4.1 | Add to the profile (deferred step of the assistant). |
| F-C26 | DUP | Legal form in `legal_status_key` (signup) and field `legal_form`; legacy `companies.siret/naf/address_*` still read. | §4.1; `EstablishmentService.php:65-67` | One source (field engine). |
| F-C27 | TECH | Referral link validity and retention days. | `referrals/[[tab]].vue:267-279` | Defaults fine; retention could follow a GDPR rule. |
| F-C28 | DUP | Three timezone levels (Market, establishment, location). | §4.3 | Inherit by default, show only on exception. |
| F-C29 | USELESS | Leave `max_balance` editable on system types returns 422. | `LeaveTypeController.php:91-98` | Disable the field. |
| F-U02 | MISPLACED | Personal theme gated by company RBAC (`theme.view` / `theme.manage`). | `ThemeModule.php:24-44`; RC:72 | Personal preference for everyone. |
| F-U04 | DUP | Account name vs HR record name. | `08c` J-08 | HR record is the source once employed. |

**Counts:** P0 0 confirmed + 1 candidate (F-C03b); P1 15; P2 25; P3 13 → **54**.

---

## 7. Proposal: progressive Company setup assistant, adapted to the JobDomain (described, not implemented)

### 7.1 What exists and is reused

| Asset | Evidence | Role in the assistant |
|---|---|---|
| Signup wizard: JobDomain, market, SIRET lookup (legal name, address, NAF), legal status, convention + sub-scope, plan, add-ons | `register/index.vue:95,449-456,523-532`; `CompanyProvisioner.php:31-82` | Step 0, already done; never asked again. |
| Creation presets: versioned (modules, catalogue, RBAC, organisation, requirements authority = position) or historical | `VersionedCompanyInitializer.php:155-195`; `JobdomainGate.php:126-357`; `CompanyConventionSetup::atCreation` | Pre-fills steps 2-6. |
| HR assistant (steps company, organization, roles, leave, worktime, first_employee) | `onboarding.vue`; `WorkforceOnboardingService.php:25-38`; progress RC:863-866 | The shell (renamed « Mise en route »). |
| Module setup contracts + readiness + settings fingerprint | `ModuleManifest.php:54` (`$setup`); `moduleSetupSteps.js:6-12`; `WorkforceSetupReadiness.php:18-46`; `company_module_setups` | Each module contributes its steps and its « ready » checks — keeps configuration inside the module (ADR). |
| Shared components | `_WorkingTimeSetup.vue` (ADR-802 « one form »), `_OrganizationPresetCard.vue`, `_RecommendedRequirements.vue`, `_PaidLeaveBasis.vue`, `_LeaveReferenceReview.vue` | Steps reuse them, no second form. |
| Hub status probes and Home priorities | `company/settings/index.vue:63-86`; `priorityProviders` (`WorkforceModule.php`) | Progress card in Réglages and on Home. |
| JobDomain `experience` (group_order, entry_points) | `[tab].vue:795-814` | Order/emphasis of steps per trade (data, not code). |

### 7.2 Steps

Rule: **pre-fill everything that a Market, convention or JobDomain preset knows; ask only what only the company
knows; defer what is needed only when a feature is first used.** Each step = one module-contributed setup step
(ordering from JobDomain `experience`), its completion = the module's readiness check.

| # | Step (FR label) | Pre-filled from | Asked | Deferred | Module / readiness |
|---|---|---|---|---|---|
| 0 | Inscription (done) | SIRET registry, JobDomain, Market | – | – | signup |
| 1 | Votre entreprise | legal name, SIRET, NAF, address (registry); billing e-mail = account; country from Market | confirm; phone; logo optional | logo, billing address if different | core.settings; status `company_profile` |
| 2 | Cadre légal | convention single match (NAF / JobDomain `convention_refs`), sub-sector options, Market legal values | confirm convention or « aucune » (justified); establishments with a different convention (exception list) | convention change reviews (appear later in Réglages) | workforce; `framework_confirmed` |
| 3 | Organisation | org profile + preset from JobDomain; main establishment from SIRET; departments/positions from the preset | keep/remove proposed services and postes; add sites only if multi-site | locations geocoding, coverage needs | workforce; org preset applied |
| 4 | Rôles & accès | proposed access profile per position (target `05` §5; today `access_role` on JobDomain functions) | who besides the owner manages (invite 0-n); « owner only » is a valid answer | fine permissions, capability view | workforce access step (`access_decided`) |
| 5 | Temps de travail | weekly reference, rest, maxima, night window, week start (Market/convention, read-only when legal) | days worked per week (5 proposed), fixed days if any | detailed rules (« Réglages détaillés ») | workforce working_time; `weekly_reference` |
| 6 | Absences | statutory types and paid-leave basis from Market/convention; agreement types (RTT…) proposed by the convention | accept the proposed agreement types; nothing else | custom types, carry-over | workforce_leave leave_types (`_LeaveReferenceReview`) |
| 7 | Suivi du temps | policy mode from JobDomain (logistics: punch on mobile) , validation = manager, geolocation off | choose « pointage » vs « déclaration » if the JobDomain does not decide | geolocation, kiosks, acts rates | workforce time policies |
| 8 | Informations & documents demandés | recommended requirements per position (JobDomain preset), Market legal documents | adopt (one click) | custom fields/types, reminders | documents; requirements adopted |
| 9 | Premier collaborateur | – | add or import people | hiring wizard, contracts | workforce first_employee |
| later | Contextual, at first use | – | signature provider (first signature), templates (first document), discipline scale (first case), referral programme (on activation), planning library (first planning: import JobDomain presets), payment method (end of trial), notification preferences (personal) | – | each module's setup contract |

JobDomain adaptation:
- **Logistics** (only fully defined trade, `04` §4): steps 3, 7, 8 are mostly « confirm »; shipments step
  `driver_identifier` data need (`ShipmentsModule.php:72-75`) added after step 9.
- **Platform-created JobDomain with no presets** (e.g. `beta-services`, `04` §5): steps 3, 4, 8 switch to « create »
  mode (free entry, no proposal), the legal base comes from the Market (F-C20); the assistant states that the trade has
  no proposal yet instead of showing empty lists.
- No step names a module or an engine; labels are the questions above.

Placement: a card at the top of Réglages and a Home priority until every readiness check passes; then the assistant
disappears and each step stays reachable as its normal settings entry.

---

## 8. Ten most important recommendations

1. Characterise and, if confirmed, fix the weekly overtime threshold overriding part-time contract hours (F-C03b, P0 candidate).
2. Apply only legally validated Market rule versions, and route law import and social-model sync through dated proposals with four-eyes (F-M01-03, P1).
3. One VAT source per Market and lock invoice numbering against decreases (F-P01, F-P02, P1).
4. Close the regulatory gaps in Company settings: legal floor for paid-leave types, minimum-wage check on position/act rates, bounded weekly reference (F-C04, F-C06, F-C03, P1).
5. One « Cadre légal » place for the convention (company + establishment exceptions), surfaced at the top of Réglages (F-C02, `06` N-08, P1).
6. One « Informations & documents demandés » and hide the role/position authority switch (F-C10, F-C07, P1).
7. Progressive setup assistant built from module setup contracts and readiness checks, pre-filled from Market/convention/JobDomain (§7, F-C19, F-C20, P1).
8. Remove or wire the ≈ 20 inert settings and orphan APIs, and fix the UI/backend default mismatches (F-C08, F-C11, F-C15, F-P03-P08, P2).
9. One week-start selector aligned with the regulatory week and used by the planning validator (F-C01, P2).
10. Hide engine switches (c4/legacy counting) and « Configurer » without settings from companies (F-C09, F-C17, P2).

## Verification by CC1 (after the sweep)

### Candidate P0 « part-time overtime threshold »: not confirmed, reclassified P2

**Fact.** `GenerateTimesheetUseCase.php:104-117` uses the weekly reference (35 h in FR) as the weekly overtime
threshold of the timesheet.

**Fact.** In French law, hours a part-time employee works between the contract and the legal duration are
*heures complémentaires*. Overtime starts at the legal duration. A 35 h overtime threshold is therefore consistent.

**Fact.** Complementary hours are computed by `TimeCountingEngine.php:169-192`:
- they run from the contract to the legal threshold;
- hours beyond the threshold are overtime;
- validated rules only.

Payroll uses that engine (`ComputePayrollUseCase.php:225-235`) once the company is switched to `c4`. The switch
defaults to `legacy` (`CountingSwitch.php:25`) and depends on the validated overtime and complementary rules, which are
at 0/11. This is the known M-D limitation, status B « waiting » in `10-feature-maturity.md`.

**Remaining gap, P2.** The legacy timesheet does not flag complementary hours as a finding to qualify. To be covered
when the `c4` counting becomes the default.

### Hypothesis « a Market rule under review applies at its date »: mostly refuted, one P2 edge

**Fact.**
- `MarketRuleSet::applicable()` (`MarketRuleSet.php:43-54`) does not filter on review status.
- Consumers go through `CountingRules::read`, which exposes `usable` and `validated` statuses.
- The direct use at `TimeCountingEngine.php:161` checks `effectiveReviewStatus() === 'validated'`.

**Edge, P2.**
- `TimeCountingEngine.php:177` reads the Market `weekly_hours_legal` value without the review check.
- It does so only to shift an already validated market overtime scale under an equivalence regime.
- If that duration were itself under review, the tranche boundaries would shift on an unreviewed value.
- **Recommendation:** apply the same `validated` guard as line 161.
