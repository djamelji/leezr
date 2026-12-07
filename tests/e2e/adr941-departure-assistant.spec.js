// ADR-941 (ADR-937 P2-A) + ADR-940.1 — « Préparer le départ » assistant, personal access after the exit, owner hand-over
// incident resolved on Platform — MARKED clone only (fixtures through the guarded `e2e:php`).
//   DB_DATABASE=leezr_recipe935 E2E_BASE_URL=http://127.0.0.1:8935 E2E_DB_DATABASE=leezr_recipe935 AUDIT_PASSWORD_FILE=<secret> \
//     npx playwright test tests/e2e/adr941-departure-assistant.spec.js
import fs from 'node:fs'
import { expect, test } from '@playwright/test'
import { FIXTURE_PASSWORD, apiRequest, loginCompany, loginPlatform } from './helpers.js'
import { recipePhp } from './recipe.js'

const OUT = 'docs/bmad/departure-assistant-941'
fs.mkdirSync(OUT, { recursive: true })
test.setTimeout(240_000)
test.describe.configure({ mode: 'serial' })

// Fixtures (idempotent) : departures of the recipe people reset ; a CDD employee ; open leave + punch for Sophie ;
// two driver accounts with the recipe secret ; company #5 : two members besides its owner (successor, then eligible).
const FIX = recipePhp(String.raw`<?php
use App\Core\Workforce\Employee; use App\Core\Models\User; use App\Core\Models\Membership;
$pw = \Illuminate\Support\Facades\Hash::make(trim(file_get_contents(getenv('AUDIT_PASSWORD_FILE'))));
foreach ([1342, 1343, 1344, 1221] as $id) { $e = Employee::withoutGlobalScopes()->find($id); $m = (array) $e->metadata; unset($m['departure']);
  $e->forceFill(['termination_date' => null, 'status' => 'active', 'metadata' => $m])->save(); }
\App\Core\Models\Membership::withoutGlobalScopes()->where('company_id', 1)->whereIn('user_id', Employee::withoutGlobalScopes()->whereIn('id', [1221])->pluck('user_id'))->update(['suspended_at' => null, 'suspension_reason' => null]);
foreach ([1220, 1221] as $id) { User::whereKey(Employee::withoutGlobalScopes()->find($id)->user_id)->update(['password' => $pw]); }
$cdd = Employee::withoutGlobalScopes()->firstOrCreate(['company_id' => 1, 'first_name' => 'Camille', 'last_name' => 'Recette CDD'], ['status' => 'active', 'hire_date' => '2026-07-01']);
$m = (array) $cdd->metadata; unset($m['departure']); $cdd->forceFill(['termination_date' => null, 'status' => 'active', 'metadata' => $m])->save();
if (! \App\Core\Workforce\EmploymentContract::withoutGlobalScopes()->where('employee_id', $cdd->id)->where('status', 'active')->exists()) {
  app(\App\Modules\Workforce\UseCases\ActivateContractUseCase::class)->execute(app(\App\Modules\Workforce\UseCases\CreateContractUseCase::class)->execute(employee: $cdd, contractType: 'cdd', workModelKey: 'horaire', startDate: '2026-07-01', weeklyHours: 35.0, endDate: '2027-01-15')); }
$type = \App\Core\Workforce\LeaveType::withoutGlobalScopes()->where('company_id', 1)->orderBy('id')->first();
\App\Core\Workforce\LeaveRequest::withoutGlobalScopes()->firstOrCreate(['company_id' => 1, 'employee_id' => 1344, 'date_from' => '2027-02-22', 'date_to' => '2027-03-05'], ['leave_type_id' => $type->id, 'days_count_hundredths' => 1000, 'status' => 'pending', 'reason' => 'recette 941']);
if (! \App\Core\Workforce\TimeEntry::withoutGlobalScopes()->where('employee_id', 1344)->whereNull('clock_out')->exists()) {
  \App\Core\Workforce\TimeEntry::withoutGlobalScopes()->create(['company_id' => 1, 'employee_id' => 1344, 'date' => '2026-12-04', 'clock_in' => '2026-12-04 07:00:00', 'status' => 'working', 'source' => 'web']); }
$role = \App\Company\RBAC\CompanyRole::where('company_id', 5)->where('is_administrative', false)->orderBy('id')->value('id')
  ?? \App\Company\RBAC\CompanyRole::create(['company_id' => 5, 'key' => 'staff941', 'name' => 'Équipe', 'is_system' => false, 'is_administrative' => false])->id;
foreach (['succ941@leezr-test.invalid' => 'Sam Successeur', 'elig941@leezr-test.invalid' => 'Eva Eligible'] as $mail => $name) {
  [$f, $l] = explode(' ', $name); $u = User::firstOrCreate(['email' => $mail], ['first_name' => $f, 'last_name' => $l, 'password' => $pw]);
  Membership::withoutGlobalScopes()->updateOrCreate(['company_id' => 5, 'user_id' => $u->id], ['role' => 'user', 'company_role_id' => $role, 'suspended_at' => null]); }
$o = Employee::withoutGlobalScopes()->find(13); $m = (array) $o->metadata; unset($m['departure']); $o->forceFill(['termination_date' => null, 'status' => 'active', 'metadata' => $m])->save();
$owner = User::where('email', 'ownerb@leezr.test')->first(); $owner->update(['password' => $pw]);
Membership::withoutGlobalScopes()->where('company_id', 5)->where('user_id', $owner->id)->update(['role' => 'owner', 'company_role_id' => null, 'suspended_at' => null, 'suspension_reason' => null]);
\App\Core\Alerts\PlatformAlert::where('type', 'owner_transfer_blocked')->where('company_id', 5)->delete();
echo json_encode(['cdd' => $cdd->id]);
`)
const CDD = JSON.parse(FIX.trim().split('\n').pop()).cdd

