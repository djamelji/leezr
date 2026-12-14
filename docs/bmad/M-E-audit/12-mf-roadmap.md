# M-E deliverable 12: proposed M-F roadmap

**Nature:** a proposal, 2026-12-14. **M-F needs its own validation** (`00-directive-checklist.md`). Nothing here is
implemented.

**Inputs:**
- the register `11-findings-register.md` (R-xxx = findings, OD-xx = owner decisions);
- the lot proposals already written in the M-E deliverables:
  - `05` §6: roles migration phases;
  - `06` §5: NAV-A to NAV-F;
  - `07` §7-8: setup assistant;
  - `09` §5: per-screen simplifications;
  - `04` §6: declarative capabilities;
  - `03` §5: commercial authority.

## 0. Governance and rules that apply to every lot

**Delivery:**
- GO DEV per lot through ChatGPT. Report at every step.
- **No PROD.** PROD only after LC-6 and RC-1 and with the owner's agreement.
- A lot is closed only with:
  - a green suite;
  - a real recipe (MySQL clone and E2E);
  - the invariants `--filter 'Invariant|Architecture|Boundary'` run before any PHP push.
- Screens that employees use are validated on the owner's real iPhone, not only at 390 px in desktop Chrome
  (`09` §1.3).

**Rulings already taken (not reopened):**
- one JobDomain per company;
- no giant `JobdomainRegistry`;
- RBAC engine kept;
- Platform roles untouched;
- Markets placement unchanged;
- one Company Settings hub;
- no « À décider » menu;
- automations and integrations hidden;
- leave counting only on validated rules;
- TRM-1/2/3 suspended;
- P500 and Mission 3 frozen;
- no regulatory value invented;
- regulatory and legal validations and pricing belong to the owner.

**Front-end standard:**
- Modern Web Guidance (WCAG 2.2 AA, labels, focus order, one `h1`, no horizontal scroll).
- Vuexy and Vuetify through the repo's own components:
  - `AppPageHeader`, `AppConfirmDialog`, `AppDialog`, `AppEmptyState`, `useAppToast`;
  - the `utils/datetime.js`, `utils/money.js` and `useMarketFormatting` formatters.
- Menus stay declared in module manifests → `NavBuilder` → `NavGroupRegistry`. No hard-coded menu.

**Data:**
- No real data migration without an explicit owner GO.
- Roles migration phases that write (`05` §6.2 P1 backfill, P3, P4, P6, P7) are gated by the owner.

**Owner gate:** ⛔ marks a step that cannot start before the owner decision named next to it.

---

## 1. Sequence at a glance

| Order | Lot | Goal in one line | Effort | Can start | Owner gate |
|---|---|---|---|---|---|
| 1 | **MF-1** Test quality safety net | Catch the J-01 class of defect (blank page, undefined variable, uncaught JS error) before it ships | M | at once | none |
| 2 | **MF-2** Employee self-service blockers | An employee can save their profile, see their hours, request leave clearly and find their requests | M | after MF-1 core | OD-18 (product), OD-19 (minor) |
| 3 | **MF-3** Commercial and documentary coherence | The site, signup, catalogue, prices and help say only what the product does | M (A) + M (B) | A: with MF-2; B: last | ⛔ OD-01, OD-02, OD-05, OD-06, OD-07, OD-08, OD-15, OD-16 for the parts they govern |
| 4 | **MF-4** Universality: declarative capabilities and JobDomain baseline | A Platform-created trade gets a usable start, and no generic engine names a trade | L | after MF-1 | OD-27 (minor) |
| 5 | **MF-5** Company roles unification | One « Rôle » for the company (work + access + qualifications), RBAC engine kept | L | dry run at once; UI after OD-11/OD-12 | ⛔ OD-11, OD-12, OD-28, OD-29 (+ OD-22, OD-23, OD-24) |
| 6 | **MF-6** Navigation NAV-A to NAV-F | Menus answer questions, settings reachable where used, one word per object | M | NAV-D/E/F at once; NAV-A after OD-11; NAV-B after MF-5 P3 | ⛔ OD-11 (NAV-A), OD-17 and OD-20 (parts) |
| 7 | **MF-7** Settings, setup assistant and legal framework | One « Cadre légal », a guided setup by trade, regulatory settings governed | L | regulatory guards at once; assistant after MF-4, MF-5 P2, NAV-A | ⛔ OD-13, OD-14 for rule policies |
| 8 | **MF-8** UX/UI design-system pass | Accessible, French, consistent and less overloaded screens | L | A: after MF-1; B: after MF-6/MF-7 | OD-25 (theme) |
| 9 | **MF-3 phase B** Help centre rewrite | Help centre revised on the stabilised M-F UI (ChatGPT ruling) | M | after MF-6, MF-7, MF-8 B | OD-01, OD-02, OD-16 |

