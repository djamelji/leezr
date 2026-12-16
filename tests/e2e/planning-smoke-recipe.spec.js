import { expect, test } from '@playwright/test'
import { apiRequest, cleanEmployeeRange, loginCompany } from './helpers.js'
import { REF } from './recipe-refs.js'

/*
 * Permanent recipe — Planning smoke (M-E.2 J-01, P0 : the page rendered blank for every profile after 6d7e1c38 —
 * `ReferenceError: can is not defined`). Checks, on a marked recipe clone (company #1 logistics, clock frozen):
 *  1. operational mode : planning + library render without a JS error ; write actions shown to a manager ;
 *  2. a shift is created and published with the planning rights, and appears published in the grid ;
 *  3. a profile with planning_view only (rh-nopay) sees the grid but no write action ;
 *  4. history mode (module archived, P3-c) : same page, no write action — simulated by marking the module archived in
 *     the module list the front reads ; the server stays the authority (its writes refusal is covered by PHP tests).
 * Run : E2E_BASE_URL=http://127.0.0.1:8983 E2E_DB_DATABASE=leezr_recipe_md1 npx playwright test tests/e2e/planning-smoke-recipe.spec.js
 */
test.skip(!process.env.E2E_BASE_URL, 'recipe clone only')
test.use({ locale: 'fr-FR' })

const CLONE_NOW = new Date(process.env.E2E_CLONE_NOW || '2027-01-20T06:00:00Z') // the clone's server clock starts there (R0 : a running recipe clock)
// R0 : the employee by email (bob@, a driver with a current contract) on the reference environment
const employee = () => Number(process.env.E2E_PLANNING_EMPLOYEE || REF.employee['bob@leezr.test'])
const WRITE_ACTIONS = ['shift-add', 'prepare-week-open']

function jsErrors(page) {
  const errors = []

  // JS errors only : a throttled background fetch (e.g. 429 on /public/plans from the home widget) is not this check
  page.on('pageerror', e => { if (!/^\[(?:GET|POST)\]/.test(e.message)) errors.push(e.message) })

  return errors
}

async function open(page, path) {
  await page.goto(path, { waitUntil: 'networkidle' })
  await page.waitForTimeout(1500)
  await expect(page.locator('.layout-page-content').first()).not.toBeEmpty()
}

async function writeActions(page) {
  const shown = []
  for (const k of WRITE_ACTIONS) {
    if (await page.locator(`[data-test="${k}"]`).first().isVisible().catch(() => false))
      shown.push(k)
  }

  return shown
}

test.beforeEach(async ({ page }) => {
  await page.clock.install({ time: CLONE_NOW })
  await page.setViewportSize({ width: 1440, height: 900 })
})

test('operational : planning and library render, a shift is created and published', async ({ page }) => {
  const errors = jsErrors(page)

  await loginCompany(page, 'manager@leezr.test')
  await open(page, '/company/workforce/planning/library')
  await open(page, '/company/workforce/planning')
  expect(await writeActions(page)).toEqual(WRITE_ACTIONS)

  const day = new Date(CLONE_NOW.getTime() + 86400000).toISOString().slice(0, 10)
  // independent of earlier runs (R0) : the day of that employee starts empty — drafts deleted, published shifts cancelled
  await cleanEmployeeRange(page, employee(), day, day)
  const body = { employee_id: employee(), date: day, start_at: `${day}T13:00:00`, end_at: `${day}T15:00:00`, timezone: 'Europe/Paris' }
  let created = await apiRequest(page, { method: 'POST', path: '/api/workforce/planning/shifts', body })

  // a reused clone may already staff that day : the over-staffing rule is exercised, never bypassed (server signature)
  if (created.status === 422 && created.json?.code === 'overstaffing_requires_confirmation')
    created = await apiRequest(page, { method: 'POST', path: '/api/workforce/planning/shifts', body: { ...body, overstaffing_ack: created.json.signature } })
  expect(created.status, JSON.stringify(created.json)).toBeLessThan(400)

  const id = created.json?.id ?? created.json?.data?.id

  const published = await apiRequest(page, { method: 'POST', path: '/api/workforce/planning/shifts/publish', body: { shift_ids: [id] } })

  expect(published.status, JSON.stringify(published.json)).toBeLessThan(400)

  await open(page, '/company/workforce/planning')
  await expect(page.locator('[data-test="locked-shift"]').first()).toBeVisible({ timeout: 10000 })
  expect(errors).toEqual([])
})

test('planning_view only (rh-nopay) : the grid renders, no write action', async ({ page }) => {
  const errors = jsErrors(page)

  await loginCompany(page, 'rh-nopay@leezr.test')
  await open(page, '/company/workforce/planning')
  expect(await writeActions(page)).toEqual([])
  expect(errors).toEqual([])
})

test('history (module archived) : the page reads, no write action', async ({ page }) => {
  const errors = jsErrors(page)

  await page.route(/\/api\/modules(\?|$)/, async route => {
    const res = await route.fetch()
    const json = await res.json()

    json.modules = (json.modules || []).map(m => m.key === 'workforce_planning' ? { ...m, is_active: false, history_readable: true } : m)
    await route.fulfill({ response: res, json })
  })
  await loginCompany(page, 'manager@leezr.test')
  await open(page, '/company/workforce/planning')
  expect(new URL(page.url()).pathname).toBe('/company/workforce/planning')
  expect(await writeActions(page)).toEqual([])
  expect(errors).toEqual([])
})
