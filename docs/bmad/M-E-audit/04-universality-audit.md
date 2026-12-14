# M-E deliverable 4: multi-JobDomain universality audit (axis 1)

**Reference SHA:** `8d0c29e1` (M-D.3 K1–K4). **Nature:** read-only audit. No code, config, test or data was changed.
**Evidence sources:**
- code under `app/**` and `resources/js/**`;
- ADRs in `docs/bmad/04-decisions.md`;
- read-only `php artisan tinker` queries against the local DEV MySQL database (fictitious companies), marked **[DB]**.

**How to read it:**
- **Fact**: proven by the file and line cited, or by a [DB] query.
- **Hypothesis**: an inference not reproduced end to end. It is labelled as such.

Classification:
- **legitimate**: sector knowledge is inside a sector module, or is data that the JobDomain declares;
- **contamination**: a generic engine, catalogue or UI assumes a sector;
- **ambiguous**: the mechanism is generic, but its values or its placement are sector-shaped, or it needs a product decision.

---

## 1. Summary

1. **Sector-free so far:**
   - The universal engines no longer branch on a JobDomain slug, except in `ActPresets` (C5) and in the `signup_available` / `workforcePresetsFor` defaults of the registry.
   - Workforce does **not** import `App\Modules\Logistics`. The only reverse links go through `FunctionActivity::provide` (`app/Providers/AppServiceProvider.php:97-98`) and the central route file.
2. **What remains is structural:**
   - **Transport vocabulary in Core catalogues and closed lists.** Examples: `TagDictionary` activities, driving fields, the `transport_license` document, the population dimensions `staff_group`, `driving_job` and `vehicle_class` (C6).
   - **Logistics code physically living in generic places.** Examples: `App\Core\Models\Shipment`, the shipment widgets in the generic Dashboard module, and the logistics strip in the generic dashboard store.
3. **Only one JobDomain is fully defined in code (`logistique`).** A JobDomain created in Platform exists only in the database, and today it gives a company almost nothing:
   - **[DB]** `beta-services` companies #5 and #58 have **0 roles, 0 document types and 0–1 field activations**;
   - they have no legal identity fields (`CORE_BILLING_FIELDS` is merged only for code-defined JobDomains);
   - they get no Workforce presets and no activity tags.
4. A restaurant, salon, retail or services company **cannot sign up** (`signup_available` is true only for `logistique`, ADR-818). It can only be created by Platform with a database-only JobDomain.

---

## 2. Findings table (sector logic in generic code)

