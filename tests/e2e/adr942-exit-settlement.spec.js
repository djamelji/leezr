// ADR-942 (ADR-937 P2-B) — end-of-contract settlement in the departure assistant — MARKED clone only.
// The rules extracted from the Labour Code are « to review » on the clone (their real state) : nothing is validated here,
// so the recipe proves the honest path (rules to validate, framed inputs, missing data, permissions, phone). The computed
// amounts, validation, transmission and payroll locks are proven in Adr942ExitSettlementTest (test database only).
//   DB_DATABASE=leezr_recipe935 E2E_BASE_URL=http://127.0.0.1:8935 E2E_DB_DATABASE=leezr_recipe935 AUDIT_PASSWORD_FILE=<secret> \
//     npx playwright test tests/e2e/adr942-exit-settlement.spec.js
import fs from 'node:fs'
import { expect, test } from '@playwright/test'
import { FIXTURE_PASSWORD, apiRequest, loginCompany } from './helpers.js'
import { recipePhp } from './recipe.js'

const OUT = 'docs/bmad/exit-settlement-942'
fs.mkdirSync(OUT, { recursive: true })
test.setTimeout(240_000)
test.describe.configure({ mode: 'serial' })

// fixtures : departures reset ; settlements of the recipe people removed ; a manager WITHOUT the pay permission
const FIX = JSON.parse(recipePhp(String.raw`<?php
use App\Core\Workforce\Employee; use App\Core\Models\User; use App\Core\Models\Membership;
$pw = \Illuminate\Support\Facades\Hash::make(trim(file_get_contents(getenv('AUDIT_PASSWORD_FILE'))));
$ids = [1342, 1343, 1345];
$cdd = Employee::withoutGlobalScopes()->where('company_id', 1)->where('first_name', 'Camille')->where('last_name', 'Recette CDD')->value('id');
if ($cdd) { $ids[] = $cdd; }
foreach ($ids as $id) { $e = Employee::withoutGlobalScopes()->find($id); $m = (array) $e->metadata; unset($m['departure']);
  $e->forceFill(['termination_date' => null, 'status' => 'active', 'metadata' => $m])->save(); }
$sids = \App\Core\Workforce\ExitSettlement::withoutGlobalScopes()->whereIn('employee_id', $ids)->pluck('id');
\App\Core\Workforce\ExitSettlementItem::withoutGlobalScopes()->whereIn('settlement_id', $sids)->delete();
\App\Core\Workforce\ExitSettlement::withoutGlobalScopes()->whereIn('id', $sids)->delete();
$role = \App\Company\RBAC\CompanyRole::firstOrCreate(['company_id' => 1, 'key' => 'manager942'], ['name' => 'Manager sans paie (recette)', 'is_system' => false, 'is_administrative' => false]);
$role->permissions()->sync(\App\Company\RBAC\CompanyPermission::whereIn('key', ['workforce.view', 'workforce.manage', 'workforce.view_all', 'members.view'])->pluck('id')->all());
$u = User::firstOrCreate(['email' => 'manager942@leezr-test.invalid'], ['first_name' => 'Max', 'last_name' => 'Manager', 'password' => $pw]);
$u->update(['password' => $pw]);
Membership::withoutGlobalScopes()->updateOrCreate(['company_id' => 1, 'user_id' => $u->id], ['role' => 'user', 'company_role_id' => $role->id, 'suspended_at' => null]);
echo json_encode(['cdd' => $cdd]);
`).trim().split('\n').pop())

