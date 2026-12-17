# MF-7 — Settings, setup assistant and legal framework: framing (preparation only)

Status: **prepared, not authorised**. Docs only, no product code. GO DEV per lot through ChatGPT; regulatory and money
policies stay with the owner. **No data migration is proposed anywhere in this lot: only guards, read-only audits and
tests.** Existing rows (rule versions, invoices, policy) are never rewritten.
Base checked: `origin/design/product-completion` @ `52121e15` (2026-12-16). Sources: `M-E-audit/01` §5–6, `11`
(R-028…R-037, R-044, R-101…R-115, R-157…R-160, OD-09/13/14), `12` §2 MF-7, `07` §6 (F-P01, F-P02, F-M0x, F-C0x),
`MF-surface-registry.md` (35 surfaces « À REFONDRE — MF-7 »). Every file:line was re-read on 2026-12-17; « H » = hypothesis.

## 1. Already covered elsewhere (stays closed)

| Item | Covered by | Evidence |
|---|---|---|
| R-034 « decrease included » | Already refused server-side and in the UI | `app/Modules/Platform/Billing/UseCases/UpdateBillingPolicyUseCase.php:38-39, 64-71`; `_SettingsBilling.vue:152-162`; `tests/Feature/PlatformBillingPolicyTest.php:272-302`. The audit overstated this part; the rest of R-034 is open (§2.3) |
| R-107 JobDomain change API | Refused once set (422) | `CompanyJobdomainController::update` (ADR-134 guard) |
| R-037 for contracts | SMIC check on the contract | `app/Modules/Workforce/Compliance/ContractCompliance.php:34`. The job-role default rate is still open |
| R-036 justification floor | Floor on the justification policy | `LeaveTypeController.php:199-210` (`assertFloor`). The entitlement floor is still open |
| One applicable convention (contract → establishment → company) | ADR-907 C2.1 | `f0de097b` |
| Legal base, Platform-created trade | MF-4 | `1add7e38`, `5b823214` |
| Access per job role for the assistant's « Rôles & accès » step | MF-5 | `9fafdbf4`, `d049279c` |

## 2. Open scope (verified on the base)

### 2.1 Legal values going live without review — R-030, R-031, R-101 (⛔ OD-13)

| Finding | Verified reference | What the code does today |
|---|---|---|
| R-030 law import | `routes/platform.php:542, 558` (`manage_markets` only); `app/Modules/Platform/Markets/Law/MarketLawSync.php:120-123` creates a **new dated version** `review_status = to_review`; `:52-53` then runs `RuleAutoValidator` when `regulatory.auto_apply` is on | No in-place edit (good). With `auto_apply` on (default everywhere except `APP_ENV=production`, `config/regulatory.php:6`), a version that passes the ADR-960 machine proofs is **validated by the system with no human** — that is the owner's ADR-960 decision (2026-12-09), which OD-13 (« four-eyes ») contradicts and must reconcile. With `auto_apply` off, the `to_review` version still **masks** the older validated one: `MarketRuleSet::applicable()` (`app/Core/Markets/MarketRuleSet.php:43-53`) returns the latest version whatever its status, so status-checking consumers fall back to « unusable » (feature goes inert) and non-checking ones read an unreviewed value (R-101) |
| R-031 social-model sync | `app/Modules/Platform/Markets/Law/SocialModelSync.php:106-122` (`forceFill` on the row with the same `effective_from`, unless a human reviewed it); scheduled daily 05:10 when `auto_apply` (`routes/console.php:22`) | Rewrites an existing version **in place** (value replaced, status reset to `to_review`). If that row was auto-validated and used, past computations read a different value afterwards. H: whether payroll / timesheet runs freeze the rule value they used |
| R-101 unchecked read | `app/Modules/Workforce/Counting/TimeCountingEngine.php:177` (no status check) vs `:161-162` (checked) | One read of `weekly_hours_legal` uses an unreviewed value for tranche boundaries |