const action = async (page, id) => {
  await page.locator('[data-test="person-actions-menu"]').click()
  await page.locator(`[data-test="person-action-${id}"]`).click()
  await expect(page.locator('[data-test="departure-assistant"]')).toBeVisible()
  await page.waitForTimeout(500)
}
const typeIn = (page, sel, v) => page.locator(`[data-test="${sel}"] input, [data-test="${sel}"] textarea:not([readonly])`).first().fill(v)
const pick = async (page, sel, text) => {
  await page.locator(`[data-test="${sel}"]`).click()
  await page.locator('.v-overlay--active .v-list-item').filter({ hasText: text }).first().click()
  await page.waitForTimeout(500)
}
const next = async page => { await page.locator('[data-test="departure-next"]').click(); await page.waitForTimeout(400) }
const openFile = async (page, ref) => {
  await page.goto(`/company/people/${ref}`, { waitUntil: 'networkidle' })
  await expect(page.locator('[data-test="person-header"]')).toBeVisible()
}

test('resignation with notice : four steps, financial items without invented amounts, then planned', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 1000 })
  await loginCompany(page, 'owner@leezr.test', FIXTURE_PASSWORD)
  await openFile(page, 'employee-1342')
  await action(page, 'terminate')
  await typeIn(page, 'departure-notified_at', '2026-12-01')
  await typeIn(page, 'departure-date', '2027-01-31')
  await typeIn(page, 'departure-reason', 'Démission (recette ADR-941)')
  await page.waitForTimeout(800)
  if (await page.locator('[data-test="departure-notice-decision"]').count()) await pick(page, 'departure-notice-decision', /commun accord|agreed/i)
  await expect(page.locator('[data-test="departure-notice"]')).toBeVisible()
  await page.screenshot({ path: `${OUT}/1-motif-resignation.png` })
  await next(page)
  await page.screenshot({ path: `${OUT}/2-regularise.png` })
  await next(page)
  await expect(page.locator('[data-test="departure-step-finance"]')).toContainText(/Calcul à venir/)
  await expect(page.locator('[data-test="departure-known-pay_basis"]')).toBeVisible()
  await page.screenshot({ path: `${OUT}/3-finance-owner.png` })
  await next(page)
  await expect(page.locator('[data-test="departure-validations"]')).toContainText(/solde de tout compte/)
  await page.screenshot({ path: `${OUT}/4-summary.png` })
  await page.locator('[data-test="departure-confirm"]').click()
  await expect(page.locator('[data-test="person-situation-banner"]')).toContainText(/31\/01\/2027/)
  await expect(page.locator('[data-test="person-departure-impacts"]')).toContainText(/solde de tout compte/)
  await page.screenshot({ path: `${OUT}/5-file-departing.png`, fullPage: true })
})

test('end of fixed-term : no notice, date proposed from the contract', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 1000 })
  await loginCompany(page, 'owner@leezr.test', FIXTURE_PASSWORD)
  await openFile(page, `employee-${CDD}`)
  await action(page, 'terminate')
  await pick(page, 'departure-kind', 'Fin de CDD')
  await expect(page.locator('[data-test="departure-date"] input')).toHaveValue('2027-01-15')
  await expect(page.locator('[data-test="departure-notified_at"]')).toHaveCount(0)
  await typeIn(page, 'departure-reason', 'Terme du CDD')
  await page.screenshot({ path: `${OUT}/6-motif-cdd.png` })
  await next(page); await next(page)
  await expect(page.locator('[data-test="departure-compute-end_of_contract_indemnity"]')).toBeVisible()
  await next(page)
  await page.locator('[data-test="departure-confirm"]').click()
  await expect(page.locator('[data-test="person-situation-banner"]')).toContainText(/15\/01\/2027/)
})

