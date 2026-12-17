# R2.3 — Accueil Company (LEEZR ONE) : framing

Branch `leezr-one/r2.3-prep` (from `origin/leezr-one/r2.2`, `4ed66202`). Status: preparation (commit `66047877`), then implementation after the answers of §9.
Readiness: **ready** — Q1–Q6 answered by ChatGPT on 2026-12-17 (§9), implemented on this branch (§10).
Sources: `preparation/R2.3-PREPARATION.md` (audit 16/12, design branch), `R2-DECOUPAGE.md` §R2.3, `R2.2/RECEPTION.md`,
sovereign sketch `reference-sketches/svg-originals/accueil-cockpit.svg` (680 × 410, design branch), `CONTRATS-ACCUEIL.md` (D3).
Directing rule (architect): **no new business service or home read model**; the home renders the five existing
contribution mechanisms (priorities, decisions, home actions, widgets, live). A gap = an extension of an existing contract
or a contribution from an existing module manifest, never an "accueil" endpoint.

## 1. Blocks, sources, gaps (top → bottom, sketch order)

| # | Block (sketch) | Source (existing) | Permission · module | Gap |
|---|---|---|---|---|
| B1 | En-tête « Bonjour, Nicolas. / Voici ce qui se passe… » (replaces `AppPageHero`) | `auth.user.first_name`, `auth.currentCompany.name` (store, no request) | core | Date is computed in the browser timezone (`WorkspaceHero.vue:20-22`); company timezone only via `/workforce/cockpit` `timezone` → **G1** |
| B2a | Votre journée · En activité « 38 sur 42 » | `GET /workforce/cockpit` → `HrCockpitReadModel::build` `present[]`, `headcount` | `workforce.view` + scope · `workforce` | Cost ~20 queries per live event; `:73` unbounded → **G2** (summary view of the same read model) |
| B2b | Tournées « 27 · 24 en cours » | widgets `shipments.today`, `shipments.in_transit` via `POST /dashboard/widgets/data` | `shipments.view` · `logistics_shipments` | No Logistics `LiveEvents` → polling only → **G3** |
| B2c | À traiter « 3 · dont 1 urgente » | `decisions.total` (`/decisions`) + `priorities[]` (`/dashboard/priorities`), one shared count rule | per provider | « urgente » = severity `error` (exists); « avant midi » not possible (no `due_at`) |
| B2d | Couverture planning « 96 % · 1 poste à pourvoir » | `GET /workforce/planning/coverage/summary` → `CoverageReadModel::forRange` | `workforce.planning_view` · `workforce_planning` | Not filtered by reader scope → **G4** (blocking for team managers) |
| B3 | Vos priorités (≤ 4 rows, « Traiter → », « Tout consulter ») | `/decisions` items (grouped by `type`, 2 first `employee.name`, `since`) + `/dashboard/priorities` | per provider | Contract `HomePriority` has no subject/detail → **G5** (optional `subject`, `detail`, `due_at`); « Planning de demain » has no provider → **G6** (`WorkforcePlanningModule` priority provider over `CoverageReadModel`) |
| B4 | Leezr vous accompagne « 42 collaborateurs sur 45 inclus · Comparer les abonnements » | `GET /company` → `member_quota` (`MemberQuota`) | `billing.manage` · `core.billing` | Only Starter has a limit; depends on **R3** → **not rendered** in R2.3 unless a real limit exists (Q2) |
| B5 | Activité de l'entreprise (frise du jour) | same `/workforce/cockpit` payload: `today[]`, `present[].since`, `late[]`, `now_wall` (0 extra request) | `workforce.view` · `workforce` | Logistics departures/returns: `Shipment.scheduled_at` not served per hour → **G7**; V1 = HR milestones only |
| — | Kept outside the main view | Onboarding (owner, head group of B3 while incomplete); widget grid (folded « Indicateurs », layouts untouched, ADR-816); `PersonalHome` → one « Ma journée » line; `QuickActionsBar` removed from default view | as today | Q3, Q4 |

Rule D3 n°4: a figure without an active **and** permitted source is not rendered; 0 figure → no B2. Cell count `--n` is
decided **without network** (`canModule` + `can`, synchronous stores).

## 2. Role and permission variations

