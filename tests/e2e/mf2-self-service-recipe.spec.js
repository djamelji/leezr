import { expect, expectRendered, test } from './support/guarded.js'
import { loginCompany } from './helpers.js'
import { recipePhp } from './recipe.js'
import { REF } from './recipe-refs.js'

/*
 * MF-2 — employee self-service, browser recipe on the marked recipe clone (ADR-830/831 ; never the DEV).
 *
 *   E2E_BASE_URL=http://127.0.0.1:8983 E2E_DB_DATABASE=leezr_recipe_md1 npx playwright test tests/e2e/mf2-self-service-recipe.spec.js --reporter=line
 *
 * Profiles of the clone (« Leezr Logistics » ; ids by email and leave type by code — recipe-refs.js, R0) : salarie@ (active contract recorded after its start : rights to take over, no
 * balance until HR decides), mf2-sanscontrat@ (no contract), mf2-partiel@ (part-time 24 h, recorded before its start :
 * days being acquired only), mf2-manager@ (an employee record AND direct reports). An EMPLOYER field (vehicle_type) is
 * mandatory on the clone and empty for the mf2 people (J-02). Serial : HR's take-over changes the salarie's balance.
 */
test.skip(!process.env.E2E_BASE_URL, 'recipe clone only')
test.use({ locale: 'fr-FR' })
test.describe.configure({ mode: 'serial' })
test.setTimeout(3 * 60 * 1000)

const SALARIE = { email: 'salarie@leezr.test', get id() { return REF.employee['salarie@leezr.test'] } }
const NONE = 'mf2-sanscontrat@leezr.test'
const PART = 'mf2-partiel@leezr.test'
const MANAGER = 'mf2-manager@leezr.test'
const ANNUAL = REF.leaveType.annual_leave // the paid-leave type of the company (by code)
const COMPANY = String(REF.company.logistics)

const absences = '/company/my-space/absences'

// Independent of any earlier run (ChatGPT R0, 2026-12-16) : the take-over below is written once ; on the marked clone
// the fixture brings the salarie back to « rights to take over » — the ledger is append-only, so earlier take-overs are
// compensated by a traced adjustment (never deleted), then the contract's decision is withdrawn. Idempotent.
recipePhp(String.raw`<?php
use App\Core\Workforce\EmploymentContract; use App\Core\Workforce\LeaveLedgerEntry; use App\Core\Workforce\Services\LeaveLedger;
$id = ${SALARIE.id};
$c = EmploymentContract::withoutGlobalScopes()->where('employee_id', $id)->where('is_current', true)->firstOrFail();
$q = fn ($src) => LeaveLedgerEntry::withoutCompanyScope()->where('employee_id', $id)->where('metadata->source', $src);
foreach ($q('rights_takeover')->get()->groupBy('leave_type_id') as $type => $rows) {
  $left = (int) $rows->sum('credit') - (int) $q('recipe_reset')->where('leave_type_id', $type)->sum('debit');
  if ($left > 0) LeaveLedger::debit(companyId: (int) $c->company_id, employeeId: $id, leaveTypeId: (int) $type, amount: $left,
    entryType: LeaveLedgerEntry::TYPE_ADJUSTMENT, periodKey: now()->format('Y-m'), correlationId: (string) \Illuminate\Support\Str::uuid(),
    description: 'Recette MF-2 : annulation de la reprise précédente', metadata: ['source' => 'recipe_reset']);
}
$m = (array) $c->metadata; unset($m['leave_rights_takeover']); $c->metadata = $m; $c->save();
echo 'ok';`)

const api = (page, method, path, body) => page.evaluate(async ([m, u, b, c]) => {
  const xsrf = decodeURIComponent((document.cookie.match(/XSRF-TOKEN=([^;]+)/) || [])[1] || '')
  const r = await fetch(u, { method: m, credentials: 'include', headers: { 'X-Company-Id': c, 'X-XSRF-TOKEN': xsrf, 'X-Locale': 'fr', Accept: 'application/json', 'Content-Type': 'application/json' }, body: b ? JSON.stringify(b) : undefined })

  return { status: r.status, body: await r.json().catch(() => null) }
}, [method, path, body, COMPANY])
const hours = '/company/my-space/hours'

test.beforeEach(async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 })
})

test('J-03 — salarie before take-over : rights explained, no impossible request offered', async ({ page }) => {
  await loginCompany(page, SALARIE.email)
  await expectRendered(page, absences)
  await expect(page.locator(`[data-test="me-leave-rights-pending"]`)).toBeVisible() // explains why nothing can be requested yet
  await expect(page.locator(`[data-test="me-request-leave"]`)).toHaveCount(0)

  // the request shortcut lands on the explanation, never on a form that would be refused
  await page.goto(`${absences}?action=request-leave`)
  await expect(page.locator(`[data-test="me-leave-rights-pending"]`)).toBeVisible()
  await expect(page.locator(`[data-test="me-leave-type"]`)).not.toBeInViewport() // the drawer stays closed

  // the home does not offer « Demander un congé » either
  await expectRendered(page, '/home')
  await expect(page.locator(`[data-test="home-card-request-leave"]`)).toHaveCount(0)

  // HR endpoints stay HR's : the person cannot take over her own rights
  const r = await api(page, 'POST', `/api/workforce/employees/${SALARIE.id}/leave-rights-takeover`, { lines: [{ leave_type_id: ANNUAL, amount_hundredths: 2500 }], reason: 'moi' })
  expect(r.status).toBe(403)
})

