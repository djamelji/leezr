# ADR-914 — Phase A delivery (local only)

Scope: navigation and permission foundations decided in ADR-914.2 (DP-2 = A, DP-4 = B, DP-10 = B, DP-16 = A), FA-31
fix, FA-32 foundation. Decisions recorded as **ADR-914.3** in `docs/bmad/04-decisions.md`. Nothing pushed, nothing
deployed, no migration, no `system:sync` on `leezr`, no business write on `leezr.test`, no global scheduler.
**Publication stays blocked by the security remediation (phase 0, ADR-914.2) — no remote operation without a specific GO.**

## 1. Method (before modifying)

| Step | How |
|---|---|
| Branch / tree | `dev` @ `8c20edce`, uncommitted files of others identified and left untouched (DMS-ARCHITECTURE.md, zip, captures) |
| Fresh clones, autonomous fixtures | `leezr_audit_pa0` (before), `pa1` / `pa2` (after) built by the same chain: clone → profiles → migrate **on the clone** → company fixture (106, new `scripts/audit842-company-fixture.php`) → recipe fixtures → `system:sync` **on the clone** → phase-A profiles (`scenarios/pa-fixture.php`) |
| Identity of the served build | `/api/_recipe/identity` (code SHA, DB, scanner) + manifest SHA + freshness gate in `tests/e2e/global-setup.js` (it refused a run while `DecisionList.vue` was newer than the build — the gate works) |
| Isolated "before" | a `git worktree` at `8c20edce` with its **own** vendor (a symlinked vendor loaded the modified `app/` — caught, rebuilt, the "before" data re-taken) |
| Initial state | `traces/matrix-before.json` (16 profiles: menus, pages, APIs, home), `traces/journeys-before.json`, `captures/*-avant.jpg` |
| Reference campaign | full E2E on both servers, failures compared (§6) |

## 2. Navigation — before / after (owner)