| Role (fixture) | B2 cells | B3 | B4 | B5 |
|---|---|---|---|---|
| Owner (`owner@leezr.test`) | up to 4 | all providers + onboarding group | if limit (R3) | yes |
| Manager (`manager@leezr.test`) | En activité (scope), À traiter; Couverture only after G4 | scoped providers | **never** (no `billing.manage`) | scoped |
| RH without pay (`rh-nopay@leezr.test`) | per permissions | no payroll decisions | never | yes |
| Plain member (`bob@leezr.test`, field worker — `salarie@` holds management rights) | none → no B2 | own items only, or calm state | **never; no price, plan name, amount or « abonnement » word anywhere on /home** | not rendered |
| Read-only (`consultation@leezr.test`) | view figures, no « Traiter » action that would 403 | rows link to view, not to act | never | yes if `workforce.view` |

Invariant: a module disabled → its cell/rows/segments absent, never a 0 or an empty box.

## 3. States

- **Loading**: skeletons of the exact shape (B2: `--n` cells, never 1; B3: min(4, reserved) rows of 56 px; B5: fixed height). B1 has no async content.
- **Empty**: B3 « Rien à traiter » in the reserved height; B2 with 0 cells not rendered (decided before network); B5 without shifts today: one-line calm state.
- **Error**: replaces content **in the same box** (same height) with « Réessayer »; no `v-if="!failed"` removal. Partial (`unavailable` provider): rows rendered + one discreet line.
- **CLS** < 0.05 at 390 and 1440, DPR 2, throttled network (PerformanceObserver `layout-shift`). Any data-dependent block (onboarding, offer) sits below already painted content.

## 4. Real time

| Block | Mechanism (existing) | Prefixes |
|---|---|---|
| B2a, B5 | `useLiveRefresh` (`core/live/useLiveRefresh.js`) | `time.`, `leave`, `shift`, `employee.`, `presence.` |
| B2c, B3 | decisions store `EVENTS` (`core/stores/decisions.js:11`) + priorities moved from manual to `useLiveRefresh` | same as decisions + `document`, `contract` |
| B2d | `useLiveRefresh` | `shift` |
| B2b | polling (no Logistics events, G3) | — |
- Label « En direct » **only** when `liveClient` status = `live`; `degraded` (polling, `BROADCAST_CONNECTION=log`) → « Actualisé à HH:MM »; `offline` → « Hors ligne ». Never a lying « En direct ».
- Two-session check: decision approved in session A → B2c and B3 updated in session B without reload (≤ polling interval).

## 5. FR/EN, long labels, widths

- All strings in `locales/fr.json` / `en.json` under `home.cockpit.*`; no English on the French screen; pluralisation through i18n (`1 demande` / `2 demandes`).
- Long labels: names (« Marie-Charlotte de La Rochefoucauld-Montbazon »), company name ×2, EN strings; rows ellipsize with `title`, never spill.
- 1440: B2 one row of `--n` cells, B3 + B4 side by side (sketch), B5 full width. 1280: same grid, page 940 px. 390: single column, B2 2×2, rows full width, no horizontal scroll, B4 below B3.

## 6. Acceptance criteria (measurable)

1. WHEN `/home` loads at 1280/1440/390 FR/EN (+ long labels) THEN `ui-geometry-guard` reports 0 finding on the 8 rules (overlaps, spills, truncated, clipped, placeholders, rows, icons, fonts) — anchor `ui-geometry-guard.spec.js` (`E2E_GEOMETRY_PAGES=/home`) + `r23-company-home.spec.js`.
2. WHEN the home is shown THEN `AppPageHero` / `.lz-hero--workspace` is absent and B1 is one heading + one sentence — anchor spec « header ».
3. WHEN a module is disabled or a permission missing THEN its cell/row is absent (not 0) — anchor unit `dayCells`.
4. WHEN the live status is not `live` THEN « En direct » is absent — anchor unit `liveLabel` + spec.
5. WHEN a real plain member (`bob@leezr.test`, non-administrative field-worker role, workspace « home ») opens /home THEN he gets the self-service home (no `r23-home-root`, no day band) and THEN no price, currency, plan name, quota or « abonnement » text in the DOM — anchor spec « member never sees prices ».
6. WHEN loading THEN B2 skeleton has `--n` cells and CLS < 0.05 — anchor spec « CLS ».
7. WHEN a provider fails THEN the block keeps its box height and shows « Réessayer » — anchor spec « error same box ».
8. WHEN a decision changes in session A THEN session B updates without reload — anchor spec « two sessions ».
9. B3 shows ≤ 4 rows sorted urgences → décisions → échéances → paramétrage, one action per row — anchor unit `priorityRows`.
10. Non-regression: the **17 reference specs (61 tests)** of R2.2 reception stay 61/61 on a fresh clone; specs using `workspace-hero*`, `home-team-*`, `home-priorities*`, `home-action-*` (ADR-775) are migrated in the same lot (`ux1-home`, `audit842-workspace857-recipe`, `mf2-self-service-recipe`), behaviour identical; `node --test tests/js` green except the R2.3 red file until implementation.

