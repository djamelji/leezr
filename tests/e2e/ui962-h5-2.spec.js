// ADR-962.40 (H5.2a) — company page › Modules : ONE table « what the company sees / why / in service / attention »,
// read from the server. Clone companies : #6 (paid options not in service), #5 (« Inclus » while billed). Read-only recipe :
// the test never switches a module. Profiles : super admin ; a view_companies-only operator (temporary, removed after).
import { execFileSync } from 'node:child_process'
import { expect, test } from '@playwright/test'
import { FIXTURE_PASSWORD, loginPlatform } from './helpers.js'

const DB = process.env.E2E_DB_DATABASE
const tinker = (php, extraEnv = {}) => execFileSync('php', ['artisan', 'tinker', `--execute=${php}`], { env: { ...process.env, DB_DATABASE: DB, ...extraEnv }, encoding: 'utf8' }).trim().split('\n').pop()

test.describe.configure({ mode: 'serial' })
test.skip(!DB, 'needs the clone database')

const OPERATOR = 'recette-h52-operator@leezr.test'
test.beforeAll(() => {
  tinker(`$r = \\App\\Platform\\Models\\PlatformRole::updateOrCreate(['key'=>'recette_h52'],['name'=>'Recette H5.2']); $r->permissions()->sync(\\App\\Platform\\Models\\PlatformPermission::whereIn('key',['view_companies'])->pluck('id')); $u = \\App\\Platform\\Models\\PlatformUser::updateOrCreate(['email'=>'${OPERATOR}'],['first_name'=>'Recette','last_name'=>'H52','password'=>\\Illuminate\\Support\\Facades\\Hash::make(getenv('RECIPE_PW'))]); $u->roles()->sync([$r->id]); echo 1;`, { RECIPE_PW: FIXTURE_PASSWORD })
})
test.afterAll(() => {
  tinker(`$u = \\App\\Platform\\Models\\PlatformUser::where('email','${OPERATOR}')->first(); if ($u) { $u->roles()->detach(); $u->delete(); } $r = \\App\\Platform\\Models\\PlatformRole::where('key','recette_h52')->first(); if ($r) { $r->permissions()->detach(); $r->delete(); } echo 1;`)
})

const shot = (page, name) => page.screenshot({ path: `docs/bmad/ui962-h5/${name}.png`, fullPage: false })
const row = (page, key) => page.locator(`[data-test="module-row-${key}"]`)

for (const device of ['desktop', 'mobile']) {
  test(`#6 : paid options not in service are flagged, nothing switched — ${device}`, async ({ page }) => {
    test.setTimeout(150000)
    if (device === 'mobile') await page.setViewportSize({ width: 390, height: 844 })
    await loginPlatform(page)
    await page.goto('/platform/companies/6/modules', { waitUntil: 'load' })
    await expect(page.locator('[data-test="company-modules-explained"]')).toBeVisible({ timeout: 20000 })
    const r = row(page, 'workforce_leave')
    await expect(r.locator('[data-test="module-company-sees"]')).toHaveText(/Disponible/)
    await expect(r.locator('[data-test="module-why"]')).toContainText('Option souscrite')
    await expect(r.locator('[data-test="module-alert-paid_not_in_service"]')).toBeVisible()
    await expect(r.locator('[data-test="module-switch"]')).toHaveCount(0) // a paid option is never switched from here
    await expect(r.locator('[data-test="module-in-service"]')).toBeVisible()
    await expect(row(page, 'logistics_shipments').locator('[data-test="module-why"]')).toHaveText('Inclus par son activité')
    // alerts first
    const first = await page.locator('[data-test^="module-row-"]').first().getAttribute('data-test')
    expect(['module-row-workforce_leave', 'module-row-workforce_planning', 'module-row-workforce_documents']).toContain(first)
    await page.waitForLoadState('networkidle')
    await page.locator('[data-test="company-modules-explained"]').scrollIntoViewIfNeeded()
    await shot(page, `h52-1-company6-${device}`)

    // the filter keeps only what needs attention
    await page.locator('[data-test="company-modules-filter"] .v-field').click()
    await page.locator('.v-overlay--active .v-list-item').filter({ hasText: /À surveiller|Needs attention/ }).click()
    await expect(page.locator('[data-test^="module-row-"]')).toHaveCount(3)
  })
}

test('#5 : historical right shown « Inclus » while billed', async ({ page }) => {
  test.setTimeout(120000)
  await loginPlatform(page)
  await page.goto('/platform/companies/5/modules', { waitUntil: 'load' })
  await expect(page.locator('[data-test="company-modules-explained"]')).toBeVisible({ timeout: 20000 })
  const r = row(page, 'workforce_planning')
  await expect(r.locator('[data-test="module-company-sees"]')).toHaveText(/Inclus/)
  await expect(r.locator('[data-test="module-why"]')).toContainText('Droit conservé')
  await expect(r.locator('[data-test="module-alert-included_but_billed"]')).toBeVisible()
  await expect(row(page, 'workforce_leave').locator('[data-test="module-why"]')).toContainText('Nécessaire à un module')
  await page.waitForLoadState('networkidle')
  await shot(page, 'h52-2-company5-desktop')
})

