import { expect, test } from './support/guarded.js'
import { loginCompany } from './helpers.js'
import { recipeEval, recipePhp } from './recipe.js'
import { REF } from './recipe-refs.js'

/*
 * EMP-FIX-01 — the employee's « Aujourd'hui » never answers a 403 (E1), and an inactive-module refusal tells only who can
 * manage features to go to Réglages (E2). Browser recipe on the marked recipe clone (never the DEV).
 *
 *   E2E_BASE_URL=http://127.0.0.1:8992 E2E_DB_DATABASE=leezr_recipe_emp1 npx playwright test tests/e2e/emp-fix-01-recipe.spec.js
 *
 * « Leezr Logistics » runs WITHOUT the Incidents module on the reference clone : salarie@ (active employee) opens
 * « Aujourd'hui » — no API call answers 403, no error toast. Then the module is switched on for the company and an
 * incident told to her : the section is there. Live : the owner switches the module on / off in ANOTHER session and the
 * employee's open page follows without a reload (polling profile of the clone : ≤ 30 s). Option A : a former employee
 * (mf2-sanscontrat@ : a departure recorded as the departure flow schedules it — exit on 2027-01-19, access kept
 * until 2027-03-31 — and APPLIED by the real mechanism at his first request) consults his incidents read-only, no action offered ; restored afterwards.
 * The clone is put back as built (module off, no incident, statuses restored).
 * E2E_OUT=<dir> E2E_THEME_TAG=<before|after> keeps a capture of each state.
 */
test.skip(!process.env.E2E_BASE_URL, 'recipe clone only')
test.use({ locale: 'fr-FR' })
test.describe.configure({ mode: 'serial' })
test.setTimeout(3 * 60 * 1000)

const SALARIE = 'salarie@leezr.test'
const FORMER = 'mf2-sanscontrat@leezr.test'
const OWNER = 'owner@leezr.test'
const COMPANY = () => Number(REF.company.logistics)
const TODAY = '/company/my-space/today'
const TITLE = 'EMP-FIX-01 — incident de recette'

// on : granted (job domain), active, one incident told to each of salarie@ and the former ; `granted` : granted and incidents
// told, NOT activated (the owner activates it from his own session) ; off : the clone as built
const incidents = (state, former = false) => recipePhp(String.raw`<?php
use App\Core\Modules\CompanyModuleActivationReason; use App\Modules\Workforce\Discipline\WorkIncident;
$co = ${COMPANY()};
WorkIncident::withoutGlobalScopes()->where('company_id', $co)->where('title', '${TITLE}')->delete();
CompanyModuleActivationReason::where('company_id', $co)->where('module_key', 'workforce_incidents')->delete();
App\Core\Modules\CompanyModule::where('company_id', $co)->where('module_key', 'workforce_incidents')->update(['is_enabled_for_company' => false]);
// the reference clone does not offer Incidents to the job domain : granted for the test, withdrawn after (as built)
$jd = App\Core\Jobdomains\Jobdomain::where('key', App\Core\Models\Company::findOrFail($co)->jobdomain_key)->firstOrFail();
$jd->update(['default_modules' => array_values(array_diff($jd->default_modules ?? [], ['workforce_incidents']))]);
// Option A — the former employee of the test : a real departure (exit passed, access kept), or his row as built (the
// original is kept on the row while the test runs, then put back exactly)
$f = App\Core\Workforce\Employee::withoutGlobalScopes()->findOrFail(${Number(REF.employee[FORMER])});
$m = (array) $f->metadata;
if (array_key_exists('emp_fix_01_original', $m)) {
  $o = $m['emp_fix_01_original']; unset($m['emp_fix_01_original'], $m['departure']);
  if ($o['departure'] !== null) $m['departure'] = $o['departure'];
  $f->forceFill(['status' => $o['status'], 'termination_date' => $o['termination_date'], 'metadata' => $m])->saveQuietly();
  $m = (array) $f->metadata;
}
if (${former ? 'true' : 'false'}) {
  $m['emp_fix_01_original'] = ['status' => $f->status, 'termination_date' => $f->termination_date?->toDateString(), 'departure' => $m['departure'] ?? null];
  // the departure as the departure flow records it when scheduled (DepartureService::schedule) ; its APPLICATION (status,
  // personal surface) is left to the real mechanism at his first request (SetCompanyContext → applyDue)
  $m['departure'] = ['termination_date' => '2027-01-19', 'status' => 'scheduled', 'end_kind' => 'other', 'reason' => 'Recette EMP-FIX-01',
    'access_policy' => 'keep_until', 'access_until' => '2027-03-31'];
  $f->forceFill(['termination_date' => '2027-01-19', 'metadata' => $m])->saveQuietly();
}
if ('${state}' !== 'off') {
  $jd->update(['default_modules' => [...($jd->default_modules ?? []), 'workforce_incidents']]);
  if ('${state}' === 'on')
    CompanyModuleActivationReason::create(['company_id' => $co, 'module_key' => 'workforce_incidents', 'reason' => CompanyModuleActivationReason::REASON_DIRECT]);
  foreach ([${Number(REF.employee[SALARIE])}, ${Number(REF.employee[FORMER])}] as $emp)
    WorkIncident::create(['company_id' => $co, 'employee_id' => $emp, 'category' => 'safety', 'occurred_on' => '2027-01-18', 'known_on' => '2027-01-19',
      'title' => '${TITLE}', 'description' => 'Note interne de recette', 'employee_summary' => 'Conduite du chariot sans ceinture le 18 janvier.', 'witnesses' => ['Témoin interne'], 'status' => 'declared',
      'declared_by_user_id' => (int) \Illuminate\Support\Facades\DB::table('users')->where('email', '${OWNER}')->value('id')]);
}
\Illuminate\Support\Facades\Cache::flush();
echo App\Core\Modules\ModuleGate::isActive(App\Core\Models\Company::findOrFail($co), 'workforce_incidents') ? 'on' : 'off';`).trim().split('\n').pop()