## 7. RED tests (this branch)

- `tests/js/r23-company-home.test.mjs` — pure contract of `resources/js/core/home/companyHome.js` (not yet written): `dayCells`, `priorityRows`, `liveLabel`, `showOffer`, `timelineMilestones`. Fails by design.
- `tests/e2e/r23-company-home.spec.js` — skeleton on `data-test="r23-home-*"` anchors; fails by design. Run only on a marked clone (ADR-831).

## 8. Blocking questions for ChatGPT

- **Q1 (G4)** Coverage cell for a team manager: hide it until `CoverageReadModel` is filtered by reader scope, or show it to company-wide roles only?
- **Q2 (B4)** « Leezr vous accompagne »: hidden entirely in R2.3 (R3 dependency), or rendered for Starter only when `member_quota.limit` exists?
- **Q3** Widget grid: folded « Indicateurs » section under B5, or a dedicated page? (layouts must not be rewritten)
- **Q4** `QuickActionsBar` removed from the default view (actions stay in search/spaces): confirm.
- **Q5 (G5/G6)** Extending `HomePriority` with optional `subject/detail/due_at` and adding a `WorkforcePlanningModule` priority provider: in R2.3 scope, or R2.3 ships without « Planning de demain » and rich subtitles?
- **Q6 (G2)** Add a `view=summary` variant to `HrCockpitReadModel` (+ date bound on `:73`) in R2.3, or accept the full cockpit payload on the home?

## 9. ChatGPT answers (2026-12-17)

