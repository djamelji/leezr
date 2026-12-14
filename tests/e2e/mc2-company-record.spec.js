// M-C.2 (2026-12-14) — the Company record as the entry point for every operation on a company, per profile, in a real
// browser on a marked clone. Each block shows only with the right its API requires, opening it never meets a refused
// request (ADR-418) nor a JS error, and no company identifier is typed anywhere. Temporary profiles, removed after.
import { execFileSync } from 'node:child_process'
import fs from 'node:fs'
import { expect, test } from '@playwright/test'
import { FIXTURE_PASSWORD, loginPlatform, watchNetwork } from './helpers.js'

const DB = process.env.E2E_DB_DATABASE
const OUT = 'docs/bmad/M-C-captures/after'
const tinker = (php, extraEnv = {}) => execFileSync('php', ['artisan', 'tinker', `--execute=${php}`], { env: { ...process.env, DB_DATABASE: DB, ...extraEnv }, encoding: 'utf8' }).trim().split('\n').pop()

test.describe.configure({ mode: 'serial' })
test.skip(!DB, 'needs the clone database')

const PROFILES = {
  'recette-mc2-super@leezr.test': { role: 'super_admin' },
  'recette-mc2-companies@leezr.test': { role: 'recette_mc2_companies', perms: ['view_companies'] },
  'recette-mc2-finance@leezr.test': { role: 'recette_mc2_finance', perms: ['view_companies', 'view_billing', 'manage_billing'] },
  'recette-mc2-support@leezr.test': { role: 'recette_mc2_support', perms: ['view_companies', 'manage_support'] },
}
const phpList = a => JSON.stringify(a).replace(/"/g, '\'')

test.beforeAll(() => {
  fs.mkdirSync(OUT, { recursive: true })
  for (const [email, p] of Object.entries(PROFILES)) {
    const role = p.perms
      ? `$r = \\App\\Platform\\Models\\PlatformRole::updateOrCreate(['key'=>'${p.role}'],['name'=>'Recette M-C.2']); $r->permissions()->sync(\\App\\Platform\\Models\\PlatformPermission::whereIn('key',${phpList(p.perms)})->pluck('id'));`
      : `$r = \\App\\Platform\\Models\\PlatformRole::where('key','${p.role}')->firstOrFail();`
    tinker(`${role} $u = \\App\\Platform\\Models\\PlatformUser::updateOrCreate(['email'=>'${email}'],['first_name'=>'Recette','last_name'=>'MC2','password'=>\\Illuminate\\Support\\Facades\\Hash::make(getenv('RECIPE_PW'))]); $u->roles()->sync([$r->id]); echo 1;`, { RECIPE_PW: FIXTURE_PASSWORD })
  }
})
test.afterAll(() => {
  tinker(`\\App\\Platform\\Models\\PlatformUser::where('email','like','recette-mc2-%')->get()->each(function ($u) { $u->roles()->detach(); $u->delete(); }); \\App\\Platform\\Models\\PlatformRole::where('key','like','recette_mc2_%')->get()->each(function ($r) { $r->permissions()->detach(); $r->delete(); }); echo 1;`)
  expect(tinker(`echo \\App\\Platform\\Models\\PlatformUser::where('email','like','recette-mc2-%')->count() + \\App\\Platform\\Models\\PlatformRole::where('key','like','recette_mc2_%')->count();`)).toBe('0')
})

const companyId = () => Number(tinker('echo \\App\\Core\\Models\\Company::query()->orderBy(\'id\')->value(\'id\');'))
const settle = async page => { await page.waitForLoadState('networkidle'); await page.waitForTimeout(400) }
const open = async (page, tab = '') => {
  await page.goto(`/platform/companies/${companyId()}${tab ? `/${tab}` : ''}`, { waitUntil: 'load' })
  await settle(page)
  await expect(page.locator('[data-test="company-detail-header"]')).toBeVisible({ timeout: 20000 })
}
const shot = (page, name) => page.screenshot({ path: `${OUT}/${name}.png`, fullPage: true })

test('super_admin : header, overview, financial control, job domain, members & access, support, one log with two sources', async ({ page }) => {
  test.setTimeout(300000)
  const net = watchNetwork(page)
  await loginPlatform(page, 'recette-mc2-super@leezr.test', FIXTURE_PASSWORD)

  await open(page)
  await expect(page.locator('[data-test="company-status-chips"] [data-testid="lifecycle-commercial"]')).toBeVisible()
  await expect(page.locator('[data-test="company-status-chips"] [data-testid="lifecycle-operational"]')).toBeVisible()
  await expect(page.locator('[data-testid="company-lifecycle"]')).toBeVisible() // overview
  await page.locator('[data-test="company-actions"]').click()
  await expect(page.locator('[data-test="company-action-suspend"], [data-test="company-action-reactivate"]')).toHaveCount(1)
  await shot(page, '1-overview-actions')
  await page.keyboard.press('Escape')

  await open(page, 'billing')
  const fc = page.locator('[data-test="company-financial-control"]')
  await expect(fc).toBeVisible()
  await fc.locator('[data-test="company-disputes-panel"] .v-expansion-panel-title').click()
  await settle(page)
  await expect(fc.locator('[data-test="company-disputes"]')).toBeVisible()
  for (const panel of ['company-ledger', 'company-governance']) {
    await fc.locator(`[data-test="${panel}"] .v-expansion-panel-title`).click()
    await settle(page)
  }
  await expect(fc.getByLabel(/ID Entreprise|Company ID/i)).toHaveCount(0) // never a typed identifier
  await shot(page, '2-billing-financial-control')

  await open(page, 'configuration')
  await expect(page.locator('[data-test="company-jobdomain-card"] [data-test="company-jobdomain-report"]')).toBeVisible()
  await settle(page)
  await shot(page, '3-configuration-jobdomain')

  await open(page, 'members')
  await expect(page.locator('[role="tab"]').filter({ hasText: /Membres et accès|Members & access/ })).toHaveAttribute('aria-selected', 'true')
  await shot(page, '4-members-access')

  await open(page, 'support')
  await expect(page.locator('[role="tab"]').filter({ hasText: /^Assistance$|^Support$/ })).toHaveAttribute('aria-selected', 'true')
  await shot(page, '5-support')

  await open(page, 'activity')
  await page.locator('[data-test="company-log-source-company"]').click()
  await settle(page)
  await expect(page.locator('[data-test="audit-company-filter"]')).toHaveCount(0)
  await shot(page, '6-log-company-source')

  net.assertClean('super_admin record')
})

test('companies reader : the blocks of other rights are not there, nothing refused', async ({ page }) => {
  test.setTimeout(240000)
  const net = watchNetwork(page)
  await loginPlatform(page, 'recette-mc2-companies@leezr.test', FIXTURE_PASSWORD)
  await open(page)
  await expect(page.locator('[data-test="company-status-chips"]')).toBeVisible()
  await expect(page.locator('[data-test="company-actions"]')).toHaveCount(0)
  await open(page, 'billing')
  await expect(page.locator('[data-test="company-financial-control"]')).toHaveCount(0)
  await open(page, 'members')
  await expect(page.locator('[data-test="company-owner-handover"]')).toHaveCount(0)
  await open(page, 'activity')
  await expect(page.locator('[data-test="company-log-source"]')).toHaveCount(0)
  await expect(page.locator('[role="tab"]').filter({ hasText: /^Assistance$|^Support$/ })).toHaveCount(0)
  net.assertClean('companies reader')
})

test('finance : the financial control opens, panel by panel, without a refused request', async ({ page }) => {
  test.setTimeout(240000)
  const net = watchNetwork(page)
  await loginPlatform(page, 'recette-mc2-finance@leezr.test', FIXTURE_PASSWORD)
  await open(page, 'billing')
  const fc = page.locator('[data-test="company-financial-control"]')
  await expect(fc).toBeVisible()
  expect(net.paths('/api/platform/billing/ledger'), 'nothing read before a panel is opened').toEqual([])
  for (const panel of ['company-ledger', 'company-disputes-panel', 'company-governance']) {
    await fc.locator(`[data-test="${panel}"] .v-expansion-panel-title`).click()
    await settle(page)
  }
  expect(net.paths('/api/platform/billing/ledger').length).toBeGreaterThan(0)
  await open(page, 'configuration').catch(() => null)
  await expect(page).not.toHaveURL(/\/configuration$/) // manage_companies : the overview is shown instead
  net.assertClean('finance')
})

test('support : this company\'s tickets in its record', async ({ page }) => {
  test.setTimeout(180000)
  const net = watchNetwork(page)
  await loginPlatform(page, 'recette-mc2-support@leezr.test', FIXTURE_PASSWORD)
  await open(page, 'support')
  await expect(page.locator('[role="tab"]').filter({ hasText: /^Assistance$|^Support$/ })).toHaveAttribute('aria-selected', 'true')
  const asked = net.calls.filter(c => c.path === '/api/platform/support/tickets')
  expect(asked.length).toBeGreaterThan(0)
  expect(net.paths('/api/platform/support/metrics'), 'no platform-wide SLA figures in a company').toEqual([])
  net.assertClean('support')
})

test('old addresses : /onboarding opens Members & access, the global ledger leads to the companies', async ({ page }) => {
  test.setTimeout(150000)
  await loginPlatform(page, 'recette-mc2-super@leezr.test', FIXTURE_PASSWORD)
  await page.goto(`/platform/companies/${companyId()}/onboarding`, { waitUntil: 'load' })
  await settle(page)
  await expect(page).toHaveURL(new RegExp(`/platform/companies/${companyId()}/members$`))
  await page.goto('/platform/billing/ledger', { waitUntil: 'load' })
  await settle(page)
  await expect(page).toHaveURL(/\/platform\/companies$/)
  await page.goto('/platform/billing/governance', { waitUntil: 'load' })
  await settle(page)
  await expect(page.getByLabel(/ID Entreprise|Company ID/i)).toHaveCount(0)
  await shot(page, '7-billing-control-governance')
})