test('view_companies operator : reads the table, cannot switch', async ({ page }) => {
  test.setTimeout(120000)
  await loginPlatform(page, OPERATOR, FIXTURE_PASSWORD)
  await page.goto('/platform/companies/6/modules', { waitUntil: 'load' })
  await expect(page.locator('[data-test="company-modules-explained"]')).toBeVisible({ timeout: 20000 })
  await expect(row(page, 'workforce_leave').locator('[data-test="module-alert-paid_not_in_service"]')).toBeVisible()
  await expect(page.locator('[data-test="module-switch"]')).toHaveCount(0) // without manage_companies : readings only
})

test('H5.2b : a module « in preparation » shows that it is not sellable, whatever its switches', async ({ page }) => {
  test.setTimeout(120000)
  await loginPlatform(page)
  await page.goto('/platform/modules/logistics_fleet/commercial', { waitUntil: 'load' })
  await expect(page.locator('[data-test="pm-delivery-status"]')).toContainText('En préparation', { timeout: 20000 })
  await expect(page.locator('[data-test="pm-sale-state"]')).toContainText('Non vendable')
  await expect(page.locator('[data-test="pm-offer-not-on-sale"]')).toBeVisible()
  await page.waitForLoadState('networkidle')
  await shot(page, 'h52-3-module-preparing-desktop')
  await page.goto('/platform/modules/workforce_leave/commercial', { waitUntil: 'load' })
  await expect(page.locator('[data-test="pm-delivery-status"]')).toContainText('Commercialisé', { timeout: 20000 })
  await expect(page.locator('[data-test="pm-sale-state"]')).toContainText('Vendable en option')
  await expect(page.locator('[data-test="pm-offer-not-on-sale"]')).toHaveCount(0)
})

test('H5.2c-1 : the plan page puts a module in preparation in « Pas en vente », never « En option »', async ({ page }) => {
  test.setTimeout(120000)
  await loginPlatform(page)
  await page.goto('/platform/plans/pro', { waitUntil: 'load' })
  const chip = page.locator('.v-chip').filter({ hasText: /^\s*Pas en vente/ })
  await expect(chip).toBeVisible({ timeout: 20000 })
  await chip.click()
  await expect(page.getByText(/Gestion de flotte/).first()).toBeVisible()
  await page.waitForLoadState('networkidle')
  await shot(page, 'h52-4-plan-not-on-sale-desktop')
})

test('company #1 : demo rights without subscription are told apart', async ({ page }) => {
  test.setTimeout(120000)
  await loginPlatform(page)
  await page.goto('/platform/companies/1/modules', { waitUntil: 'load' })
  await expect(page.locator('[data-test="company-modules-explained"]')).toBeVisible({ timeout: 20000 })
  await expect(row(page, 'workforce_leave').locator('[data-test="module-alert-unverified_right"]')).toBeVisible()
  await expect(row(page, 'workforce').locator('[data-test="module-why"]')).toContainText('jamais facturé')
  await expect(row(page, 'logistics_fleet').locator('[data-test="module-why"]')).toContainText('Pas en vente')
  await expect(row(page, 'workforce_signature').locator('[data-test="module-why"]')).toContainText('Fonctionnalité accordée')
  await page.waitForLoadState('networkidle')
  await shot(page, 'h52-5-company1-desktop')
})

test('H5.2c-2 : understandable vocabulary, technical key kept discreet, expert mode explained', async ({ page }) => {
  test.setTimeout(120000)
  await loginPlatform(page)
  await page.goto('/platform/modules/workforce_leave/general', { waitUntil: 'load' })
  const header = page.locator('[data-test="pm-header"]')
  await expect(header).toContainText('Module à activer', { timeout: 20000 })
  await expect(header).not.toContainText(/Addon|Extension/)
  await expect(header).toContainText('Disponible dans Leezr')
  await page.goto('/platform/modules/workforce_leave/advanced', { waitUntil: 'load' })
  await expect(page.locator('[data-test="pm-advanced-hint"]')).toContainText('Commercialisation', { timeout: 20000 })
  await expect(page.locator('textarea')).toHaveCount(0) // raw JSON only behind the expert switch
  // a per-employee price is said to be not billed today, right in the price editor
  await page.goto('/platform/modules/workforce_payroll/commercial', { waitUntil: 'load' })
  await expect(page.locator('[data-test="pm-pricing-not-billed"]')).toBeVisible({ timeout: 20000 })
  await page.goto('/platform/modules/workforce_leave/commercial', { waitUntil: 'load' })
  await expect(page.locator('[data-test="pm-sale-state"]')).toBeVisible({ timeout: 20000 })
  await expect(page.locator('[data-test="pm-pricing-not-billed"]')).toHaveCount(0)
  await page.goto('/platform/catalog/modules', { waitUntil: 'load' })
  await expect(page.getByText('Absences et congés').first()).toBeVisible({ timeout: 20000 })
  await expect(page.getByText('workforce_leave', { exact: true })).toHaveCount(0) // no technical key in the list
  // the offer column reads the server resolver : a module in preparation is never « Option payante »
  const fleet = page.locator('tr').filter({ hasText: 'Gestion de flotte' })
  await expect(fleet.locator('[data-test="pm-offer-cell"]')).toContainText('Pas en vente')
  await expect(page.locator('[data-test="pm-kind-filter"]')).toContainText('Modules à activer')
  await page.waitForLoadState('networkidle')
  await shot(page, 'h52-6-catalog-desktop')
})