| Q | Answer | Consequence |
|---|---|---|
| Q1 | Planning coverage is limited to the scope the user is authorised for : a team manager sees their own team only. | `CoverageReadModel::forRange(…, employeeIds)` ; `GET coverage/summary` passes `WorkforceAccess::scopeIdsOrNull($request, 'planning')` (needs of the reader's teams, covered by the reader's people ; a company-wide need is not in a team perimeter). |
| Q2 | Offer panel only when the offer is real and the company eligible ; otherwise hidden. | `showOffer` : `billing.manage`, not suspended, a real member limit (only the limited plan has one, so a larger plan exists) and ≥ 80 % of it used. Otherwise not rendered (no reserved hole). |
| Q3 | Complementary widgets go below the cockpit. | The widget grid (« Vue d'ensemble », Personnaliser, saved layouts untouched) stays, under the cockpit, the start-up card and the person's own block. |
| Q4 | Quick actions stay, compact and contextual. | The server-filtered home actions (`home: true`, ≤ 6) are small tonal buttons under the header, one `home-action-<key>` each (ADR-775). |
| Q5 | Enriched priorities are in scope ; planning anomalies must be real only, never invented. | `HomePriority` optional `subject / detail / due_at` (G5) ; `PlanningHomePriorities` lists only the declared needs tomorrow's planning does not fill (G6). |
| Q6 | A summarised HR cockpit with targeted refresh, not a full reload on every live event. | `GET /workforce/cockpit?view=summary` (G2) ; each home source refreshes on its own events only (`useHomeCockpit`). |

## 10. Gaps closed (minimal, additive)

| Gap | Change | Test |
|---|---|---|
| G1 | No browser date : the sketch's sentence has none ; the company's day (coverage) uses `currentCompany.market.timezone`, the timeline the server's `now_wall`. | — |
| G2 | `HrCockpitReadModel` `view=summary` (counts + `today[]` without names, lists, filters, deadlines, per-person states) ; `replaces_shift_id` bounded to today's shifts (both views). | `R23CompanyHomeContractsTest::test_g2…` |
| G3 | `shipment.created` / `shipment.status_changed` in the outbox (audience `shipments.view`). | `…test_g3_g7…`, e2e two sessions |
| G4 | Coverage in the reader's planning perimeter (Q1). | `…test_q1…` |
| G5 | `HomePriority::enrich` ; `onboarding_incomplete` (nearest arrival) and `contract_deadlines` (nearest deadline) name their first subject. | `…test_g5…` |
| G6 | `WorkforcePlanningModule` → `PlanningHomePriorities` (`planning_gaps_tomorrow`). | `…test_q5…` |
| G7 | `shipments.today` widget data adds `departures` by hour of the company's wall clock (count unchanged). | `…test_g3_g7…` |

## 11. Implementation notes

- Front : `core/home/companyHome.js` (pure rules, `tests/js/r23-company-home.test.mjs` 9/9), `composables/useHomeCockpit.js` (sources +
  targeted live refresh), `components/home/cockpit/` (`HomeDayBand`, `HomePriorityList`, `HomeOfferPanel`, `HomeActivity`),
  `CompanyHome.vue` (header + cockpit ; `WorkspaceHero`, `WorkforceTodayBand`, `HomePrioritiesSection`, `QuickActionsBar` no longer on
  the company home ; the employee's own home keeps its hero). i18n `home.cockpit.*`, `home.priorities.planning_gaps_tomorrow` (fr / en).
- Sizes follow the design-system tokens (R2.2 directive), the sketch gives the proportions : page title 32, KPI 36, sections 20,
  rows 16 / 13, band and boxes radius 18 / 16. Deltas vs the sketch, by decision : the everyday actions row (Q4) ; no offer
  panel on a plan without member limit (Q2) ; the decision rows read « Congés 2 » (label + count, the same label as « À décider »).
- Red-spec corrections after the answers : the plain-member test now uses a REAL plain member, `bob@leezr.test` (seeded,
  role « Chauffeur-livreur », non-administrative, archetype field_worker, server workspace « home » — all asserted from
  `/api/my-companies`, no management permission) and asserts the self-service home (`workspace-hero`, no `r23-home-root`),
  no day band, no offer, no price / plan / quota text (`salarie@` was rejected : it holds management rights) ; « En direct » reads the band's own
  `data-status` (no window hook) ; the two-session check uses a shipment (G3) ; the error box is compared to the reserved loading box.
- Real vs SVG : `captures/accueil-1440-real-vs-svg.jpg` (real | SVG | 50/50), `accueil-1280-real.jpg`, `accueil-390-real.jpg`,
  `accueil-1440-full.jpg`.

## 12. Gates (2026-12-17)

| Gate | Result |
|---|---|
| `node --test tests/js` | 165 / 165 (R2.3 unit file 9 / 9) |
| PHPUnit `Invariant\|Architecture\|Boundary` + Coverage, Cockpit, HomePriorit, Shipment, Widget, Dashboard, Planning, Live, R23, Ux1 | 652 run, 1 failure (missing `home.priorities.planning_gaps_tomorrow` label) fixed ; re-run 131 / 131 |
| ESLint (CI config) on the touched JS / Vue | 0 |
| Fresh clone `leezr_recipe_r23a` (`reference-env.sh`, same schema / data fingerprints as R2.2), `vite build` of this branch | |
| `r23-company-home.spec.js` | 20 / 20 (CLS < 0.05 at 390 / 1440, two sessions without reload, geometry 1280 / 1440 / 390 FR / EN + long labels) |
| The 17 reference specs | **61 / 61** (10.8 min) |
| `ui-geometry-guard.spec.js` | 10 / 10 |
| `ux1-home.spec.js` (migrated), same clone, **r2.2 build vs r2.3 build** | identical on both : 5 passed, 1 skipped, 3 failed — `pay@` / `consultation@` 401 (accounts absent from the reference seed) ; owner journey times out on role option « Driver » (the role is « Chauffeur-livreur »). Pre-existing, not introduced by R2.3 |
| `audit842-workspace857-recipe.spec.js` (migrated) | run on `leezr_audit_r23` (marked copy of the same clone ; the spec's guard needs a `leezr_audit*` name) with the missing accounts created by `scripts/recipe/r23-fixtures.php audit` (clone-guarded, not the seeders) : **9 / 10 on both builds, identical** — « Autre métier … paie » : the payroll role (`workforce.view`, `payroll_prepare`, `payroll_view`) has an EMPTY widget catalogue, so the home renders neither a tile nor `home-overview-empty` (container hidden when the catalogue is empty — r2.2 behaviour) ; consultation@ passes |
| Offer panel (Q2), `r23-company-home` test « Starter plan at 80 % » | `scripts/recipe/r23-fixtures.php offer` : « Pending Approval Co » (Starter, 5 seats) → 4 / 5. Owner : panel visible « 4 collaborateurs sur 5 inclus » at 1440 / 1280 / 390 ; ops manager (management, no billing.manage) and driver of the same company : 0 panel node, no quota / price text. `captures/offer-{1440,1280,390}-real-vs-svg.jpg` |
| `r23-company-home.spec.js` after these changes | **21 / 21** |
Clone dropped, server stopped, generated files restored.
