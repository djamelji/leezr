/**
 * ADR-921 — a trade that maintains itself : overview · automatic configuration · exceptions ; detailed sections on
 * demand ; read-only for a trade reader ; the company sees where each rule comes from (no Platform word).
 * Runs on a recipe clone only (E2E_BASE_URL / E2E_DB_DATABASE), whatever its data.
 */
import { test, expect } from '@playwright/test'
import { loginCompany, loginPlatform, FIXTURE_PASSWORD as PASSWORD } from './helpers.js'

test('Platform : the trade opens on ONE screen (activities → convention → configuration), settings and exceptions on demand (ADR-930)', async ({ page }) => {
  test.setTimeout(3 * 60 * 1000)
  const bad = []
  page.on('response', r => { if (r.url().includes('/api/') && r.status() >= 400 && !/unread|\/me$/.test(r.url())) bad.push(`${r.status()} ${new URL(r.url()).pathname}`) })
  await loginPlatform(page)
  for (const old of ['/overview', '/automatic', '/conventions']) { // every former address lands on the configurator (ADR-934 : « Règles de travail »)
    await page.goto(`/platform/jobdomains/1${old}`, { waitUntil: 'networkidle' })
    await expect(page.locator('[data-test="jd-configurator"]')).toBeVisible({ timeout: 30000 })
    await expect(page.locator('[data-test="jd-tabs"]')).toHaveCount(0)
  }
  await expect(page.locator('[data-test="jd-activities"]')).toBeVisible()
  await expect(page.locator('[data-test="compliance-configuration"]')).toBeVisible({ timeout: 30000 })
  // ADR-934 : the former settings drawer is dissolved into five spaces (one level of tabs)
  await expect(page.locator('[data-test="jd-spaces"]')).toBeVisible()
  await page.locator('[data-test="jd-space-functions"]').click()
  await expect(page.locator('[data-test="jd-functions"]')).toBeVisible()
  await page.goto('/platform/jobdomains/1/exceptions', { waitUntil: 'networkidle' })
  await expect(page.locator('[data-test="jd-exceptions"]')).toBeVisible()
  expect(bad).toEqual([])
})

test('Platform : a trade reader reads everything and changes nothing', async ({ page }) => {
  test.setTimeout(2 * 60 * 1000)
  await loginPlatform(page, 'jd-viewer@leezr-test.invalid', PASSWORD)
  await page.goto('/platform/jobdomains/1/rules', { waitUntil: 'networkidle' }) // ADR-934 : the configurator lives in « Règles de travail »
  await expect(page.locator('[data-test="jd-configurator"]')).toBeVisible({ timeout: 30000 })
  await expect(page.locator('[data-test="jd-prepare"]')).toHaveCount(0)
  await expect(page.locator('[data-test="jd-watch"]')).toHaveCount(0)
  await expect(page.locator('[data-test="jd-activity-add"]')).toHaveCount(0)
})

test('Company : each rule says where it comes from ; inherited rules need nothing', async ({ page }) => {
  test.setTimeout(2 * 60 * 1000)
  await loginCompany(page, 'owner@leezr.test', PASSWORD)
  await page.goto('/company/workforce/settings/convention', { waitUntil: 'networkidle' })
  // ADR-931 : ONE list « Votre configuration » — each parameter with its origin, and the own setting on the same row
  const card = page.locator('[data-test="company-compliance"]')
  await expect(card).toBeVisible({ timeout: 30000 })
  await expect(card.locator('[data-test^="compliance-param-"]').first()).toBeVisible()
  await expect(page.locator('[data-test="rule-sources"]')).toHaveCount(0)
  await expect(card).not.toContainText(/JobDomain|Preset|Platform|Market/)
})

// ADR-922 — the configuration really provided : operational parameters, their status and the control that uses them
test('Platform and Company : the compliance configuration is shown as operational parameters with honest statuses', async ({ page }) => {
  test.setTimeout(3 * 60 * 1000)
  await loginPlatform(page)
  await page.goto('/platform/jobdomains/1/rules', { waitUntil: 'networkidle' }) // ADR-934 : « Règles de travail », families folded
  const ref = page.locator('[data-test="jd-configurator"]')
  await expect(ref.locator('[data-test="compliance-summary"]').first()).toBeVisible({ timeout: 30000 })
  await ref.locator('[data-test="compliance-group-working_time"] .v-expansion-panel-title').first().click()
  await expect(ref.locator('[data-test="compliance-param-daily_rest_min_hours"]').first()).toContainText(/Planning/)
  await page.context().clearCookies()
  await loginCompany(page, 'owner@leezr.test', PASSWORD)
  await page.goto('/company/workforce/settings/convention', { waitUntil: 'networkidle' })
  const mine = page.locator('[data-test="company-compliance"]')
  await expect(mine.locator('[data-test="compliance-summary"]')).toBeVisible({ timeout: 30000 })
  await expect(mine).not.toContainText(/JobDomain|Preset|Platform|Market/)
})