**Dependency graph (simplified):**

```mermaid
graph LR
  MF1[MF-1 tests] --> MF2[MF-2 self-service]
  MF1 --> MF3A[MF-3 A commercial]
  MF1 --> MF4[MF-4 universality]
  MF1 --> MF5[MF-5 roles]
  MF1 --> MF6[MF-6 navigation]
  MF1 --> MF8A[MF-8 A design system]
  MF4 --> MF5
  MF4 --> MF7[MF-7 settings & assistant]
  MF5 -->|P3 confirmed| NAVB[NAV-B]
  MF5 --> MF7
  MF6 --> MF7
  MF6 --> MF8B[MF-8 B screen simplification]
  MF7 --> MF8B
  MF8B --> MF3B[MF-3 B help centre]
  MF3A --> MF3B
```

The lot count is kept at 8 (with MF-3 split into two phases) on purpose. NAV-C is delivered inside MF-2.

---

## 2. Lots

### MF-1 — Test quality safety net (ChatGPT ruling)

**Goal.**
- J-01 shipped a blank Planning page for every profile because of one undefined variable (`can`). Neither the build
  nor the suite saw it (R-002).
- This lot makes that class of defect visible **without rebuilding the test infrastructure**.

**Findings covered:**
- R-002: root-cause prevention.
- R-001: keep a recipe so the driver qualifications stay offered.
- Recipe environment: R-165, R-166, R-167, R-129.
- Hypotheses to settle with a cheap check: R-138, R-139, R-140.
- Plus the ADR-418 rule from `08b` §Summary: « a link never targets a page whose guard is narrower than the source's ».

**Scope in:**
1. **Undefined-variable detection compatible with Vue auto-imports.**
   - Lint or type check `no-undef` on `<script setup>` and templates.
   - It must use the auto-import declaration files generated by `unplugin-auto-import` and `unplugin-vue-components`
     (globals list), so auto-imported composables are not false positives.
   - It runs in CI on changed files at least.
2. **Browser smoke tests of critical pages.**
   - Each one opens the page, waits for its main landmark and fails on any `pageerror`.
   - Pages: Home (owner, manager, employee), People, person file, Planning and its library, Absences, Time, Payroll
     periods and pay run, Documents, Réglages, Fonctionnalités, Billing, Mon espace (all tabs), Platform dashboard,
     companies and company 360.
   - Extend the existing `planning-smoke-recipe.spec.js` pattern (`cf411447`).
3. **Uncaught JS exception detection.**
   - One shared Playwright fixture records `pageerror` and console errors and fails the test.
   - An allowlist covers known noise; the 429s are explained in `08d`.
4. **Recipes of essential features with several profiles.**
   - Profiles: owner, manager, rh-nopay, consultation, ops, pay, salarie, and the 3 Platform profiles.
   - Reuse the `me2-journeys-*` specs and the `me2-journeys-links` ADR-418 sweep as permanent recipes, with
     assertions instead of records.
5. **Recipe environment.**
   - Reset throttle keys before runs (`08d` note).
   - Enable scheduled tasks on the clone so absence detection (E5) can be tested.
   - Tag recipe companies clearly.
   - Fix dataset #6 (OD-04).

**Scope out:** a new test framework; visual regression; a rewrite of existing specs.

**Prerequisites:** none. OD-04 only for the dataset #6 fix.

**Dependencies:** all other lots rely on it as their safeguard.

**Regression risk and safeguards:**
- Low: tests only.
- Risk of false positives from auto-imports, handled by the generated globals list.
- Flaky smoke tests, handled by waiting on landmarks, never on fixed delays.

**Effort:** M.

**Acceptance criteria:**
- Re-introducing the `6d7e1c38` change (remove `can` from `useCan()` while it is still provided) fails CI at the lint
  step **and** in the Planning smoke test.
