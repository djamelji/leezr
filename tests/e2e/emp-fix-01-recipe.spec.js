import { expect, test } from './support/guarded.js'
import { loginCompany } from './helpers.js'
import { recipePhp } from './recipe.js'
import { REF } from './recipe-refs.js'

/*
 * EMP-FIX-01 — the employee's « Aujourd'hui » never answers a 403 (E1), and an inactive-module refusal tells only who can
 * manage features to go to Réglages (E2). Browser recipe on the marked recipe clone (never the DEV).
 *
 *   E2E_BASE_URL=http://127.0.0.1:8992 E2E_DB_DATABASE=leezr_recipe_emp1 npx playwright test tests/e2e/emp-fix-01-recipe.spec.js
 *
 * « Leezr Logistics » runs WITHOUT the Incidents module on the reference clone : salarie@ (active employee) opens
 * « Aujourd'hui » — no API call answers 403, no error toast. Then the module is switched on for the company and an
 * incident told to her : the section is there. The clone is put back as built (module off, no incident).
 * E2E_OUT=<dir> E2E_THEME_TAG=<before|after> keeps a capture of each state.
 */
test.skip(!process.env.E2E_BASE_URL, 'recipe clone only')
test.use({ locale: 'fr-FR' })
test.describe.configure({ mode: 'serial' })
test.setTimeout(3 * 60 * 1000)

const SALARIE = 'salarie@leezr.test'
const OWNER = 'owner@leezr.test'
const COMPANY = () => Number(REF.company.logistics)
const TODAY = '/company/my-space/today'
const TITLE = 'EMP-FIX-01 — incident de recette'

const incidents = on => recipePhp(String.raw`<?php
use App\Core\Modules\CompanyModuleActivationReason; use App\Modules\Workforce\Discipline\WorkIncident;
$co = ${COMPANY()}; $emp = ${Number(REF.employee[SALARIE])};
WorkIncident::withoutGlobalScopes()->where('company_id', $co)->where('title', '${TITLE}')->delete();
CompanyModuleActivationReason::where('company_id', $co)->where('module_key', 'workforce_incidents')->delete();
// the reference clone does not offer Incidents to the job domain : granted for the test, withdrawn after (as built)
$jd = App\Core\Jobdomains\Jobdomain::where('key', App\Core\Models\Company::findOrFail($co)->jobdomain_key)->firstOrFail();
$jd->update(['default_modules' => array_values(array_diff($jd->default_modules ?? [], ['workforce_incidents']))]);
if (${on ? 'true' : 'false'}) {
  $jd->update(['default_modules' => [...($jd->default_modules ?? []), 'workforce_incidents']]);
  CompanyModuleActivationReason::create(['company_id' => $co, 'module_key' => 'workforce_incidents', 'reason' => CompanyModuleActivationReason::REASON_DIRECT]);
  WorkIncident::create(['company_id' => $co, 'employee_id' => $emp, 'category' => 'safety', 'occurred_on' => '2027-01-18', 'known_on' => '2027-01-19',
    'title' => '${TITLE}', 'description' => 'Recette', 'employee_summary' => 'Conduite du chariot sans ceinture le 18 janvier.', 'witnesses' => [], 'status' => 'declared',
    'declared_by_user_id' => (int) \Illuminate\Support\Facades\DB::table('users')->where('email', '${OWNER}')->value('id')]);
}
\Illuminate\Support\Facades\Cache::flush();
echo App\Core\Modules\ModuleGate::isActive(App\Core\Models\Company::findOrFail($co), 'workforce_incidents') ? 'on' : 'off';`).trim().split('\n').pop()

const api = (page, path) => page.evaluate(async ([u, c]) => {
  const r = await fetch(u, { credentials: 'include', headers: { 'X-Company-Id': String(c), 'X-Locale': 'fr', Accept: 'application/json' } })

  return { status: r.status, body: await r.json().catch(() => null) }
}, [path, COMPANY()])

/** Opens « Aujourd'hui » and returns every API 403 and every error toast seen while it settles. */
async function openToday(page) {
  const refused = []
  const onResponse = r => { if (r.url().includes('/api/') && r.status() === 403) refused.push(new URL(r.url()).pathname) }

  page.on('response', onResponse)
  await page.goto(TODAY, { waitUntil: 'networkidle' })
  await expect(page.locator('[data-test="me-week-hours"], [data-test="me-today"], .me-section').first()).toBeVisible({ timeout: 20000 }).catch(() => {})
  await page.waitForTimeout(1500)

  const toasts = await page.locator('.v-snackbar--active .v-snackbar__content').allInnerTexts()

  page.off('response', onResponse)

  return { refused, toasts }
}

async function capture(page, name) {
  if (process.env.E2E_OUT)
    await page.screenshot({ path: `${process.env.E2E_OUT}/${name}-${process.env.E2E_THEME_TAG || 'run'}.png` })
}

test.beforeEach(async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 })
})

test.afterAll(() => { incidents(false) })

test('E1 — module off : « Aujourd\'hui » calls nothing refused and shows no error toast', async ({ page }) => {
  expect(incidents(false)).toBe('off')
  await loginCompany(page, SALARIE)

  const { refused, toasts } = await openToday(page)

  await capture(page, 'today-incidents-off')
  expect(refused, 'no API call answers 403').toEqual([])
  expect(toasts, 'no error toast').toEqual([])
  await expect(page.locator('[data-test="me-work-incidents"]')).toHaveCount(0)

  const space = await api(page, '/api/profile/space')

  expect(space.body.capabilities.work_incidents).toBe(false)

  // the server keeps refusing (a missing frontend call never replaces the authorization) — worded for an employee
  const direct = await api(page, '/api/workforce/me/work-incidents')

  expect(direct.status).toBe(403)
  expect(direct.body.code).toBe('module_inactive')
  expect(direct.body.message).not.toContain('Réglages')
})

test('E2 — the owner (who manages features) is told where to activate it', async ({ page }) => {
  await loginCompany(page, OWNER)

  const direct = await api(page, '/api/workforce/me/work-incidents')

  expect(direct.status).toBe(403)
  expect(direct.body.message).toContain('Réglages › Fonctionnalités')
})

test('E1 — module on : the incident told to the employee is shown', async ({ page }) => {
  expect(incidents(true)).toBe('on')
  await loginCompany(page, SALARIE)

  const { refused, toasts } = await openToday(page)
  const section = page.locator('[data-test="me-work-incidents"]')

  await expect(section).toBeVisible({ timeout: 20000 })
  await section.scrollIntoViewIfNeeded()
  await capture(page, 'today-incidents-on')
  expect(refused).toEqual([])
  expect(toasts).toEqual([])
  await expect(section).toContainText('Conduite du chariot sans ceinture')
})