const api = (page, path, method = 'GET', body) => page.evaluate(async ([u, c, m, b]) => {
  const xsrf = decodeURIComponent((document.cookie.match(/XSRF-TOKEN=([^;]+)/) || [])[1] || '')
  const r = await fetch(u, { method: m, credentials: 'include', headers: { 'X-Company-Id': String(c), 'X-XSRF-TOKEN': xsrf, 'X-Locale': 'fr', Accept: 'application/json', 'Content-Type': 'application/json' }, body: b ? JSON.stringify(b) : undefined })

  return { status: r.status, body: await r.json().catch(() => null) }
}, [path, COMPANY(), method, body])

/** Opens « Aujourd'hui » and returns every API 403 and every error toast seen while it settles. */
async function openToday(page) {
  const refused = []
  const onResponse = r => { if (r.url().includes('/api/') && r.status() === 403) refused.push(new URL(r.url()).pathname) }

  page.on('response', onResponse)
  await page.goto(TODAY, { waitUntil: 'networkidle' })

  // the page really rendered « Aujourd'hui » (my day card) before anything is concluded
  await expect(page.locator('[data-test="my-today"]')).toBeVisible({ timeout: 20000 })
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

test.afterAll(() => { incidents('off') })

test('E1 — module off : « Aujourd\'hui » calls nothing refused and shows no error toast', async ({ page }) => {
  expect(incidents('off')).toBe('off')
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
  expect(incidents('on')).toBe('on')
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

test('live — the owner switches the module in another session : the employee\'s open page follows without a reload', async ({ page, browser }) => {
  test.setTimeout(4 * 60 * 1000)
  expect(incidents('granted')).toBe('off')
  await loginCompany(page, SALARIE)
  await openToday(page)

  const section = page.locator('[data-test="me-work-incidents"]')

  await expect(section).toHaveCount(0)

  const ownerCtx = await browser.newContext({ locale: 'fr-FR' })
  const owner = await ownerCtx.newPage()

  try {
    await loginCompany(owner, OWNER)
    expect((await api(owner, '/api/modules/workforce_incidents/enable', 'PUT')).status).toBe(200)

    // no reload of the employee's page : the personal capabilities follow (SSE topic, or the 30 s polling profile)
    await expect(section).toBeVisible({ timeout: 70_000 })
    await expect(section).toContainText('Conduite du chariot sans ceinture')
    expect((await api(owner, '/api/modules/workforce_incidents/disable', 'PUT')).status).toBe(200)
    await expect(section).toHaveCount(0, { timeout: 70_000 })
    expect(await page.locator('.v-snackbar--active .v-snackbar__content').allInnerTexts()).not.toContainEqual(expect.stringContaining('activ'))
  }
  finally {
    await ownerCtx.close()
  }
})

test('Option A — a former employee consults his incidents read-only : zero refusal, no raw toast, personal shell only', async ({ page }) => {
  test.setTimeout(4 * 60 * 1000)
  expect(incidents('on', true)).toBe('on')

  // EVERY response of the session, from the login on (round 3 : no tolerance), and every call to the company shell
  const refused = []
  const shellCalls = []
  const toasts = []

  page.on('response', r => { if (r.url().includes('/api/') && r.status() >= 400) refused.push(`${r.status()} ${r.request().method()} ${new URL(r.url()).pathname}`) })
  page.on('request', r => { if (/\/api\/(?:modules|live\/config|realtime\/stream|company\/jobdomain)(?:\/|\?|$)/.test(r.url())) shellCalls.push(new URL(r.url()).pathname) })
  await page.exposeFunction('__lzrToast', t => toasts.push(t))
  await page.addInitScript(() => {
    new MutationObserver(() => document.querySelectorAll('.v-snackbar--active .v-snackbar__content').forEach(n => window.__lzrToast?.(n.textContent.trim())))
      .observe(document, { childList: true, subtree: true })
  })

  await loginCompany(page, FORMER)

  // the departure mechanism really applied it : terminated, personal read-only access (not a status flipped by hand)
  expect(recipeEval(`$e = App\\Core\\Workforce\\Employee::withoutGlobalScopes()->findOrFail(${Number(REF.employee[FORMER])});
echo $e->status.':'.App\\Modules\\Workforce\\Departures\\DepartureAccess::state((int) $e->company_id, (int) $e->user_id);`)).toBe('terminated:personal')

  // any company screen leads to « Mon espace » ; the menu offers only the personal space
  await page.goto('/home', { waitUntil: 'networkidle' })
  await expect(page).toHaveURL(/\/company\/my-space\//)
  await page.goto('/company/my-space/work-incidents', { waitUntil: 'networkidle' })

  const section = page.locator('[data-test="me-work-incidents"]')

  await expect(section).toBeVisible({ timeout: 20000 })
  await expect(section).toHaveAttribute('data-read-only', 'true')
  await expect(page.locator('[data-test="me-work-incidents-subtitle"]')).toHaveText('Consultation seule depuis la fin de votre contrat. Pour toute contestation, adressez-vous à votre ancien employeur (service RH).')
  await expect(page.locator('[data-test="me-work-incidents-failed"], [data-test="me-work-incidents-empty"]')).toHaveCount(0)
  await expect(section).toContainText('Conduite du chariot sans ceinture')
  await expect(section).not.toContainText('Note interne de recette')
  await expect(section).not.toContainText('Témoin interne')
  await expect(page.locator('[data-test^="me-wi-observe-"]')).toHaveCount(0)
  await expect(page.locator('[data-test^="me-fact-contest-"]')).toHaveCount(0)
  await expect(page.getByRole('link', { name: 'Temps & pointages' })).toHaveCount(0)

  const space = await api(page, '/api/profile/space')

  expect(space.body.capabilities.work_incidents).toBe(false)
  expect(space.body.capabilities.work_incidents_readonly).toBe(true)
  await capture(page, 'former-read-only')

  // one polling period (30 s) : still nothing outside his personal surface
  await page.waitForTimeout(35_000)
  expect(shellCalls, 'no modules / live config / realtime stream / job domain call').toEqual([])
  expect(refused, 'zero refusal in the whole session').toEqual([])
  expect(toasts.filter(t => /departure|personal documents|Unauthorized/i.test(t)), 'no raw / English refusal toast').toEqual([])
  expect(toasts, 'no toast at all').toEqual([])

  // the server refuses the action anyway (asked on purpose, after the traffic check)
  const id = (await api(page, '/api/workforce/me/work-incidents')).body.incidents[0].id
  const write = await api(page, `/api/workforce/me/work-incidents/${id}/observations`, 'POST', { text: 'x' })

  expect(write.status).toBe(403)
})
