import { expect, expectRefused, expectRendered, test } from './support/guarded.js'
import { loginCompany, loginPlatform } from './helpers.js'
import { REF } from './recipe-refs.js'

/*
 * MF-1 — browser smoke of the critical pages, one profile at a time, on a marked recipe clone (ADR-830/831 : E2E
 * never targets the DEV; the CI does not serve the app). READ-ONLY : it only navigates.
 *
 *   E2E_BASE_URL=http://127.0.0.1:8983 E2E_DB_DATABASE=leezr_recipe_md1 pnpm -s test:e2e tests/e2e/smoke-critical-recipe.spec.js
 *
 * Every page must render real content for its profile, without an uncaught JavaScript exception (shared guard
 * tests/e2e/support/guarded.js), and the refusals a partial profile must meet stay explicit 403 pages.
 * The list is deliberately short (high-value pages per scope): the 222-surface characterisation sweep
 * (me4-surface-sweep.spec.js) stays an on-demand audit tool, not a per-commit gate.
 * Ids are resolved by stable keys on the clone (tests/e2e/recipe-refs.js, R0 reference environment) — SMOKE_* still
 * override one of them.
 */
test.skip(!process.env.E2E_BASE_URL, 'recipe clone only')
test.use({ locale: 'fr-FR' })
test.setTimeout(6 * 60 * 1000)

const ID = {
  get person() { return process.env.SMOKE_PERSON || `employee-${REF.employee['admin@leezr.test']}` },
  get position() { return process.env.SMOKE_POSITION || String(REF.jobRole) },
  get payRun() { return process.env.SMOKE_PAY_RUN || String(REF.payRun) },
  get timesheet() { return process.env.SMOKE_TIMESHEET || String(REF.timesheet) },
  get invoice() { return process.env.SMOKE_INVOICE || String(REF.invoice['INV-RECETTE-V2-LARGE']) },
  get platformInvoice() { return process.env.SMOKE_PLATFORM_INVOICE || String(REF.invoice['INV-RECETTE-0002']) },
  get company() { return process.env.SMOKE_COMPANY || String(REF.company.logistics) },
}

// No page.clock here, on purpose: a faked clock swallows exceptions thrown inside timers (see support/guarded.js).
test.beforeEach(async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 })
})

test('platform admin — operations, catalogue, billing', async ({ page }) => {
  await loginPlatform(page)
  for (const path of [
    '/platform/dashboard/overview',
    '/platform/companies',
    `/platform/companies/${ID.company}`,
    `/platform/companies/${ID.company}/billing`,
    `/platform/companies/${ID.company}/modules`,
    '/platform/billing/overview',
    '/platform/billing/invoices',
    `/platform/billing/invoices/${ID.platformInvoice}`,
    '/platform/catalog/modules',
    '/platform/catalog/jobdomains',
    '/platform/catalog/plans',
    '/platform/markets/FR',
    '/platform/access/users',
    '/platform/access/roles',
  ])
    await expectRendered(page, path)
})

test('company owner — people, operations, pay, settings, billing', async ({ page }) => {
  await loginCompany(page, 'owner@leezr.test')
  for (const path of [
    '/home',
    '/company/people',
    `/company/people/${ID.person}`,
    `/company/people/${ID.person}/profile`,
    '/company/workforce/planning',
    '/company/workforce/planning/library',
    '/company/workforce/leave',
    '/company/workforce/requests',
    '/company/workforce/time/timesheets',
    `/company/workforce/time/${ID.timesheet}`,
    '/company/workforce/payroll',
    `/company/workforce/payroll/${ID.payRun}`,
    `/company/roles/jobs/${ID.position}`, // MF-5 (d049279c) : the job role page replaced the position page
    '/company/documents/todo',
    '/company/shipments',
    '/company/settings',
    '/company/workforce/settings/general',
    '/company/workforce/settings/convention',
    '/company/roles',
    '/company/modules',
    '/company/billing/plan',
    `/company/billing/invoices/${ID.invoice}`,
  ])
    await expectRendered(page, path)
})

test('company manager (partial rights) — operations render, administration stays refused', async ({ page }) => {
  await loginCompany(page, 'manager@leezr.test')
  for (const path of ['/home', '/company/people', `/company/people/${ID.person}`, '/company/workforce/planning', '/company/workforce/leave', '/company/workforce/time/timesheets'])
    await expectRendered(page, path)
  // MF-5 (d049279c) : a team manager sees the job roles of the Rôles space (accesses stripped by the server)
  await expectRendered(page, '/company/roles')
  for (const path of ['/company/billing/plan', '/company/workforce/payroll', '/company/workforce/settings/general', '/company/modules'])
    await expectRefused(page, path)
})

test('company HR without pay — people render, pay stays refused', async ({ page }) => {
  await loginCompany(page, 'rh-nopay@leezr.test')
  for (const path of ['/company/people', `/company/people/${ID.person}`, '/company/workforce/planning'])
    await expectRendered(page, path)
  await expectRefused(page, '/company/workforce/payroll')
})

test('employee — personal space renders, company administration stays refused', async ({ page }) => {
  await loginCompany(page, 'salarie@leezr.test')
  for (const path of [
    '/company/my-space/today',
    '/company/my-space/overview',
    '/company/my-space/absences',
    '/company/my-space/documents',
    '/company/my-space/payslips',
    '/account-settings/account',
  ])
    await expectRendered(page, path)
  for (const path of ['/company/people', '/company/workforce/payroll', '/company/billing/plan'])
    await expectRefused(page, path)
})

test('public — home, help centre, signup', async ({ page }) => {
  for (const path of ['/', '/help-center', '/help-center/demarrage/activer-premiers-modules', '/register'])
    await expectRendered(page, path)
})

// The guard must itself be able to fail — each check asserts the precise cause, so it cannot pass for another reason.
test.describe('guard self-check', () => {
  test('an uncaught JavaScript exception is caught by the guard', async ({ page, guard }) => {
    await expectRendered(page, '/help-center')
    expect(guard.errors).toEqual([])
    await page.evaluate(() => setTimeout(() => { throw new Error('MF-1 guard probe') }, 0))
    await expect.poll(() => guard.errors.length).toBe(1)
    expect(guard.errors[0]).toContain('MF-1 guard probe')
    guard.errors.length = 0 // proven; the teardown assertion is the one every other test relies on
  })

  test('a blank critical page fails the render check', async ({ page }) => {
    await page.route(/\/build\/assets\/.*\.js$/, route => route.abort()) // the application bundle never loads
    await expect(expectRendered(page, '/help-center')).rejects.toThrow(/renders its layout|must not be blank/)
  })

  test('a refused page fails the render check', async ({ page }) => {
    await loginCompany(page, 'salarie@leezr.test')
    await expect(expectRendered(page, '/company/workforce/payroll')).rejects.toThrow(/refusal or not-found page/)
  })

  test('a fetch rejection alone is not mistaken for a JavaScript defect', async ({ page, guard }) => {
    await expectRendered(page, '/help-center')
    await page.evaluate(() => setTimeout(() => Promise.reject(new Error('[GET] /api/probe: 429')), 0))
    await expect.poll(() => guard.fetchFailures.length).toBe(1)
    expect(guard.errors).toEqual([])
  })
})
