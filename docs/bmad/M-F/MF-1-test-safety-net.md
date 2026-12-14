# MF-1: test safety net

**Date:** 2026-12-14. **GO:** ChatGPT, M-E closure ruling (M-E reference `42e53280`).

**Goal:** catch the M-E J-01 class of defect before it ships. That defect was an undeclared identifier (`can`) that
left Planning blank for every profile, and no test saw it. No new test infrastructure: the PHP suite, the `test:js`
job and the recipe-clone E2E harness (ADR-830/831) are reused as they are.

## 1. What runs where

| Safety net | Where | Cost | Catches |
|---|---|---|---|
| `pnpm lint:undef`: `no-undef` only (`.eslintrc.undef.cjs`), with the generated auto-import globals and the Vue macros | CI, job « JS unit tests », before `test:js` | ≈ 3 s | An identifier used but never declared or imported, in every `.js` and `.vue` file of `resources/js` |
| `tests/js/lint-undef-gate.test.mjs` | CI (`test:js`) | < 5 s | The gate itself regressing: it must flag J-01's `can`, must accept auto-imports and macros, and must find the front end clean (more than 500 files linted) |
| `tests/e2e/support/guarded.js`: an automatic Playwright fixture | every spec that imports `test` from it | – | Any uncaught JavaScript exception fails the test. Fetch rejections (`[GET] …`) are recorded apart |
| `tests/e2e/smoke-critical-recipe.spec.js` | recipe clone, before each DEV delivery that touches the front end | ≈ 2 min | A critical page that is blank, refused, not found or crashing, for 6 profiles; the refusals a partial profile must meet |
| `tests/e2e/planning-smoke-recipe.spec.js` (J-01) | recipe clone | ≈ 1 min | Planning: write actions per profile, publication, history mode |
| PHP regression tests for U-28 and MAT-01 | CI (PHPUnit) | in the suite | Logistics qualifications preset; help-centre data-retention claims |

The 222-surface sweep (`tests/e2e/me4-surface-sweep.spec.js`) stays an on-demand audit tool. It is not run on every
commit.

## 2. Smoke coverage (recipe clone, company #1 logistics)

- **Platform admin, 14 pages:** dashboard, companies, company 360 (overview, billing, modules), billing overview,
  invoices and one invoice, module catalogue, JobDomains, plans, Market FR, users, roles.
- **Company owner, 22 pages:** home, people, a person file and its profile, Planning and its library, leave, requests,
  timesheets and one period, payroll and one pay run, a position, documents to do, shipments, settings hub, HR
  « Général » and « Convention » settings, roles, modules, plan, one invoice.
- **Manager with partial rights:** 6 pages render; billing, payroll, HR settings, roles and modules are refused (403).
- **HR without pay rights:** people, a person file and Planning render; payroll is refused.
- **Employee:** today, overview, absences, documents, payslips and account render; people, payroll and billing are
  refused.
- **Public:** home, help centre, one article, signup.
- **Guard self-checks.** Each one asserts the precise cause:
  - an uncaught exception is caught;
  - a blocked bundle (blank page) fails;
  - a refused page fails the render check;
  - a fetch rejection alone is not taken for a JS defect.

Run:

```
E2E_BASE_URL=http://127.0.0.1:<port> E2E_DB_DATABASE=<marked clone> pnpm -s test:e2e tests/e2e/smoke-critical-recipe.spec.js
```

## 3. Known limits, measured

- **A frozen clock hides timer exceptions.** Once a spec calls `page.clock.install()`, an exception thrown inside a
  `setTimeout` or `setInterval` callback never reaches `pageerror`. Synchronous and microtask exceptions are still
  reported. This was probed both ways on the clone. The smoke and the sweep therefore run without a frozen clock. The
  J-01 Planning recipe keeps its clock because it needs the clone's date to create a shift: its exception check covers
  render-time errors (J-01 itself was one) but not timer errors.
- **Script blocks only.** `no-undef` checks script code, `<script setup>` included. An undeclared name used only in a
  `<template>` is not reported. Vue renders it as `undefined` without crashing, and the browser smoke covers the
  visible result on the critical pages.
- **Auto-imports must be committed.** The gate relies on the committed `.eslintrc-auto-import.json`. When a new
  composable becomes auto-imported, commit the regenerated file, or the gate reports it as undefined. That is a
  deliberate fail-safe.
- **No browser smoke in CI.** CI does not serve the application, and E2E only targets a marked clone (ADR-830/831).
  Adding a served app to CI would be new infrastructure, which MF-1 excludes. The undefined-identifier gate in CI
  covers J-01's cause on every push. The browser smoke covers render and permissions on the clone before delivery.
