# EMP-FIX-01 — no predictable 403 on the employee's « Aujourd'hui » (reception)

Branch `fix/emp-fix-01` from `7bfd2d2e`. Input : `R2-leezr-one/preparation/EMPLOYEE-PREPARATION.md` (E1, E2, E3, double toast).

## Fixes

| # | Cause | Fix |
|---|---|---|
| E1 | `MyWork.vue` mounted `_MyWorkIncidents` for every employee ; it called `GET /workforce/me/work-incidents` (`company.access:use-module,workforce_incidents`) and showed a 403 toast on every opening when the module was off | Capability `work_incidents` = active HR record + `workforce_incidents` in `PersonalSpaceReadModel` (canonical source, `GET /profile/space`) ; `MyWork.vue` mounts the section on `employee && space.can('work_incidents')`. Route guard unchanged |
| E2 | `modules.inactive_for_company` (« activez-la dans Réglages › Fonctionnalités ») sent to every reader | `CompanyAccess::moduleInactiveMessage()` : owner / `modules.manage` → the current text ; anyone else → `modules.inactive_for_member` (« … pas disponible pour votre compte. Contactez votre responsable. », FR/EN — the server has no AR lang files, AR falls back as before). Used by `EnsureCompanyAccess` (use-module) and `EnsureModuleActive`. Responses add `code: module_inactive` ; status stays 403 |
| E3 | `module-unavailable.vue` « on request » option told everyone to contact sales from Réglages | `contactSales` only when `canManageModules` ; otherwise `option.contactSalesMember` (FR/EN ; `ar.json` has no `moduleUnavailable` namespace) + the existing « ask an administrator » hint |
| Double toast | `MyHours.vue:129`, `AbsenceFileDrawer.vue:20` toast after the global 403 toast | **Not changed** : the toast is a single `VSnackbar` slot (`App.vue:46`, `useAppToast` overwrites `message`), so the second call replaces the first with the same server text — never two visible toasts. Cause not confirmed as a visible defect |

Re-check of the 13 « conform » call families (every `$api` / `openApiFile` of `my-space/*`, `_My*.vue`, `[tab].vue`, `PersonalHome`, home stores, `workforce-clock`, `AssistantPanel`, `WorkDayDrawer`, matched to `routes/company.php`) : confirmed, no other predictable 403. The discipline letters / contest calls live inside `_MyWorkIncidents` (now gated) and are fed only when `workforce_discipline` is active (server).

## Tests

- `tests/Feature/EmpFix01EmployeeModuleRefusalTest.php` (3 tests) : capability on/off, active vs terminated, permission never grants it ; the self routes (index, observations, documents) still 403 with the module off, 200 when on ; message per reader (employee, `modules.manage`, owner, `EnsureModuleActive` with / without user) ; other refusals keep their text and no `code`.
- `tests/js/my-space-module-guards.test.mjs` (+2) ; `node --test tests/js` 138/138.
- `Invariant|Architecture|Boundary` all green ; related suites (M7Lot3/4, PersonalSpace, MyWork, MyHours, Incident, Discipline, Module, CompanyAccess, Adr839, Adr9501, Adr943, RBAC) all green. Full PHP suite in the worktree : all green except the 3 `Adr853PdfsigOpenBasedirTest` (open_basedir refuses the symlinked vendor — worktree limitation, CI runs them).
- Browser : `tests/e2e/emp-fix-01-recipe.spec.js` (3) on a fresh `leezr_recipe_emp1` ; the 17 reference specs **61/61** + this spec 3/3 on the build of `f2929d49`. Before the fix, the same spec fails (« module off » : 403 + error toast).

## Captures (`captures/`, salarie@ on Leezr Logistics, 1440×900)

- `today-incidents-off-before.png` — red toast « … activez-la dans Réglages › Fonctionnalités ».
- `today-incidents-off-after.png` — no toast, no section, no 403.
- `today-incidents-on-after.png` — module on : « Incidents professionnels » with the incident told to her.

## Not verified

Arabic wording (no server AR file, no `moduleUnavailable` in `ar.json`) ; the `module-unavailable` « on request » case in the browser (no `contact_sales` module on the clone — static test only) ; real iPhone.
