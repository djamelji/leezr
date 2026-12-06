// ADR-938 — trade / activity / convention associations, real screens on a MARKED clone (never leezr.test, DEV or PROD).
//   E2E_BASE_URL=http://127.0.0.1:8935 E2E_DB_DATABASE=leezr_recipe935 AUDIT_PASSWORD_FILE=<secret> \
//   npx playwright test tests/e2e/adr938-convention-associations.spec.js
// Clone : catalogue synchronised from KALI (ADR-932) ; Logistique activities 49.41B (+ 52.10B added here) ; company 1 = 49.41B.
import fs from 'node:fs'
import { expect, test } from '@playwright/test'
import { FIXTURE_PASSWORD, loginCompany, loginPlatform } from './helpers.js'

const OUT = 'docs/bmad/convention-associations-938'
fs.mkdirSync(OUT, { recursive: true })
test.describe.configure({ mode: 'serial' })
test.setTimeout(180_000)

const activities = page => page.locator('[data-test="jd-activities"]')

test('Platform — activities, official evidence, justified exclusion, warehousing with several candidates', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 1000 })
  await loginPlatform(page, 'admin@leezr.com', FIXTURE_PASSWORD)
  await page.goto('/platform/jobdomains/1/rules', { waitUntil: 'networkidle' })
  await expect(activities(page)).toBeVisible()
  await page.locator('[data-test="jd-activity-49.41B"]').click()
  await expect(page.locator('[data-test="jd-candidate-16"]')).toBeVisible()
  await expect(page.locator('[data-test="jd-evidence-16-official_scope"]')).toBeVisible()
  await expect(page.locator('[data-test^="jd-candidate-3248"]')).toHaveCount(0)
  await page.screenshot({ path: `${OUT}/platform-49.41B.png`, fullPage: true })

  // exclude 7004 for 49.41B with a justification → listed apart, reversible
  if (await page.locator('[data-test="jd-candidate-7004"]').count()) {
    await page.locator('[data-test="jd-exclude-7004"]').click()
    await expect(page.locator('[data-test="jd-decision-save"]')).toBeDisabled()
    await page.locator('[data-test="jd-decision-justification"] textarea:not([readonly])').fill('Recette : convention hors transport routier de marchandises')
    await page.locator('[data-test="jd-decision-save"]').click()
    await expect(page.locator('[data-test="jd-excluded-7004"]')).toBeVisible()
    await expect(page.locator('[data-test="jd-candidate-7004"]')).toHaveCount(0)
    await page.screenshot({ path: `${OUT}/platform-excluded.png`, fullPage: true })
    await page.locator('[data-test="jd-restore-7004"]').click()
    await expect(page.locator('[data-test="jd-candidate-7004"]')).toBeVisible()
  }

  // warehousing : several candidates, one conditional
  await page.locator('[data-test="jd-activity-new"] input').fill('52.10B')
  await page.locator('[data-test="jd-activity-add"]').click()
  await page.waitForLoadState('networkidle')
  await page.locator('[data-test="jd-activity-52.10B"]').click()
  await expect(page.locator('[data-test="jd-candidate-16"]')).toBeVisible()
  await expect(page.locator('[data-test="jd-evidence-16-official_scope_partial"]')).toBeVisible()
  expect(await page.locator('[data-test^="jd-candidate-"]').count()).toBeGreaterThanOrEqual(3)
  await page.screenshot({ path: `${OUT}/platform-52.10B.png`, fullPage: true })
})

test('Company — proposals for 49.41B, never Métallurgie ; another convention needs a justification', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 1000 })
  await loginCompany(page, 'owner@leezr.test', FIXTURE_PASSWORD)
  await page.goto('/company/workforce/settings/convention', { waitUntil: 'networkidle' })
  await expect(page.locator('[data-test="wt-proposals-basis"]')).toContainText('49.41B')
  await page.locator('[data-test="wt-convention"]').click()
  await page.locator('.v-overlay--active .v-list-item-title').first().waitFor()
  const options = await page.locator('.v-overlay--active .v-list-item-title').allInnerTexts()
  expect(options[0]).toContain('IDCC 16')
  expect(options.join('|')).not.toMatch(/Métallurgie|IDCC 3248/)
  await page.screenshot({ path: `${OUT}/company-proposals.png`, fullPage: true })
  await page.keyboard.press('Escape')

  await page.locator('[data-test="wt-other-open"]').click()
  await page.locator('[data-test="wt-other-search"] input').fill('métallurgie')
  await page.waitForResponse(r => r.url().includes('/conventions/search'))
  await page.waitForTimeout(300)
  await page.locator('[data-test="wt-convention"]').click()
  await page.locator('.v-overlay--active .v-list-item').filter({ hasText: 'IDCC 3248' }).first().click()
  await expect(page.locator('[data-test="wt-justification"]')).toBeVisible()
  await expect(page.locator('[data-test="wt-confirm-convention"]')).toBeDisabled()
  await page.screenshot({ path: `${OUT}/company-other-justification.png`, fullPage: true })

  // confirm the proposal (clone) : the evidence is kept with it
  await page.locator('[data-test="wt-convention"]').click()
  await page.locator('.v-overlay--active .v-list-item').filter({ hasText: 'IDCC 16' }).first().click()
  await expect(page.locator('[data-test="wt-justification"]')).toHaveCount(0)
  const resp = page.waitForResponse(r => r.url().includes('/working-time-setup/convention') && r.request().method() === 'POST')
  await page.locator('[data-test="wt-confirm-convention"]').click()
  expect((await resp).status()).toBe(200)
  await expect(page.locator('[data-test="wt-framework-status"]')).toHaveClass(/text-success/)
})

test('Company — mobile', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 })
  await loginCompany(page, 'owner@leezr.test', FIXTURE_PASSWORD)
  await page.goto('/company/workforce/settings/convention', { waitUntil: 'networkidle' })
  await expect(page.locator('[data-test="wt-convention"]')).toBeVisible()
  await page.screenshot({ path: `${OUT}/company-mobile.png`, fullPage: true })
})
