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
- `former-read-only-after.png` — a former employee (mf2-sanscontrat@, terminated for the test) : « Mes documents › Incidents professionnels », read-only, no action.

## Not verified

Live refresh over SSE (the clone runs the polling profile, `REALTIME_DRIVER=null` — the topic path is covered by a JS test only) ; Arabic wording (no server AR file, no `moduleUnavailable` in `ar.json`) ; the `module-unavailable` « on request » case in the browser (no `contact_sales` module on the clone — static test only) ; real iPhone.
