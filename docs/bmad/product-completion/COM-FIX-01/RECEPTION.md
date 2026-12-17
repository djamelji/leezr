# COM-FIX-01 — Commercial exposure (CF1) and non-qualified modules (CF2) : reception

Branch `fix/com-fix-01` from `7bfd2d2e`. Input: `R2.4-PREPARATION.md` §7 (risks « `addon_pricing` exposed to every member »,
« Discipline sellable by default »), ADR-986 §2.4 / §12, ADR-732, ADR-818. Architect decision: GO (ChatGPT).

## CF1 — commercial data filtered on the server, per company and per role

Rule (ADR-986 §12): **see** a price = `modules.manage` OR `billing.manage` in THIS company; **configure** = `modules.manage`;
**spend** = `billing.manage` (+ `modules.manage` for a module). A plain member reads activation states only.

| Change | Where |
|---|---|
| Audience of commercial data, one authority (per-company permission check) | `app/Core/Modules/ModuleCommercialPolicy.php:112` `viewsCommercialData()` |
| Commercial fields of a catalogue entry : `addon_pricing`, `pricing_mode`, `purchasable`, `purchase_mode`, `category` (premium = priced), `is_subscribed`, `contracted_amount_cents`, `subscribed_interval` | `app/Core/Modules/ModuleCatalogReadModel.php:23` `COMMERCIAL_FIELDS` |
| Catalogue as THIS viewer reads it (keys kept, values null : graceful absence) | `ModuleCatalogReadModel.php:41` `forViewer()`, `:49` `withoutCommercialData()` |
| `GET /api/modules` uses it ; paid subscriptions emptied outside the audience (was : only contracted amounts masked, catalogue price leaked) | `app/Modules/Core/Modules/Http/CompanyModuleController.php:42-45` |

Kept for every member (no price) : `is_active`, `display_state`, `activation_state`, `requires`, `upgrade_target_plan`
(plan name, used by `module-unavailable.vue`), `commercial_status`. Front : no change needed — outside
`pages/company/modules/index.vue` (guarded `modules.manage`) no component reads the removed fields (grep).

### Endpoints audited

| Endpoint | Audience | Commercial data | Status |
|---|---|---|---|
| `GET /api/modules` (`routes/company.php:570`) | every member | prices, modes, contracted amounts, subscriptions | **fixed** (filtered) |
| `PUT /modules/{key}/enable` `/disable`, `POST schedule-activation`, `lifecycle/cancel` (catalogue in response) | `modules.manage` | full catalogue | OK (audience) |
| `GET /modules/quote` (`:609`) | `modules.manage` | quote | OK ; now refuses a non-sellable module (CF2). Note : a `billing.manage`-only member gets 403 (narrower than ADR-986 §12, not a leak) |
| `POST /modules/{key}/settle` (`:582`) | `modules.manage` + `billing.manage` | payment | OK ; now refuses a non-sellable module (CF2) |
| `/modules/{key}/settings`, `setup/*`, `activation-preview`, `data-needs`, `deactivation-preview` (`:586-611`) | `modules.manage` | amounts paid (deactivation) | OK (audience) |
| `/billing/*`, `/company/plan` (`:119-201`) | `billing.manage` on the whole group | all billing | OK |
| `GET /nav`, `GET /me`, `/my-companies` | every member | none (checked) | OK |
| Realtime `modules.changed` | company channel | `action` + `module_key` only | OK |
| `GET /api/public/addons`, `/public/plans` | public (marketing by design) | list prices | OK ; goes through `SignupOffer` → `ModuleCommercialPolicy::blockReason` : Discipline never offered |
| Platform read models (`CompanyModuleExplanation`, `PlatformModuleReadModel`) | Platform permissions | — | out of tenant scope |

## CF2 — fail-safe commercial status, every purchase / activation path refuses, holders keep their right

