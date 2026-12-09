// ADR-962.35 (H4.3 : C-044, C-045, C-055, C-056) — payroll : the DSN at ONE address (Paie › Déclarations), the former
// address resolves there without changing anyone's rights ; the counting METHOD is a company setting (Réglages ›
// Paramètres RH › Suivi du temps), the period only reads it and simulates. Profiles : full payroll (pay), preparer
// without export (temporary role on the clone, restored after), HR without payroll right (rh-nopay), owner.
import { execFileSync } from 'node:child_process'
import { expect, test } from '@playwright/test'
import { FIXTURE_PASSWORD, loginCompany } from './helpers.js'

const DB = process.env.E2E_DB_DATABASE
const tinker = php => execFileSync('php', ['artisan', 'tinker', `--execute=${php}`], { env: { ...process.env, DB_DATABASE: DB }, encoding: 'utf8' }).trim().split('\n').pop()

test.describe.configure({ mode: 'serial' })
test.skip(!DB, 'needs the clone database')

let previousRole = null
test.beforeAll(() => {
  // a « preparer without export » profile : a temporary role given to the manager fixture, put back after
  previousRole = tinker(`$u = \\App\\Core\\Models\\User::where('email','manager@leezr.test')->first(); $m = \\App\\Core\\Models\\Membership::where('user_id',$u->id)->where('company_id',1)->first(); $was = $m->company_role_id; $r = \\App\\Company\\RBAC\\CompanyRole::updateOrCreate(['company_id'=>1,'key'=>'recette-h43-prepare'],['name'=>'Recette H4.3 préparation','is_system'=>false,'is_administrative'=>false]); $r->permissions()->sync(\\App\\Company\\RBAC\\CompanyPermission::whereIn('key',['workforce.payroll_prepare','workforce.view'])->pluck('id')); $m->update(['company_role_id'=>$r->id]); echo $was;`)
})
test.afterAll(() => {
  if (previousRole) tinker(`$u = \\App\\Core\\Models\\User::where('email','manager@leezr.test')->first(); \\App\\Core\\Models\\Membership::where('user_id',$u->id)->where('company_id',1)->update(['company_role_id'=>${Number(previousRole)}]); $r = \\App\\Company\\RBAC\\CompanyRole::where('company_id',1)->where('key','recette-h43-prepare')->first(); if ($r) { $r->permissions()->detach(); $r->delete(); } echo 1;`)
})

const asUser = async (page, who) => {
  await page.context().clearCookies()
  await loginCompany(page, `${who}@leezr.test`, FIXTURE_PASSWORD)
}

const shot = (page, name) => page.screenshot({ path: `docs/bmad/ui962-h4/h43-${name}.png`, fullPage: true })
const noSideScroll = page => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1)

for (const device of ['desktop', 'mobile']) {
  test(`C-045 → C-055 : the former DSN address leads to Paie › Déclarations (full payroll) — ${device}`, async ({ page }) => {
    test.setTimeout(150000)
    if (device === 'mobile') await page.setViewportSize({ width: 390, height: 844 })
    await asUser(page, 'pay')
    await page.goto('/company/workforce/dsn?from=test', { waitUntil: 'load' })
    await page.waitForURL(/\/company\/workforce\/payroll\/declarations\?from=test/, { timeout: 20000 })
    await expect(page.locator('[data-test="pd-tab-declarations"]')).toBeVisible()
    await expect(page.locator('[data-test="payroll-disclaimer"]')).toBeVisible()
    expect(await noSideScroll(page)).toBe(true)
    await shot(page, `1-declarations-${device}`)
  })
}

test('C-045 : a preparer without export keeps what he had — the periods, never the declarations', async ({ page }) => {
  test.setTimeout(150000)
  await asUser(page, 'manager')
  await page.goto('/company/workforce/dsn', { waitUntil: 'load' })
  await page.waitForURL(u => u.pathname === '/company/workforce/payroll', { timeout: 20000 })
  await expect(page.locator('[data-test="pd-tab-periods"]')).toBeVisible()
  await expect(page.locator('[data-test="pd-tab-declarations"]')).toHaveCount(0)
  // the server keeps refusing the DSN data to this profile (unchanged : payroll_export, ANO-014)
  const status = await page.evaluate(async () => {
    const get = n => (document.cookie.match(new RegExp(n + '=([^;]+)')) || [])[1]
    const r = await fetch('/api/workforce/dsn', { credentials: 'include', headers: { Accept: 'application/json', 'X-Company-Id': decodeURIComponent(get('currentCompanyId') || '') } })

    return r.status
  })

  expect(status).toBe(403)
  await shot(page, '2-preparer-periods')
})

test('C-055 : without a payroll right, no payroll page', async ({ page }) => {
  test.setTimeout(120000)
  await asUser(page, 'rh-nopay')
  await page.goto('/company/workforce/dsn', { waitUntil: 'load' })
  await page.waitForTimeout(2500)
  expect(page.url()).not.toMatch(/\/payroll\/declarations/)
  await expect(page.locator('[data-test="pd-tab-declarations"]')).toHaveCount(0)
})

for (const device of ['desktop', 'mobile']) {
  test(`C-056 : the counting method is chosen in Réglages ; the period reads it and links there — ${device}`, async ({ page }) => {
    test.setTimeout(150000)
    if (device === 'mobile') await page.setViewportSize({ width: 390, height: 844 })
    await asUser(page, 'owner')
    const runId = tinker(`echo \\Illuminate\\Support\\Facades\\DB::table('workforce_payroll_runs')->where('company_id',1)->orderByDesc('id')->value('id');`)

    await page.goto(`/company/workforce/payroll/${runId}`, { waitUntil: 'load' })
    const panel = page.locator('[data-test="counting-panel"]')

    await expect(panel).toBeVisible({ timeout: 20000 })
    await expect(panel.locator('[data-test="counting-switch"]')).toHaveCount(0)
    await expect(panel).not.toContainText(/moteur|bascul|hérité/i)
    expect(await noSideScroll(page)).toBe(true)
    await shot(page, `3-period-${device}`)
    await panel.locator('[data-test="counting-method-link"]').click()
    await page.waitForURL(/\/company\/workforce\/settings\/timetracking/)
    const method = page.locator('[data-test="counting-method"]')

    await expect(method).toBeVisible({ timeout: 20000 })
    await expect(method.locator('[data-test="counting-method-today"]')).toBeVisible()
    await method.scrollIntoViewIfNeeded()
    await page.screenshot({ path: `docs/bmad/ui962-h4/h43-4-settings-method-${device}.png` })
    await method.locator('[data-test="counting-switch"]').click()
    await expect(page.locator('[data-test="counting-switch-confirm"]')).toBeDisabled() // a reason is required first
    await page.keyboard.press('Escape')
  })
}

test('C-056 : full payroll profile without workforce.manage — the period shows no link to change the method', async ({ page }) => {
  test.setTimeout(120000)
  await asUser(page, 'pay')
  const runId = tinker(`echo \\Illuminate\\Support\\Facades\\DB::table('workforce_payroll_runs')->where('company_id',1)->orderByDesc('id')->value('id');`)

  await page.goto(`/company/workforce/payroll/${runId}`, { waitUntil: 'load' })
  await expect(page.locator('[data-test="counting-panel"]')).toBeVisible({ timeout: 20000 })
  await expect(page.locator('[data-test="counting-method-link"]')).toHaveCount(0)
  await expect(page.locator('[data-test="counting-simulate"]')).toBeVisible()
})
