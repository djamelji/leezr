# M-D.3: TRM framing (read-only, 2026-12-14)

**Status:** framing only. No TRM development before this framing is validated (ChatGPT, 2026-12-14). ADR-957.4 still
applies:
- populations by legal text and activity, not by job title;
- temps de service, travail effectif, équivalence and temps de conduite kept apart;
- a proposed rule never blocks;
- an independent legal review comes first;
- without tachograph data Leezr never claims a planning complies with transport law.

**No legal value in this document.** Every text below is cited so the legal review can confirm it. Its scope and
date of effect are marked **to confirm** unless they are already established in the repository.

**Sources:**
- code inventory of 2026-12-14;
- `M-D-0-inventory.md`;
- `LEGAL-EVIDENCE-957.md`;
- `LEGAL-COVERAGE-957-MATRIX.md`;
- `leezr-finition/adr926`, `adr928`, `adr932`;
- `leezr-workforce-6/conception-metier/05-catalogue-regles-conventions.md`.

## 1. Why first: the target customer

Last-mile delivery subcontractors (Amazon-type DSPs) employ mostly van drivers. Several regimes may apply to them, and
**the same driver may fall under different rules depending on the vehicle and the activity**. The table below holds the
questions the legal review must answer; none is answered here.

| Question | Why it matters |
|---|---|
| Which collective agreement applies to a DSP (IDCC 16, or another one, depending on its main activity / NAF code)? | Leezr infers IDCC 16 from NAF 49.41A/B only; a delivery company may have another code. |
| Does the French road-crew working-time regime (temps de service, équivalence) apply to van drivers of a delivery company, and to which category (courte distance, messagerie…)? | It decides whether the 35–39 h band is équivalence or overtime. |
| Which EU driving-time rules apply to vans? The EU rules (Reg. 561/2006) historically cover vehicles over 3.5 t. The Mobility Package extends parts of them to 2.5–3.5 t vans in international transport (**scope and dates to confirm**). | Domestic van delivery may be outside the EU driving-time rules but inside French working-time rules. |
| FIMO/FCO: required for which vehicles (heavy goods vehicles; **light vehicles to confirm**)? | Decides which document types are mandatory per population. |

## 2. Plan by domain: what exists, what to reuse, what is missing

### 2.1 Populations and classifications

**What exists:**
- `PopulationInference` covers three dimensions:
  - staff_group: roulant / sédentaire;
  - driving_job: grand_routier / courte_distance / autre;
  - night_work.
- A value declared on the contract always wins. `PopulationSituation` feeds the « Cadre de travail » card.
- Classification fields exist on the contract: category, coefficient, category_ref.
- The IDCC 16 classification proposals are extracted from the salary tables: 34 rules, 0 validated.

**What to reuse:** the dimensions, the declared-value-first rule and the review workflow.

**What is missing:**
- Populations by **activity**, not only by title (`Chauffeur`): messagerie, the delivery / van driver category, and
  ambulance (another sector, already detected).
- A declaration per contract proposed from the activity, for example from `ShipmentsDrivingEvidence`, which records
  who actually drives. Proposed, never imposed.
- No validated IDCC 16 grid.

### 2.2 Working time: temps de service, travail effectif, équivalence

**What exists:**
- `CountingRules::equivalence()`, with regimes filterable by IDCC, staff_group, driving_job and sub_sector.
- An « équivalence source missing » flag for road crew.
- The counting engine shifts the overtime scale under an équivalence regime.
- Payroll blocks the 35–39 h band (`below_agreement_scale`) until someone decides.

**What to reuse:** all of it. The mechanism is ready, and its data is missing on purpose:
`weekly_hours_equivalence` has never been seeded.

**What is missing:**
- The **temps de service** concept: driving + other work + availability, as distinct from travail effectif.
- Équivalence values from a validated source: texts on working time in road haulage
  (Code des transports and its regulatory part; décret n° 2016-1550 cited in the repository; **scope and versions
  to confirm**).
- Their monthly treatment (mensualisation).
- Modulation / annualisation: no code at all. Whether it is needed for the target is an owner decision.

### 2.3 Overtime

**What exists:**
- Weekly counting with a convention scale and a legal floor.
- Annual quota and compulsory rest (`OvertimeQuota`), for information only.
- 0 of 11 overtime rules validated.

**What to reuse:** the engine. A TRM regime only has to feed it different thresholds per population.

**What is missing:**
- TRM-specific thresholds and majorations: possibly different reference periods or starting hours for long-distance
  crew. **To be established by the legal review; no value here.**

### 2.4 Driving time, breaks and rest

**What exists:**
- The planning compliance engine applies the common-law limits.
- Since M-D.1, for road crew those findings are shown as « not established » with a permanent notice, never as violations.