test('dismissal : interview and notification required, decisions listed', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 1000 })
  await loginCompany(page, 'owner@leezr.test', FIXTURE_PASSWORD)
  await openFile(page, 'employee-1343')
  await action(page, 'terminate')
  await pick(page, 'departure-kind', 'Licenciement')
  await typeIn(page, 'departure-date', '2027-03-05')
  await typeIn(page, 'departure-reason', 'Licenciement (recette ADR-941)')
  await expect(page.locator('[data-test="departure-next"]')).toBeDisabled() // interview + notification missing
  await typeIn(page, 'departure-interview_at', '2026-11-27')
  await typeIn(page, 'departure-notified_at', '2026-12-03')
  await page.waitForTimeout(800)
  if (await page.locator('[data-test="departure-notice-decision"]').count()) await pick(page, 'departure-notice-decision', /grave|misconduct/i)
  await page.screenshot({ path: `${OUT}/7-motif-dismissal.png` })
  await next(page); await next(page)
  await expect(page.locator('[data-test="departure-compute-dismissal_indemnity"]')).toBeVisible()
  await next(page)
  await page.locator('[data-test="departure-confirm"]').click()
  await expect(page.locator('[data-test="person-situation-banner"]')).toBeVisible()
})

test('open leave and punch reported ; planned departure changed then cancelled with a reason', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 1000 })
  await loginCompany(page, 'owner@leezr.test', FIXTURE_PASSWORD)
  await openFile(page, 'employee-1344')
  await action(page, 'terminate')
  await pick(page, 'departure-kind', 'Autre situation')
  await typeIn(page, 'departure-date', '2027-02-26')
  await typeIn(page, 'departure-reason', 'Mutation groupe')
  await next(page)
  await expect(page.locator('[data-test="departure-impact-leave"]')).toContainText(/1 congé/)
  await expect(page.locator('[data-test="departure-impact-punches"]')).toContainText(/1 pointage/)
  await page.locator('[data-test="departure-cancel-shifts"] input').check().catch(() => {})
  await page.screenshot({ path: `${OUT}/8-regularise-open-items.png` })
  await next(page); await next(page)
  await page.locator('[data-test="departure-confirm"]').click()
  await expect(page.locator('[data-test="person-situation-banner"]')).toContainText(/26\/02\/2027/)
  await action(page, 'change-departure')
  await typeIn(page, 'departure-date', '2027-03-12')
  await next(page); await next(page); await next(page)
  await page.locator('[data-test="departure-confirm"]').click()
  await expect(page.locator('[data-test="person-situation-banner"]')).toContainText(/12\/03\/2027/)
  await page.locator('[data-test="person-actions-menu"]').click()
  await page.locator('[data-test="person-action-cancel-departure"]').click()
  await typeIn(page, 'person-cancel-departure-reason', 'La mutation est reportée')
  await page.locator('[data-test="person-cancel-departure-confirm"]').click()
  await expect(page.locator('[data-test="person-situation-banner"]')).toHaveCount(0)
})

test('user without HR rights : no assistant, refused by the server', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 1000 })
  const email = recipePhp(String.raw`<?php echo \App\Core\Models\User::find(\App\Core\Workforce\Employee::withoutGlobalScopes()->find(1220)->user_id)->email;`).trim()
  await loginCompany(page, email, FIXTURE_PASSWORD)
  const r = await apiRequest(page, { path: '/api/workforce/employees/1344/departure/preview?end_kind=other' })
  expect(r.status).toBe(403)
  await page.goto('/company/people/employee-1344', { waitUntil: 'networkidle' })
  await expect(page.locator('[data-test="person-action-terminate"]')).toHaveCount(0)
})

test('personal access after the exit : own documents only, never the former rights', async ({ page, browser }) => {
  await page.setViewportSize({ width: 1440, height: 1000 })
  await loginCompany(page, 'owner@leezr.test', FIXTURE_PASSWORD)
  const set = await apiRequest(page, { method: 'POST', path: '/api/workforce/employees/1221/departure', body: { end_kind: 'other', termination_date: '2026-12-04', reason: 'Fin de mission (recette)', access_policy: 'keep_until', access_until: '2027-01-31' } })
  expect(set.status).toBe(200)
  const email = recipePhp(String.raw`<?php echo \App\Core\Models\User::find(\App\Core\Workforce\Employee::withoutGlobalScopes()->find(1221)->user_id)->email;`).trim()
  const ctx = await browser.newContext({ baseURL: process.env.E2E_BASE_URL })
  const p2 = await ctx.newPage()
  await loginCompany(p2, email, FIXTURE_PASSWORD)
  expect((await apiRequest(p2, { path: '/api/profile/documents' })).status).toBe(200)
  const op = await apiRequest(p2, { path: '/api/workforce/me/shifts' })
  expect([op.status, op.json?.reason]).toEqual([403, 'departure_personal_only'])
  await p2.goto('/profile/space', { waitUntil: 'networkidle' }).catch(() => {})
  await p2.screenshot({ path: `${OUT}/9-personal-access.png` })
  await ctx.close()
})