| Change | Where |
|---|---|
| Manifest status nullable : undeclared = `null` | `app/Core/Modules/ModuleManifest.php:22,50` |
| A Company add-on without declaration reads `unqualified` (not sellable) ; core / platform unchanged (`available`, never an object of sale) ; unknown key → `unqualified` | `ModuleCommercialPolicy.php:26,33` `statusFor()`, `:44` `sellableStatus()` (used by `blockReason` / `presentable`) |
| Single commercial refusal of an activation : non-sellable + priced → always refused ; non-sellable unpriced → refused unless the company already holds the right | `ModuleCommercialPolicy.php:59` `activationRefusal()` |
| Right of use = active row, activation reason, retained data of past use (archived, P3-b), active add-on subscription, or Platform grant through the activity profile. An inactive reconciliation row (system:sync) is **not** a right | `ModuleCommercialPolicy.php:98` `holdsRight()` |
| Activation engine (enable, scheduled activation, registration add-ons, due scheduled intents) | `app/Core/Modules/ModuleActivationEngine.php:47` |
| Quote | `app/Modules/Core/Modules/Http/ModuleQuoteController.php:33-38` |
| Immediate settlement (refused before any intent / payment) | `app/Core/Billing/SpendIntents/SpendIntentService.php:35-38` ; message `lang/{fr,en}/billing.php:41` |
| Platform label of the new status | `resources/js/plugins/i18n/locales/{fr,en,ar}.json` `platformModulesCatalog.commercial.unqualified` |

### Module statuses (Company add-ons, all explicit now)

| Module | Status | Declared at |
|---|---|---|
| `workforce` | available | `app/Modules/Workforce/Employees/WorkforceModule.php:217` |
| `workforce_leave` | available | `app/Modules/Workforce/WorkforceLeaveModule.php:69` |
| `workforce_planning` | available | `app/Modules/Workforce/WorkforcePlanningModule.php:80` |
| `workforce_documents` | available | `app/Modules/Workforce/Documents/WorkforceDocumentsModule.php:53` |
| `workforce_payroll` | available | `app/Modules/Workforce/Payroll/WorkforcePayrollModule.php:52` |
| `workforce_contract` | available | `app/Modules/Workforce/Contract/WorkforceContractModule.php:55` |
| `workforce_signature` | available | `app/Modules/Workforce/Signature/WorkforceSignatureModule.php:61` |
| `workforce_referral` | available | `app/Modules/Workforce/Referral/WorkforceReferralModule.php:47` |
| `workforce_incidents` | **preview** (round 2, architect rule) | `app/Modules/Workforce/Discipline/WorkforceIncidentsModule.php:44` |
| `workforce_discipline` | **preview** | `app/Modules/Workforce/Discipline/WorkforceDisciplineModule.php:49` |
| `logistics_shipments` | available | `app/Modules/Logistics/Shipments/ShipmentsModule.php:66` |
| `logistics_tracking`, `logistics_fleet`, `logistics_analytics` | preview (unchanged) | `app/Modules/Logistics/*/…Module.php:30-31` |

`available` = the status every one of them already had by default : no commercial change for them. Discipline (as
`PRODUCT-COMPLETION-CC1-2026-12-16.md` « Discipline (jamais proposé) ») and, in round 2, Incidents (architect rule : no price,
no quote path — « Contacter les ventes » is a mailto, nothing recorded — entitlement `not_available`) are declared `preview`.

No price, plan, `platform_modules` row, subscription or historical right modified.

## Tests

