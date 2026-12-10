// ADR-962.73 — a new validated Market reference is reviewed in the absence types tab, decided one by one.
// Needs a temporary validated `absence_type_catalog` on the clone (renamed paid leave + a new adoption type).
import { expect, test } from '@playwright/test'
import { loginCompany } from './helpers.js'

const DB = process.env.E2E_DB_DATABASE

test.skip(!DB || !/^leezr_(audit|clone|recipe)/.test(DB) || !process.env.E2E_REFERENCE_REVIEW, 'needs a marked recipe clone with a validated catalog')

test('absence types : review the new reference, keep a change, add a new type', async ({ page }) => {
  await loginCompany(page)
  await page.goto('/company/workforce/leave/config', { waitUntil: 'load' })
  await page.waitForLoadState('networkidle')
  const panel = page.locator('[data-test="leave-reference-review"]')
  await expect(panel).toBeVisible({ timeout: 15000 })
  await expect(panel.locator('[data-test="leave-reference-row-annual_leave"]')).toContainText('Congés payés annuels')
  await expect(panel.locator('[data-test="leave-reference-row-adoption"]')).toContainText('Nouveau type')
  await page.screenshot({ path: 'docs/bmad/ui962-h5/adr96273-reference-review.png', fullPage: false })
  await panel.locator('[data-test="leave-reference-keep-annual_leave"]').click()
  await expect(panel.locator('[data-test="leave-reference-row-annual_leave"]')).toHaveCount(0)
  await panel.locator('[data-test="leave-reference-adopt-adoption"]').click()
  await expect(page.locator('[data-test="leave-reference-review"]')).toHaveCount(0)
  await expect(page.locator('[data-test="leave-type-origin-adoption"]')).toContainText('Référence Marché')
})