| id | file:line | what | class | impact on non-logistics companies | prio | recommendation |
|---|---|---|---|---|---|---|
| U-01 | `app/Modules/Workforce/Acts/ActPresets.php:11-15` | **C5.** `BY_JOBDOMAIN` keyed by `logistique` / `restauration` / `coiffure` inside Workforce. 2 of the 3 keys are JobDomains that exist neither in the registry nor in the database. Read by `ActController.php:39`. | contamination | A Platform-created `restauration` would silently get these presets, and a `coiffure_fr` would get none. Workforce knows sector names. | P2 | Move to a JobDomain-declared `act_presets` capability (§6). |
| U-02 | `app/Modules/Workforce/Contract/PopulationSituation.php:20-21, 40-42` | **C6.** `VALUES` hard-codes `roulant/sedentaire`, `grand_routier/courte_distance/messagerie`, `light/heavy`. Line 42 special-cases `driving_job` on `roulant`. `ContractTermsConfirmation.php:53` validates against it. | contamination | When a dimension is needed, every company is offered transport choices. No other sector can declare its own population values (for example kitchen / dining room). | P1 | Values declared per JobDomain (§6). |
| U-03 | `app/Core/Workforce/Conventions/PopulationInference.php:74, 87-93, 141-145` | Fixed dimension list `staff_group`, `driving_job`, `night_work`, `vehicle_class`. Lines 141-145: if the company's Market has **any** `weekly_hours_equivalence` rule, `staff_groups` and `driving_jobs` become "needed" for **every** company of that Market, whatever its convention or JobDomain. `CountingRules.php:70-73` does filter by `conventions`; this method does not. | contamination (latent) | **Hypothesis**, not reproduced: **[DB]** there is no FR equivalence rule in DEV today. Once Platform adds the TRM equivalence regime for FR, every FR employee (restaurant, salon…) would get a `staff_group` "to complete" task in the "Cadre de travail" card (`PopulationSituation.php:42-44`). | P1 | Apply the same `conventions` filter as `CountingRules::equivalence`, and only for dimensions the JobDomain declares. |
| U-04 | `app/Core/Workforce/ConventionCollectiveRule.php:56`; `app/Core/Workforce/Conventions/ConventionPopulation.php:22-24, 50-51` | Core dimension catalogue contains `driving_jobs` and `vehicle_classes` next to universal ones. | ambiguous (C6) | No runtime impact when no provision targets them. The vocabulary of Core is transport-shaped. | P3 | Keep the generic notion of "dimension". Let the registered dimensions come from capabilities (§6). |
| U-05 | `app/Modules/Workforce/Planning/Compliance/PlanningComplianceEngine.php:59-64, 152-165, 349` | `ROAD_CREW_DEROGABLE` and a `road_crew` flag computed as `staff_group === 'roulant'` inside the universal planning engine. | contamination (contained) | None today: no other JobDomain produces `roulant`. But the generic "derogating regime" concept is hard-wired to road transport. | P2 | Generalise as "a population value declares a derogating regime, plus its derogable checks", declared in `population_capability`. |
| U-06 | `app/Modules/Workforce/Conventions/Extraction/ArticleContext.php:57-63`; `ReferenceConfiguration.php:198` | Convention-text extraction regex `personnels? roulants?|conducteurs?`, and the "equivalence missing" rule for `roulant`. | ambiguous | Extraction runs on every convention. Only the transport population is recognised; HCR or hairdressing populations are not. | P3 | Patterns per dimension value, declared with the capability. |
| U-07 | `app/Modules/Platform/Jobdomains/Http/JobdomainFunctionsController.php:34`; `JobdomainAutomationController.php:58`; `resources/js/pages/platform/jobdomains/_JobdomainConfigurator.vue:23, 54, 167-181`; `_JobdomainFunctions.vue:411` | Platform JobDomain admin validates and offers `staff_group in:roulant,sedentaire` and `driving_job in:grand_routier,…` for **every** JobDomain. | contamination | A Platform operator setting up a "Restauration" JobDomain sees transport choices. Their own population values cannot be entered. | P2 | Validate against the JobDomain's declared capability. |
| U-08 | `app/Core/Fields/TagDictionary.php:16-22`; `app/Modules/Workforce/Employees/Http/JobRoleController.php:70`; `resources/js/pages/company/people/_PersonFile.vue:470`; `resources/js/pages/company/workforce/organization/positions/[id]/[[tab]].vue:57` | Closed activity list `driving`, `dispatching`, `management` (commented `// Logistics domain`). It is enforced server-side and hard-coded in two Vue files. | contamination | A salon, restaurant or shop cannot declare its activities (hair services, cooking, cash register). Activity-scoped requirements (ADR-861/862) work only for transport. | P1 | Open registry: activities declared by JobDomain and by modules (manifest `contributions`). The UI reads them from the server. |
| U-09 | `app/Core/Fields/FieldDefinitionCatalog.php:372-431` | Driving and dispatch fields (`license_*`, `adr_certified`, `vehicle_type`, `geographic_zone`, `work_schedule`) live in the **Core** catalogue with `required_by_modules: logistics_fleet/logistics_tracking`. Those modules are previews with no code. | ambiguous | The fields are offered in every company's field catalogue (category `domain`). | P2 | Move them to Logistics module `contributions` (the ADR-794 mechanism already exists). |
| U-10 | `app/Core/Fields/FieldDefinitionCatalog.php:297, 307` | `hire_date` and `employee_status` are `required_by_jobdomains: ['logistique']`. | contamination (reverse) | Universal HR fields are mandatory only for logistics. A restaurant gets them optional. | P2 | Make them Market or Workforce requirements, not tied to a JobDomain. |
| U-11 | `app/Core/Documents/DocumentTypeCatalog.php:170-176` | `transport_license` (company scope) is **not** marked `sectoral`, unlike FIMO, FCO, driver card and ADR (lines 122-146, K3). | contamination | `SectorDocuments::offeredTo` (`app/Core/Documents/SectorDocuments.php:28-31`) lets it through, so every company's document library offers a "Transport License". | P2 | Mark it `sectoral`, or move it to a Logistics module contribution. |
| U-12 | `app/Core/Documents/DocumentTypeCatalog.php:39-48` | `medical_certificate` is tagged `DRIVING`. | ambiguous | The FR occupational-health notice (visite d'information et de prévention) is universal. Tagging it as driving scopes it to drivers. | P3 | Product decision: untag it, or split it into a universal notice and a driver fitness certificate. |
| U-13 | `app/Core/Models/Shipment.php`; `app/Core/Models/Company.php:131-134` | The sector model lives in `App\Core\Models`, and the Core `Company` has a `shipments()` relation. | contamination (structural) | None at runtime. Core compiles against a sector model. | P2 | Move it to `App\Modules\Logistics\Shipments\Models` and drop the relation (or resolve it dynamically). |
| U-14 | `app/Modules/Dashboard/widgets.php:49-57`; `app/Modules/Dashboard/Widgets/{Shipments*,Deliveries*,DriversActive,LogisticsFleet}Widget.php` | 10 shipment widgets live in the generic Dashboard module (each one is gated by `module(): logistics_shipments`). | contamination (structural) | They are hidden when the module is inactive, so no visible impact. | P3 | Widgets declared by the Shipments manifest. |
| U-15 | `resources/js/modules/company/dashboard/dashboard.store.js:87-130`; `resources/js/core/surface-engine/workspaceSituation.js:9-20, 33-59`; `resources/js/composables/useDashboardGrid.js:39-44`; `resources/js/components/dashboard/widgetProfiles.js:46-51` | The generic dashboard and "workspace situation" engine know the shipment widget keys, and contain a `'logistics'` focus branch. | contamination | No visible impact for others (the keys are absent). Each new sector would need edits to generic UI. | P2 | Widget priority and grouping declared by widget manifests. |
| U-16 | `resources/js/components/home/PersonalHome.vue:39-42, 94, 124, 131`; `resources/js/modules/company/home/employee-home.store.js:70-77` | The generic employee home hard-codes the "my deliveries" card and link, and the "Bonne tournée" greeting. They are gated by `canModule('logistics_shipments')`. | ambiguous | Hidden for others. But the backend already has a module "home contribution" folder (`app/Modules/Logistics/Shipments/Home`) that the UI bypasses. | P3 | Render home cards from module contributions. |
| U-17 | `app/Providers/AppServiceProvider.php:97-98`; `routes/company.php:51-52` | The global provider registers `ShipmentsDrivingEvidence`, and the central company route file imports Logistics controllers. | ambiguous | None. | P3 | A per-module boot hook (manifest `contributions['activity_evidence']`). |
| U-18 | `app/Company/RBAC/CompanyRole.php:121-125` | Core `PERSONAL_PERMISSIONS` lists `shipments.view_own` and `shipments.manage_status`. | ambiguous | None. A new sector's "own" permissions would need a Core edit. | P3 | Derive them from bundles with `'scope' => 'own'` (`ModuleManifest.php:51-53`). |
| U-19 | `app/Core/Jobdomains/JobdomainRegistry.php:41-42`; `JobdomainGate.php:36-51`; `JobdomainCatalogReadModel.php:59-60`; `resources/js/modules/company/jobdomain/jobdomain.store.js:24, 29` | `landing_route` and `nav_profile` are declared and served, but **never consumed** by the UI: no caller of `landingRoute` or `navProfile`, and `landingRouteFor` / `navProfileFor` have no PHP callers. The backend default is `/`; the frontend default is `/home`. | ambiguous (dead config) | None. These are misleading "extension points". | P3 | Remove them, or wire them up. Navigation is driven by module manifests, so the nav profile is redundant. |
| U-20 | `app/Core/Jobdomains/Jobdomain.php:23`; `app/Modules/Platform/Jobdomains/Http/JobdomainController.php:93-94` | `terminology` (ADR-797, "collaborateur → livreur") is editable in Platform but never read by the Company UI. | ambiguous | Sector vocabulary cannot be applied. | P3 | Wire it up, or drop it. |
| U-21 | `resources/js/plugins/i18n/locales/fr.json:500, 5177, 5183, 5197, 5227` (`dashboard.tasksPlaceholder`, `modulePreview.core.{members,roles,documents,workflows}.example`) | The copy of **core** modules uses transport examples (chauffeur, fleet manager, PL licence). | contamination (copy) | A salon owner reads driver examples in the core feature previews. | P3 | Neutral examples, or examples per JobDomain. |
| U-22 | `fr.json:16128` (`l5.catalog.hint.moduleFor` "… (poste, livraisons ou rôle)") and `moduleData.*` (driver_identifier, "affecter une livraison") | The generic requirement hint mentions deliveries. The `moduleData` keys are Shipments data needs placed in the generic namespace. | ambiguous | Minor wording. | P3 | Make the hint neutral; namespace the module copy under the module. |
| U-23 | `app/Modules/Core/Documents/Services/DocumentAiAnalysisService.php:150-160` | The AI classifier lists `driving_license` among the identity types. | legitimate | A driving licence is a universal identity document. | – | – |
| U-24 | `app/Core/Jobdomains/JobdomainRegistry.php:38-365, 439-511` | All logistics roles, fields, documents, archetypes, population capability and Workforce presets. | legitimate (declared data) | – | – | Keep it declarative, but see U-25 and §6 for size. |
| U-25 | `app/Core/Jobdomains/JobdomainRegistry.php:429, 441` | `signup_available => $key === 'logistique'` and `workforcePresetsFor` returning `[]` when `$key !== 'logistique'`. | ambiguous | Slug comparisons inside the registry engine. A second code JobDomain would need edits to engine code. | P3 | Read them from the definition (`'signup_default' => true`, `'workforce_presets' => [...]`, already supported at line 427). |
| U-26 | `app/Console/Commands/{RbacDriverRole*,SyncLogisticsFieldsCommand,WorkforcePlanningLoadTestCommand,TenancyWorkerProofCommand}.php` | Logistics-specific maintenance and test commands in the generic console. | legitimate (tooling) | – | – | – |
| U-27 | `app/Core/Jobdomains/Modernization/*`, `app/Core/Documents/Services/DocumentVariableResolver.php`, `app/Core/Presets/*` | See D-01 (Core imports Workforce). | dependency | – | – | – |
| U-28 | **[DB]** `jobdomains.default_documents` for `logistique` = `id_card, driving_license, medical_certificate, kbis, insurance_certificate`. The code (`JobdomainRegistry.php:100-111`) declares 9, including `fimo`, `fco`, `driver_card` and `adr_certificate`. | `JobdomainGate::defaultDocumentsFor` reads the DB first (`JobdomainGate.php:66-75`), so `SectorDocuments` hides FIMO, FCO, driver card and ADR from logistique companies in this DEV database. | ambiguous | Logistics only. | P2 | **Hypothesis:** either `JobdomainRegistry::sync()` has not run since TRM-0, or SystemSync preserved a Platform edit (ADR-832). Check on the recipe clone before closing M-D.3/K3. |

---

## 3. Dependency findings

Measured with `grep -rho 'App\\Modules\\…'` over `app/Core`, `app/Modules/Workforce` and `app/Modules/Logistics`.

| id | edge | evidence | assessment | prio |
|---|---|---|---|---|
| D-01 | **Core → Workforce module** (8 files) | `app/Core/Workforce/ConventionCollective.php` and `Companies/CompanyOnboardingChecklist.php` → `Modules\Workforce\Conventions`. `Jobdomains/Modernization/JobdomainPresetWorkspace.php`, `Presets/PresetService.php` and `Presets/Adapters/OrganizationPresetAdapter.php` → `Workforce\Organization`. `Presets/Adapters/PlanningPresetAdapter.php` → `Workforce\Presets`. `Documents/Services/DocumentVariableResolver.php` → `Workforce\Contract`. `Jobdomains/Modernization/CompanyJobdomainCompatibility.php` → `Workforce\Requirements`. | Layering inversion: Core depends on an option module. This is not a sector leak, but it blocks a "Core without Workforce" company (for example a retail shop with Shipments only). | P2 |
| D-02 | Core → Dashboard module | `app/Core/Jobdomains/JobdomainGate.php` and `Modernization/VersionedCompanyInitializer.php` → `Modules\Dashboard\{CompanyDashboardLayout,JobdomainDashboardDefault,DashboardWidgetRegistry}`. `Core/Billing/ReadModels/*` → `Dashboard\PeriodParser`. | Inversion. | P3 |
| D-03 | Core → `Modules\Core\Billing` (12 refs) | `app/Core/Billing/{PricingEngine,InvoiceIssuer,RenewalQuote,FirstPeriodSettlement,…}.php` | The Core billing engine is split across two namespaces. | P3 |
| D-04 | Workforce → Platform admin modules | `Workforce/Contract/Services/ContractTemplateService.php:404` → `Platform\Markets\Rules\RuleLegalReviewService`. `Workforce/Conventions/ConventionWatch.php:50-51` → `RuleAutoValidator`. `Workforce/Organization/OrganizationPresetService.php:163` and `Conventions/Registration/RegistrationPreview.php:85` → `Platform\Jobdomains\JobdomainFunctions`. | A company-scope business module depends on Platform-admin modules. `JobdomainFunctions` is effectively a Core service placed in `Modules/Platform`. | P2 |
| D-05 | Workforce → Logistics | **none** (`grep` returns 0 hits). | Compliant with the target. | – |
| D-06 | Logistics → Workforce | `Logistics/Shipments/Setup/ShipmentsSetupReadiness.php:10` → `Workforce\Documents\Setup\DocumentsSetupReadiness`. `Shipments/Extract/ShipmentsExtract.php:43` → `Workforce\Employees\Extract\EmployeeKey`. | Allowed direction (sector → universal). But `logistics_shipments` declares `requires: []`, so the dependency is **undeclared**. | P3 |
| D-07 | Frontend | No file outside `pages/company/{shipments,my-deliveries}` imports `@/modules/logistics-shipments`. `modules/company/workforce` imports only itself. | Clean at import level. Sector knowledge still leaks by **key** (U-15, U-16). | – |

---

## 4. Which JobDomains really exist

| JobDomain | Code registry (`JobdomainRegistry::definitions`) | DB `jobdomains` [DB] | signup | Platform admin | Referenced elsewhere |
|---|---|---|---|---|---|
| `logistique` | **yes** (only entry, lines 38-366). Full roles, fields, documents, archetypes, `population_capability`, Workforce presets. | active, `signup_available=1`, 9 companies (pivot) / 22 (`jobdomain_key`) | **yes** (`JobdomainRegistry.php:429`; migration `2026_12_08_000001_jobdomains_signup_available.php:22`) | yes | seeders `DevSeeder.php:151,208,397`, `OrganizationPresetSeeder.php:16-51` |
| `beta-services` | **no** | active, `signup_available=0`, `default_modules=[workforce, workforce_planning, workforce_payroll]`. `default_roles`, `default_documents`, `default_fields`, `workforce_presets` and `sector` are all null. 2 companies. | no | yes (created via `CreateJobdomainUseCase`, which only sets key, label, description, modules and fields) | `decision-commerciale-962-h52.md` case #5 |
| `restauration`, `coiffure` | no | no | no | no | `ActPresets.php:13-14` only (orphan keys) |
| retail, generic services | no | no | no | no | landing copy only (`fr.json:6395` "et pour les sociétés de services") |

**Conventions** [DB]: 287 conventions are catalogued, including IDCC 1979 HCR, 2596 coiffure, 1517 retail and 1486 Syntec. But the convention rules are almost all for **IDCC 16** (143 rules), against 4 for 7004 and 1 for 9999. Non-transport conventions are therefore catalogue entries with no rules.

**Platform "create JobDomain" is shallow.** `CreateJobdomainUseCase.php:15-22` writes key, label, description, modules and fields. Code-only features cannot be set from Platform at all:
- `population_capability`, `archetypes`, `landing_route` and `nav_profile` are read from code: `JobdomainRegistry::capability()` at line 374-377 and `JobdomainGate.php:250-252`;
- `CORE_BILLING_FIELDS` is merged only in `get()` and `sync()`, both of which iterate code definitions.

---

## 5. What each company type gets today

Assumptions:
- created by Platform (signup is refused by `RegisterRequest.php:39` and `PublicAddonController.php:28`), market FR, plan pro;
- with a Platform-created JobDomain, as `beta-services` is today.

The "restaurant / salon / retail / services" columns are **derived from the code paths** (`JobdomainGate::assignToCompany` and `JobdomainPresetResolver::resolve`) and **confirmed on `beta-services`** [DB].

| Aspect | Logistics (`logistique`) | Restaurant / salon / retail / services (Platform-created JobDomain) |
|---|---|---|
| Signup | Self-service | **Impossible**: Platform creation only (ADR-818 "Logistics Only") |
| Modules at start | 14 core + `logistics_shipments` (`included`, source `jobdomain`) [DB, company #4] | 14 core + whatever `default_modules` lists. If those are paid options, ADR-821 still shows them as "Included" once active (CM-03 in `03-modules-map.md`). |
| Sector modules | Shipments (available); Tracking, Fleet and Analytics in preview | None. All 4 logistics modules are `incompatible_jobdomain`. |
| Roles | owner, manager, dispatcher, driver, ops_manager, with bundles, field config, doc config and dashboard widgets (`JobdomainRegistry.php:118-365`). [DB] logistique company #1 has 12 roles. | **None.** [DB] companies #5 and #58 have 0 roles. The owner works through the membership role, and every other role has to be built by hand. |
| Archetypes / activity tags | field_worker = driving, operations_center = dispatching, management | None (archetypes are read from code only: `JobdomainGate.php:250-252`). Even if defined, `TagDictionary` offers only driving, dispatching and management (U-08). |
| Fields | `CORE_BILLING_FIELDS` (siret, naf, vat…) plus identity, HR and driving. [DB] company #1 has 45 activations. | **None or 1** [DB]. Legal identity fields are not activated (U-29 below). |
| Documents | id_card, driving_license, medical, kbis, insurance (+ FIMO, FCO, driver card, ADR in code, U-28). [DB] 8 activations. | **None** [DB]. The library still offers the universal types plus `transport_license` (U-11). |
| Population questions (C6) | staff_group, driving_job and vehicle_class confirmed per contract | Nothing is asked (no capability), **except** the latent U-03 once an FR equivalence rule exists. If asked, the choices are transport values (U-02). |
| Act presets (C5) | delivery, pickup | Only if the JobDomain key is exactly `restauration` or `coiffure` (U-01). Otherwise none. |
| Workforce presets (org profiles, coverage categories, activities, shifts, week templates) | Yes (`JobdomainRegistry.php:439-511`) and `OrganizationPresetSeeder` | **None** (`workforcePresetsFor` returns `[]`, line 441). |
| Convention | IDCC 16 with 143 rules | Catalogue entry only, no rules [DB]. |
| Nav profile / landing | `logistique` and `/`, both unused (U-19) | null and `/`, also unused. The nav comes from module manifests, so it is identical apart from the modules. |
| Dashboard | Role widget layouts, including shipment KPIs | No role layouts, so the frontend smart default (`dashboard.store.js`) is used. |

**U-29 (P1, contamination).**
- `JobdomainRegistry::CORE_BILLING_FIELDS` (siret, naf_code, vat_number, legal_name, billing_*; ADR-785 legal identity for DSN and payslips) is merged only into **code-defined** JobDomains (`JobdomainRegistry.php:386-391, 404-411`).
- A Platform-created JobDomain carries none of them: **[DB]** `beta-services.default_fields = null`, and company #5 has 1 field activation.
- **Hypothesis** on the consequence: the company's SIRET and NAF are not collected or shown through the field engine. This would affect DSN and official payslips for every non-logistics company.
- **Recommendation:** inject the universal legal base by Market or by Core, never through the JobDomain.

### What a fictitious recipe configuration would need

To test a restaurant, salon, retail or services company **without code**, Platform can create the JobDomain and set:
- label;
- `default_modules` (workforce, workforce_planning, workforce_leave…);
- `default_fields`, `default_roles` and `default_documents` (through `jobdomains.legacy_editing`, ADR-797/832);
- market overlays;
- convention links and activity codes (`routes/platform.php:769-776`).

It **cannot** provide the following without a code change:
- population dimensions and values (C6);
- activity tags beyond driving, dispatching and management (U-08);
- archetypes;
- act presets other than under the slugs `restauration` / `coiffure` (C5);
- Workforce presets;
- the legal base fields (U-29);
- convention rules for IDCC 1979, 2596, 1517 or 1486 (a data job for Platform legal review).

So a meaningful recipe for the four non-logistics types needs either:
- (a) fictitious **code** definitions in `JobdomainRegistry` (which makes the "giant registry" risk worse); or
- (b) the declarative target below first.

---

## 6. C5 / C6 analysis and target

### Facts

**C5** (`ActPresets.php:11-15`):
- Act type suggestions are keyed by JobDomain slug inside Workforce.
- They are read only by `ActController.php:39`.
- Two of the three keys are not real JobDomains.

**C6** (`PopulationSituation::VALUES`, `PopulationInference`, `ConventionPopulation::DIMENSIONS`, `ConventionCollectiveRule::POPULATION_DIMENSIONS`):
- K1 (`8d0c29e1`) already moved **which dimensions are confirmed**, the **title hints** and the **activity evidence** into `JobdomainRegistry['logistique']['population_capability']` (lines 50-59).
- The **domain of values**, the **fixed list of dimensions iterated** (`PopulationSituation.php:40`, `PopulationInference.php:74`), the `driving_job ⇐ roulant` dependency (`PopulationSituation.php:42`, duplicated with `depends_on` at registry line 58) and the road-crew regime (U-05) are still Workforce or Core constants.

### Target: declarative per JobDomain, without a giant registry

1. **One small, generic "capability" contract in Core**, with no sector values. For example `App\Core\Jobdomains\Capabilities\PopulationCapability`, `ActPresetCapability` and `ActivityCapability`. Each one:
   - defines the **schema** (keys, types, validation);
   - knows nothing about transport.

   The engines (`PopulationSituation`, `PopulationInference`, `ActController`, `JobRoleController`, Platform validators) call `JobdomainCapabilities::for($company)->population()` and **iterate the declared dimensions and values**:
   - no `VALUES` constant;
   - no `foreach ([staff_group, driving_job, …])`;
   - no `in:roulant,sedentaire`.
2. **Sector content lives with the sector, not in one file.** For example:
   - `app/Modules/Logistics/Jobdomain/logistique.php`, or a `jobdomains/logistique/*.php` data folder holding `population.php`, `acts.php`, `activities.php`, `roles.php`, `documents.php` and `workforce_presets.php`;
   - each file returns plain arrays;
   - `JobdomainRegistry` becomes a **loader and aggregator** (as `ModuleRegistry` autodiscovers manifests). It stays at about 100 lines instead of 523 and growing.

   Universal "dimensions" that every sector may use (`category`, `work_model`, `time_basis`, `night_work`, `territory`) stay in Core. Sector dimensions (`staff_group` values, `driving_job`, `vehicle_class`, and later `hcr_service_zone`…) come only from declarations.
3. **Platform-editable overlay in the DB, as today.** Code provides versioned defaults, and Platform edits through the existing `SystemSync` "administered" pattern (ADR-832). The capability gets one new JSON column (`jobdomains.capabilities`), or reuses `experience` / `workforce_presets`. This is also what lets Platform create a real Restaurant JobDomain without a deploy, which closes U-29 and the empty-role problem.
4. **Derogating regimes (U-05)** become data on a population value. For example `staff_group.values.roulant.derogates = ['daily_max', 'weekly_max', 'weekly_hours_avg', 'daily_rest']`, with the regime label key. The planning engine reads "the person's population declares a regime that Leezr does not cover", whatever the sector.
5. **Activities (U-08)**: `TagDictionary::ACTIVITIES` becomes the union of the JobDomain's declared activities and the activities contributed by active modules. `driving` stays a tag that the Fleet and Shipments contributions reference.
6. **Act presets (C5)**: `ActPresets` is deleted, and `ActController` reads `capabilities.act_presets`. The `restauration` / `coiffure` sample data moves into the fictitious recipe JobDomains (DB only), not into code.

**Guard (invariant test).** Add an Architecture test in the existing `--filter 'Invariant|Architecture|Boundary'` suite. It fails if:
- any `app/Core/**` or `app/Modules/{Workforce,Core,Dashboard,Platform}/**` file contains a JobDomain key literal, or a value literal declared in a capability; or
- any `app/Modules/Workforce/**` file references `App\Modules\Logistics`.

---

## 7. Priority recap (universality)

- **P1:**
  - U-02 (C6 values);
  - U-03 (latent population task for every FR company);
  - U-08 (closed activity list);
  - U-29 (legal base fields only for code JobDomains);
  - the empty start of a Platform-created JobDomain (0 roles, documents and fields; §5).
- **P2:**
  - U-01 (C5), U-05, U-07, U-09, U-10, U-11, U-13, U-15, U-28;
  - D-01, D-04.
- **P3:** U-04, U-06, U-12, U-14, U-16 to U-22, U-25, D-02, D-03, D-06.
- **No P0 found** on this axis. No security or data-integrity issue: a sector leak shows a wrong choice, never another tenant's data.