**What to reuse:** the engine and the notice.

**What is missing:**
- Everything specific to driving: driving time, breaks, amplitude, daily / weekly rest per transport rules. The texts are
  Reg. (EC) 561/2006 as amended, directive 2002/15/EC on the working time of mobile workers, and the French Code des
  transports (**versions and scope to confirm**).
- Above all, **the data**: without tachograph or telematics data, driving time cannot be checked. Leezr must keep saying
  so (ADR-957.4).

### 2.5 Planning and time tracking

**What exists:**
- Shifts, activities, clocking (QR, self-clocking, geolocation).
- Timesheets and regularisations.
- Logistique presets (routes, deliveries).

**What to reuse:** all of it, as the declared side.

**What is missing:**
- Driver activity codes: driving / other work / availability / rest.
- Import of tachograph files (.ddd) or telematics: **a separate decision** (provider, format, cost).

### 2.6 Contracts and pay

**What exists:**
- Contract types and compensation plans (no default rate).
- The payroll engine; contributions from Market rules (to review).
- Per-act pay; individual expense reports.

**What to reuse:** the engine. Allowances should go through the existing benefit / allowance mechanisms with
company-stated facts (the M-D.2 pattern).

**What is missing:**
- Road expenses: meal, snack, night away (découcher). These are convention scales and URSSAF exemption limits,
  **validated values required**.
- The IDCC 16 seniority bonus.
- Équivalence hours paid with their premium.

### 2.7 Payroll and DSN

**What exists:**
- The DSN blocks, IDCC in S21.G00.40.
- DSN refused until 22 references are validated; real sending off.

**What is missing:**
- Transport-specific DSN content: équivalence hours, allowances (S21.G00.54, the same arbitration as benefits in kind).
- No DSN change before the references are validated.

### 2.8 FIMO / FCO and document tracking

**What exists:**
- Driving licence and medical certificate (tag DRIVING).
- Expiry tracking and renewal reminders, `documents:check-expiration`.
- Logistique fields: licence number, category, expiry, ADR.

**What to reuse:** the catalogue and the expiry engine, unchanged.

**What is missing:**
- Document types: FIMO, FCO (with its renewal period, **to confirm**), driver card, and the medical check for heavy
  licences.
- **Inconsistency to fix in any case:** the public help centre already promises them
  (`database/seeders/data/help-center-public.php`).
- This is the one item that needs no legal value: types and expiry dates are entered from the document itself.

### 2.9 Market rules and IDCC 16

**What exists:**
- Review statuses: draft / to_review / validated. A convention rule applies only once validated.
- The KALI pipeline imported IDCC 16 into DEV: 2,939 articles, about 147 provisions, all to review, **not in seeders**.
- No legal reviewer is designated on DEV.

**General vs specific rules:**
- general labour law: the FR Market;
- road-transport law (Code des transports, EU regulations): FR Market, transport domain? **Owner decision**;
- IDCC 16 provisions: the convention, applicable once validated.

## 3. Proposed lots (after validation of this framing)

1. **TRM-0 (no legal value, can start first):**
   - FIMO / FCO / driver card / medical check document types, expiry from the document;
   - align the help centre with reality;
   - population declared per contract by activity (proposed from the delivery evidence, confirmed by the company).
2. **TRM-1 (needs validated sources):**
   - temps de service vs travail effectif;
   - équivalence regimes per population;
   - overtime thresholds per population;
   - all non-blocking until validated.
3. **TRM-2 (needs data):** driving time / rest checks, only with tachograph or telematics data (provider decision).
4. **TRM-3 (needs validated scales):** road allowances, IDCC 16 bonuses, payroll / DSN restitution.

## 4. Decisions reserved to the owner (one consolidated request)

1. Start TRM-0, which needs no legal value.
2. Legal review: who validates the transport rules and IDCC 16 (no reviewer designated), and on which budget.
3. Where transport rules live: FR Market (transport domain) or IDCC 16.
4. Target: which populations first (van delivery drivers of DSPs?), and which conventions the target companies apply.
5. Tachograph / telematics data: needed, which provider, at what cost; without it, driving-time compliance stays out of
   scope and said so.
6. Modulation / annualisation: needed for the target or not.

## 5. TRM-0 delivered (2026-12-14, ChatGPT ruling « GO TRM-0 uniquement »)

### 5.1 Documents (existing catalogue, `DocumentTypeCatalog`)

- New system types, person scope, tag `driving`, **never required**:
  - `fimo`;
  - `fco`, `driver_card` and `adr_certificate`, which ask for the end date printed on the document.