- The smoke set runs for 7 company profiles and 3 Platform profiles with 0 `pageerror` and 0 × 403 on shown links.
- E5 « justify an absence » runs on the clone.

---

### MF-2 — Employee self-service blockers

**Goal.** An employee can save their profile, see their own hours, request leave with a clear outcome, and reach their
pending requests.

**Findings covered:**
- R-017 (J-02);
- R-018 (J-09, i.e. NAV-C);
- R-059 (J-06);
- R-060 (J-03 interface, J-07, MAT-23);
- R-061 (J-04, N-15);
- R-062 (J-05);
- R-063 (J-08);
- R-064 (J-10);
- R-065 (J-19).

**Scope in:**
- **Self-profile validation.** « Required » applies only to fields the person owns, using the same ownership test as
  `PersonFieldWriter` (`08d` recommendation). HR-owned missing fields are reported to HR, never demanded from the
  employee.
- **« Mon dossier ».**
  - HR-owned fields are shown as read-only text in a « Tenu par votre entreprise » section, with a « Demander une
    correction » action.
  - Editable fields (phone, address, emergency contact) are kept apart.
  - This is `06` migration row 50 and `09` §5 « Employee ».
- **« Mes heures » tab in Mon espace.** It shows own time entries and timesheets. « Temps & pointages » is kept for
  managers only, through a manifest filter (`06` NAV-C, row 26).
- **Leave form.**
  - The action is disabled with the reason in the employee's words when there is no contract or no balance.
  - No balance warning appears before dates are chosen.
  - No internal caveat is shown to the employee.
  - The deep link opens the drawer.
- **Requests and identity.**
  - The Home sentence « 1 demande vous attend » becomes a link to the request's tab.
  - The greeting uses the HR record name; the account name is filled from the HR record once the person is employed.
- **Small fixes.** « Voir mon planning » links straight to the canonical page. The upload confirmation drops to one
  step, and the empty-state label is fixed.

**Scope out:**
- the leave engine;
- accrual rules (ADR-910 R5, ADR-965.1 stay);
- adding leave types (OD-18).

**Prerequisites:**
- OD-18, a product decision for ChatGPT: which non-deducted types appear in self-service.
- OD-19 (owner): opening-balance prompt for backdated contracts. Optional; it can follow.

**Dependencies:** MF-1 smoke and recipes for the employee profile.

**Regression risk and safeguards:**
- Medium. The field-validation change touches the generic field engine (all scopes).
- Safeguards:
  - characterisation tests on `UpdateProfileRequest` for owned, HR-owned and required combinations;
  - the E9 and E9b probes from `08c` as a permanent recipe;
  - the server keeps refusing HR fields (positive fact of J-02).
- Validate on the owner's iPhone.

**Effort:** M.

**Acceptance criteria:**
- The recipe employee changes their phone number and saves: 200.
- Sending an HR field from self-service is still refused.
- Mes heures shows the 3 recorded entries.
- The leave action is disabled with an employee-worded reason when ineligible.
- The manager's Home sentence opens the request.
- 0 `pageerror` on Mon espace, desktop and mobile.

---

### MF-3 — Commercial and documentary coherence (ChatGPT ruling)

**Goal.** The public site, signup, catalogue, prices, module availability and the help centre say only what the
product really does, and money shown equals money billed.

**Findings covered.**

Phase A (now):

| Area | Findings |
|---|---|
| Commercial authority and catalogue | R-004 (CM-02), R-046 (CM-07), R-045 (CM-05), R-126 (CM-06) |
| Dependencies, start-up path, billing flags | R-047, R-049, R-058 |
| Display that follows owner decisions | R-005 ⛔ OD-02, R-006 ⛔ OD-01, R-007 ⛔ OD-05, R-048 ⛔ OD-15 |
| Landing and signup copy | R-010, R-012, R-013, R-050 |
| Signature wording | R-011 ⛔ OD-06 for the provider |
| Sales flow | R-053 |
| Withdrawn Workflows and API | R-009: unpublish now, like MAT-01 |
| Help content pipeline | R-052: a versioned content migration path |
| Legal acceptance at signup | R-014 ⛔ OD-08 texts |

Phase B (last, after the M-F UI is stable, per ChatGPT): R-008 ⛔ OD-01/OD-02, R-051, R-054, R-055 ⛔ OD-16,
R-056, R-128.

