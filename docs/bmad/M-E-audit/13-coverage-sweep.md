# M-E.4: coverage sweep of every routable surface

**Date:** 2026-12-14.

**What it is:** a characterisation run that loads in a browser every routable surface of the inventory (`02`). It
checks only whether the page renders, whether it throws a JavaScript error, whether access is refused, and whether an
API call fails. It does not replace the in-depth reviews (`08c` journeys, `09` design and accessibility), which covered
48 surfaces.

**How:**
- Spec: `tests/e2e/me4-surface-sweep.spec.js`. It runs on demand on the recipe clone only (ADR-831), with the clock
  frozen at the clone date.
- The URL list comes from `02-surface-inventory.md`. Parameters are replaced by real ids from the clone (invoice 62
  and 384, shipment 1, DSN 2, position 11, pay run 14, timesheet period 135, person `m-3`, JobDomain 1, Market FR,
  plan `pro`, platform user 1, organisation preset 3, help article `demarrage/activer-premiers-modules`).
- Each surface is loaded with its natural profile:
  - Platform surfaces: Platform admin;
  - Company surfaces: the owner, then a manager with partial rights on the same URLs;
  - « Mon espace » surfaces: the employee;
  - public pages: anonymous.
- Recorded per visit: landing path, 403 page, in-layout « Page introuvable » (404), blank content (fewer than 20
  characters), uncaught JS errors (fetch rejections excluded), API responses ≥ 400. Raw results are kept outside the
  repository (scratchpad `me4-sweep/`).

**Correction (MF-1, same day).** The first run counted an in-layout 404 page as « rendered » (it contains text), and it
froze the browser clock, which hides exceptions thrown inside timers (measured in MF-1, see
`tests/e2e/support/guarded.js`). One URL was also mis-expanded: `…/company` (company document vault) became
`/company` instead of `/company/documents/company`. The sweep was rerun with 404 detection, without the clock and with
the URL fixed. The figures below are from the rerun.

## 1. Coverage

| Profile | Surfaces | Refused (403 page) | 404 page | Blank | Uncaught JS error |
|---|---|---|---|---|---|
| Platform admin | 105 | 1 (the 403 page itself) | 5 (dev-only labs) | 0 | 0 |
| Company owner | 92 | 1 (the 403 page itself) | 7 (dev-only labs) | 0 | 0 |
| Company manager (partial rights) | 92 | 56 | 7 (dev-only labs) | 0 | 0 |
| Employee | 15 | 2 | 0 | 0 | 0 |
| Anonymous | 10 | 0 | 1 (dev-only `/ui-lab`) | 0 | 0 |
| **Total** | **314 visits, 222 distinct surfaces** | | **13 surfaces, all expected** | **0** | **0** |

The 13 surfaces ending on « Page introuvable » are the design and dev labs (`/platform/design-lab/*`,
`/platform/presentation-lab`, `/company/design-lab/*`, `/company/dev-lab`, `/ui-lab`). The inventory marks them
« devOnly, build-excluded » (`02`, LAB/DEV): in a built application they are meant to be absent. No other surface ends
on a not-found page.

**Not loaded (21 of 243):**
- 13 need a token, an external link or a special state: login, forgot and reset password, invitation and signature
  tokens, audience pages, the display screen, device pairing, the two error catch-alls.
- 8 detail routes have no data on the clone: Platform support ticket, Company support ticket, workflow, Live Cockpit
  device and its content, cockpit profile, hiring file, Platform document type (loaded with id 1, no record).

## 2. Reading of the refusals

- **Owner:** reaches all 92 Company surfaces. Only the 403 page itself shows a refusal.
- **Manager:** the 56 refusals are direct URLs outside the profile (billing, documents including the company vault, settings, payroll, roles,
  shipments, integrations, workflows…). None of them is shown in the manager's navigation: `08b` found **zero 403 on
  displayed links** for 7 profiles. This is the expected ADR-418 behaviour, not a finding.
- **Employee:** the 2 refusals are « Mes livraisons » and one delivery. Shipments is not active for this employee's
  profile; the entries are not in their menu.
- **Redirects that behave as designed:** old member address → person file; `/company/people/roles` → roles;
  `/company/workforce/dsn` → payroll declarations; referrals → « module unavailable » (module inactive);
  `/platform/workforce/referentials` → JobDomain catalogue; `/maintenance` → home when maintenance is off.

## 3. New findings (all P3)

| id | Finding | Evidence | Register |
|---|---|---|---|
| SW-01 | On the clone, `GET /api/platform/billing/payment-modules` and `GET /api/platform/ai/providers` answer 500. Cause: stored credentials encrypted with another application key (`DecryptException: The MAC is invalid`). This is a clone artefact, not a DEV defect, but it shows that one undecryptable entry breaks the whole page instead of only that entry. | reproduced by calling both controllers on the clone | R-169 |
| SW-02 | The position « Reprise » tab is hidden without configure rights (`canConfigure`, `positions/[id]/[[tab]].vue:34`), but its direct URL still triggers the proposal call (`:180`), which answers 403. Not reachable from the UI. | manager visit of `/company/workforce/organization/positions/11/reprise` | R-170 |
| SW-03 | The old `/platform/modules/{dependencies,permissions,commercial,companies,advanced}` addresses call `GET /api/platform/modules/{tab}` (404), then land on the module catalogue. | Platform admin visits | R-171 |

## 4. What this changes in the audit

- The union of surfaces seen in a browser is now computed: **222 of 243**, instead of « at least 48 ».
- No page is blank, no page throws an uncaught JS error (measured without a frozen clock), and no surface outside the
  dev-only labs ends on a not-found page, for any profile. J-01 does not reappear anywhere.
- The closure criterion « real count of audited surfaces » is met with a computed figure. The other partial criteria
  (individual decision per surface, non-logistics JobDomains run for real, journeys E5, E7, C2, C8, C9) are unchanged:
  the sweep checks render and access, not journeys.