- No validity period is computed anywhere: the date is the one the uploader reads.
- Offered in the logistique preset (`required: false`). Existing companies activate them from their catalogue.
- Medical fitness notice (`medical_certificate`, relabelled « Visite médicale (avis d'aptitude) »): `content_extraction: none`.
  - No OCR text is kept, whatever the write path: model `saving` hook, plus a guard on the two query-builder writes.
  - The AI analysis is never run, so no medical content is read or kept.
  - Nothing already stored is purged; a purge would be an owner decision.
- Help centre: the inexact promises are corrected in the seed and in existing databases. The migration replaces a sentence
  only where it is still the seeded text, so an article edited on the platform is never overwritten. Corrected claims:
  - vehicle documents (carte grise, contrôle technique) are not handled;
  - reminders are 30 and 7 days before expiry by default, not 60/30/7;
  - the reminder tiers are not set per document type;
  - the AI does not specialise in transport documents and never reads medical documents.
- Migration `2027_01_22_000300_trm0_transport_documents` is additive and idempotent.

### 5.2 Populations (existing dimensions, `PopulationSituation` / `PopulationInference` / `ConventionPopulation`)

- `driving_job` gains `messagerie` (parcel / messagerie delivery).
- New dimension `vehicle_class` (`light` = van up to 3.5 t, `heavy` = over 3.5 t): declared only, never deduced.
- In a transport company (jobdomain logistique), the company is invited to confirm, per contract:
  - the staff group;
  - for a driver, the driving activity and the vehicle class.
- This status is `to_confirm`: shown with a hint that these answers alone do not decide the applicable regulation. It is
  never a blocking task, and raises no `population_to_complete` warning.
- A function title only **proposes** (shown « À confirmer »).
- Recent deliveries (`FunctionActivity::evidenced`, i.e. ShipmentsDrivingEvidence) propose « roulant » and are never applied
  before confirmation.
- Confirmation uses the existing audited `ContractTermsConfirmation` on the chosen contract. A historical contract is never
  reclassified.
- No new engine, module, JobDomain or parameter. The vehicle class reaches the existing provision selector (`vehicle_classes`
  population key) for future validated rules.

### 5.3 Residual points for ChatGPT

- A value read from the title still feeds the existing ADR-928 profile, which only matters for **validated** provisions
  (none for IDCC 16 today). It is now displayed as « to confirm ».
- The driver role preset still marks the medical certificate and the driving licence as required (ADR-389, before M-D.3).

## 6. Universality correction (K1–K4, 2026-12-14, owner rectification relayed by ChatGPT)

Leezr is a universal multi-JobDomain SaaS: logistics is the first specialisation, never the foundation. TRM-1, TRM-2
and TRM-3 are suspended but stay in the logistics roadmap.

- **K1, sector capability.**
  - The JobDomain declares `population_capability` in `JobdomainRegistry` (code only, not persisted):
    - `confirm`: the dimensions the company confirms;
    - `title_hints`: title pattern → suggested value;
    - `activity_evidence`: activity tag → suggested value;
    - `depends_on`: a dimension asked only once another one is a given value.
  - `PopulationSituation` and `PopulationInference` read it. No slug or transport pattern is left in Workforce or Core.
  - A JobDomain without the capability asks nothing and deduces nothing of this kind.
- **K2, suggestions.**
  - For a declared dimension, any deduction is a suggestion. `ConventionPopulation::profile` keeps the confirmed answer
    only, so a specific provision needs a confirmed population **and** a validated rule. General rules still apply.
  - The panel states the consequence.
  - A module's evidence counts only when that module is active for the company (`FunctionActivity::evidenced`,
    `MODULE` constant).
- **K3, sector documents.**
  - `fimo`, `fco`, `driver_card` and `adr_certificate` carry `sectoral: true`.
  - `SectorDocuments` offers them only where the company's JobDomain proposes them (default documents), or where the
    company already uses them (activation or document held: never hidden).
  - Applied to:
    - the activation catalogue API;
    - the Catalogues page;
    - the requirements catalogue, which also guards its writes;
    - the activation write, which returns 422.
  - Migration `2027_01_22_000400_md3_sectoral_document_types` marks the types; nothing else changes.
- **K4, driver role preset.** The driving licence and the medical certificate are visible but not required. Existing roles
  are never rewritten.
- **Multi-JobDomain proof** (`MD3UniversalityTest`), each case checked through the APIs:
  - logistics;
  - a restaurant with a « Chauffeur »;
  - a beauty salon;
  - a company with no capability;
  - a restaurant already using FIMO;
  - logistics without Shipments.
- **For the M-E audit:**
  - C5: `ActPresets` (sector act suggestions) lives in Workforce rather than in `JobdomainRegistry`.
  - C6: the population values (roulant / sédentaire, driving jobs, vehicle class) are Workforce constants; they should
    become declarative per JobDomain.
