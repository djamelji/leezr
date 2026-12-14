// ADR-962.36 (H5.1 : P-003, P-010, P-011, menu) — ONE audit journal (Accès › Journal, scopes « Équipe Leezr » /
// « Entreprises », `?company=` from a company page), Accès under Système ; rights unchanged (`view_audit_logs`). Profiles :
// super admin, and a Platform operator with `view_companies` only (temporary account on the clone, removed after).
import { execFileSync } from 'node:child_process'
import { expect, test } from '@playwright/test'
import { FIXTURE_PASSWORD, loginPlatform } from './helpers.js'

const DB = process.env.E2E_DB_DATABASE
const tinker = (php, extraEnv = {}) => execFileSync('php', ['artisan', 'tinker', `--execute=${php}`], { env: { ...process.env, DB_DATABASE: DB, ...extraEnv }, encoding: 'utf8' }).trim().split('\n').pop()

test.describe.configure({ mode: 'serial' })
test.skip(!DB, 'needs the clone database')

const OPERATOR = 'recette-h51-operator@leezr.test'
let companyId = 1
test.beforeAll(() => {
  // the password is the fixture one, passed through the environment (never printed)
  tinker(`$r = \\App\\Platform\\Models\\PlatformRole::updateOrCreate(['key'=>'recette_h51'],['name'=>'Recette H5.1']); $r->permissions()->sync(\\App\\Platform\\Models\\PlatformPermission::whereIn('key',['view_companies'])->pluck('id')); $u = \\App\\Platform\\Models\\PlatformUser::updateOrCreate(['email'=>'${OPERATOR}'],['first_name'=>'Recette','last_name'=>'H51','password'=>\\Illuminate\\Support\\Facades\\Hash::make(getenv('RECIPE_PW'))]); $u->roles()->sync([$r->id]); echo 1;`, { RECIPE_PW: FIXTURE_PASSWORD })
  companyId = Number(tinker(`echo \\App\\Core\\Models\\Company::orderBy('id')->value('id');`))
})
test.afterAll(() => {
  tinker(`$u = \\App\\Platform\\Models\\PlatformUser::where('email','${OPERATOR}')->first(); if ($u) { $u->roles()->detach(); $u->delete(); } $r = \\App\\Platform\\Models\\PlatformRole::where('key','recette_h51')->first(); if ($r) { $r->permissions()->detach(); $r->delete(); } echo 1;`)
})

const shot = (page, name) => page.screenshot({ path: `docs/bmad/ui962-h5/${name}.png`, fullPage: false })

for (const device of ['desktop', 'mobile']) {
  test(`P-003 : one journal, two scopes ; a company page opens it filtered — ${device}`, async ({ page }) => {
    test.setTimeout(150000)
    if (device === 'mobile') await page.setViewportSize({ width: 390, height: 844 })
    await loginPlatform(page)
    await page.goto('/platform/access/logs', { waitUntil: 'load' })
    await expect(page.locator('[data-test="audit-scope"]')).toBeVisible({ timeout: 20000 })
    await page.locator('[data-test="audit-scope"] .v-field').click()
    await page.locator('.v-overlay--active .v-list-item').filter({ hasText: /Entreprises|Companies/ }).click()
    await page.waitForURL(/scope=companies/)
    await expect(page.locator('[data-test="audit-company-filter"]')).toHaveCount(0)
    if (device === 'desktop') await shot(page, '1-journal-companies')

    // the companies list no longer carries its own log tab
    await page.goto('/platform/companies', { waitUntil: 'load' })
    await expect(page.locator('[data-test="companies-header"]')).toBeVisible({ timeout: 20000 })
    await expect(page.locator('.v-tab').filter({ hasText: /Logs|Journal/i })).toHaveCount(0)

    // M-C.2 : the company's own log is read inside its record (Log tab, « Company log » source) ; the platform-wide
    // journal still opens on one company from its address
    await page.goto(`/platform/companies/${companyId}/activity`, { waitUntil: 'load' })
    await page.locator('[data-test="company-log-source-company"]').click()
    await expect(page.locator('[data-test="audit-company-filter"]')).toHaveCount(0)
    await expect(page.getByText(/Chargement des éléments|Loading items/)).toHaveCount(0, { timeout: 20000 })
    await page.goto(`/platform/access/logs?scope=companies&company=${companyId}`, { waitUntil: 'load' })
    await expect(page.locator('[data-test="audit-company-filter"]')).toContainText(String(companyId))
    await expect(page.getByText(/Chargement des éléments|Loading items/)).toHaveCount(0, { timeout: 20000 })
    if (device === 'desktop') await shot(page, '2-journal-one-company')
    await page.locator('[data-test="audit-company-filter"] .v-chip__close').click()
    await expect(page.locator('[data-test="audit-company-filter"]')).toHaveCount(0)
    await expect(page).not.toHaveURL(/company=/)
  })
}