**Scope in:**
- **One commercial authority everywhere** (`03` §5.1).
  - `PublicAddonController::index`, `RegisterCompanyUseCase` and `PricingEngine::forRegistration` use
    `ModuleCommercialPolicy::isPurchasable`, with a transient company built from JobDomain, plan and Market.
  - Signup surfaces activation refusals.
  - Preview modules are unlisted, or listed with a « Bientôt » badge and never priced.
  - `addon_pricing` shapes are normalised, with an explicit `included` / `internal` model.
- **Server-side consent.** A paid activation carries the quoted total or a quote id; the server refuses a mismatch
  (`08a`).
- **Contact sales.** « Contacter les ventes » records a request or says that the mail client will open.
- **Copy aligned with the shipped scope:** landing, signup trade card, module drawer copy, plan labels.
  - Where a decision is pending, the copy states the honest interim (« tarif par salarié : gratuit pendant le
    lancement »), as `03` §5.2 suggests.
  - No price is invented.
- **Help-centre content.**
  - Replace the inert seeder path with a versioned content migration (the MAT-01 fix pattern, `01da74f4`).
  - Phase B rewrites pricing, AI, security, reminders and Workforce articles against the stabilised UI, and adds the
    missing HR, planning, leave, payroll, DSN and DPAE articles.