| Before (17 entries) | After |
|---|---|
| Accueil · **À décider 11** · Équipe (**Vue RH**, Personnes, Embauches, Communication, Contrats) · Planning & temps (Planning, Temps & pointages, Absences) · Documents · Préparation de la paie · Expéditions · **Modules** · Réglages | Accueil · Équipe (Personnes, Embauches, Communication, Contrats) · Planning & temps (**Aujourd'hui**, Planning, Temps & pointages, Absences) · Documents · Préparation de la paie · Expéditions · Réglages |

- Decisions: reached from the Home widget only — no entry, no badge (DP-1 / DP-10). The list page stays (`/company/workforce/requests`, opened by the widget).
- « Vue RH » becomes **Aujourd'hui** under Planning & temps (the live day of the team is operational, not HR).
- « Modules » becomes **Fonctionnalités**, a section of Réglages (DP-2).
- Réglages = five sections: Entreprise · Organisation · Accès · Fonctionnalités · Abonnement (+ « Avancé » folded). The former documents / automation / work sections are merged into Organisation. No Market / JobDomain / Preset / Platform vocabulary on the Company side (`tests/js/company-vocabulary.test.mjs`).
- Automations and integrations: not offered (DP-16); Platform keeps its technical controls.
- The Planning view bar (VTabs) is removed: the views are the menu entries themselves.

Per profile (full diff: `traces/matrix-diff.txt`):

| Profile | Change |
|---|---|
| planning, planning-op, pay-read, manager, emp-mgr | lose Contrats, Communication, Organisation / Paramètres RH (they only held `workforce.view`) — pages **and** APIs now 403 |
| rh-nopay, rh-op, abs-noconf | gain **Absences** (they handle the files without having to « request for themselves ») |
| admin-flag-only (administrative role, 0 permission) | opens nothing; « Personnaliser » disappears |
| rh-op (non-administrative, with dashboard rights) | « Personnaliser » appears (it follows the catalogue, not the flag) |
| employee, driver, Platform profiles | unchanged |

0 error, 0 unexpected 403 on the 16 profiles after (`traces/matrix-after.json`).

## 3. Permission matrix (server-enforced)

| Surface | Required | Before |
|---|---|---|
| Paramètres RH, Organisation, rules, time policies, work-time / breaks config, acts catalogue (reads) | `workforce.view` **and one of** `workforce.admin`, `workforce.manage`, `settings.manage`, `workforce_contract.view`, `workforce_signature.admin` (`WorkforceSettingsAccess`) | `workforce.view` |
| Departments, job roles, week start (shared referentials) | `workforce.view` | same |
| Contract register | `workforce.view` + `workforce.contracts` | `workforce.view` |
| Communications | `workforce.announcements_manage` or `workforce.view_all` | `workforce.view` |
| Absences (menu + leaves, calendar, statistics, types, balances) | one of `leave_request`, `leave_view_all`, `leave_approve`, `leave_manage` (menu: the three collective ones) — controllers keep their own scoping | `leave_request` required |
| Fonctionnalités | `modules.manage` | same |
| Dashboard layout (Personnaliser) | dashboard catalogue rights; widgets not allowed are not stored | administrative flag |
| FA-32 decisions | `workforce.leave_manage` | — |

No permission created, none widened silently, the delegation policy (admin-only permissions) unchanged. Writes keep
their finer permissions. No business operation on read (proved for FA-32 by `Adr914PhaseANavigationTest`).

## 4. FA-31 and FA-32

- **FA-31**: `WorkforceRuleResolver` no longer shows raw keys (`daily_rest_min_hours`): the rule's label, or « cette règle » when none.
- **FA-32 foundation**: `AbsencePolicyDecisions` lists enabled absence types whose policy is not confirmed (`absent` / `proposed`) as read-only decisions linking to the absence configuration. No rule invented: it states that, until confirmed, no proof is required and no extension is possible — the current engine behaviour. Alert rules themselves are left to phase B.

## 5. Journeys (real clicks from the Home page, `traces/journeys-*.json`)

| Journey | Before | After |
|---|---|---|
| Decide (owner) | 1 click | 1 click (widget) |
| Open Fonctionnalités (owner) | 1 | 2 (Réglages → Fonctionnalités) — accepted: rare, configuration task |
| Open absences, HR without « request for self » | impossible | 2 |
| Open the contract register, planning-only profile | 2 | refused (intended, DP-4 / FA-06) |
| Open HR settings, manager | 2 | refused (intended, DP-4) |
| Open the team's day (owner) | 2 | 2 |

## 6. Test results

| Suite | Result |
|---|---|
| PHPUnit (full) | **5241 passed, 13 skipped, 0 failed** (23 tests encoding the former rules updated; new `Adr914PhaseANavigationTest` 7 tests / 84 assertions) |
| JS (`tests/js`) | **80 / 80** |
| `pnpm build` | OK (rebuilt after the last front fix) |
| E2E full, before (pa0) | 507 passed / **50 failed** / 14 skipped / 1 did not run |
| E2E full, after (pa2) | 515 passed / **41 failed** / 14 skipped / 2 did not run |

Comparison (`traces/e2e-failures.txt`):

- **37 failing before and after** — pre-existing, not caused by phase A (recipes audit842-*, ui-lab, platform usage, hrux4/5, planning grid / copy / undo, wsig12…).
- **13 failing before only** — repaired (onboarding with the simulated scanner, working-time tabs, hiring recipe, UX0 navigation ×3, UX5 hub, partial absence, generated documents, billing persona, self-service signatures).
- **4 failing after only**, requalified one by one on the after server:
  1. `ux6-modules-nav` — encoded « Modules is a main entry, not in Réglages », reversed by DP-2 → spec rewritten (Fonctionnalités in the Réglages hub, reached from it, still refused without `modules.manage`) → **passes**.
  2. `workforce-nav-e2-recette` (ops) — expected Organisation / Paramètres for a profile holding only `workforce.view`, reversed by DP-4 → spec updated → **passes**.
  3. `m7-lot4-recette` responsive — « stuck loading » on Documents: the « Analyse en cours… » chips of two documents uploaded by the onboarding recipe, **which failed before and now passes**; with no queue worker in the recipe the analysis stays pending. Data-order effect, not a phase-A change (the same probe on the before server shows no such documents). Kept as an anomaly.
  4. `dashboard-p1-a11y` — 1 contrast violation: the « Recommencer une période » button of the clock widget (success tonal, 1.94:1). It only appears once the owner has clocked out during the campaign; the component is untouched by phase A and the same probe on the before server (owner never clocked) shows none. **Pre-existing defect revealed by data** — listed below.

## 7. Remaining regressions and anomalies

| # | Item | Status |
|---|---|---|
| R-1 | Clock widget « Recommencer une période » contrast 1.94:1 (`PersonalHome.vue`, success tonal) | pre-existing, to fix in the UI pass (phase C) |
| R-2 | Onboarding scan stays « Analyse en cours » with no worker → the responsive recipe sees an indeterminate loader | recipe order / worker; decide whether the recipe runs the scan job (phase B) |
| R-3 | « Structure » surface still gated by the administrative flag: a non-administrative HR has no Documents entry | needs the driver-role cleanup (data GO, ADR-840) |
| R-4 | FA-07: the employee still has « Temps & pointages » next to Mon espace | phase C |
| R-5 | planning-op: the time page asks for the cockpit board without the right (403 in the console, before and after) | pre-existing, phase C |
| R-6 | 37 pre-existing E2E failures | unchanged by phase A, to be treated in the stabilisation phase |
| R-7 | Lint: the baseline already had errors; phase A adds only `camelcase` on `absence_policy` (API type key) | accepted |
| R-8 | The before and after E2E campaigns ran concurrently (two servers, two clones) | timing noise possible; the 4 new failures were rerun alone |

## 8. Captures

`captures/<screen>-<device>-<theme>-avant|apres.jpg`: Accueil (desktop light / dark, phone), Réglages (desktop light /
dark, phone), Planning (light / dark), Aujourd'hui, decisions « politiques d'absence », Fonctionnalités, HR home and
absences, planning-only home, employee home (desktop, phone). Same profiles, same viewport, isolated before server.

## 9. Commits and synchronisation

- One local commit on `dev` (this delivery). **No push.** Origin is behind by the ADR-914 commits (b82201ad, 054e16c3, 8c20edce) and this one.
- Before any publication: phase 0 security remediation (rotation, privilege reduction, revocation, history) with its own GO.
- On a target environment, phase A needs **no migration** and **no data change**; users whose role only held `workforce.view` lose Organisation / Paramètres RH / Contrats / Communication by design — announce it with the release notes.
- Clones `leezr_audit_pa0/pa1/pa2` kept locally for review (marked recipe clones; can be dropped).
