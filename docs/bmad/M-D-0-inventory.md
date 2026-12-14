# M-D.0: inventory of the business features to finish (read-only, 2026-12-14)

**Scope:** TRM, RTT, DPAE, DSN (late answers and uncertain transmissions), benefits in kind, and the other features already identified as partial.
**Not covered:** Platform administration (M-C), Device Manager / Live Cockpit, P500, Mission 3.
**Method:** code + ADRs + tests. The P0 points below were **checked line by line in the code**; the rest comes from three cross-checked inventories.
**Priorities:** P0 = security, integrity or calculation error · P1 = needed to sell · P2 = can be deferred.

## 1. Summary per subject

| Subject | Works | Partial or missing | Verdict |
|---|---|---|---|
| **TRM** (road-crew regime) | Populations (roulant/sédentaire, grand routier/courte distance), equivalence engine (`CountingRules`), planning per population, payroll blocks the 35–39 h band (IDCC 16) | **Not started (ADR-957.4, owner).** No equivalence data (`weekly_hours_equivalence` never seeded); IDCC 16 has no working-time rules for road crew; the common-law limits (10 h/day, 48 h/week, 11 h rest) apply to drivers (false alerts, driving times unchecked); population inferred from the job title ("Chauffeur"), not the activity; no "messagerie" population; no FIMO/FCO/driver card in the document catalogue, yet the public help centre promises them | Owner chantier + legal review. One P0 that can be done now: show the limitation on the planning for road crew |
| **RTT** | Reference type `rtt`, "to configure" until the company confirms; standard request/approval/ledger; historical types frozen (ADR-962.69) | **12 days a year, invented and not editable** (`LeaveTypeSeeder`; `annual_entitlement_hundredths` is not in `POLICY_FIELDS`). **Catalogue path: entitlement 0** (`ReferenceLeaveTypeProvisioner:107`, and accrual skips `<= 0`), so a confirmed RTT type would acquire nothing once the catalogue is validated. RTT enabled at signup (legacy seed); no carry-over or expiry; no agreement-driven acquisition (D23); wrong legal citation in the seeder (L3121-44) | P0 entitlement; P1 agreement / year end |
| **DPAE** | Nothing modelled. Honest UI: "the DPAE is not deemed done by activating the contract"; payroll blocks a hire whose hiring file is not finalised (ADR-959.3) | No formality, no proof, no API. Reusable pattern: the formalities checklist of the AT/MP absence files (`AbsenceFileService`) | P1 manual formality; P2 Urssaf API (owner) |
| **DSN** | Generation + validator + hash + supersession (ADR-981), **refused until the 22 references are validated** (0/22); real sending **switched off** (`DSN_SUBMIT_ENABLED=false`, Null gateway); ~430 tests, all against a fake Net-Entreprises | See §2 (P0 before any real sending). Late answers: no business report (CRM) recorded; a 72 h timeout marks the declaration **rejected** and freezes the run for good with no way out; `dsn:poll-pending` not scheduled; i18n gateway statuses don't match the backend (raw codes shown); envelope blocks S10/S20/S90 missing, no ISO-8859-1 encoding | P0 integrity; P1 late answers / UI |
| **Benefits in kind** | Pure engine (`BenefitCalculator`), gross includes taxable benefits, persisted and exposed on the payslip | **The chain is broken:** `benefits` neither fillable nor in the snapshot, no input screen, so always empty. **Calculation error:** a non-cash benefit is never deducted from net pay (`NetAggregator`); test T14 asserts the wrong result. No valuation from Market rules, no DSN S21.G00.54 | P0 net pay (before any input); P1 input + valuation |

## 2. P0: checked in the code

| # | Point | Evidence | Today's impact |
|---|---|---|---|
| P0-1 | Non-cash benefit included in net pay (paid out on top of the benefit) | `app/Core/Workforce/Services/NetAggregator.php:31`; `tests/Unit/PayrollCalculatorTest.php` T14 | None yet (nothing can be entered), certain as soon as input opens |
| P0-2 | DSN: reference **invented** when Net-Entreprises returns none (`'NE-' . md5`) | `NetEntreprisesHttpClient.php:86` | Locked (sending off) |
| P0-3 | DSN: status **guessed** from keywords ("certificat", "cco", "conforme" → accepted) | `resolveGatewayStatus`, l.21 | Locked |
| P0-4 | DSN: deposit not idempotent (two retry loops, up to ~6 deposits; resubmission possible after a transport exception; `hasTransmissionTrace()` not checked) | `SubmitDsnDeclarationUseCase`, `NetEntreprisesHttpClient::submit` | Locked |
| P0-5 | DSN: simulated rows look "accepted" for good; the "(simulation)" label comes from the global setting, not the row | `NullDsnGateway::poll`, UI | Real as soon as the setting changes |
| P0-6 | RTT: 12 days not editable / catalogue entitlement 0 | see §1 | Wrong balances as soon as a company confirms RTT |
| P0-7 | Planning: common-law limits applied to drivers, no stated limitation | `PlanningComplianceEngine`, LEGAL-EVIDENCE-957 E-2 | Misleading alerts for a carrier |
| P0-8 | **PROD request: data migration ADR-956 omitted** (`shipments.scheduled_at` rewritten) | runbook RUNBOOK-956 | **Fixed in the documents (57ac0bbc, A2bis)**; candidate code unchanged |

