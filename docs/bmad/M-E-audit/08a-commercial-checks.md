# M-E.2: commercial checks on the recipe clone (CM-02 / CM-03 priority)

Clone `leezr_recipe_md1` (fictitious data), server 127.0.0.1:8983, code at `8d0c29e1`. Write checks run inside a
transaction that is rolled back.

## CM-02: public signup catalogue and preview modules

**Fact.** `GET /api/public/addons?plan=…&jobdomain=logistique` (`PublicAddonController.php:40-92`) returns the
following.

| Plan | Preview modules offered | Shown at 0 € |
|---|---|---|
| starter | `logistics_tracking` 29 € | `workforce_contract`, `workforce_signature` |
| pro | tracking 29 €, `logistics_fleet` (per employee, 10 included then 0.80 €) | idem |
| business | tracking, fleet, `logistics_analytics` 19 € | idem |

`workforce` and `workforce_payroll` show a per-employee price (`seat_pricing`), for example « 5 included, then 3 € ».

The catalogue filters on:
- the module type;
- the JobDomain defaults;
- `minPlan`;
- `compatibleJobdomains`;
- global enablement;
- `addon_pricing`.

It does **not** apply the commercial authority (`ModuleCommercialPolicy::statusFor` / `SELLABLE_STATUSES`) that
`ModuleActivationEngine::enableRefusal` uses (`ModuleActivationEngine.php:44-58`, ADR-732).

**Fact.** At signup, `RegisterCompanyUseCase.php:117-119` calls `ModuleActivationEngine::enable()` for each chosen
add-on and ignores the result. On the clone, company #1:
- `logistics_tracking`: refused, `not_commercialisable`;
- `logistics_fleet`: refused, `not_commercialisable`;
- `workforce_contract`: enabled.

**Fact: no unjustified charge.**
- Add-on billing is created only by `AddonBillingListener` on the `ModuleEnabled` event
  (`app/Core/Billing/Listeners/AddonBillingListener.php:43-109`), and nothing is created when the amount is ≤ 0
  (lines 70-71).
- Measured: add-on subscriptions for company #1 stayed at 1 → 1 after the refused attempts.
- With a trial, the first invoice is the canonical renewal (`RegisterCompanyUseCase`, comment at line ~205), so a
  refused module is never invoiced.

**Consequences for the user:**
- The signup summary (`register/index.vue:327-383`, `addonsTotalPrice` / `totalMonthlyPrice`) adds 29 € (or 19 €) for
  a module the company will not get.
- The company is never told it was refused.

**Classification:** P1, commercial incoherence and misleading display. Not P0, because no money is taken.

**Recommendation (M-F):**
- the public catalogue reuses the commercial authority (one shared filter with `enableRefusal`);
- signup reports any refusal instead of ignoring it.

## CM-03: ADR-821, shown « Inclus » but billed (reproduced, already pending with the owner)

**Fact, clone, company #5 (beta-services, pro).**
- The JobDomain's `default_modules` are `workforce`, `workforce_planning` and `workforce_payroll`.
- `ModuleCatalogReadModel::forCompany` returns `is_included = true` and `display_state = included` for planning, leave
  and payroll.
- Yet `company_addon_subscriptions` has two active rows since 2026-10-20: `workforce_planning` at 2,900 and
  `workforce_leave` at 1,900. Leave is active only as a dependency of payroll (`reason = required`).

**Fact: renewal bills them.** `RenewalQuote.php:191-195` adds one invoice line per active add-on subscription. It does
not check whether the module is shown as included.

**Extent on the DEV database:**
- one row (company #5) whose subscribed module is a JobDomain default, plus its leave dependency;
- fictitious, with no payment recorded.

**Status.** This is not new. Commercial decision note H5.2 (`docs/bmad/decision-commerciale-962-h52.md`, 2026-12-09,
case #5) already documented it, with three readings of the ADR-821 « historical right »:
1. acquired advantage;
2. temporary compatibility;
3. resolution anomaly.

The decision is still the owner's. The note also holds a read-only PROD query for the owner to run. Kept at **P1,
pending owner decision**. Not reclassified as a new P0, because it is already documented, limited to fictitious data
on DEV, and has no payment recorded.

## Paid dependency: information and consent

**Fact, interface.**
- `company/modules/index.vue:61-74, 420-453` (ADR-807) computes the closure of requirements that are not yet active.
- It opens a quote dialog (`fetchQuote([module, ...missing])`) that lists each dependency that activation will add and
  bill, before confirmation.

**Fact, API.** `PUT /api/company/modules/{key}/enable` (`CompanyModuleController.php:71-108`):
- serialises paid activations (`spendLock`);
- computes the amount actually invoiced, dependencies included (`DeferredPaymentPolicy::moduleActivationExposure`);
- for a paid activation, requires `billing.manage` (ADR-964.5) and the payment gate (`PaidActivationGate`);
- does **not** require any acknowledgement of the quoted amount, such as an amount or quote id echoed back.

**Finding, P2.** Explicit consent is enforced by the interface only. A member with `billing.manage` who calls the API
directly activates and pays for the dependencies without the quote. The actor is authorised to spend, so this is no
escalation.

**Recommendation (M-F):**
- the activation carries the quoted total (or a quote id);
- the server refuses it when the amount differs, the existing pattern of a « settle » confirmation.

## CM-01: per-employee price shown, never billed (confirmed, already pending with the owner)

**Fact, display.** On the clone, `/api/public/addons` returns `seat_pricing` for `workforce` and `workforce_payroll`
(for example starter: 5 included, then 3 € and 5 €), with `price` = 0.

**Fact, billing.**
- `ModuleQuoteCalculator::computeAmount` (`ModuleQuoteCalculator.php:157`: « Other models return 0 (future: per_seat,
  usage, tiered) »).
- `AddonBillingListener` stops at an amount ≤ 0 (lines 70-71).
- Nothing counts seats in renewal or `BillingRun`.

**Status.** Same as H5.2 « Tarifs par salarié jamais facturés »: owner decision 1bis is open (implement seat billing,
switch to a flat price, or present the modules as included). P1. No claim is certain; the read-only PROD query is in
the note.

## Summary of the commercial checks

| Check | Result | Priority |
|---|---|---|
| Signup with a preview module | Shown and priced at signup; activation refused silently; **no charge** | P1 (misleading display) |
| Refused activation | Refused `not_commercialisable`, no subscription | — (correct) |
| First invoice | Canonical renewal after trial; refused modules never invoiced | — (correct) |
| Shown « Inclus » | Billed at renewal (#5); known in H5.2, owner decision open | P1 (owner decision) |
| Dependency required | Activated and billed with the module; quoted in the UI | — (correct) |
| Paid dependency consent | UI quote only; API needs no acknowledgement | P2 |
| Per-employee price | Shown, never billed; owner decision 1bis open | P1 (owner decision) |

No new P0: nothing takes money that was not shown, except the already documented case #5 (fictitious, no payment).