test('J-03 — HR takes the backdated rights over explicitly', async ({ page }) => {
  await loginCompany(page, 'owner@leezr.test')
  await expectRendered(page, `/company/workforce/leave/balances?employee=${SALARIE.id}`, { landing: '/company/workforce/leave/balances' })
  await expect(page.locator(`[data-test="leave-takeover-pending"]`)).toBeVisible()
  await page.locator(`[data-test="leave-takeover-open"]`).click()
  const dialog = page.locator(`[data-test="leave-takeover-dialog"]`)
  await expect(dialog).toBeVisible()
  await dialog.locator(`[data-test="leave-takeover-days-${ANNUAL}"]`).locator('input').fill('12.5')
  await dialog.locator(`[data-test="leave-takeover-reason"]`).locator('textarea').first().fill('Recette MF-2 : reprise du relevé')
  const saved = page.waitForResponse(res => res.url().includes(`/employees/${SALARIE.id}/leave-rights-takeover`) && res.request().method() === 'POST')
  await dialog.locator(`[data-test="leave-takeover-submit"]`).click()
  expect((await saved).status()).toBe(201)
  await expect(page.locator(`[data-test="leave-takeover-pending"]`)).toHaveCount(0)
})

test('J-03 / J-04 / J-09 — salarie after take-over : balance, direct form, my hours', async ({ page }) => {
  await loginCompany(page, SALARIE.email)
  await expectRendered(page, absences)
  await expect(page.locator(`[data-test="me-leave-rights-pending"]`)).toHaveCount(0)
  await expect(page.locator(`[data-test="me-leave-usable-${ANNUAL}"]`)).toContainText('12,5')
  await expect(page.locator(`[data-test="me-request-leave"]`)).toBeVisible()

  // the shortcut opens the form directly
  await page.goto(`${absences}?action=request-leave`)
  await expect(page.locator(`[data-test="me-leave-type"]`)).toBeInViewport() // the drawer is open
  await page.keyboard.press('Escape')

  // home : the request shortcut is offered now ; a pending-request sentence always has its destination
  await expectRendered(page, '/home')
  await expect(page.locator(`[data-test="home-card-request-leave"]`)).toBeVisible()
  const space = (await api(page, 'GET', '/api/profile/space')).body
  const todo = (space.counts?.document_requests ?? 0) + (space.counts?.signatures_to_sign ?? 0)
  if (todo > 0)
    await expect(page.locator(`[data-test="workspace-hero-action-my-requests"]`)).toBeVisible()

  // J-09 : my hours, own data only ; the team time page sends a person who follows only her own time here
  await expectRendered(page, hours)
  await expect(page.locator(`[data-test="my-hours-stat-worked"]`)).toBeVisible()
  await page.goto('/company/workforce/time/timesheets')
  await expect(page).toHaveURL(/\/company\/my-space\/hours/)
  const get = async q => (await api(page, 'GET', `/api/workforce/me/hours/history?from=2027-01-01&to=2027-01-31${q}`)).body
  expect(await get(`&employee_id=${REF.employee[MANAGER]}`), 'a parameter never reaches another person').toEqual(await get(''))
})

test('J-03 — no contract : the person is told, in her words', async ({ page }) => {
  await loginCompany(page, NONE)
  await expectRendered(page, absences)
  await expect(page.locator(`[data-test="me-leave-unavailable"]`)).toContainText('aucun droit')
  await expect(page.locator(`[data-test="me-request-leave"]`)).toHaveCount(0)
  const r = await api(page, 'POST', '/api/workforce/me/leaves/deduction-preview', { date_from: '2027-02-01', date_to: '2027-02-01' })
  expect(r.status).toBe(422)
  expect(r.body.message).toContain('pas de contrat en cours')
})

test('J-02 / J-03 / J-09 — part-time : days being acquired, profile saved despite an HR field', async ({ page }) => {
  await loginCompany(page, PART)
  await expectRendered(page, absences)
  await expect(page.locator(`[data-test="me-leave-unavailable"]`)).toBeVisible()
  await expect(page.locator(`[data-test="me-request-leave"]`)).toHaveCount(0)
  await expectRendered(page, hours)

  // J-02 : the employer field is missing, it is said, and a personal save is not blocked by it
  await expectRendered(page, '/account-settings/account')
  await expect(page.locator(`[data-test="profile-employer-missing"]`)).toBeVisible()
  const saved = page.waitForResponse(res => new URL(res.url()).pathname === '/api/profile' && res.request().method() === 'PUT')
  await page.getByRole('button', { name: /enregistrer/i }).first().click()
  expect((await saved).status()).toBe(200)
})

test('J-09 — an employee who is also a manager keeps the team page', async ({ page }) => {
  await loginCompany(page, MANAGER)
  await expectRendered(page, hours)
  await expectRendered(page, '/company/workforce/time/timesheets')
  await page.waitForTimeout(1500) // the personal-space answer has arrived : still on the team page
  await expect(page).toHaveURL(/\/company\/workforce\/time/)
})

test('mobile — Mes heures and Mes absences fit a phone', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 })
  await loginCompany(page, SALARIE.email)
  for (const path of [hours, absences]) {
    await expectRendered(page, path)
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)
    expect(overflow, `${path} horizontal overflow`).toBeLessThanOrEqual(1)
  }
})
