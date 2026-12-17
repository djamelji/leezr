# INTEG-COMFIX-BILLSEAT — integration of COM-FIX-01 and BILL-SEAT-01

Branch `integ/comfix-billseat` = `origin/fix/com-fix-01` (8c6c37b11) + merge of `origin/fix/bill-seat-01` (b25650b58),
then the fix below. GO from ChatGPT (product pilot). Neither source branch is modified.

## 1. What broke

The two branches merge without a textual conflict, but the result is broken:

- COM-FIX-01 replaced the commercial check in `ModuleActivationEngine::enableRefusal()` with
  `ModuleCommercialPolicy::saleRefusal()` and removed the local `$pm = PlatformModule::where('key', $key)->first()`.
- BILL-SEAT-01 added a price gate on the next lines that still reads `$pm` (`$kpm = $k === $key ? $pm : …`).
- Result: `ErrorException: Undefined variable $pm` (ModuleActivationEngine.php:62) on **every** module activation
  (UI, quote/consent, scheduled activation, Platform, signup), per seat or not.

Proof: `tests/Feature/IntegComfixBillseatTest.php` fails **6/6** on the raw merge (36ec1f6d2, `Undefined variable $pm`)
and passes **6/6** after the fix.

## 2. The fix: one canonical price path

The reference fix on `leezr-one/r2.4-prep` (ac4d9e20c) re-introduced a lookup in the engine
(`$kpm = PlatformModule::where('key', $k)->first()`). We did not keep it. Pricing logic now goes through one path only:

- **Price authority (unchanged):** `ModuleCommercialPolicy::priceDetermined()` → `ModuleQuoteCalculator::determinable()`.
  `blockReason()` (catalogue, signup), `SignupOffer`, the quote and the per-seat contract (`SeatBilling` /
  `ModuleQuoteCalculator::perSeat`) already use this rule.
- **New `ModuleCommercialPolicy::pricingRefusal(Company, key): ?array {reason, module}`:** the price side of
  `saleRefusal()`, with the same perimeter. It covers the module and every transitive requirement the activation would
  bring along, each only when it is not active yet (acquired rights stay untouched). The method owns the traversal and
  loads the `PlatformModule`s in one `whereIn` query.
- **`ModuleActivationEngine::enableRefusal()`** now only calls `pricingRefusal()` and maps it to the existing
  `pricing_undetermined` response, naming the module concerned. The engine no longer holds any `PlatformModule` lookup
  or pricing logic.

The behaviour matches BILL-SEAT-01's gate: the same modules are checked, under the same conditions, with the same
reason code.

## 3. Cascade rule (confirmed by ChatGPT)

Workforce is now a per-seat add-on paid ahead. Its deactivation therefore follows the add-on policy
(`addon_deactivation_timing = end_of_period`): `ModuleLifecycle::deactivate()` schedules a `DEACTIVATE / END_OF_PERIOD`
intent. The intent carries the cascade the admin confirmed (`cascade=true`, `dependents=[Incidents, Discipline, …]`).

- **Until the deactivation takes effect:** the dependents stay operational, within the rights already held. No sale
  happens and nothing is renewed past the date (`deactivated_at = effective_at` on the paid add-ons).
- **When it takes effect** (`modules:execute-due`): Workforce and its confirmed dependents are switched off. They are
  operationally suspended (module gate → 403 on writes), and nothing is lost:
  - **data:** business rows are kept; the module is `archived`, and its declared historical read stays open;
  - **configuration:** `company_modules.config_json` is kept;
  - **acquired rights:** `holdsRight` is true and `activationRefusal` is null, so the module can be reactivated without
    any sale.
- **Cancellation during the grace period** (enable on the pending module, P3-a): the intent is cancelled, the add-on
  is renewed again, and nothing is billed a second time.

The code already expressed this rule (ModuleLifecycle, ModuleHistoryAccess, holdsRight). The integration only had to
make the tests state it.

## 4. Changed assertions (COM-FIX-01)

The only change is in `tests/Feature/ComFix01CommercialExposureTest::test_buying_workforce_through_the_company_endpoint_switches_on_the_granted_preview_modules_at_once`,
in its last block:

| | Assertion |
|---|---|
| **Before** | after `PUT /api/modules/workforce/disable {cascade:true}`, `workforce`, `workforce_incidents` and `workforce_discipline` are **inactive immediately** |
| **After** | the response schedules the cascade (`scheduled.cascade = true`, `scheduled.dependents = [incidents, discipline]`); all three stay **active** until the effective date; after `travelTo(effective_at + 1 min)` and `ModuleLifecycle::executeDue()`, all three are **inactive** (the original final assertion is unchanged) |