test('menu : Accès sits under Système', async ({ page }) => {
  test.setTimeout(120000)
  await loginPlatform(page)
  const nav = await page.evaluate(async () => {
    const r = await fetch('/api/platform/nav', { credentials: 'include', headers: { Accept: 'application/json' } })

    return r.ok ? r.json() : null
  })

  const groups = (nav?.groups || nav || [])
  const system = (Array.isArray(groups) ? groups : []).find(g => g.key === 'system')

  expect(system?.items?.map(i => i.key)).toContain('platform-access')
})

test('operator without view_audit_logs : company activity kept, no company log source, journal refused', async ({ page }) => {
  test.setTimeout(120000)
  await loginPlatform(page, OPERATOR, FIXTURE_PASSWORD)
  await page.goto(`/platform/companies/${companyId}/activity`, { waitUntil: 'load' })
  await page.waitForTimeout(2500)
  await expect(page.locator('[data-test="company-log-source"]')).toHaveCount(0)
  await shot(page, '3-operator-company-activity')
  const status = await page.evaluate(async () => (await fetch('/api/platform/audit/companies', { credentials: 'include', headers: { Accept: 'application/json' } })).status)

  expect(status).toBe(403)
})

test('P-010 : the list shows the chosen size, reloads on page change, speaks French', async ({ page }) => {
  test.setTimeout(120000)
  await loginPlatform(page)
  await page.goto('/platform/companies', { waitUntil: 'load' })
  const rows = page.locator('.v-data-table tbody tr')

  await page.setViewportSize({ width: 1440, height: 1400 })

  await expect(rows).toHaveCount(10, { timeout: 20000 })
  await expect(page.getByText(/^1 à 10 sur \d+$/)).toBeVisible()
  await expect(page.locator('.v-data-table thead').getByText(/^Slug$/i)).toHaveCount(0)
  const first = await rows.first().locator('td').nth(1).innerText()

  await page.locator('.v-pagination__item button').filter({ hasText: /^\s*2\s*$/ }).first().click()
  await expect(page.getByText(/^11 à 20 sur \d+$/)).toBeVisible({ timeout: 15000 })
  await expect(rows.first().locator('td').nth(1)).not.toHaveText(first)
  await shot(page, '4-companies-page-2')
})

for (const device of ['desktop', 'mobile']) {
  test(`P-011 : the overview says where the account and subscription stand and what needs attention — ${device}`, async ({ page }) => {
    test.setTimeout(120000)
    if (device === 'mobile') await page.setViewportSize({ width: 390, height: 844 })
    await loginPlatform(page)
    await page.goto(`/platform/companies/${companyId}`, { waitUntil: 'load' })
    await expect(page.locator('[data-test="pc-stats"]')).toBeVisible({ timeout: 20000 })
    await expect(page.locator('[data-test="pc-attention"]')).toBeVisible()
    await expect(page.locator('[data-test="pc-subscription"]')).toBeVisible()
    await expect(page.locator('[data-test="pc-subscription-status"], [data-test="pc-subscription"] .text-disabled').first()).toBeVisible({ timeout: 15000 })
    // read-only : no amount, no financial action on the overview
    await expect(page.locator('[data-test="pc-subscription"]')).not.toContainText(/€|\$/)
    await expect(page.locator('[data-test="pc-subscription"] button').filter({ hasText: /Annuler|Résilier|Prolonger|Rembourser/ })).toHaveCount(0)
    await page.screenshot({ path: `docs/bmad/ui962-h5/5-company-overview-${device}.png`, fullPage: true })
    await page.locator('[data-test="pc-subscription-open"]').click()
    await page.waitForURL(new RegExp(`/platform/companies/${companyId}/billing`))
  })
}

test('P-011 : operator with view_companies reads the same subscription summary as the billing tab, nothing more', async ({ page }) => {
  test.setTimeout(120000)
  await loginPlatform(page, OPERATOR, FIXTURE_PASSWORD)
  await page.goto(`/platform/companies/${companyId}`, { waitUntil: 'load' })
  await expect(page.locator('[data-test="pc-subscription"]')).toBeVisible({ timeout: 20000 })
  await expect(page.locator('[data-test="pc-subscription"]')).not.toContainText(/€|\$/)
  await expect(page.locator('.v-tab').filter({ hasText: /Identité et adresses/ })).toHaveCount(0) // configuration = manage_companies
})