- New `tests/Feature/ComFix01CommercialExposureTest.php` — **11 tests / 534 assertions** : employee gets every commercial
  field null + no subscription + no `pricing_*` in the payload ; owner / `modules.manage` only / `billing.manage` only see prices,
  modes, contracted amount ; per company (billing.manage in B = plain member in A, A's amount never in B) ; cross-tenant 403 ;
  quote / deactivation-preview / activation-preview / settings / billing closed to the employee ; every Company add-on declares
  its status ; fail-safe (synthetic undeclared add-on listed + sellable + priced → not sold) ; Discipline refused on enable,
  quote, schedule-activation, and — with a Platform price — enable, quote, settle (no intent, no subscription) ; holder through
  the activity profile keeps it (active, listed, no price, re-enable after disable) ; historical activated holder keeps it ;
  reconciliation row is not a right. Counter-proof : 7 / 10 fail on the base code.
- Fixtures adapted (assertions not weakened) : `tests/Feature/ModuleQuoteEndpointTest.php` (3 tests) and
  `tests/Feature/BillingLotJTest.php` (2 tests) quoted the « preview » Tracking / Fleet : now quoted on sellable Leave / Planning
  (requiring Workforce), same assertions. `tests/Unit/ModuleActivationEngineTest.php::test_enable_rejects_unentitled_module` :
  Fleet (preview) is now refused as `not_commercialisable` (commercial authority first) — asserted exactly, plus its
  entitlement still `plan_required`.
- Gate `--filter 'Invariant|Architecture|Boundary'` : 114 tests OK (2 skipped). Targeted `Module|Billing|Entitlement|Catalog|
  Commercial|Discipline|Signup|Funnel|Quote|SpendIntent|Adr784|ComFix|Addon|Registration|Plan` : 1727 tests, 6 failures = the 6
  above, fixed and rerun green (53 tests). Full suite (6700) : only those 6 + 3 errors `Adr853PdfsigOpenBasedirTest`
  (open_basedir : the worktree's vendor packages are links, `FULL_COPY=1` needed — ADR-853 / ADR-974.3), CI runs it.
  Runs on the worktree's own autoload (`scripts/worktree-vendor.sh`, isolation checked), sqlite.
- `node --test tests/js` : 136/136. Pint : changed files clean.

## Browser recipe (fresh reference clone `leezr_recipe_com1`, worktree build served on :8993)

Clone : schema `13578f5a…`, data `df9d90e2…` (17 users, 11 companies). New spec
`tests/e2e/com-fix-01-commercial-exposure-recipe.spec.js` (adds two personas on the marked clone : `billing.manage` only,
`modules.manage` only) : **5/5**. Payload proofs (`GET /api/modules`, `workforce_leave`, 26 modules each) :

| persona | `addon_pricing` | `pricing_mode` | `purchasable` | `addon_subscriptions` | `/company/modules` |
|---|---|---|---|---|---|
| salarie@ (employee) | null | null | null | [] | « Accès refusé », no buy action |
| owner@ | `{flat, price_monthly: 19}` | addon | true | served | catalogue with prices |
| billing.manage only | `{flat, price_monthly: 19}` | addon | true | served | « Accès refusé » (page guard `modules.manage`, unchanged : ADR-986 entry not in this lot) |
| modules.manage only | `{flat, price_monthly: 19}` | addon | true | served | catalogue |

Discipline (owner) : absent from the catalogue ; `GET /modules/quote?keys[]=workforce_discipline` → 422
`not_commercialisable` ; `PUT /modules/workforce_discipline/enable` → 422 `not_commercialisable`.

Reference specs (17 files incl. company-module-toggle, company-billing-pay, smoke-critical-recipe) : **61 passed / 61**
(12.7 min, 1 worker) ; tracked files rewritten by the specs restored.


## Round 2 — Tenant Guardian reserves (GO WITH RESERVES) and architect imperative

Commits : `1df95a29` (round 1), `45b66f76` (round 2), then a catalogue fix + this document (round 2b, see below).

### The four dimensions, kept apart (« non commercialisable ≠ non utilisable »)

| Dimension | Question | Authority | Effect of `preview` |
|---|---|---|---|
| **Commercial availability** | may it be offered, quoted, sold, paid ? | `ModuleCommercialPolicy::statusFor / blockReason / activationRefusal / saleRefusal` (`:33`, `:59`, `:79`) | none for a holder : no offer, no price, no quote amount, no payment |
| **Acquired right** | does THIS company already hold it ? | `ModuleCommercialPolicy::holdsRight` (`:98`) : active row or activation reason, data of a past use retained (archived), active add-on subscription, Platform grant through the activity profile (`jobdomain` / `jobdomain_dependency`) | none : a right is never withdrawn ; an unpriced module off sale is activable by its holder only |
| **Activation** | is it switched on ? | `ModuleActivationEngine` (reasons) / `ModuleGate::isActive` | unchanged : holders enable, disable, re-enable, schedule |
| **Operational state** | configured, archived, to regularise ? | `setup_status`, `lifecycle_state`, `history_readable`, `to_regularise` | unchanged ; a held module stays listed (R3) so its history stays reachable |

Rule decided from evidence (R3, docblock `ModuleCommercialPolicy.php:50-58`) : « already activated once » is **not** a right on
its own — a `company_modules` row does not prove it (DevSeeder writes one per module from the entitlement ; the recipe clone has
inactive Discipline / Incidents rows in 4 companies that never had them). The proof of a past use is the retained data. No holder
loses anything : an unpriced module (Discipline, Incidents) can only ever be activated with an entitlement, and the only
entitlement of an unpriced module is the Platform grant, which `holdsRight` counts ; a priced module off sale (Fleet, Tracking,
Analytics) was already never re-activated (ADR-732, unchanged).

### Changes

| Reserve | Change | Where |
|---|---|---|
| R1 | Non-commercial viewer : additionally null `presentable`, `min_plan`, `upgrade_target_plan`, `is_entitled`, `entitlement_source`, `entitlement_reason`, `is_included`, `recommended_for_jobdomain`, `is_featured`, `commercial_status` ; `display_state` = `active` / `inactive` (reason withheld) / `market_not_ready` (regulatory, kept) ; `company_plan_key` and `addon_deactivation_timing` null | `app/Core/Modules/ModuleCatalogReadModel.php:25,35,49` ; `CompanyModuleController.php:43-49` |
| R1 front | `inactive` → « not activated, ask your manager » (never a plan nor an option) ; the store defaults the two nulls | `resources/js/core/modules/moduleAvailability.js:15` ; `tests/js/module-availability.test.mjs` (+1) |
| R2 | `saleRefusal()` : the module, then every transitive requirement not already active, through `activationRefusal` ; used by the engine (enable, scheduled, registration), quote, settle ; activation preview announces `not_commercialisable` | `ModuleCommercialPolicy.php:79` ; `ModuleActivationEngine.php:48` ; `ModuleQuoteController.php:36` ; `SpendIntentService.php:36` ; `ModuleDependencyResolver.php:195` ; lang `modules.activation.dependency_not_commercialisable`, `billing.spend_intent.dependency_not_commercialisable`, `companyModules.blocked.not_commercialisable` |
| R3 | A module off sale the company holds a right to stays listed (round 2b : a Platform grant alone exposes it only if it declares a real capability — an undelivered shell, Tracking / Fleet / Analytics, stays hidden until in place, ADR-818, `ModuleEntitlementEnforcementTest::test_catalog_includes_dependents_for_shipments`) ; `reactivatable` = held + not active + entitled + no sale refusal → « Mettre en service » in « À ajouter », chip « Disponible », no price ; priced modules off sale never re-activatable | `ModuleCatalogReadModel.php:122,207` ; `resources/js/pages/company/modules/index.vue:45,66,326,1228,1236` |
| R4 | Platform company creation : `activationRefusal($probe, $key)` instead of its own rule | `PlatformCompanyCreationCatalog.php:77` |
| R5 | `plan_required` on enable for a SELLABLE add-on (declared `available`, `minPlan: pro` — `EntitlementResolver` reads the manifest minPlan, not `min_plan_override`, so a registered manifest is used) | `tests/Unit/ModuleActivationEngineTest.php::test_enable_rejects_a_sellable_module_whose_plan_is_not_reached` |
| Incidents | `preview` | `WorkforceIncidentsModule.php:44` |

Current sellable pairs unaffected (test) : Leave, Payroll (→ Leave, Workforce), Contract / Signature (→ Documents, Workforce),
Planning, Documents. Only Discipline → Incidents involves a non-sellable requirement.

### Tests (round 2)

- `ComFix01CommercialExposureTest` : **18 tests / 1106 assertions** (was 11). Added : employee gets no hint (display states, plan,
  policy, `locked_*` / `contact_sales` absent) and viewers keep them ; non-sellable requirement refuses enable / quote / settle
  (nothing activated, no intent) ; current pairs ; **Discipline holder via Platform grant of Discipline only** → Incidents is its
  right as dependency, enable, disable, still listed `reactivatable`, quote 0, activation preview `can_activate`, re-enable,
  Incidents active again ; **Incidents holder directly** → enable, disable, listed, scheduled activation accepted then cancelled,
  re-enable ; Incidents refused (enable, quote, preview `blocked`) to a company without right ; priced module off sale held →
  listed, never re-activatable ; Platform creation catalogue through the shared authority.
- Related classes + gate (`ComFix01|ModuleActivationEngineTest|BillingLotJTest|ModuleQuoteEndpointTest|Adr784SecurityTest|
  ModuleCommercialPolicyP0ATest|Invariant|Architecture|Boundary|Incident|Discipline|Adr962H52|FunnelCommercial|Adr821|Adr806|
  PlatformCompan|CompanyCreation`) : **293 tests, 0 failure** (2 skipped) ; then `ComFix01|Adr821` 28/28 after the preview change.
- Full suite on `45b66f76` : 6709 tests — 1 failure `ModuleEntitlementEnforcementTest::test_catalog_includes_dependents_for_shipments`
  (an unpriced Tracking granted by the test's activity profile became listed / a dependent : fixed in round 2b, assertion
  untouched) + the 3 `Adr853PdfsigOpenBasedirTest` errors (open_basedir with linked vendor packages, CI). After round 2b :
  gate + related (`ComFix01|ModuleEntitlementEnforcementTest|…|Catalog|Incident|Discipline|Invariant|Architecture|Boundary`)
  **350 tests, 0 failure** ; targeted `Module|Billing|Entitlement|Catalog|Commercial|Discipline|Incident|Signup|Funnel|Quote|
  SpendIntent|Adr784|ComFix|Addon|Registration|Plan|Jobdomain|Company` **2475 tests, 0 failure** (2 skipped).
- `node --test tests/js` : **137/137**. Pint clean. ESLint on `index.vue` : 22 findings, identical to the base (no new one).

### Browser (fresh clone `leezr_recipe_com3` built from `45b66f76`, build of `45b66f76`, :8993)

- `com-fix-01-commercial-exposure-recipe.spec.js` : **6/6** (on `45b66f76`, and again after round 2b) — includes R1 on the employee payload, and R3 : the
  activity profile of Leezr Logistics grants Incidents → listed in « À ajouter », « Disponible », « Mettre en service »,
  activation preview enabled, confirmed → active ; Fleet / Tracking (priced, off sale, held) not re-activatable ; grant restored.
- 17 reference specs on `45b66f76` : **61 passed / 61** (11.2 min, 1 worker). After round 2b (PHP catalogue visibility only) :
  com-fix + company-module-toggle + company-billing-pay + smoke-critical **20 passed / 20** on the same clone ; the 61 not rerun.
  Tracked files rewritten by the specs restored.

## Round 3 — automatic activation of profile-granted modules (Tenant Guardian minor reserve)

`VersionedCompanyInitializer::classifyModules/activateModules` (new company), `ActivateIncludedModulesCommand::candidates`
(existing company) and `PlatformCompanyCreationCatalog` read the commercial status : a module off sale (Incidents,
Discipline = `preview`) granted by the activity profile was no longer switched on. They now read
`ModuleDependencyResolver::usageStatus()` — the right of use : a delivered module off sale **without a price**, granted by
the profile (entitlement source `jobdomain` still required by the callers), counts as included ; a **priced** module off
sale (Fleet, Tracking) or an undelivered one stays « not on sale » (never given away, ADR-821 unchanged) ; every other
module keeps `commercialStatus()`. Tests (`ComFix01CommercialExposureTest`) : profile grants Incidents + Discipline →
classified `activated_at_creation`, a new company is created with both active, Platform creation catalogue shows them as
`base` — **corrected in round 4** : those tests set Workforce's price to null ; with the real seeded catalogue (Workforce
`per_seat`) round 3 was inert, and a new company does NOT get them at initialisation (see Round 4) ; `modules:activate-included --apply` switches Incidents on for an existing company of that profile, idempotent,
Discipline (not granted) never offered ; priced Tracking never activated. Both tests fail when `usageStatus` falls back to
the commercial status (mutation checked).

## Round 4 — independent review of round 3 (GO WITH RESERVES), all reserves fixed

**R2 — usage evaluated at company level (real seeded prices).** With `ModuleProductConfigSeeder` (Workforce `per_seat`),
the plan-level `usageStatus` gives `with_dependency` for Incidents/Discipline : round 3 was inert. New
`ModuleDependencyResolver::companyUsageStatus(Company, key)` : the module itself covered at no charge (`baseUsageStatus` :
included in the plan, or delivered `preview` without a price) AND every transitive requirement either held ACTIVELY by the
company (any source : purchase, trial, plan inclusion), or included in its plan, or switched on just before it in the same
pass (Incidents before Discipline). A requirement neither held nor included → `with_dependency` : nothing activated,
nothing bought nor given by cascade. The plan-level `usageStatus` stays for the catalogue / creation preview.
New `App\Core\Modules\ProfileGrantedModules` (single rule) : `candidates()` (used by `modules:activate-included`, whose
docblock is now true) and `activateAtCreation()`, called by `CreatePlatformCompanyUseCase` and `RegisterCompanyUseCase`
right after the modules chosen at creation are switched on.
**Real behaviour at creation** : the versioned initialisation alone never activates Incidents/Discipline (Workforce is a
paid option, not held yet) ; when Workforce is chosen at creation (Platform wizard or signup add-on), the granted preview
modules are switched on right after it ; otherwise `modules:activate-included --apply` puts them in service once Workforce
is acquired. A purchase made later through the UI does not trigger it automatically (the command does) — **superseded in
round 5** : it now does, synchronously.

**R1 — a requirement switched off is never switched back on** : `companyUsageStatus` returns `requirement_switched_off`
when a requirement has a `company_modules` row false.
**R3 — only `preview`** (`ModuleDependencyResolver::USABLE_OFF_SALE_STATUSES`) : beta / internal / demo / deprecated /
unqualified stay non-activated.
**R4 — the priced off-sale branch isolated** : Incidents granted, Workforce held, but Incidents priced → `not_on_sale`,
never a candidate, never activated.

Tests (all with the real seeded prices ; Workforce `per_seat` asserted) — `ComFix01CommercialExposureTest` :
creation without Workforce → nothing activated, no subscription ; Workforce held → `activateAtCreation` switches on
Incidents then Discipline, no purchase ; command : not a candidate until Workforce is held, then activated, idempotent,
Discipline not granted never offered, no purchase ; R1 : Workforce disabled with cascade → `--apply` leaves Workforce and
Incidents off, and a fake preview module over Shipments (included) switched off by the admin → `requirement_switched_off`,
Shipments stays off ; R3 : fake unpriced `deprecated` and undeclared (unqualified) add-ons never candidates, `preview`
control is ; R4 as above. `Adr834PlatformCompanyCreationTest` : the HTTP Platform creation on the versioned path, seeded
Workforce price reproduced exactly : without Workforce → neither Workforce nor Incidents active ; with `module_keys=[workforce]`
→ Incidents active, Discipline (not granted) not. Mutations checked, each makes its test fail : price check removed (R4),
`preview`-only removed (R3), switched-off check removed (R1), held check removed (R2).

**Finding for ChatGPT (outside the lot, not fixed)** — confirmed by reading : `ModuleQuoteCalculator::computeAmount`
(`app/Core/Modules/Pricing/ModuleQuoteCalculator.php:159-169`) supports `flat` and `plan_flat` only, `default => 0` for
`per_seat` (Workforce). Hence `PlatformCompanyCreationCatalog.php:97` shows Workforce (`option`) at price 0, and
`AddonBillingListener.php:68-72` returns early (`$amount <= 0`) : activating Workforce creates no add-on subscription nor
charge. Also found (fixed in round 5, B) : the historical creation path `JobdomainGate::assignToCompany` (`app/Core/Jobdomains/JobdomainGate.php:109-170`,
used when the activity has no published library/RBAC preset — ADR-820 fallback) activates every default module and its
requirements without any commercial check (e.g. Incidents → Workforce given away). Pre-existing, outside COM-FIX-01.

## Round 5 — right of use on acquisition, historical creation path filtered

**A — no command needed.** `ProfileGrantedModules::onModuleEnabled()` is a synchronous `ModuleEnabled` listener
(`AppServiceProvider`) : when a company acquires a module (any path : UI purchase, trial, Platform, creation), the
profile-granted `preview` modules that require it and that the company may now use (same guards : preview only, no price,
requirement held, requirement switched off never re-enabled, a module with a `company_modules` row never overridden, no
purchase) are switched on through `ModuleActivationEngine::enable`. Activating Incidents re-fires the event → Discipline.
Idempotent (an active module is never a candidate) ; a fast exit when no `preview` module depends on the module enabled (no
catalogue scan) ; a depth bound against a faulty graph. Tests : Workforce bought through the real company endpoint
(`PUT /api/modules/workforce/enable`) → Incidents and Discipline active without the command, never sold ; Workforce disabled
with cascade → both follow ; Incidents switched off by the admin, Workforce re-enabled → Incidents stays off ; listener
idempotent, ignores an unrelated module. Mutation : listener unregistered → both endpoint tests fail.

**B — historical path filtered.** `JobdomainGate::assignToCompany` (activity without a published library/RBAC preset) now
keeps only the default modules the company may use without a sale (`companyUsageStatus === 'included'` : core, included in
its plan, granted unpriced `preview` whose requirements are held/included) — never a priced option, never an off-sale
non-preview module, nor their requirements by cascade. Only new activations are affected : existing companies are not
regularised. Test (`Adr834PlatformCompanyCreationTest`, HTTP Platform creation on the historical path, Workforce priced
`per_seat`, Tracking priced, Incidents/Discipline/Leave in the defaults) : none of Workforce, Leave, Incidents, Discipline,
Tracking active ; Shipments (free) and core still active. Mutation : filter removed → the test fails.

**C — `per_seat` at 0** : not fixed (billing, arbitration in progress) ; the round-4 finding stands.

## Round 6 — Tenant Guardian NO-GO on 7ee3109f (free cascade cancelling billing), resolved

**F1 (blocking) — the free cascade could cancel the billing of the requirement.** The listener was registered BEFORE
`AddonBillingListener` and did not catch : a throwable in the nested activation of Incidents/Discipline (their own
listeners) stopped the billing of Workforce on the paths without an outer transaction (company invoice/deferred enable,
Platform enable) — Workforce active, no `CompanyAddonSubscription`, never re-fired. Fixed both ways : (a) the listener is now
registered LAST among the `ModuleEnabled` listeners in `AppServiceProvider` (after `AddonBillingListener`) ; (b)
`ProfileGrantedModules::onModuleEnabled` and every activation it (or `activateAtCreation`) makes go through a
`try/catch (Throwable)` that logs a warning and never rethrows. Regression test reproducing the probe (Workforce flat 29 €,
a listener throwing on `workforce_incidents`, `ModuleActivationEngine::enable` called directly as on those paths) :
acquisition succeeds, Workforce active and billed (1 add-on subscription), billing already done when the dependent's
listeners start, the free dependent never sold. Mutations : listener moved back before billing → fails ; catch removed →
fails (error).

**F2 — a requirement with a scheduled deactivation is no longer « held ».** `companyUsageStatus` returns
`requirement_ending` when a requirement has a pending `ModuleLifecycle::pending()` intent with action `deactivate` : the
command and the listener both skip it (otherwise `executeDeactivation` would fail with `dependents_changed`, Workforce
staying active unbilled). Test : both paths skip Incidents. Mutation : check removed → fails.

**F3 — chained preview defaults on the historical path : fixed (not only documented).** `JobdomainGate::assignToCompany`
now filters the defaults to a fixpoint passing the defaults already kept as `$alsoHeld` (they are all switched on in the
same pass, REASON_DIRECT, so counting them as held is exact ; a module is still kept only if every requirement is held,
included or kept — nothing priced enters). Trivial and safe, hence done rather than recorded. Test : test add-ons B →
A → Shipments (preview, unpriced) in the defaults : `assignToCompany` keeps both ; also through the HTTP creation.
Mutation : `$alsoHeld` emptied → fails.

## Round 7 — Guardian re-check of 2b21cce9 : GO, reservation N1 closed

**N1 — a database failure inside an outer transaction is never swallowed.** The `catch (Throwable)` of
`ProfileGrantedModules::onModuleEnabled` / `tryEnable` (round 6) also swallowed deadlocks / lock timeouts / lost
connections inside an outer `DB::transaction` (public signup, Platform creation, `SpendIntentFulfiller`) : MySQL had already
rolled the whole outer transaction back and the caller would go on committing what it writes afterwards (worst case : an
intent marked fulfilled, the activation and its billing rolled back). Now both catches call `rethrowIfTransactionLost()` :
when `DB::transactionLevel() > 0` and the error is a `QueryException` or `PDOException` (this covers Laravel's
`DeadlockException`, concurrency and lost-connection errors, all database exceptions), it is rethrown ; anything else is
still logged and the acquisition continues.
**Nit** — after a failure `tryEnable` re-reads `ModuleGate::isActive` : the warning says « switched on, but a follow-up
listener failed » when the engine had committed, « not switched on » otherwise (and the module is reported as switched on).
Tests : a simulated deadlock (`QueryException` over a `PDOException` 40001) thrown by the dependent's listener inside an
outer `DB::transaction` propagates to the caller, which never writes after it (the in-memory test database does not roll
back on a simulated deadlock, so the rollback itself — MySQL's — is not asserted) ; a non-database failure is still
swallowed, Workforce still billed, and the accurate warning logged once. Mutations : rethrow removed → fails ; `isActive`
re-check removed → fails. Only `ProfileGrantedModules.php` and the test changed : reference browser specs not re-run.

## Final reception on a12488ad

**CI** — run `49949794479` (workflow « Tests (SQLite + MariaDB) »), head `a12488ad`, conclusion **success**, its 3 jobs
all success :

| Job | Result |
|---|---|
| PHPUnit (sqlite) | success — full suite in one run : 6724 tests, 153994 assertions, 8 skipped, 0 failure |
| PHPUnit (mariadb) | success — full suite in one run on MariaDB 11.8 : 6724 tests, 154053 assertions, 3 skipped, 0 failure |
| JS unit tests | success |

This is the full PHP suite green in a single run, on sqlite AND on MariaDB, including `Adr853PdfsigOpenBasedirTest`
(full vendor on CI).

**Browser** — fresh reference clone `leezr_recipe_com10` built by `scripts/recipe/reference-env.sh` from an empty database
with the code of `a12488ad` (migrate, local seed, `RecipeReferenceSeeder`, `system:sync`, `notifications:check-topics`) :
schema `13578f5a…`, data `df9d90e2…` (17 users, 11 companies) — the same fingerprints as the earlier COM-FIX-01 clones.
Front built from `a12488ad` (`pnpm build`, build identity head `a12488ad`, 0 uncommitted front file), served on :8993,
1 worker, the fixture password file passed as `LEEZR_SEED_PASSWORD_FILE` / `AUDIT_PASSWORD_FILE` / `P2_*` as the script
prescribes.

- `com-fix-01-commercial-exposure-recipe.spec.js` : **6 passed / 6** (33.0 s).
- The 17 reference specs (smoke-critical, audit842-isolation, auth-identity, auth-identity-switch, mf6-register-captures,
  company-billing-pay, company-module-toggle, company-member-lifecycle, mf5-document-editor, mf5-person-generate-document,
  mf5-roles, adr982-p2, planning-smoke, mf2-self-service, adr9675-device-manager, adr9676-live-cockpit,
  status-colours-compare) : **61 passed / 61** (11.8 min), 0 skipped, 0 flaky.
- Tracked files rewritten by the specs (device-manager / live-cockpit captures, isolation audit JSON) and by the build
  (generated `.d.ts` / auto-import files) restored.
- A first attempt on clone `leezr_recipe_com9` gave com-fix 4/6 : the two added personas (`billing.manage` only,
  `modules.manage` only) got a random password because `LEEZR_SEED_PASSWORD_FILE` was not exported to the spec run
  (`SeedCredentials::forNewAccount`), so their login returned 401. Environment, not product : that clone was dropped and the
  run above was made on a fresh clone with the variable set, spec unchanged.

## Not verified

- MySQL concurrency : the rollback of the outer transaction on a real deadlock (round 7) is not asserted — the test
  simulates the deadlock ; MariaDB CI runs the test, not a real concurrent deadlock.
- Paid Stripe journey in the browser : still out of the reference recipe (DEV webhook missing, R0 dossier B1).