**Justification:** before the merge, Workforce had no per-seat contract on COM-FIX-01, so its deactivation was
immediate. With BILL-SEAT-01 it is a paid add-on, and the confirmed rule says its deactivation and the cascade take
effect at the end of the period. The test is not weakened: it still proves the cascade switches off all three modules,
and it now also proves they stay operational until the effective date.

No other COM-FIX-01 or BILL-SEAT-01 assertion was changed. `test_re_enabling_workforce_never_switches_back_on_incidents_the_admin_switched_off`
passes unchanged. On the merge, its re-enable now goes through the cancellation path (P3-a), and Incidents stays off.

New tests, in `tests/Feature/IntegComfixBillseatTest.php`:

- per-seat activation (Workforce, per-seat contract recorded);
- flat activation (Planning) that brings along its per-seat requirement;
- an undetermined per-seat requirement refuses the activation and names the requirement;
- an active requirement is never priced again;
- the full cascade rule: operational before the date; suspended after it; data, configuration and rights kept;
  history readable; writes refused;
- cancellation during the grace period keeps everything running.

## 5. Gates (sqlite)

- Targeted (ComFix01, BillSeat01, ModuleActivation, ModuleLifecycle, IntegComfix, Entitlement, ModuleQuote,
  SpendIntent): all green, 2019 assertions.
- `--filter 'Invariant|Architecture|Boundary'`: 6 passed (3877 assertions).
- Full sqlite suite (run to completion): **OK — 6783 tests, 154333 assertions, 8 skipped, 0 failure** (16 min 34 s).
- Node: `pnpm test:js` 137/137; `pnpm lint:undef` clean; pint clean on the changed files.

## 6. MySQL recipe (fresh reference clone)

`scripts/recipe/reference-env.sh --clone=leezr_recipe_integ_cb` (built from an empty base by this checkout, schema
75bb6e48…), then `system:sync --force`. All steps go through the real HTTP routes (full middleware stack) as the owner
of company 1 (Leezr Logistics, pro, period ending 2027-01-31), using the recipe clock. Probe and raw outputs are in
`evidence/`.

| Step | Evidence |
|---|---|
| Fixture | profile `logistique` grants Incidents + Discipline. The historical Workforce (no contract) is switched off through the route; immediate, as expected for an unbilled module (ev-01) |
| Per-seat activation + consent | quote `per_seat`, total 0 (7 employees ≤ 15 included); enable without hash → **409 quote_required**; with hash → **200**. Contract recorded: `per_seat, included 15, unit 200, billed_quantity 7` (ev-02) |
| Dependents | Incidents / Discipline: `saleRefusal = null`, enable **200** with no sale (profile grant) (ev-03) |
| Flat activation + consent | Planning: quote 2900 flat, 409 then 200, add-on 2900 (ev-04) |
| Operational write | 10 hires (17 employees), `POST /api/workforce/work-incidents` → **201** (ev-05) |
| Scheduled deactivation + **settleBeforeGrace** | `PUT disable {cascade}` → `end_of_period`, effective 2027-01-31T23:59:59, dependents [discipline, incidents, planning]. Seats settled before the grace: invoice line **qty 2, 146 cts** (prorated), `billed_quantity 17`, add-ons `deactivated_at = effective_at`. All 4 modules **still active** (ev-06) |
| Cancellation (reactivation during the grace) | enable → intent **cancelled**, `deactivated_at` null, **no new invoice line** (ev-07) |
| Re-scheduling | new intent; the seats are not billed again (still one line, 146) (ev-08) |
| During the grace | `POST work-incident` → **201** (ev-09); at 2027-01-31T23:00, `modules:execute-due` → `nothing due`, all active (ev-10a) |
| Effective date passed | at 2027-02-01T00:05, `modules:execute-due` → **executed=1** (ev-10) |
| Suspension without loss | Workforce / Incidents / Discipline / Planning **inactive**; incident rows **2 kept**; `config_json` **kept**; Incidents `archived`, Discipline `never_used`; `holdsRight` true and `activationRefusal` null for both; `POST work-incident` → **403**; `GET work-incidents` passes the gate (history read, 422 = missing filter, not 403) (ev-11) |

The clone was dropped with `scripts/recipe/drop-clone.sh` at the end.

## 7. Finding outside this integration (to be ruled on by ChatGPT)

After Workforce's paid period ends, buying it again through `PUT /api/modules/workforce/enable` is refused with
**422 `addon_inactive`** (ev-11, last line). The cause is `EntitlementResolver` Gate 5 (ADR-734): an add-on whose only
commercial rows are deactivated is cut. This gate is the same on `origin/dev`, on both source branches and on the
merge-base, so it is not introduced by this integration. It affects every paid add-on that is cancelled at the end of
its period. It was not changed here: it is a commercial rule that ChatGPT has to rule on.
