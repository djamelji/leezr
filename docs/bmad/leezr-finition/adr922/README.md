# ADR-922 — From validated rule to effective control (operational compliance configuration)

Chain : validated legal rule → operational parameter → reference configuration of the trade → inherited by the company
(dated engine, no copy) → control applied by the module → updated at the effective date of a new validated rule.

## Inventory and what was finished

| Provision (referential) | Operational parameter | Control in the software | Before | Now |
|---|---|---|---|---|
| daily / weekly rest, daily / weekly max, breaks (workforce) | WorkforceRuleResolver | Planning (ShiftRuleValidator, PlanningComplianceEngine), time tracking (WorkTimeComplianceChecker) | wired | **proved** (rest 12 h refused / accepted around its date) |
| overtime premiums (workforce_payroll / overtime_premium) | overtime scale of the counting engine | Payroll (TimeCountingEngine, C4 valuation) | **not read** (engine read `overtime_scale` only) | translated in CountingRules (single reader), validated only |
| trial period | contract probation end | Contract creation : prepared when the text gives one duration, refused beyond the maximum | none | wired |
| minimum wage by coefficient (salary_minimum.*) | minimum per hour of the coefficient (sub-sector, category) | Contract creation : refused below the minimum | none | wired (validated tables only) |
| family-event leave (exceptional_leave) | right in days by category / seniority | Absence request : refused beyond the right / below seniority | copy in metadata only | wired, read at the date (follows amendments) |
| classification | functions | Organisation (created at signup, inherited updates — ADR-921) | wired | unchanged |
| notice | duration by seniority | End of contract : **information only** (no control) | none | shown |
| paid leave (annual_leave) | accrual entitlement | Leave accrual | none | **to decide** : the convention counts in working days (6/week), the counter in worked days (5/week) — conversion is a decision, not applied |
| conventional contributions (mutuelle, prévoyance), seniority bonus | — | Payroll | none | **not wired** : payroll consumption needs its own GO (ADR-917) |

## Where it is shown

- Platform › Catalogue › Métiers › [trade] › Configuration automatique › **Configuration fournie aux sociétés** : every
  parameter with value, origin (law / convention / default), state (applied / to verify / to decide / not provided) and
  the control that uses it — per convention, category, sub-sector (`platform-reference-configuration.jpg`).
- Company › Paramètres RH › Convention › **Votre configuration de conformité** : the same, for the company, per
  establishment / category (`company-compliance-configuration.jpg`). « Conformité non garantie » is said whenever a
  parameter is to verify or to decide.

## Tests

`tests/Feature/Adr922OperationalComplianceTest.php` (rest enforced + updated at date, overtime scale validated-only,
trial prepared / bounded, minimum wage control, unvalidated table controls nothing, family leave bounded + follows an
amendment, trade configuration = company configuration with honest statuses) ; E2E `adr921-self-maintaining-jobdomain`.
