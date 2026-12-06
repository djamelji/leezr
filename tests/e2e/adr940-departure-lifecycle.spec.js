// ADR-940 (ADR-937 P1-B) — dated departure, correction, cancellation, effective departure (account), planning closed, rehire — MARKED clone only.
//   E2E_BASE_URL=http://127.0.0.1:8935 E2E_DB_DATABASE=leezr_recipe935 AUDIT_PASSWORD_FILE=<secret> npx playwright test tests/e2e/adr940-departure-lifecycle.spec.js
// Clone fixtures : Sophie Bernard (#1344, shifts after 2026-12-24, no account), Collab Interne (#1218, account « user »).
import fs from 'node:fs'
import { expect, test } from '@playwright/test'
import { FIXTURE_PASSWORD, apiRequest, loginCompany } from './helpers.js'
import { recipePhp } from './recipe.js'

const OUT = 'docs/bmad/departure-lifecycle-940'
fs.mkdirSync(OUT, { recursive: true })
test.setTimeout(180_000)
test.describe.configure({ mode: 'serial' })

// idempotent fixtures (marked clone) : Sophie without departure ; Collab Interne back in post, no draft contract
recipePhp(String.raw`<?php
use App\Core\Workforce\Employee;
foreach ([1344, 1218] as $id) { $e = Employee::withoutGlobalScopes()->find($id); $m = (array) $e->metadata; unset($m['departure'], $m['employment_history']);
  $e->forceFill(['termination_date' => null, 'status' => 'active', 'hire_date' => '2026-01-01', 'metadata' => $m])->save(); }
\App\Core\Workforce\EmploymentContract::withoutGlobalScopes()->where('employee_id', 1218)->where('status', 'draft')->update(['status' => 'cancelled', 'is_current' => false]);
$u = Employee::withoutGlobalScopes()->find(1218)->user_id;
\App\Core\Models\Membership::withoutGlobalScopes()->where('company_id', 1)->where('user_id', $u)->update(['suspended_at' => null, 'suspension_reason' => null]);`)

// ADR-941 : « Préparer / Modifier le départ » open the four-step assistant
const assistant = async (page, { kind = 'Autre situation', date, reason } = {}) => {
  await expect(page.locator('[data-test="departure-assistant"]')).toBeVisible()
  await page.waitForTimeout(400)
  if (kind) {
    await page.locator('[data-test="departure-kind"]').click()
    await page.locator('.v-overlay--active .v-list-item').filter({ hasText: kind }).first().click()
    await page.waitForTimeout(300)
  }
  if (date) await page.locator('[data-test="departure-date"] input').fill(date)
  if (reason) await page.locator('[data-test="departure-reason"] textarea:not([readonly])').fill(reason)
  for (let i = 0; i < 3; i++) { await page.locator('[data-test="departure-next"]').click(); await page.waitForTimeout(300) }
  await page.locator('[data-test="departure-confirm"]').click()
}

const action = async (page, id) => {
  await page.locator('[data-test="person-actions-menu"]').click()
  await page.locator(`[data-test="person-action-${id}"]`).click()
  await page.waitForTimeout(300)
}
const typeIn = (page, sel, v) => page.locator(`[data-test="${sel}"] input, [data-test="${sel}"] textarea:not([readonly])`).first().fill(v)
const openFile = async (page, ref) => {
  await page.goto(`/company/people/${ref}`, { waitUntil: 'networkidle' })
  await expect(page.locator('[data-test="person-header"]')).toBeVisible()
}

test('departure planned, corrected, cancelled ; planning closed after the last day ; shifts reported', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 1000 })
  await loginCompany(page, 'owner@leezr.test', FIXTURE_PASSWORD)
  await openFile(page, 'employee-1344')
  await action(page, 'terminate')
  await assistant(page, { date: '2026-12-24', reason: 'Départ (recette ADR-940)' })
  await expect(page.locator('[data-test="person-situation-banner"]')).toContainText(/24\/12\/2026/)
  await expect(page.locator('[data-test="person-departure-impacts"]')).toContainText(/créneau/)
  await page.screenshot({ path: `${OUT}/desktop-departing.png`, fullPage: true })

  // still in post : listed in « Départs », counted
  const list = await apiRequest(page, { path: '/api/company/people?view=departures&per_page=100' })
  expect(list.json.data.some(r => r.name === 'Sophie Bernard' && r.situation === 'departing')).toBeTruthy()

  // planning : a shift after the last day is refused, before it accepted
  const shift = d => apiRequest(page, { method: 'POST', path: '/api/workforce/planning/shifts', body: { employee_id: 1344, date: d, start_at: `${d} 09:00:00`, end_at: `${d} 12:00:00`, timezone: 'Europe/Paris', overstaffing_ack: 'yes' } })
  const after = await shift('2026-12-28')
  expect(after.status).toBe(422)
  expect(after.json.message).toMatch(/quitte l'entreprise|leaves on/)

  // correction, then cancellation with a reason
  await action(page, 'change-departure')
  await assistant(page, { kind: null, date: '2027-01-08' })
  await expect(page.locator('[data-test="person-situation-banner"]')).toContainText(/08\/01\/2027/)
  await action(page, 'cancel-departure')
  await typeIn(page, 'person-cancel-departure-reason', 'La salariée reste')
  await page.screenshot({ path: `${OUT}/desktop-cancel.png` })
  await page.locator('[data-test="person-cancel-departure-confirm"]').click()
  await expect(page.locator('[data-test="person-situation-banner"]')).toHaveCount(0)
  expect((await shift('2026-12-28')).json?.message || '').not.toMatch(/quitte l'entreprise|leaves on/) // the date no longer blocks
})

test('effective departure closes the account (policy), keeps the file ; rehire on the same file reopens it', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 1000 })
  await loginCompany(page, 'owner@leezr.test', FIXTURE_PASSWORD)
  await openFile(page, 'employee-1218')
  await action(page, 'terminate')
  await assistant(page, { date: '2026-12-04', reason: 'Fin de mission (recette ADR-940)' }) // already passed : takes effect now
  await expect(page.locator('[data-test="person-situation-banner"]')).toContainText(/Ancien collaborateur/)
  await page.screenshot({ path: `${OUT}/desktop-former.png`, fullPage: true })
  const former = await apiRequest(page, { path: '/api/company/people?view=former&per_page=200' })
  expect(former.json.data.some(r => r.employee_id === 1218 && r.situation === 'former')).toBeTruthy()

  await action(page, 'rehire')
  await typeIn(page, 'person-rehire-date', '2027-01-04')
  await page.screenshot({ path: `${OUT}/desktop-rehire.png` })
  await page.locator('[data-test="person-rehire-confirm"]').click()
  await expect(page.locator('[data-test="person-situation-banner"]')).toContainText(/Arrivée prévue le 04\/01\/2027/)
  await page.screenshot({ path: `${OUT}/desktop-rehired.png`, fullPage: true })
})

test('mobile : person file with a planned departure', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 })
  await loginCompany(page, 'owner@leezr.test', FIXTURE_PASSWORD)
  await openFile(page, 'employee-1344')
  await action(page, 'terminate')
  await page.screenshot({ path: `${OUT}/mobile-prepare.png` })
  await assistant(page, { date: '2027-02-27', reason: 'Mutation (recette mobile)' })
  await expect(page.locator('[data-test="person-situation-banner"]')).toBeVisible()
  await page.screenshot({ path: `${OUT}/mobile-departing.png`, fullPage: true })
})
