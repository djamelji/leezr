# EMP-FIX-01 — no predictable 403 on the employee's « Aujourd'hui » (reception)

Branch `fix/emp-fix-01` from `7bfd2d2e`. Input : `R2-leezr-one/preparation/EMPLOYEE-PREPARATION.md` (E1, E2, E3, double toast).

## Fixes

| # | Cause | Fix |
|---|---|---|
| E1 | `MyWork.vue` mounted `_MyWorkIncidents` for every employee ; it called `GET /workforce/me/work-incidents` (`company.access:use-module,workforce_incidents`) and showed a 403 toast on every opening when the module was off | Capability `work_incidents` = active HR record + `workforce_incidents` in `PersonalSpaceReadModel` (canonical source, `GET /profile/space`) ; `MyWork.vue` mounts the section on `employee && space.can('work_incidents')`. Route guard unchanged |
| E2 | `modules.inactive_for_company` (« activez-la dans Réglages › Fonctionnalités ») sent to every reader | `CompanyAccess::moduleInactiveMessage()` : owner / `modules.manage` → the current text ; anyone else → `modules.inactive_for_member` (« Cette fonctionnalité n'est pas activée pour votre entreprise. Contactez votre responsable. », FR/EN — the server has no AR lang files, AR falls back as before). Used by `EnsureCompanyAccess` (use-module) and `EnsureModuleActive`. Responses add `code: module_inactive` ; status stays 403 |
| E3 | `module-unavailable.vue` « on request » option told everyone to contact sales from Réglages | `contactSales` only when `canManageModules` ; otherwise `option.contactSalesMember` (« … n'est pas activée pour votre entreprise. », FR/EN ; `ar.json` has no `moduleUnavailable` namespace) + the existing « ask an administrator » hint |
| Double toast | `MyHours.vue:129`, `AbsenceFileDrawer.vue:20` toast after the global 403 toast | **Not changed** : the toast is a single `VSnackbar` slot (`App.vue:46`, `useAppToast` overwrites `message`), so the second call replaces the first with the same server text — never two visible toasts. Cause not confirmed as a visible defect |

| Live (review) | The personal capabilities were loaded once : a module switched in another session left the section stale | `modules.changed`, `rbac.changed`, `plan.changed`, `jobdomain.changed` invalidate `me:space` ; the runtime refreshes the personal-space store on that topic AND in the polling profile (no SSE, 30 s) — `refresh()` keeps the last answer on failure and never toasts. Incidents, Planning and Leave sections follow without a reload |
| Option A (architect) | A former employee (`terminated`, membership still authorised) : the UI hid everything while `MyWorkIncidentController::me()` served reads AND writes (observations, contest) | Capability `work_incidents_readonly` (terminated + module) → « Mes documents › Incidents professionnels », read-only (« Consultation seule depuis la fin de votre contrat. », no observe / contest button). Server : `index` returns `read_only` ; `observe` and `contest` answer 403 `discipline.mine_read_only` for a former employee. Reads unchanged : own incidents (never description / witnesses / internal events), notified convocations and sanctions with their letters (read + download), communicable pieces. Drafts (prepared letters, unnotified sanctions) never served. Revoked membership → no company context, nothing. Other statuses (on_leave, suspended, inactive) unchanged |

## Round 2 (independent review NO-GO → fixed)

| # | Finding | Fix |
|---|---|---|
| B1 | A REAL former employee (exit passed, access kept until a date) was cut by `SetCompanyContext` (`departure_personal_only`) : capability true, `GET work-incidents` 403, false empty state + toast | `DepartureAccess::PERSONAL_PREFIXES` (GET only) gains `api/workforce/me/work-incidents`, `…/discipline-convocations/`, `…/discipline-sanctions/` ; writes stay refused (POST outside the surface, and the controller refuses a former employee) ; access ended → 403 everything. `_MyWorkIncidents` shows a neutral error state with « Réessayer » when the load fails — never « Aucun incident… » |
| R1 | `personal-space` load / refresh could write company A's answer into company B | answers applied only if the request generation and the current company still match (and `res.company_id` when present) ; `reset()` bumps the generation |
| R3 | on leave / suspended : no section while the server lets them read and contest | `work_incidents` = active, on_leave or suspended (+ module) ; where « Aujourd'hui » is not offered (`employment` false) the section lives in « Mes documents › Incidents professionnels » with its actions. `inactive` unchanged (not served a section) |
| R4 | read-only wording | « Consultation seule depuis la fin de votre contrat. Pour toute contestation, adressez-vous à votre ancien employeur (service RH). » (UI and server 403 message) |
| R2 | polling cost | documented : in the polling profile (`REALTIME_DRIVER=null`) each visible company tab adds one `GET /profile/space` every 30 s, and only once the store was loaded (a personal screen was opened) ; hidden tabs do not poll ; with SSE the refresh only follows a topic |

Tests round 2 : `EmpFix01FormerEmployeeReadOnlyTest` + real departure through the departure flow (`POST /workforce/employees/{id}/departure`, keep_until) : reads 200, letter download 200, observations / contest 403, former operational route 403, access ended → 403 (fails without the B1 prefixes, checked) ; on leave / suspended keep section and actions. `EmpFix01*` 9/9 ; related suites (+ Departure / Adr940 / Adr944 / CompanyContext) 895 green ; `node --test tests/js` 144/144. e2e : the former case now uses a departure recorded as the departure flow schedules it and **applied by the real mechanism** at his first request (asserted `terminated:personal`) ; `emp-fix-01` + `mf2-self-service` + `smoke-critical` **22/22** on a fresh clone (build `8e27674e`). The 17 reference specs on a fresh clone, same build (head `1d9e4a69`) : **61/61**. (An earlier 61 run on `b317e4d0` was cut by an external SIGTERM — another session killing Playwright — and gave no verdict.)

**Departed shell (found in round 2) : RESOLVED in round 3** — see below.

## Round 3 (departed shell, coordinator decision : no route opened)

`/api/modules`, `/api/live/config`, `/api/realtime/stream` stay refused to a departed person (ADR-940.1 surface unchanged ; the PHP test asserts 403 `departure_personal_only`). The client stops calling them :

| Piece | Change |
|---|---|
| Source of the state | `UserCompaniesReadModel` (my-companies) adds `departed` = `DepartureAccess::state() === 'personal'` ; `auth.isDepartedPersonal` getter (same pattern as `suspended`) |
| Boot / resources | `skipWhenDeparted` on `features:modules` and `tenant:jobdomain` (job runner skips them) |
| Realtime | `_initRealtime` returns before `live.start` (no `/live/config`, no EventSource) ; the 30 s poll only refreshes the personal space (no nav, no companies, no module fetch) |
| Navigation | `DEPARTED_ROUTES` (my-space, account settings, notifications, 403) ; menu, widgets, footer, actions and search limited to the personal space ; any other route redirects to « Mes documents » ; module guard skipped |
| Messages | `departures.personal_only` / `departures.access_ended` (FR default, EN) server-side ; the client stays silent on a leftover `departure_personal_only` 403 and shows one translated toast when access has ended (`departure.accessEnded`) |

Tests round 3 : `tests/js/departed-shell.test.mjs` (6) ; `node --test tests/js` **150/150** ; `EmpFix01*` + `Adr940*` 25 green ; related PHP suites (`EmpFix01|Invariant|Architecture|Boundary|M7Lot3|M7Lot4|PersonalSpace|MyWork|MyHours|Incident|Discipline|Module|CompanyAccess|Adr839|Adr9501|Adr943|Adr940|Adr944|Departure|SelfService|Rbac|RBAC|CompanyContext|Auth|Companies|Realtime|Sse|Suspend`) **1225 tests, 0 failure**. e2e, former case tightened : every response ≥ 400 on the whole traffic is recorded from before login → **zero** ; no call to modules / live config / realtime stream / jobdomain, over one full polling period (35 s) ; no toast ; the write still 403. The annotation tolerance is removed. `emp-fix-01` + `mf2-self-service` + `smoke-critical` **22/22** on a fresh clone. The 17 reference specs on a fresh clone from `4abfc43b` : **61/61** (build `fe104d58`, head `4abfc43b`, port 8992, clone `leezr_recipe_emp1` ; an earlier run was cut by an external SIGTERM at 60/60, rerun in full).

Re-check of the 13 « conform » call families (every `$api` / `openApiFile` of `my-space/*`, `_My*.vue`, `[tab].vue`, `PersonalHome`, home stores, `workforce-clock`, `AssistantPanel`, `WorkDayDrawer`, matched to `routes/company.php`) : confirmed, no other predictable 403. The discipline letters / contest calls live inside `_MyWorkIncidents` (now gated) and are fed only when `workforce_discipline` is active (server).

## Tests

- `tests/Feature/EmpFix01EmployeeModuleRefusalTest.php` (3 tests) : capability on/off, active vs terminated, permission never grants it ; the self routes (index, observations, documents) still 403 with the module off, 200 when on ; message per reader (employee, `modules.manage`, owner, `EnsureModuleActive` with / without user) ; other refusals keep their text and no `code`.
- `tests/Feature/EmpFix01FormerEmployeeReadOnlyTest.php` (4 tests) : capabilities active → former ; a former employee reads only his own communicable items (no description, witnesses, another person's incident, prepared letter ; the convocation once sent : listed and downloadable) ; observations / contest 403 (nothing written), allowed again while employed ; revoked membership reads nothing.
- `tests/js/my-space-module-guards.test.mjs` (+2), `tests/js/my-space-live-capabilities.test.mjs` (4) ; `node --test tests/js` 142/142.
- `Invariant|Architecture|Boundary` all green ; related suites (M7Lot3/4, PersonalSpace, MyWork, MyHours, Incident, Discipline, Module, CompanyAccess, Adr839, Adr9501, Adr943, RBAC) all green. Full PHP suite in the worktree : all green except the 3 `Adr853PdfsigOpenBasedirTest` (open_basedir refuses the symlinked vendor — worktree limitation, CI runs them).
- Browser : the 17 reference specs **61/61** on the build of `f2929d49`. Final build `412dc7e6`, fresh `leezr_recipe_emp1` : `emp-fix-01-recipe` (5 : module off with a rendered anchor, owner wording, module on, **multi-session live** — the owner enables then disables the module from his own session, the employee's open page shows then removes the section without a reload —, former read-only) + `mf2-self-service-recipe` + `smoke-critical-recipe` : **22/22**. Before the fix, the « module off » test fails (403 + error toast). The clone is restored by the spec (module off, no incident, statuses).
- Related PHP suites after the follow-up : 866 green. Pint : new code clean ; `lang/*/discipline.php` and the two middlewares carry pre-existing Pint findings (not reformatted).

## Captures (`captures/`, salarie@ on Leezr Logistics, 1440×900)

- `today-incidents-off-before.png` — red toast « … activez-la dans Réglages › Fonctionnalités ».
- `today-incidents-off-after.png` — no toast, no section, no 403.
- `today-incidents-on-after.png` — module on : « Incidents professionnels » with the incident told to her.
- `former-read-only-after.png` — a former employee (mf2-sanscontrat@, real departure applied) : « Mes documents › Incidents professionnels », read-only, pointer to the former employer, no action, no shell toast, menu limited to « Mon espace » (round 3).

## Not verified

Live refresh over SSE (the clone runs the polling profile, `REALTIME_DRIVER=null` — the topic path is covered by a JS test only) ; Arabic wording (no server AR file, no `moduleUnavailable` in `ar.json`) ; the `module-unavailable` « on request » case in the browser (no `contact_sales` module on the clone — static test only) ; real iPhone.