**Guards proposed (no data change):**
- G1.1 `SocialModelSync` never updates an existing version: it creates a superseding dated version or records a conflict
  (same shape as `MarketLawSync`). Existing rows untouched; a read-only query lists rows already rewritten
  (`audit_logs` action `market_rule.official_model_update`).
- G1.2 Law import writes through the existing proposal → four-eyes path (`publish_market_rules`, reviewer ≠ importer,
  `RuleLegalReviewService.php:133-136`), **or** stays as is if the owner keeps ADR-960 automatic validation — owner choice.
- G1.3 A newer unvalidated version never masks a validated one for consumers (read-side guard in the consumers or a
  `validatedAt()` reader next to `applicable()`; `applicable()` itself unchanged), plus the `validated` check at
  `TimeCountingEngine.php:177`.
- G1.4 Invariant test: no code path calls `forceFill` / `update` on `market_rule_sets.value`.

### 2.2 VAT sources — R-033 (money)

| Source | Verified reference | Role today |
|---|---|---|
| `markets.vat_rate_bps` | `app/Core/Markets/MarketRegistry.php:37, 62` (code); read by `app/Core/Billing/TaxResolver.php:34-41` | The rate actually charged |
| `platform_billing_policies.default_tax_rate_bps` | `TaxResolver.php:44`; editable 0–10000 bps (`PlatformBillingPolicyController.php:72`) | Fallback when the market has no rate **or a rate of 0** (`> 0` test, l.39) — H: a 0 % market would get the Platform default |
| `legal_statuses.vat_rate` | free edit `resources/js/pages/platform/markets/[key].vue:719`; snapshotted `app/Core/Billing/InvoiceIssuer.php:404-405` | Informational (`TaxResolver.php:18`); not on the PDF, but exported (`BillingDetailsExtract.php:41`) |
| `platform_settings.billing.policies.vat_rate` | `07` row 61 (no reader) | Dead key — re-verify |

Tax applied: `TaxContextResolver.php:34, 51, 90` → `InvoiceIssuer.php:221-222` (`tax_rate_bps` on the invoice) — so
the snapshot's `vat_rate` can disagree with the charged rate without changing the amount.