test('owner leaving : successor required ; blocked hand-over becomes a Platform incident resolved by the procedure', async ({ page, browser }) => {
  await page.setViewportSize({ width: 1440, height: 1000 })
  await loginCompany(page, 'ownerb@leezr.test', FIXTURE_PASSWORD)
  await openFile(page, 'employee-13')
  await action(page, 'terminate')
  await pick(page, 'departure-kind', 'Autre situation')
  await typeIn(page, 'departure-date', '2027-01-29')
  await typeIn(page, 'departure-reason', 'Cession de la société')
  await expect(page.locator('[data-test="departure-next"]')).toBeDisabled() // successor required
  await pick(page, 'departure-owner-successor', 'Sam')
  await page.screenshot({ path: `${OUT}/10-owner-successor.png` })
  await next(page); await next(page); await next(page)
  await page.locator('[data-test="departure-confirm"]').click()
  await expect(page.locator('[data-test="person-situation-banner"]')).toBeVisible()
  // the successor becomes ineligible, then the date passes (simulated on the clone) : the hand-over is blocked
  recipePhp(String.raw`<?php
    $u = \App\Core\Models\User::where('email', 'succ941@leezr-test.invalid')->first();
    \App\Core\Models\Membership::withoutGlobalScopes()->where('company_id', 5)->where('user_id', $u->id)->update(['suspended_at' => now()]);
    // the scheduled departure's date passed : both the file's date and the scheduled departure (ADR-944 : only a scheduled departure is applied)
    $e13 = \App\Core\Workforce\Employee::withoutGlobalScopes()->findOrFail(13); $m13 = (array) $e13->metadata; $m13['departure']['termination_date'] = now()->subDays(2)->toDateString();
    $e13->forceFill(['termination_date' => now()->subDays(2)->toDateString(), 'metadata' => $m13])->save();
    app(\App\Modules\Workforce\Departures\DepartureService::class)->applyDue(5);`)
  const denied = await apiRequest(page, { path: '/api/nav' })
  expect(denied.status).toBe(403)

  const ctx = await browser.newContext({ baseURL: process.env.E2E_BASE_URL })
  const pp = await ctx.newPage()
  await pp.setViewportSize({ width: 1440, height: 1000 })
  await loginPlatform(pp, 'admin@leezr.com', FIXTURE_PASSWORD)
  await pp.goto('/platform/operations/alerts', { waitUntil: 'networkidle' })
  await expect(pp.getByText('Transfert de propriété bloqué après un départ').first()).toBeVisible() // ADR-942 : translated
  await pp.locator('[data-test="alert-owner-handover"]').first().click()
  await pp.waitForTimeout(800)
  await pick(pp, 'handover-successor', 'Eva')
  await typeIn(pp, 'handover-reason', 'Nouveau gérant vérifié sur le Kbis')
  await typeIn(pp, 'handover-confirm', 'Beta Services')
  await pp.screenshot({ path: `${OUT}/11-platform-handover.png` })
  await pp.locator('[data-test="handover-submit"]').click()
  await expect(pp.locator('[data-test="alert-owner-handover"]')).toHaveCount(0)
  await ctx.close()
  const owner = recipePhp(String.raw`<?php echo \App\Core\Models\Membership::withoutGlobalScopes()->where('company_id', 5)->where('role', 'owner')->with('user')->get()->pluck('user.email')->implode(',');`).trim()
  expect(owner).toBe('elig941@leezr-test.invalid')
})

test('mobile : the assistant on a phone', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 })
  await loginCompany(page, 'owner@leezr.test', FIXTURE_PASSWORD)
  await openFile(page, 'employee-1344')
  await action(page, 'terminate')
  await typeIn(page, 'departure-notified_at', '2026-12-05')
  await typeIn(page, 'departure-date', '2027-02-05')
  await typeIn(page, 'departure-reason', 'Démission (mobile)')
  await page.screenshot({ path: `${OUT}/12-mobile-motif.png` })
  await page.waitForTimeout(800)
  if (await page.locator('[data-test="departure-notice-decision"]').count()) await pick(page, 'departure-notice-decision', /commun accord|agreed/i)
  await next(page); await next(page)
  await page.screenshot({ path: `${OUT}/13-mobile-finance.png` })
})