const typeIn = (page, sel, v) => page.locator(`[data-test="${sel}"] input, [data-test="${sel}"] textarea:not([readonly])`).first().fill(v)
const pick = async (page, sel, text) => {
  await page.locator(`[data-test="${sel}"]`).click()
  await page.locator('.v-overlay--active .v-list-item').filter({ hasText: text }).first().click()
  await page.waitForTimeout(400)
}
const openFile = async (page, ref) => {
  await page.goto(`/company/people/${ref}`, { waitUntil: 'networkidle' })
  await expect(page.locator('[data-test="person-header"]')).toBeVisible()
}
const plan = async (page, ref, { kind, date, extra = async () => {}, reason = 'Recette ADR-942' }) => {
  await openFile(page, ref)
  await page.locator('[data-test="person-actions-menu"]').click()
  await page.locator('[data-test="person-action-terminate"]').click()
  await expect(page.locator('[data-test="departure-assistant"]')).toBeVisible()
  await page.waitForTimeout(400)
  if (kind) await pick(page, 'departure-kind', kind)
  if (date) await typeIn(page, 'departure-date', date)
  await extra()
  await typeIn(page, 'departure-reason', reason)
  await page.waitForTimeout(800)
  if (await page.locator('[data-test="departure-notice-decision"]').count()) await pick(page, 'departure-notice-decision', /dispense|waived/i)
  for (let i = 0; i < 3; i++) { await page.locator('[data-test="departure-next"]').click(); await page.waitForTimeout(300) }
  await page.locator('[data-test="departure-confirm"]').click()
  await expect(page.locator('[data-test="person-situation-banner"]')).toBeVisible()
}
const openSettlement = async page => {
  await page.locator('[data-test="person-open-settlement"]').click()
  await expect(page.locator('[data-test="exit-settlement"]')).toBeVisible()
  await page.waitForTimeout(800)
}

test('CDI resignation : the file shows the financial decisions, the settlement says which rules wait for validation', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 1000 })
  await loginCompany(page, 'owner@leezr.test', FIXTURE_PASSWORD)
  await plan(page, 'employee-1342', { date: '2027-01-29', extra: () => typeIn(page, 'departure-notified_at', '2026-12-01') })
  await expect(page.locator('[data-test="person-departure-impacts"]')).toContainText(/Décompte/)
  await page.waitForTimeout(800)
  await page.screenshot({ path: `${OUT}/1-file-decisions.png`, fullPage: true })
  await openSettlement(page)
  await expect(page.locator('[data-test="exit-state-paid_leave_indemnity"]')).toContainText('Non calculable')
  await expect(page.locator('[data-test="exit-item-paid_leave_indemnity"]')).toContainText(/Règle à valider/)
  await expect(page.locator('[data-test="exit-item-dismissal_indemnity"]')).toHaveCount(0) // a resignation has no dismissal indemnity
  await page.locator('[data-test="exit-detail-paid_leave_indemnity"]').click()
  await expect(page.locator('[data-test="exit-justification-paid_leave_indemnity"]')).toContainText(/L3141-24/)
  await expect(page.locator('[data-test="exit-total"]')).toContainText(/Total brut provisoire/)
  await page.screenshot({ path: `${OUT}/2-settlement-resignation.png` })
})

test('dismissal with waived notice : framed input with reason and history, still not computed without a validated rule', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 1000 })
  await loginCompany(page, 'owner@leezr.test', FIXTURE_PASSWORD)
  await plan(page, 'employee-1343', { kind: 'Licenciement', date: '2026-12-31', extra: async () => {
    await typeIn(page, 'departure-interview_at', '2026-11-20')
    await typeIn(page, 'departure-notified_at', '2026-11-30')
  } })
  await openSettlement(page)
  await expect(page.locator('[data-test="exit-item-dismissal_indemnity"]')).toContainText(/indemnité légale de licenciement/)
  await expect(page.locator('[data-test="exit-item-notice_indemnity"]')).toBeVisible()
  // the reference pay is not in Leezr (no payslips before) : entered with its reason — never a guessed amount
  const ref = await apiRequest(page, { method: 'POST', path: '/api/workforce/employees/1343/exit-settlement/inputs', body: { key: 'reference_monthly_pay', value: Array(12).fill(280000), reason: 'Bulletins 2026 fournis par le cabinet' } })
  expect(ref.status).toBe(200)
  expect(ref.json.settlement.inputs.reference_monthly_pay.reason).toBe('Bulletins 2026 fournis par le cabinet')
  const item = ref.json.settlement.items.find(i => i.key === 'dismissal_indemnity')
  expect([item.state, item.gross_cents]).toEqual(['not_computable', null])
  expect(item.missing).toContain('rule:dismissal_indemnity_legal')
  const refused = await apiRequest(page, { method: 'POST', path: '/api/workforce/employees/1343/exit-settlement/items/dismissal_indemnity/validate' })
  expect(refused.status).toBe(422) // nothing to validate without the rule
  await page.reload({ waitUntil: 'networkidle' })
  await openSettlement(page)
  await page.screenshot({ path: `${OUT}/3-settlement-dismissal.png` })
})

