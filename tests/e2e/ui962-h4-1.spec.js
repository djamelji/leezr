// ADR-962.32 (H4.1 : C-060, C-054, C-008, C-016) — what is asked of people is EDITED in one place (Réglages ›
// Informations & documents demandés) ; the position file and the catalogue read it and link there ; Documents no
// longer offers configuration in its daily « Outils » menu (models and reminders opened from Réglages, with the
// return to Réglages). Read-only recipe : nothing is changed in the data.
import { execFileSync } from 'node:child_process'
import { expect, test } from '@playwright/test'
import { FIXTURE_PASSWORD, loginCompany } from './helpers.js'

const DB = process.env.E2E_DB_DATABASE
const tinker = php => execFileSync('php', ['artisan', 'tinker', `--execute=${php}`], { env: { ...process.env, DB_DATABASE: DB }, encoding: 'utf8' }).trim().split('\n').pop()

test.describe.configure({ mode: 'serial' })
test.skip(!DB, 'needs the clone database')

let positionId = null
test.beforeAll(() => {
  positionId = Number(tinker(`echo \\App\\Core\\Workforce\\JobRole::withoutGlobalScopes()->where('company_id',1)->orderBy('id')->value('id');`))
})

const asUser = async (page, who) => {
  await page.context().clearCookies()
  await loginCompany(page, `${who}@leezr.test`, FIXTURE_PASSWORD)
}

const shot = (page, name) => page.screenshot({ path: `docs/bmad/ui962-h4/${name}.png`, fullPage: false })

for (const device of ['desktop', 'mobile']) {
  test(`C-054 → C-060 : the position reads what it asks and links to the one place — ${device}`, async ({ page }) => {
    test.setTimeout(150000)
    if (device === 'mobile') await page.setViewportSize({ width: 390, height: 844 })
    await asUser(page, 'owner')

    // legacy addresses of the former editing tabs open the overview
    for (const legacy of ['fields', 'documents', 'requirements']) {
      await page.goto(`/company/workforce/organization/positions/${positionId}/${legacy}`, { waitUntil: 'load' })
      await expect(page.locator('[data-test="position-effective"]')).toBeVisible({ timeout: 20000 })
    }
    await expect(page.locator('[data-test="position-tab-fields"]')).toHaveCount(0)
    await expect(page.locator('[data-test="position-tab-documents"]')).toHaveCount(0)
    await expect(page.locator('[data-test="position-tab-people"]')).toBeVisible()
    await expect(page.locator('[data-test="position-effective"]')).not.toContainText('bascule')
    if (device === 'desktop') await shot(page, '1-position-reads')

    await page.locator('[data-test="position-effective-edit-documents"]').click()
    await page.waitForURL(new RegExp(`/company/workforce/requirements\\?scope=job_role(%3A|:)${positionId}`))
    const scope = page.locator('[data-test="requirements-scope"]')

    await expect(scope).toBeVisible({ timeout: 20000 })

    const position = tinker(`echo \\App\\Core\\Workforce\\JobRole::withoutGlobalScopes()->find(${positionId})->title;`)

    await expect(scope).toContainText(position)
    if (device === 'desktop') await shot(page, '2-requirements-on-position')

    // an unknown scope value is ignored : everyone
    await page.goto('/company/workforce/requirements?scope=drop', { waitUntil: 'load' })
    await expect(page.locator('[data-test="requirements-scope"]')).not.toContainText(position, { timeout: 20000 })
  })

  test(`C-008 : the catalogue without the teaching block, « Exiger pour un poste » leads to C-060 — ${device}`, async ({ page }) => {
    test.setTimeout(150000)
    if (device === 'mobile') await page.setViewportSize({ width: 390, height: 844 })
    await asUser(page, 'owner')
    await page.goto('/company/catalogs/fields', { waitUntil: 'load' })
    await expect(page.locator('[data-test="catalog-search"]')).toBeVisible({ timeout: 20000 })
    await expect(page.locator('[data-test="catalog-inheritance"]')).toHaveCount(0)
    if (device === 'desktop') await shot(page, '3-catalog')

    const menu = page.locator('[data-test^="catalog-actions-"]').first()

    await menu.click()

    // the position link only (never « required for everyone », a company rule that would change data)
    const require = page.locator('.v-overlay--active [data-test^="catalog-require-"]:not([data-test^="catalog-require-all-"])').first()

    await expect(require).toBeVisible()
    await require.click()
    await page.waitForURL(/\/company\/workforce\/requirements/)
    await expect(page.locator('[data-test="requirements-scope"]')).toBeVisible({ timeout: 20000 })
    await expect(page.locator('[data-test="catalog-require-position"]')).toHaveCount(0)
  })

  test(`C-016 : Documents « Outils » holds daily tools only ; models and reminders return to Réglages — ${device}`, async ({ page }) => {
    test.setTimeout(150000)
    if (device === 'mobile') await page.setViewportSize({ width: 390, height: 844 })
    await asUser(page, 'owner')
    await page.goto('/company/documents/todo', { waitUntil: 'load' })
    await page.locator('[data-test="documents-tools"]').click()
    await expect(page.locator('[data-test="documents-tool-compliance"]')).toBeVisible({ timeout: 20000 })
    await expect(page.locator('[data-test="documents-tool-templates"]')).toHaveCount(0)
    await expect(page.locator('[data-test="documents-tool-settings"]')).toHaveCount(0)
    await expect(page.locator('[data-test^="documents-configure-"]')).toHaveCount(0)
    if (device === 'desktop') await shot(page, '4-documents-tools')
    await page.keyboard.press('Escape')

    for (const tab of ['settings', 'templates']) {
      await page.goto(`/company/documents/${tab}?from=settings`, { waitUntil: 'load' })
      await expect(page.locator('[data-test="documents-config-header"]')).toBeVisible({ timeout: 20000 })
      await expect(page.locator('[data-test="settings-return"]')).toBeVisible()
      await expect(page.locator('[data-test="documents-tool-back"]')).toHaveCount(0)
      expect(page.url()).toContain(`/company/documents/${tab}`)
    }
    if (device === 'desktop') await shot(page, '5-documents-templates-from-settings')
  })
}