Also known (owner, out of M-D scope): ADR-821 "historical right": a module shown as "Included" but billed as an option (decision-commerciale-962-h52).

## 3. Other partial features (P1/P2, mostly owner-dependent)
- **Billing:** per-employee prices shown but never billed (P1, owner: per seat / fixed / included); no acceptance of terms / privacy policy at signup (P1, owner texts); add-on with its own monthly cycle (P2).
- **Leave:** closing and carry-over refused under the FR 1 June reference period (P1, needs validated `leave_carry_over`); absence-type catalogue pending review (P1, owner).
- **Planning and payroll:** legal limits 0/11 and overtime 0/11 validated; payslip and DSN blocked until 22 references are validated; minimum-wage hand values wrong (E-1); exit settlement 7 rules awaiting the reviewer (P1, legal review).
- **Export to payroll software:** JSON only; ADP/Silae/PayFit need partner access (P1, external).
- **Discipline:** no protected employees, no suspension (paie link), no registered letter (P2; protected employees P1); Discipline/Incidents cannot be bought through any offer (P1, owner).
- **Contracts:** no template published per function, `legal_status` to review (P1); external e-signature off with no provider contracted (P2).
- **GDPR:** onboarding retention in dry run (P1, owner); Data Extract never deletes (P1, owner, "BLOCKING COMMERCIAL").
- **Logistics:** no "failed / to retry" shipment state (P2); Fleet/Tracking/Analytics are previews only (P2).

## 4. Proposed plan (3 lots + owner decisions)

**M-D.1 — Calculation and transmission integrity (P0, no owner decision, no legal value)**
1. Benefits: deduct non-cash benefits from net pay, correct T14. Benefits stay unenterable until M-D.2.
2. DSN without guessing:
   - no invented reference: a missing `idFlux` is treated as an uncertain outcome;
   - no keyword heuristic: only explicit statuses are accepted, everything else is "to be checked";
   - an idempotent deposit: no retry after a possible receipt, a transport exception after sending is uncertain, and resubmission is refused once there is a transmission trace;
   - simulation recorded per row (`gateway_driver`/environment), shown on the row itself.
3. RTT: the system type's entitlement becomes the company's own setting (on confirmation, none imposed, no default value); the catalogue path asks for it rather than storing 0. Wording without the wrong citation.
4. Planning: road crew → the common-law limits are shown as "not applicable without a validated specific regime" rather than as violations (no new rule, no value).

Tests: targeted, then the cumulative run; DSN entirely against the fake, **no real sending**.

**M-D.2 — Finishing what can be sold without new legal values (P1)**
- DPAE as a manual formality in the hiring file (to do / done / N/A, date, reference, proof), on the AT/MP formality pattern. No API.
- DSN late answers:
  - append-only record of late answers (CCO/BAN, CRM per body);
  - an audited, controlled way out of `poll_timeout` (shown as "uncertain", never "rejected");
  - `dsn:poll-pending` scheduled;
  - consistent gateway statuses;
  - URL/environment consistency enforced at submission.
- Benefits in kind: input per contract and per run (payroll variable), separate "subject to contributions" and "taxable" flags. Valuation **only from validated Market rules**: without a rule, the amount is the company's input, never a hard-coded scale.
- RTT: year end (carry-over/expiry) as a company setting, framed by the agreement (no imposed value).

**M-D.3 — TRM (only with the owner's GO, ADR-957.4)**
- Populations by activity, including messagerie; service time vs effective work vs equivalence.
- `weekly_hours_equivalence` from validated sources only.
- Driver documents (FIMO/FCO, card, licence medical) in the catalogue.
- Proposed rules are never blocking until reviewed.

**Decisions reserved to the owner (to group into a single request)**
- Start the TRM chantier and where its rules live (FR Market or IDCC 16).
- DPAE: scope, and whether payroll is blocked on a missing DPAE.
- RTT disabled at signup?
- DSN: Leezr as the single declarant vs per-company credentials; any real sending.
- Validation of the 22 references, the CTP mapping and the benefits scales.
- Per-employee billing.
- Terms/privacy texts.
- Shipment times conversion in PROD (A2bis).
- Help-centre claims (FIMO, "built for transport").

**External prerequisites:** Net-Entreprises habilitation + sandbox exchange (confirm real formats, envelope S10/S20/S90); Urssaf DPAE access; KALI texts; independent legal reviewer (designatedCount = 0 on DEV).