- **Platform visibility.** Billing coherence alerts (« payé mais pas en service », « inclus à l'écran mais souscrit »)
  stay read-only (H5.2).

**Scope out:**
- retroactive billing, refunds or forced activation (forbidden without the owner, H5.2);
- building seat billing (only if OD-02 = a, then as its own sub-lot, effort L);
- any price change;
- a deletion engine (OD-07).

**Prerequisites (owner):**
- OD-01, OD-02, OD-03, OD-05, OD-06, OD-07, OD-08, OD-15, OD-16;
- the read-only PROD queries in H5.2 (owner-run).

**Dependencies:**
- Phase A needs MF-1 (signup and modules recipes).
- Phase B needs MF-6, MF-7 and MF-8 phase B, so that screenshots and paths in the articles are final.

**Regression risk and safeguards:**
- Medium to high on money paths.
- Safeguards:
  - signup recipe per plan with preview, internal and paid add-ons;
  - assertion that subscriptions equal activated paid modules;
  - renewal quote test for a « Souscrit » module;
  - no change to `AddonBillingListener` amounts;
  - the `08a` checks rerun as permanent tests.

**Effort:** M (phase A) + M (phase B). Add L if seat billing is chosen.

**Acceptance criteria:**
- `/api/public/addons` returns no preview module with a price and no internal module.
- A refused add-on at signup is shown to the user.
- Every claim on the landing page and signup traces to a working feature (checklist against `10` §3).
- The help-centre content migrates on an existing database.
- After the owner decisions, the « Inclus », « Souscrit » and per-employee displays match what renewal bills, checked
  on the recipe for company types #1, #5 and #6.

---

### MF-4 — Universality: declarative capabilities (C5/C6) and Platform-created JobDomain baseline

**Goal.**
- A trade created by Platform gets a usable start.
- No generic engine names a trade or hard-codes sector values.
- This follows the owner's « universality first » rectification (M-D status §1b).

**Findings covered:**
- P1: R-019 (U-02, U-07), R-020 (U-03), R-021 (U-08), R-022 (U-29), R-023 (empty start).
- P2: R-092 (U-01, C5), R-093 (U-05), R-094, R-095, R-096, R-097, R-098, R-099 (D-01), R-100 (D-04).
- P3: R-148, R-149 (⛔ OD-27), R-150, R-151, R-152, R-153, R-154, R-155.
- Enables R-127 later.

**Scope in** (`04` §6):
1. **Small Core capability contracts** with no sector values: `PopulationCapability`, `ActPresetCapability` and
   `ActivityCapability`.
   - Engines iterate the declared dimensions and values: no `VALUES` constant, no `in:roulant,sedentaire`.
   - The latent U-03 inference gets the `conventions` filter.
2. **Sector content lives with the sector.**
   - For example `app/Modules/Logistics/Jobdomain/*.php` returning plain arrays.
   - `JobdomainRegistry` becomes a loader and aggregator (about 100 lines; no giant registry).
3. **A Platform-editable overlay** (`jobdomains.capabilities` JSON) through the existing SystemSync « administered »
   pattern (ADR-832).
4. **Open activity registry:** the union of the JobDomain's activities and the activities contributed by modules.
   The UI reads it from the server.
5. **Legal base (SIRET, NAF, VAT, legal name, billing fields)** injected by Market or Core, never by the JobDomain.
6. **Platform « create JobDomain » baseline.**
   - It offers a proposal-free but complete start: legal base, universal documents and fields, a default owner and
     manager access profile.
   - The assistant (MF-7) states that the trade has no proposals yet.
7. **Mechanical moves:**
   - `transport_license` marked sectoral;
   - driving fields and `Shipment` model, widgets and home cards moved to Logistics contributions;
   - the undeclared Shipments → Workforce dependency declared.
8. **Architecture invariant test** in the `Invariant|Architecture|Boundary` suite. It fails when:
   - generic code contains a JobDomain key literal or a capability value literal;
   - Workforce imports `App\Modules\Logistics`.

**Scope out:**
- new trade definitions in code;
- convention rules for other IDCCs (legal data job, OD-09, R-156);
- TRM-1/2/3 (suspended);
- sector modules for other trades (R-127).

**Prerequisites:** none blocking. OD-27 (medical certificate tag, product and legal) for R-149 only.

**Dependencies:**
- MF-1.
- MF-5 uses the open activity registry.
- MF-7 uses the legal base and the baseline.

**Regression risk and safeguards:**
- Medium to high (logistics behaviour must not change).
- Safeguards:
  - before/after snapshot of logistics company outputs (population questions, documents offered, presets, act
    presets, road-crew notice) asserted byte-identical;
  - the K1–K4 universality API checks from M-D.3 rerun on a restaurant and a salon recipe JobDomain created **in the
    DB only** (fictitious), which `04` §5 shows is impossible today;
  - R-001 recipe kept green.

**Effort:** L.

**Acceptance criteria:**
- The invariant test passes with 0 sector literals in generic code.
- A Platform-created « Restauration (fiction) » JobDomain can declare its population values and activities without a
  deploy.
- Its first company gets the legal identity fields and a non-empty start.
- Logistics snapshots are identical.

---

### MF-5 — Company roles unification (target and phases from `05`)

**Goal.**
- One « Rôle » object from the company's point of view: work (position), access (RBAC profile and perimeter),
  qualifications and documents (requirements registry), sector origin.
- The RBAC engine is kept and Platform roles are untouched.
- Access is always granted explicitly, and an access change never silently changes a contract.

**Findings covered:**
- P1: R-024, R-025, R-026, R-027.
- P2: R-067, R-081, R-082, R-083, R-084, R-085, R-086, R-087 ⛔ OD-22, R-088 ⛔ OD-23 (later phase), R-089,
  R-090 ⛔ OD-24, R-091.
- P3: R-142, R-143 ⛔ OD-26, R-144, R-145, R-147.

**Scope in, by phase** (`05` §6.2). Invariants I1–I5 are checked at every phase:
- I1: no privilege elevation, effective permissions byte-identical per user;
- I2: no interruption;
- I3: contracts untouched;
- I4: no newly required item without adoption;
- I5: Platform untouched.

| Phase | Content | Gate |
|---|---|---|
| P0, dry run | Per-company report from the existing read-only tools (`jobroles:quality-report`, `rbac:least-privilege-report`, `requirements:compare --with-registry`, `legacyMapping()`, authority switch preview, `FieldRuleMigrationPlanner` plan mode) plus the position × access matrix. Run on a marked clone. | none |
| Quick fixes that need no data migration | R-081 (stop the `field_config` overlay under position authority, with the extended preview); R-090 session revocation; R-067 preselect the proposed basic access and never offer « Propriétaire »; R-147 check the preset | ⛔ OD-24 for R-090 |
| P1, additive schema | `workforce_job_roles.access_role_id` (nullable); optional `company_roles.kind`. Backfill only from the published function profile when the role is non-administrative. | ⛔ owner GO (schema + backfill) |
| P2, mapping proposal | Rules M1–M7 (`05` §6.3), conflicts listed (§6.4), never auto-resolved | ⛔ OD-12 |
| P3, company confirmation | One review screen per company | ⛔ OD-28 + owner GO (writes) |
| P4, authority switch | Including fields, reversible | ⛔ owner GO |
| P5, unified Role editor | Composition `05` §5.2: one list, capability view first, module assistant writing to the same Role, mismatch signal, « access-only » roles, R-082 enforced with adoption | ⛔ OD-11, OD-12 |
| P6 and P7, freeze then retire legacy writes | — | ⛔ OD-29 + owner GO |

**Scope out:**
- any change to `CompanyRole`, permissions, bundles, `MembershipSecurityPolicy` or `CapabilityAccessService`
  semantics;
- department and establishment perimeters (OD-21, out of scope);
- dated grants unless OD-23 says yes (then a later sub-lot);
- Platform roles;
- pay moved out of positions beyond the edit location (OD-26).

**Prerequisites (owner):**
- OD-11 vocabulary, OD-12 cardinality, OD-28 existing companies, OD-29 retirement delay;
- OD-22, OD-23, OD-24 and OD-30 for their parts;
- explicit GO before any phase that writes data.

**Dependencies:**
- MF-1 profile recipes.
- MF-4 open activity registry (R-083).
- NAV-A vocabulary (MF-6).
- NAV-B is delivered after P3.

**Regression risk and safeguards:**
- High (access).
- Safeguards:
  - I1 byte-identical permission comparison per `user_id` before and after each phase;
  - snapshots before P3/P4 (`FieldRuleMigrationPlanner` backup pattern, `CompanyPresetSnapshot`);
  - reversible authority switch;
  - `Adr96267RoleVersusPositionTest` kept green (a position never changes access);
  - recipe with owner, administrator, manager, driver, account-less person and external accountant (`05` §6.2 P5).

**Effort:** L, spread over phases. The dry run and quick fixes are M.

**Acceptance criteria:**
- The dry-run report exists for every recipe company, with 0 permission delta.
- After P5, a company sees one list of roles with no duplicated names, and adding a person preselects the proposed
  non-administrative access.
- A change of function proposes the access difference without applying it.
- The `field_config` overlay no longer applies under position authority.

---

### MF-6 — Navigation NAV-A to NAV-F (`06` §5)

**Goal.** Menus answer user questions, every setting is reachable where it is used, and one word means one object.
Everything stays declared in manifests.

**Findings covered:**

| Sub-lot | Findings |
|---|---|
| NAV-A | R-024 (vocabulary part), R-073, R-074, R-075 |
| NAV-B | R-026 (one « Informations & documents demandés » entry with « Par poste » and « Catalogue » tabs) |
| NAV-C | Delivered in MF-2 (R-018) |
| NAV-D | R-071, R-072, R-066, R-077 |
| NAV-E | R-078, R-079, R-080, R-133, and R-057 ⛔ OD-17 |
| NAV-F | R-130, R-131, R-132, R-076 ⛔ OD-20, R-134, R-135, R-136, R-137 |

**Scope in:**
- **NAV-A.**
  - « Rôle » only for access until OD-11.
  - « Postes » becomes the canonical tab key.
  - « Paramètres RH » is split into « Temps de travail » hub entries with the convention first (the entry itself
    comes from MF-7).
  - Labels are aligned (« Organisation », « Réglages » / « Paramètres » per scope).
- **NAV-D.**
  - « Paramètres » header buttons on Absences, Discipline, Parrainages, Documents and Planning (the ADR-962.57
    pattern).
  - Setting tabs always offered to their permission holders.
  - Contract register « Nouveau contrat » action with a person picker.
  - « Configurer » shown only when a module has a setup contract or a panel.
- **NAV-E.**
  - Notification topics next to orchestration.
  - Presets under Catalogue with one guard.
  - Feature flags under their own permission, or hidden until a flag is consumed.
  - Billing reads per the H5.3a orientation if OD-17 says so.
- **NAV-F.**
  - Remove the `decide` and `modules` spaces, the historical groups, the duplicate « Personnes » item and stale
    `routeNames` and i18n keys.
  - Profile becomes a single page.
  - Orphan consolidated previews are linked or removed.
  - Redirect guards are aligned (the ADR-418 rule, tested in MF-1).
  - Automations and integrations are refused at guard level if OD-20 says so.

**Scope out:**
- Markets placement;
- a new menu engine;
- an « À décider » entry;
- page deletion without a recorded decision (TERMINER or SUPPRIMER rows of `06` §4 only).

**Prerequisites:** ⛔ OD-11 for NAV-A wording; OD-17 and OD-20 for their parts.

**Dependencies:**
- MF-1, whose link sweep becomes the regression net.
- NAV-B after MF-5 P3.
- NAV-A before MF-7's « Cadre légal » entry.

**Regression risk and safeguards:**
- Low to medium (addresses kept; permissions differ between the merged entries in NAV-B).
- Safeguards:
  - `Adr914PhaseANavigationTest` updated;
  - the ADR-418 link sweep for every profile (0 × 403, 0 blank);
  - every old address redirects.

**Effort:** M in total (NAV-A S, NAV-B M, NAV-D S, NAV-E S, NAV-F S, per `06` §5).

**Acceptance criteria:**
- Each setting tab is reachable from its operational page by a holder of its permission.
- The hub sections read as questions.
- No manifest declares an empty space.
- The link sweep is green for all profiles.

---

### MF-7 — Settings, setup assistant and legal framework placement (`07`)

**Goal.**
- One visible « Cadre légal » (convention with establishment exceptions).
- A progressive setup assistant adapted to the trade.
- Regulatory settings governed, never free.
- Inert and technical settings removed from customers.

**Findings covered:**
- P1: R-028, R-029, R-044, and R-030 to R-037 ⛔ OD-13 / OD-14 for the policy choices.
- P2: R-101, R-102, R-103 to R-115.
- P3: R-157 to R-160.

**Scope in:**
- **« Cadre légal » entry** at the top of Réglages › Entreprise / Temps de travail.
  - It holds the company convention with per-establishment exceptions in the same list.
  - Onboarding reuses the same component (ADR-802).
  - The convention screen shows the decision first, rules as a compact table with one state chip, and legal ids in a
    detail drawer (`09` UX-07, §5).
- **Setup assistant** (`07` §7).
  - Steps 0–9 contributed by module setup contracts and readiness checks, ordered by the JobDomain `experience` data.
  - It pre-fills what the Market, convention or JobDomain knows, asks only what the company knows, and defers the
    rest.
  - It shows as a card in Réglages and a Home priority until ready.
  - For a Platform-created trade it switches to « create » mode (MF-4).
- **Regulatory guards.** These reuse the existing proposal, four-eyes and legal-review workflow; no value is invented.
  - Law import and social-model sync create dated proposals, never in-place edits.
  - The `validated` guard is added at `TimeCountingEngine.php:177`.
  - Public holidays become dated Market data.
  - VAT has one source per Market, and the dead key is removed.
  - Invoice numbering can only increase, with a reason.
  - Weekly reference, custom paid-leave category and minimum wage get bounds (warning or refusal per OD-13).
- **Hygiene.**
  - One week-start selector aligned with the regulatory week.
  - One overtime key.
  - Remove or wire the about 12 inert settings and the orphan APIs. The JobDomain-change API stays impossible: one
    JobDomain per company.
  - Hide the « c4 / legacy » switch (Platform-driven, effective date shown).
  - Smart defaults (pause, work days, maximum consecutive days, correction delay, AI default), one server default
    each.
  - Remove the dead Platform settings, fix the `/billing/config` merge, and store the e-mail identity.
  - Store the user's language.

**Scope out:**
- choosing regulatory values;
- turning on `regulatory.auto_apply` in production;
- moving Markets;
- a second settings hub.

**Prerequisites (owner):**
- ⛔ OD-13 (governance of Market data and company overrides, warning or refusal);
- ⛔ OD-14 (numbering);
- OD-09 (legal reviewer) to make validated values exist. Without it, the guards keep features inert, which is the
  honest state.

**Dependencies:**
- MF-4 (legal base, Platform-created baseline);
- MF-5 P2 (proposed access per position for the assistant's « Rôles & accès » step);
- NAV-A (hub sections).

**Regression risk and safeguards:**
- Medium to high (payroll, timesheets, invoices).
- Safeguards:
  - characterisation tests before each regulatory guard (the `07` CC1 method);
  - invoice issuance tests for VAT and numbering;
  - timesheet and payroll golden files on the recipe;
  - assistant recipe for a logistics company and a Platform-created company.

**Effort:** L.

**Acceptance criteria:**
- The convention is reachable in one click from Réglages.
- A new recipe company completes setup through the assistant without meeting « rôle / poste » or « c4 / legacy ».
- No regulatory value can be lowered below its Market or convention value without the governed path.
- Every visible setting has a consumer.

---

### MF-8 — UX/UI design-system pass (`09`)

**Goal.**
- Accessible (WCAG 2.2 AA), French and consistent screens.
- Overloaded screens simplified without changing business engines.

**Findings covered:**

| Phase | Findings |
|---|---|
| A, systemic | R-038 to R-042 (P1), R-123, R-118, R-119, R-074 (glossary part), R-116 ⛔ OD-25, R-161, R-162, R-163 |
| B, per-screen | R-043, R-068, R-069, R-070, R-117, R-120, R-121, R-122, R-124, R-125, R-164 |

**Scope in.**

Phase A:
- contrast tokens for tonal buttons, captions and table headers, in light and dark mode;
- a global focus ring;
- closed drawers unmounted;
- a required `label` on `AppSelect` and `AppTextField`;
- tooltip names;
- `formatDate`, `formatDuration` and `formatMoney` as the only formatters, with a lint rule against
  `toLocaleDateString` in pages, and the `en-US` hard-code removed;
- a French label layer for seeded roles, manifest names and audit events (no slugs or enums shown), and the Vuexy
  footer and theme menu translated;
- `useConfirm` and `ConfirmDialog` retired in favour of `AppConfirmDialog` with verb buttons;
- `AppPageHeader` with one `h1` everywhere;
- one glossary (Personne / Collaborateur…, Métier, Fonctionnalités);
- theme as a personal preference (OD-25).

Phase B (`09` §5):
- pay run ordered stepper → KPIs → grouped blockers → lines;
- coherent payroll statuses (J-14);
- homes with one « À traiter » list and at most 6 default widgets;
- lists with counts **or** KPI cards, 2 visible filters, the scope stated in empty states;
- company 360 with 4 tab groups and status once;
- catalogue with at most 2 navigation levels;
- planning metrics made consistent;
- one definition of « member » for counts;
- the billing sentence template.

**Scope out:**
- a redesign or new visual identity;
- business engine changes;
- moving pages (that is MF-6).

**Prerequisites:** OD-25 (theme permission gate) only.

**Dependencies:**
- Phase A after MF-1 (smoke + axe in CI).
- Phase B after MF-6 and MF-7, so restructured screens are not simplified twice.

**Regression risk and safeguards:**
- Low to medium (wide but shallow).
- Safeguards:
  - `me3-ux-surfaces.spec.js` and `me3-ux-interactions.spec.js` turned into gates: axe `label` = 0 and contrast
    failures falling on the 48 surfaces;
  - screenshot review in light and dark mode;
  - owner iPhone check for employee screens.

**Effort:** L (A: M, B: M to L).

**Acceptance criteria:**
- axe `label` and `aria-tooltip-name` violations reach 0 on the 48 surfaces, and contrast failures fall from 31 to 0
  surfaces in light mode.
- The keyboard walk never leaves the viewport.
- There is one date format and one duration format (French).
- No English or raw key is found by the `me3` text scan.
- The pay run shows the next action above the fold.

---

## 3. What needs an owner decision before starting (summary)

| Lot | Can start without the owner | Waits for the owner |
|---|---|---|
| MF-1 | everything | OD-04 (dataset #6) |
| MF-2 | everything | OD-18 (product, ChatGPT) and OD-19 for two refinements |
| MF-3 | the commercial authority, honest interim copy, unpublishing withdrawn features, the content migration path | OD-01, OD-02, OD-03, OD-05, OD-06, OD-07, OD-08, OD-15, OD-16 for the final displays, texts and help |
| MF-4 | everything | OD-27 (medical certificate tag) |
| MF-5 | P0 dry run, quick fixes (except session revocation) | OD-11, OD-12, OD-28, OD-29, OD-24, OD-22, OD-23; explicit GO for every writing phase |
| MF-6 | NAV-D, NAV-E (except billing reads), NAV-F (except guard-level hiding) | OD-11 (NAV-A), OD-17, OD-20 |
| MF-7 | the « Cadre légal » entry, the assistant shell, hygiene, the `validated` guard | OD-13, OD-14 for regulatory policies; OD-09 for validated values to exist |
| MF-8 | everything | OD-25 (theme) |

Not in any lot, owner only:
- OD-07 deletion engine;
- OD-09 legal reviewer;
- OD-10 external accesses;
- OD-21 perimeters;
- R-156 convention rules for other trades (legal data).
