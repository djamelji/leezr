# Leezr: consolidated status of the features (after M-D.3 TRM-0, 2026-12-14)

**Sources:** M-D-0-inventory, M-D-2-closure, M-D-3-TRM-cadrage §5, LEGAL-COVERAGE-957-MATRIX, decision-commerciale-962-h52.
**Status of this document:** DEV only. Nothing here has been deployed to PROD.
**Out of scope:** Platform administration (M-C), Device Manager / Live Cockpit, P500 and Mission 3, all frozen.

**Legend:**
- **Operational:** usable and sellable as is, with the stated limitations.
- **Awaiting validation:** built, but inert until a legal review or an owner decision; Leezr says so on screen.
- **Not sellable:** missing, preview only, or blocked by an external prerequisite.

## 1. Table

| Domain | Operational | Awaiting validation | Not sellable |
|---|---|---|---|
| People / HR file | Directory, person file, hiring wizard and files, contracts and amendments, establishments, functions, departures and exit documents | Contract `legal_status`, function templates | — |
| Documents (DMS) | Catalogue, requests, renewals, reminders (30 / 7 days by default), vault, versions, antivirus pipeline, driver qualifications FIMO / FCO / driver card / ADR (TRM-0, offered to logistics only) and the medical fitness notice without content extraction | Which documents are **mandatory** per transport population (legal review) | Vehicle documents (carte grise, contrôle technique) |
| Sector populations (TRM-0, K1/K2) | Declared by the JobDomain (logistics: staff group, driving activity incl. messagerie, vehicle class). The company confirms per contract; title and activity only suggest; specific provisions apply to confirmed populations only | Regime attached to each population (TRM-1, suspended) | — |
| Planning / time | Planning, publication, time entries, counters; road crew shown as « specific regime not established », with no false violations | Legal limits 0/11 and overtime 0/11 validated; temps de service, équivalence, transport overtime thresholds (TRM-1) | Driving / rest time checks (TRM-2: no tachograph or telematics data) |
| Leave and absences | Requests, approvals, ledger; RTT with the company's own entitlement and year-end statement (M-D.1 / M-D.2) | Paid-leave closing and carry-over (`leave_carry_over`), absence-type catalogue | RTT on a shifted reference period |
| Payroll preparation | Variables, benefits in kind entered by amendment (company amount), payroll snapshot, JSON export | Payslip and DSN references (0/22 validated), minimum-wage values, exit settlement (7 rules), IDCC 16 grids and bonuses (TRM-3) | Export to ADP / Silae / PayFit (partner access) |
| DSN | Generation, validator, supersession; late answers history; audited resolution of uncertain transmissions | The 22 references; DSN mapping of benefits (export refused with a non-zero benefit) | Real sending (switched off; Net-Entreprises habilitation) |
| DPAE | Manual formality in the hiring file: date, reference, analysed proof, corrections explained | — | API transmission (Urssaf access, owner decision) |
| Conventions | Convention resolution, KALI import pipeline, review workflow | IDCC 16: 143 rules, 0 validated; 34 classification proposals | — |
| Logistics | Shipments, assignment, delivery evidence | — | « Failed / to retry » state; Fleet, Tracking, Analytics (previews) |
| Discipline | Records, sanctions | Protected employees | Suspension linked to payroll, registered letter; no offer sells Discipline / Incidents |
| Billing | Plans, modules, consolidated renewal (ADR-964.1) | Per-employee billing model (owner) | Terms / privacy acceptance at signup (owner texts) |
| GDPR / data | Data Extract (export, withheld files, contract checks) | Onboarding retention (dry run) | Deletion (Data Extract never deletes; owner, « BLOCKING COMMERCIAL ») |

## 1b. Universality (K1–K4)

The same Workforce, Planning, Documents and payroll engines serve every JobDomain. Logistics specifics come only from
what the logistics JobDomain declares:
- its population capability;
- its proposed documents;
- its role presets.

What a restaurant, a salon or a company with no sector capability gets, checked through the APIs:
- no transport document;
- no transport population;
- no road-crew notice.

Open points for the M-E audit: C5 and C6 (M-D-3-TRM-cadrage §6). TRM-1/2/3 are suspended.

## 2. The real blockers before the global audit

The software is not what blocks a sale. Every remaining blocker is a validation, an access or an owner decision.

1. **Legal review: no reviewer designated** (designatedCount = 0).
   - This keeps everything in the « Awaiting validation » column inert: Market limits, payroll references, IDCC 16,
     TRM-1 and TRM-3.
   - It is the single largest blocker.
2. **ClamAV (or another engine) on DEV and PROD.**
   - Without an engine, DPAE proofs, DSN resolution proofs and expense receipts cannot be uploaded (fail-closed, by design).
3. **PROD authorisations.**
   - Nothing from M-D.1 to M-D.3 is in PROD.
   - The PROD request also carries the ADR-956 data migration (RUNBOOK-956).
4. **External accesses:**
   - Net-Entreprises habilitation and sandbox, for real DSN;
   - Urssaf, for a DPAE API;
   - tachograph or telematics sources, for TRM-2;
   - payroll software partners.
5. **Commercial and legal texts (owner):**
   - terms and privacy at signup;
   - per-employee billing;
   - Discipline / Incidents offer;
   - data deletion policy.

## 3. What can still be done without any of these decisions

- TRM-1/2/3 are suspended (owner rectification, universality first). Everything else in the table waits on §2; the next
  phase is the M-E functional audit, with universality as a mandatory axis.
