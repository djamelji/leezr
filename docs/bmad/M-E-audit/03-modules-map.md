# M-E deliverable 3: modules map and commercial coherence (axis 6)

**Reference SHA:** `8d0c29e1`. **Nature:** read-only audit.

**Sources:**
- manifests, read through `ModuleRegistry::definitions()`;
- the authorities: `app/Core/Modules/{ModuleManifest,ModuleCommercialPolicy,EntitlementResolver,ModuleDisplayStateResolver,ModuleActivationEngine,ModuleCatalogReadModel}.php`, `app/Core/Plans/PlanRegistry.php` and `database/seeders/ModuleProductConfigSeeder.php`;
- read-only tinker queries on the local DEV MySQL database, marked **[DB]**: `platform_modules` rows, and entitlement and display state for a logistique company (#4, pro, FR) and a `beta-services` company (#5, pro, FR).

**Facts and hypotheses:**
- **Fact**: shown by a cited file or line, or by a [DB] query.
- **Hypothesis**: an inference that was not reproduced. It is labelled as such.

---

## 1. The rules (facts)

**Type**
- `core` modules: always entitled and shown as `INCLUDED` (`EntitlementResolver.php:38-41`, `ModuleDisplayStateResolver.php` step 3).
- `addon` modules: these are business modules.

**Commercial authority (ADR-732)**
- A module is purchasable only if **all** of these hold (`ModuleCommercialPolicy.php:46-71`):
  - `commercialStatus === 'available'`;
  - `is_listed`, `is_sellable` and `addon_pricing` are set;
  - the company's JobDomain is compatible.
- `ModuleActivationEngine::enableRefusal` (`ModuleActivationEngine.php:45-60`) refuses a priced module whose status is not sellable.

**Entitlement** (`EntitlementResolver.php:30-111`), checked in this order:
- core;
- `min_plan`;
- `compatibleJobdomains`;
- the JobDomain `default_modules` (ADR-821: a **priced** default is not granted unless the company already has a `CompanyModule` row);
- a transitive dependency of a default;
- a priced module with no `CompanyAddonSubscription` row is **entitled** (ADR-734 "preserve");
- otherwise `not_available`, shown as `CONTACT_SALES`.

**Billing**
- `AddonBillingListener` (on `ModuleEnabled`) bills `ModuleQuoteCalculator::computeAmount`.
- `computeAmount` knows only `flat` and `plan_flat`. Every other model returns **0** (`ModuleQuoteCalculator.php:153-167`), and no subscription is created when the amount is 0 (`AddonBillingListener.php:70-72`).

**Plans** (`PlanRegistry.php:34-95`)
- starter 0 €, pro 29 €, business 79 €.
- **No plan includes any module.** Modules are included only by JobDomain defaults (ADR-821 §1: "Plan = commercial rights, read from the module").
- The plan feature labels say "the business tools included in your plan" (ADR-962.31).

---

## 2. Modules table (company scope)

Abbreviations:
- **st.** = `commercialStatus`;
- **compat** = `compatibleJobdomains` (`null` = every JobDomain);
- **[DB] pricing** = `platform_modules.addon_pricing` plus `is_listed`/`is_sellable` (L/S);
- **state L4 / B5** = display state for logistique company #4 and `beta-services` company #5.

| key | type | surface | st. | compat | requires | min plan | [DB] pricing (L/S) | nav entries (route names) | state L4 / B5 |
|---|---|---|---|---|---|---|---|---|---|
| core.dashboard | core | structure | available | null | – | – | null (0/0) | home | included |
| core.members | core | structure | available | null | – | – | null | company-people | included |
| core.settings | core | structure | available | null | – | – | null | company-profile, company-data, company-catalogs, my-space, account-settings | included |
| core.roles | core | structure | available | null | – | – | null | company-roles | included |
| core.documents | core | structure | available | null | – | – | null | company-documents (settings, todo) | included |
| core.workflows | core | structure | available | null | – | – | null | – | included |
| core.billing | core | structure | available | null | – | – | null | company-billing | included |
| core.modules | core | structure | available | null | – | – | null | company-modules | included |
| core.audit | core | structure | available | null | – | – | null | company-audit | included |
| core.jobdomain / theme / support / notifications / documentation | core | – | available | null | – | – | null | – | included |
| **workforce** | addon | hr | available | null | – | – | **per_seat employees**: 5/15/50 included, then 3/2/1 € (1/1) | people, hiring, cockpit, communications, contracts, time, organization, requirements, settings | available / included |
| workforce_planning | addon | hr | available | null | workforce | – | flat 29 € (1/1) | planning, planning-library | available / included |
| workforce_leave | addon | hr | available | null | workforce | – | flat 19 € (1/1) | leave, leave config | available / **included (via payroll dependency) while billed** |
| workforce_payroll | addon | hr | available | null | workforce, **workforce_leave** | – | **per_seat employees**: 5/15/50, then 5/3/2 € (1/1) | payroll | available / included |
| workforce_documents | addon | hr | available | null | workforce | – | flat 9 € (1/1) | (route only) | available / available |
| workforce_contract | addon | hr | available | null | workforce, workforce_documents | – | `{"pricing_model":"internal"}` (**0/0**) | documents templates tab | available (free) / available |
| workforce_signature | addon | hr | available | null | workforce, workforce_documents | – | `{"monthly_cents":0}` (non-standard shape, **0/0**) | workforce settings › signature | available (free) / available |
| workforce_referral | addon | hr | available | null | workforce | – | **null (0/0)** | referrals, my-referrals, referral settings | **contact_sales** / contact_sales |
| workforce_incidents | addon | hr | available | null | workforce | – | **null (0/0)** | – | **contact_sales** / contact_sales |
| workforce_discipline | addon | hr | available | null | workforce, workforce_incidents | – | **null (0/0)** | discipline, discipline settings | **contact_sales** / contact_sales |
| **logistics_shipments** | addon (sector) | operations | available | [logistique] | – (but see D-06 in `04-universality-audit.md`) | – | null (0/0) | shipments, my-deliveries | **included** (JobDomain default) / hidden (incompatible) |
| logistics_tracking | addon (sector) | operations | **preview** | [logistique] | logistics_shipments | – | flat 29 € (**1/1**) | **none**: manifest only, no code (`app/Modules/Logistics/Tracking/TrackingModule.php`) | hidden from catalogue (`ModuleCatalogReadModel.php:74-80`); entitlement says entitled (source `addon`) |
| logistics_fleet | addon (sector) | operations | **preview** | [logistique] | logistics_shipments | pro | per_seat **users**: 5/10/25, then 1/0.8/0.6 € (**1/1**) | none (`Fleet/FleetModule.php:15-29`) | hidden; entitled (source `addon`) |
| logistics_analytics | addon (sector) | operations | **preview** | [logistique] | logistics_shipments | business | plan_flat 49/29/19 € (**1/1**) | none | hidden; `plan_required` on pro |

**Admin-scope modules** (not sold to companies; 28 in total, listed for completeness): `payments.stripe` (addon) and 27 `platform.*` modules (internal/platform). The only declared requirement among them is `platform.activity → platform.audit`.

**Maturity hints**
- Three modules are manifest-only shells: Tracking, Fleet and Analytics. They have 0 permissions, 0 routes and 0 nav entries, and are `commercialStatus: 'preview'` (ADR-732).
- They are hidden from catalogues of companies that do not have them (ADR-818, `ModuleCatalogReadModel.php:74-80`).
- They are still priced, listed and sellable in the database [DB].
- Every module is `is_enabled_globally=1` [DB]. No module is globally disabled.

---

## 3. Dependency graph

```mermaid
graph LR
  subgraph Core["Core (type core, always included)"]
    CM[core.members]:::core
    CD[core.documents]:::core
    CB[core.billing]:::core
    CO[core.* others]:::core
  end
  subgraph Workforce["Workforce (universal, addon)"]
    W[workforce<br/>per-seat, never billed]
    WP[workforce_planning 29€]
    WL[workforce_leave 19€]
    WPay[workforce_payroll<br/>per-seat, never billed]
    WD[workforce_documents 9€]
    WC[workforce_contract<br/>internal, 0€]
    WS[workforce_signature<br/>0€]
    WR[workforce_referral<br/>no price: contact sales]
    WI[workforce_incidents<br/>no price: contact sales]
    WDis[workforce_discipline<br/>no price: contact sales]
  end
  subgraph Logistics["Logistics (sector, compat logistique)"]
    LS[logistics_shipments<br/>JobDomain default, free]
    LT[logistics_tracking<br/>PREVIEW, 29€ in DB]
    LF[logistics_fleet<br/>PREVIEW, min pro]
    LA[logistics_analytics<br/>PREVIEW, min business]
  end
  WP --> W
  WL --> W
  WPay --> W
  WPay --> WL
  WD --> W
  WC --> W
  WC --> WD
  WS --> W
  WS --> WD
  WR --> W
  WI --> W
  WDis --> W
  WDis --> WI
  LT --> LS
  LF --> LS
  LA --> LS
  LS -. undeclared code dependency .-> WD
  LS -. undeclared code dependency .-> W
  classDef core fill:#eef,stroke:#88a
```

**Dependency handling (facts)**
- There is one resolver, `ModuleDependencyResolver`, which is transitive and refuses cycles and unknown keys (ADR-821 §2, `ModuleActivationEngine.php:101-107`).
- `enable()` cascades the requirements with reason `required`. Each one must be entitled, otherwise it is refused with `dependency_unavailable` (`ModuleActivationEngine.php:108-137`).
- Disabling a required module is refused unless the cascade is explicit (ADR-821 §3).
- `JobdomainGate::assignToCompany` expands the transitive requirements of the defaults. It activates them **without** an entitlement or commercial check (`JobdomainGate.php:118-170`). This is by design: the JobDomain start-up.

---

## 4. Plan and commercial coherence findings

| id | finding | evidence | impact | prio |
|---|---|---|---|---|
| **CM-01** | **Per-employee prices are shown but never billed.** `workforce` and `workforce_payroll` are listed and sellable at per-seat prices in PROD config. `computeAmount` returns 0 for `per_seat`, so no subscription or invoice is created; they are free in practice. `logistics_fleet` has the same model on users (preview). | `ModuleProductConfigSeeder.php:81-122`; `ModuleQuoteCalculator.php:153-167`; `AddonBillingListener.php:70-72`; `PublicAddonController.php:91, 104-112` (signup shows "N included, then X €"). [DB] public catalogue: `workforce=0(seat)`, `workforce_payroll=0(seat)`. Owner decision pending (`decision-commerciale-962-h52.md` question 1bis; no later ADR found in `04-decisions.md` up to line 38885). | Revenue displayed but not collected, and the screen contradicts the invoice. Not a certain claim against customers (see the note). | **P1** |
| **CM-02** | **The public signup catalogue offers modules that cannot be sold.** `GET /api/public/addons` filters only on type, JobDomain defaults, `min_plan`, compatibility, `is_enabled_globally` and `addon_pricing != null`. It **does not** call `ModuleCommercialPolicy`, so it ignores `commercialStatus`, `is_listed` and `is_sellable`. | `PublicAddonController.php:40-92`. [DB] (logistique, pro): `logistics_tracking=29€`, `logistics_fleet=0(seat)`, `workforce_contract=0`, `workforce_signature=0`; on business also `logistics_analytics=19€`. Signup then calls `ModuleActivationEngine::enable` for each selected key and **ignores the result** (`RegisterCompanyUseCase.php:117-119`). `PricingEngine::forRegistration` quotes the same keys (`PublicPlanController.php:134-140`). | (a) Preview modules Tracking, Fleet and Analytics are shown at signup with a price. If chosen, the activation is refused silently (`not_commercialisable`), while the registration quote included the price. **Hypothesis**, not run end to end: is a first invoice issued for it? (b) Internal modules (`workforce_contract`, `workforce_signature`, `is_listed=0`) appear as "0 €" options and are activated for free. This contradicts ADR-732 ("one server authority"). | **P1** |
| **CM-03** | **ADR-821 "historical right": shown as "Included" but billed.** Once a priced JobDomain default is active, `CompanyModule` exists, so `$paidOption` is false and the source becomes `jobdomain`, shown as `INCLUDED`. The same applies to a priced **dependency** of a default (`jobdomain_dependency`). | `EntitlementResolver.php:63-75`; `ModuleDisplayStateResolver.php` step 5. [DB] company #5 (`beta-services`): `workforce_planning` and `workforce_leave` are shown `included` **and** have active subscriptions (2900 and 1900 cents, `deactivated_at=null`). `workforce_leave` is "included" only as a dependency of `workforce_payroll`. Documented as case #5 in `decision-commerciale-962-h52.md`. | The customer is billed for what the screen calls included. The right sustains itself (activation creates the row that creates the right). Owner decision pending (readings 1, 2 or 3). | **P1** |
| **CM-04** | **Three "available" modules cannot be subscribed to by anyone.** `workforce_referral`, `workforce_incidents` and `workforce_discipline` have no `addon_pricing` and are in no JobDomain `default_modules`, so they are `not_available` and shown as `CONTACT_SALES` for every company. | [DB] states L4 and B5 = `contact_sales`, `blockReason=not_offered`. No price in `ModuleProductConfigSeeder.php` (its CONFIG has no entry for them). [DB] 0 companies have them active. ADR-822 already flagged referral "presented as included while its HR dependency is paid". | Delivered features (with routes, nav entries and permissions) cannot be bought. Self-service is impossible, and there is no "contact sales" flow to evidence. | **P1** |
| CM-05 | **Malformed or "internal" pricing makes modules free by accident.** `workforce_contract` has `{"pricing_model":"internal"}` and `workforce_signature` has `{"monthly_cents":0}` (not the `pricing_model/pricing_params` shape). Both are non-null, so EntitlementResolver gate 5 makes them entitled (source `addon`) for every company, with amount 0. | [DB] `platform_modules`; `EntitlementResolver.php:90-103`; `ModuleQuoteCalculator.php:160-166`. ADR-652 (signature: deliberate 0 € DEV test price) per `decision-commerciale-962-h52.md` case #1. | Hidden from purchase (`not_offered`) but activatable for free. Under CM-02 they are offered at signup. The intent (included? paid?) is undeclared. | P2 |
| CM-06 | **Preview modules are entitled.** For logistique companies, `logistics_tracking` and `logistics_fleet` return `entitled=true, source=addon` (priced, no subscription). Only the activation engine and the catalogue filter apply `commercialStatus`. | [DB] company #4; `EntitlementResolver.php` (no status check) versus `ModuleCommercialPolicy` "does NOT touch EntitlementResolver" (`ModuleCommercialPolicy.php:17-18`). | Defence in depth only (they ship no code). Any future path that trusts `entitled` (for example a Platform grant) would open an empty shell. | P3 |
| CM-07 | **Preview modules are still priced, listed and sellable in the database.** Tracking (29 €), Fleet (per seat) and Analytics (plan_flat) have `is_listed=1, is_sellable=1`. The display name "Fleet Management: Manage vehicles, drivers and maintenance schedules" describes a module with no code. | `ModuleProductConfigSeeder.php:47-79` (seeded in PROD); [DB]. | This feeds CM-02. The Platform catalogue reads as if they were sellable. | P2 |
| CM-08 | **A paid dependency is forced.** `workforce_payroll` requires `workforce_leave` (19 €), so buying payroll adds a paid leave subscription through the cascade. Each cascaded module goes through `AddonBillingListener` on `ModuleEnabled`. | Manifest requirements (§2); `ModuleActivationEngine.php:157-170`. **Hypothesis:** the activation preview (ADR-821 §3 "achats") shows it before confirmation; not re-verified in the browser here. | Pricing transparency. | P2 |
| CM-09 | **The plans include no module, but the plan copy suggests they do.** The plan labels say "Essential features and the business tools included in your plan". In fact, "included" comes only from the JobDomain (`logistics_shipments`), and all Workforce modules are options on every plan. Analytics' business-only `min_plan` is the only plan lever. | `PlanRegistry.php:38-90`; ADR-962.31 (wording "owner to validate"). | Plan differentiation is storage, members and support only. Starter limits members to 5, while Workforce per-seat "included" quotas (5/15/50) are a separate, unbilled notion (CM-01). | P2 |
| CM-10 | **JobDomain start-up bypasses commercial checks.** `assignToCompany` activates `default_modules` directly. For a Platform-created JobDomain with paid Workforce defaults (`beta-services`: workforce, planning, payroll), the result depends on the path: direct assignment gives no subscription, while the E2E recipe through `enable()` gives billed subscriptions. In both cases CM-03 then shows them as "Included". | `JobdomainGate.php:118-170`; `decision-commerciale-962-h52.md` case #5 (recipe path). [DB] B5 subscriptions exist for planning and leave only (not workforce or payroll, which are per-seat and so 0). | Inconsistent outcome depending on the start-up path. | P2 |
| CM-11 | **No module is gated to a JobDomain other than logistique, and no sector module exists for other trades.** Every non-logistics company sees the Workforce options only. | §2 compat column. | Expected at this stage ("Logistics Only", ADR-818). Listed for the M-F roadmap. | P3 |

**Note on CM-01/CM-03 (facts versus decisions).**
- The amounts that would be "contractually expected" depend on PROD headcount and contracts. `decision-commerciale-962-h52.md` explicitly says they are **not a certain claim**.
- Nothing here recommends retroactive billing.
- The owner still has to decide between:
  - (a) implementing per-seat billing;
  - (b) a flat price;
  - (c) "included".
- The owner also has to choose a reading of ADR-821's historical right.

---

## 5. Recommendations (for M-F, owner and ChatGPT arbitration)

1. **One commercial authority everywhere (CM-02, CM-05, CM-06, CM-07).**
   - `PublicAddonController::index` and `RegisterCompanyUseCase` should use `ModuleCommercialPolicy::isPurchasable` (with a transient company: JobDomain, plan, market).
   - Signup should **surface** activation refusals instead of ignoring them.
   - Normalise the `addon_pricing` shapes. Add an explicit `pricing_model: 'included' | 'internal'` that `EntitlementResolver` treats as "not an option".
   - Unlist the preview modules in the database, or keep them listed but never priced.
2. **Decide per-seat (CM-01)** before any new sale of Workforce or Payroll. Until then, the display should say "free during launch", or the modules should be unlisted. ADR-951 already says "0 € today is not free forever".
3. **Decide the ADR-821 reading (CM-03).** The display should then follow `is_subscribed` first: "Souscrit" whenever an active `CompanyAddonSubscription` exists, whatever the entitlement source.
4. **Give referral, incidents and discipline a commercial status (CM-04):** a price, inclusion in a plan or JobDomain, or `beta` / `internal`, so that "available" means buyable.
5. **Declare the real dependencies (D-06):** `logistics_shipments` should require workforce, or the code paths that read Workforce data should be made optional.
6. **Plans:** either include modules in plans (a `plan.modules` list read by `EntitlementResolver` gate 4), or change the plan copy so it no longer suggests that business tools are plan-included (CM-09).