test('mutual termination without approval : not final, said ; fixed-term : the exception is asked', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 1000 })
  await loginCompany(page, 'owner@leezr.test', FIXTURE_PASSWORD)
  await plan(page, 'employee-1345', { kind: 'Rupture conventionnelle', date: '2027-02-20', extra: () => typeIn(page, 'departure-agreement_signed_at', '2026-12-05') })
  await openSettlement(page)
  await expect(page.locator('[data-test="exit-item-conventional_break_indemnity"]')).toContainText(/Homologation non confirmée/)
  await page.screenshot({ path: `${OUT}/4-settlement-conventional-break.png` })
  await page.keyboard.press('Escape')
  if (FIX.cdd) {
    await plan(page, `employee-${FIX.cdd}`, { kind: 'Fin de CDD' })
    await openSettlement(page)
    await expect(page.locator('[data-test="exit-item-end_of_fixed_term_indemnity"]')).toBeVisible()
    await page.screenshot({ path: `${OUT}/5-settlement-fixed-term.png` })
  }
})

test('changed departure : the settlement follows the new date, the inputs and their history are kept', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 1000 })
  await loginCompany(page, 'owner@leezr.test', FIXTURE_PASSWORD)
  const r = await apiRequest(page, { method: 'PUT', path: '/api/workforce/employees/1343/departure', body: { termination_date: '2027-01-29' } })
  expect(r.status).toBe(200)
  const s = await apiRequest(page, { path: '/api/workforce/employees/1343/exit-settlement' })
  expect(s.json.settlement.termination_date).toBe('2027-01-29')
  expect(s.json.settlement.inputs.reference_monthly_pay.value).toHaveLength(12)
})

test('manager without the pay permission : states and items to instruct, never an amount', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 1000 })
  await loginCompany(page, 'manager942@leezr-test.invalid', FIXTURE_PASSWORD)
  const s = await apiRequest(page, { path: '/api/workforce/employees/1343/exit-settlement' })
  expect(s.status).toBe(200)
  expect(s.json.settlement.provisional_total_cents).toBeNull()
  expect(s.json.settlement.inputs).toBeNull()
  expect(s.json.settlement.items.every(i => i.gross_cents === null)).toBeTruthy()
  expect((await apiRequest(page, { method: 'POST', path: '/api/workforce/employees/1343/exit-settlement/inputs', body: { key: 'agreed_indemnity', value: 1, reason: 'essai manager' } })).status).toBe(403)
  await openFile(page, 'employee-1343')
  await openSettlement(page)
  await expect(page.locator('[data-test="exit-settlement-restricted"]')).toBeVisible()
  await expect(page.locator('[data-test="exit-total"]')).toHaveCount(0)
  await page.screenshot({ path: `${OUT}/6-manager-no-pay.png` })
})

test('phone : compact steps and the settlement', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 })
  await loginCompany(page, 'owner@leezr.test', FIXTURE_PASSWORD)
  await openFile(page, 'employee-1342')
  await page.locator('[data-test="person-actions-menu"]').click()
  await page.locator('[data-test="person-action-change-departure"]').click()
  await expect(page.locator('[data-test="departure-step-compact"]')).toContainText(/Étape 1 sur 4/)
  await page.screenshot({ path: `${OUT}/7-mobile-steps.png` })
  for (let i = 0; i < 2; i++) { await page.locator('[data-test="departure-next"]').click(); await page.waitForTimeout(400) }
  await expect(page.locator('[data-test="departure-step-compact"]')).toContainText(/Étape 3 sur 4/)
  await expect(page.locator('[data-test="exit-settlement"]')).toBeVisible()
  await page.waitForTimeout(800)
  await page.screenshot({ path: `${OUT}/8-mobile-settlement.png`, fullPage: true })
})
