# COM-FIX-01 — Commercial exposure (CF1) and non-qualified modules (CF2) : reception

Branch `fix/com-fix-01` from `7bfd2d2e`. Input: `R2.4-PREPARATION.md` §7 (risks « `addon_pricing` exposed to every member »,
« Discipline sellable by default »), ADR-986 §2.4 / §12, ADR-732, ADR-818. Architect decision: GO (ChatGPT).

## CF1 — commercial data filtered on the server, per company and per role

Rule (ADR-986 §12): **see** a price = `modules.manage` OR `billing.manage` in THIS company; **configure** = `modules.manage`;
**spend** = `billing.manage` (+ `modules.manage` for a module). A plain member reads activation states only.

| Change | Where |
|---|---|
| Audience of commercial data, one authority (per-company permission check) | `app/Core/Modules/ModuleCommercialPolicy.php:88` `viewsCommercialData()` |
| Commercial fields of a catalogue entry : `addon_pricing`, `pricing_mode`, `purchasable`, `purchase_mode`, `category` (premium = priced), `is_subscribed`, `contracted_amount_cents`, `subscribed_interval` | `app/Core/Modules/ModuleCatalogReadModel.php:23` `COMMERCIAL_FIELDS` |
| Catalogue as THIS viewer reads it (keys kept, values null : graceful absence) | `ModuleCatalogReadModel.php:30` `forViewer()`, `:38` `withoutCommercialData()` |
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
| Single commercial refusal of an activation : non-sellable + priced → always refused ; non-sellable unpriced → refused unless the company already holds the right | `ModuleCommercialPolicy.php:56` `activationRefusal()` |
| Right of use = active row, activation reason, retained data of past use (archived, P3-b), active add-on subscription, or Platform grant through the activity profile. An inactive reconciliation row (system:sync) is **not** a right | `ModuleCommercialPolicy.php:74` `holdsRight()` |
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
| `workforce_incidents` | available (to confirm, see below) | `app/Modules/Workforce/Discipline/WorkforceIncidentsModule.php:42` |
| `workforce_discipline` | **preview** | `app/Modules/Workforce/Discipline/WorkforceDisciplineModule.php:49` |
| `logistics_shipments` | available | `app/Modules/Logistics/Shipments/ShipmentsModule.php:66` |
| `logistics_tracking`, `logistics_fleet`, `logistics_analytics` | preview (unchanged) | `app/Modules/Logistics/*/…Module.php:30-31` |

`available` = the status every one of them already had by default : no commercial change for them. Only Discipline changes
(declared non-sellable, as `PRODUCT-COMPLETION-CC1-2026-12-16.md` « Discipline (jamais proposé) »). **To confirm by the
architect** : `workforce_incidents` (no price in base, `contact_sales`) kept `available`.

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

## Not verified

- Full PHP suite green in one run : the 6 fixed tests were rerun separately ; Adr853 needs a full vendor copy (CI).
- The 61 reference specs ran before the 6 test-fixture edits and the i18n label (no runtime impact on Company screens).
- MySQL : PHP tests run on sqlite ; MySQL only through the recipe clone.