**Guards proposed:**
- G2.1 Read-only audit query on the recipe clone (and PROD only with the owner's GO): invoices whose snapshot
  `vat_rate × 100 ≠ tax_rate_bps` while `is_vat_applicable`; invoices taxed with the Platform fallback. Report only.
- G2.2 Issued invoices are never recomputed (characterisation test on `InvoiceIssuer`).
- G2.3 One source per Market: the legal status keeps « VAT applicable yes / no »; its free `vat_rate` input becomes
  read-only (shows the Market rate). Column kept, no migration.
- G2.4 The Platform fallback is used only when a company has no Market (explicit), never for a 0 % Market; every use is
  logged. Changing `default_tax_rate_bps` or `tax_mode` asks for a reason and is audited.
- G2.5 The dead `billing.policies.vat_rate` key is no longer written or shown (stored values left as they are).

### 2.3 Invoice numbering — R-034 remainder (⛔ OD-14)

| Gap | Verified reference |
|---|---|
| Increase allowed with no reason (creates a gap in the legal sequence; audit stores only the diff) | `UpdateBillingPolicyUseCase.php:48-58` |
| Prefixes editable at any time (series changes mid-year) | `PlatformBillingPolicyController.php:66, 68` |
| Guard reads the cached singleton without a lock, while issuance locks the row | `UpdateBillingPolicyUseCase.php:35` (`instance()`, cache `PlatformBillingPolicy.php:96-98`) vs `app/Core/Billing/InvoiceNumbering.php:24-41` (`lockForUpdate`). The unique index on `invoices.number` (`2026_02_27_100004…:13`) prevents duplicates; H: a race could make one issuance fail |
| Auto-save sends the numbering fields with any other edit | `_SettingsBilling.vue:221-224, 245` — after an invoice is issued, an unrelated edit from a stale form gets a 422 |

**Guards proposed:** G3.1 numbering leaves the generic policy PUT for a dedicated action (lock the row, compare-and-set
on the current value, reason required, audited); G3.2 prefix locked once an invoice exists for the current year (or
changeable only with reason — OD-14); G3.3 invariant test: the sequence never decreases, never repeats, and every gap
has an audited reason. No renumbering of existing invoices.

### 2.4 Company bounds — R-035, R-036, R-037, R-114 (⛔ OD-13 warning vs refusal)

| Finding | Verified reference |
|---|---|
| R-035 `weekly_hours_reference` free | `app/Core/Workforce/Services/WorkforceRuleResolver.php:69` (`nature => config`); consumed `GenerateTimesheetUseCase.php:117, 132`, `ComputePayrollUseCase.php:109`, `RegulatoryContext.php:120, 141` |
| R-036 paid-leave entitlement without floor | `LeaveTypeController.php:20` (`annual_entitlement_hundredths min:0`), floor only on justification (`:199-210`) |
| R-037 job-role default rate | `JobRoleController.php:42, 67` (`min:0`); payroll fallback `app/Core/Workforce/Employee.php:237-250` |
| R-114 recovery window | `MarketCrudController.php:69` (1–365, free); read `ContractClosureService.php:28-30` |

Guard shape (one engine, per-rule mode chosen by the owner): compare to the **validated** Market / convention value
only; no validated value → no check, and the screen says so (never an invented value).

### 2.5 Public holidays — R-032

`database/seeders/MarketPublicHolidaySeeder.php:9-13`: seeder only, no route. **New fact:** FR dates are written for
2025, 2026, 2027 only — from 2028-01-01 no public holiday exists unless data is added. Proposal: holidays become dated
Market data through the same proposal / review path; a readiness check warns 90 days before a year with no holidays.
Dates come from the official source, entered by a reviewer (OD-09), never computed or invented by us.

### 2.6 Settings and assistant

| Finding | Verified reference |
|---|---|
| R-028 no « Cadre légal » entry | 0 occurrence in code; convention set in `pages/company/workforce/settings/[tab].vue:320-334`, establishments `organization/_OrganizationEstablishments.vue:38-42`, signup `register/_RegisterStepConvention.vue` |
| R-044 convention screen for experts | `settings/_ConventionCompliance.vue`, `_ConventionChangesSection.vue` (capture `me3-CO-WF-SETTINGS-convention`) |
| R-029 assistant reachable by search only | `app/Modules/Workforce/Employees/WorkforceModule.php:67`; page `pages/company/workforce/onboarding.vue`; contracts exist (`app/Core/Modules/Setup/ModuleSetupService.php`, ADR-803) |
| R-106 « c4 / legacy » switch exposed | `settings/_CountingMethodSection.vue:100-103` |
| R-112 `/billing/config` wipes policies | `app/Modules/Platform/Billing/BillingConfigCrudService.php:16-21` (`billing => $validated`) — confirmed |
| R-102…R-105, R-108…R-111, R-113, R-115, R-157…R-160 | `07` §6 references; re-verify each at lot start |

## 3. Dependencies

- Owner: **OD-13**, **OD-14**, **OD-09** (legal reviewer — without it the guards keep features inert, which is the honest state).
- ADR-960 (automatic validation, owner 2026-12-09) must be reconciled with OD-13 before G1.2.
- MF-6 N4 (hub slot) before C1; MF-4 and MF-5 delivered (assistant steps).
- R1 « Confiance et conformité » (roadmap) runs in parallel; no overlap except legal reviewers.

## 4. Lots (in order)

| Lot | Content | Acceptance criteria |
|---|---|---|
| **G0** Characterisation (no behaviour change) | Tests pinning today's law import, social sync, tax, numbering, bounds; read-only queries G2.1, numbering gaps, in-place rewrites | Tests green on base; query results recorded in the lot doc; 0 row written |
| **G1** Rule write governance | G1.1, G1.3, G1.4 now; G1.2 after OD-13 | 0 in-place update of a version (invariant); an unvalidated newer version never changes a computed value (golden timesheet / payroll identical before and after on the clone) |
| **G2** VAT | G2.2–G2.5 | Charged rate = Market rate for every recipe invoice; a 0 % Market never yields the Platform rate (test); `default_tax_rate_bps` change without reason = 422 |
| **G3** Numbering (after OD-14) | G3.1–G3.3 | Decrease, repeat and unexplained gap impossible (tests incl. concurrent issuance); unrelated settings edit never touches numbering |
| **G4** Company bounds (after OD-13) | R-035, R-036, R-037, R-114 | A value below the validated legal value is warned or refused per OD-13 (one test per rule and mode); no check when no validated value, stated on screen |
| **G5** Public holidays | R-032 | Governed dated data; readiness alert test; 2028 dates entered by a reviewer only |
| **C1** « Cadre légal » | R-028, R-044 | Convention reachable in one click from Réglages; same component in onboarding; legal ids in a detail drawer |
| **C2** Setup assistant | R-029, R-110 | A new logistics recipe company and a Platform-created one finish setup through the assistant without meeting « rôle / poste » or « c4 / legacy » |
| **H1** Hygiene | R-102…R-113, R-115, R-157…R-160 | Every visible setting has a consumer (scan); `/billing/config` keeps policies (test) |

## 5. Gates (every lot)

- Full suite (PHPUnit SQLite + MariaDB, JS) and invariants filter before any PHP push. Existing tests kept green:
  `Adr945LawImportTest`, `Adr9601SocialModelSyncTest`, `Adr960RuleAutoValidationTest`, `PlatformBillingPolicyTest`,
  `InvoiceNumberingTest`, `TaxContextResolverTest`, `InvoiceTaxExemptionTest`, `Adr96269LeaveTypeProvisioningTest`.
- MySQL clone recipe (`make-clone.sh` → `migrate` → `system:sync`): timesheet and payroll golden files identical before /
  after for G1; invoice issuance recipe for G2 / G3; assistant recipe for C2.
- Captures before / after (1440 / 1024 / 390, light / dark) for C1, C2 and every changed settings screen.
- `regulatory.auto_apply` is never switched on in PROD by this lot.

## 6. Risks

- Payroll, timesheets and invoices are touched: characterisation first, golden files, no recomputation of the past.
- G1.3 changes what consumers read → behind tests on every consumer of `applicable()` (`WorkforceRuleResolver.php:472`,
  `TimeCountingEngine.php:161, 177`, `PopulationInference`).
- ADR-960 vs OD-13 contradiction left open → G1.2 blocked, not guessed.
- 2028 holidays: a calendar deadline independent of this lot.
- Any temptation to « fix » stored data → forbidden here; findings are reported, the owner decides.

## 7. Questions

**For ChatGPT (product / technical):**
1. Order: G0 → G1 (non-policy part) → G2 → C1 → C2 → H1, with G3 / G4 / G5 when the owner answers — agree?
2. Place of « Cadre légal »: top of Réglages › Entreprise, or of the « Temps de travail » section created by MF-6 N4?
3. Hide « c4 / legacy » from companies (Platform-driven with effective date shown) — confirm.
4. G1.3 read-side: a `validatedAt()` reader for consumers, `applicable()` unchanged — confirm the approach.
5. Which inert settings to remove vs wire (H1 list) — validate the list when G0 publishes it.

**For the owner only (legal, money, PROD data):**
1. OD-13 / ADR-960: keep automatic validation of law-import and social-model versions by machine proofs (ADR-960), or
   require a human four-eyes review before a version applies?
2. OD-13 per rule — warning or refusal: weekly reference hours, paid-leave entitlement, job-role default rate vs
   minimum wage, recovery window.
3. OD-14: numbering locked once an invoice exists, or increase allowed with an audited reason? May the prefix change, and when?
4. VAT: confirm one source per Market (legal status keeps only « VAT applicable yes / no »).
5. May the read-only VAT and numbering audit queries run on PROD data?
6. OD-09: who enters and validates legal values (including the 2028 public holidays)?
