// ADR-962.70 — each absence type says where it comes from (read only) : reference list, agreement, your company.
import { expect, test } from '@playwright/test'
import { loginCompany } from './helpers.js'

const DB = process.env.E2E_DB_DATABASE

test.skip(!DB || !/^leezr_(audit|clone|recipe)/.test(DB), 'needs a marked recipe clone')

test('leave types list : origin chip with its explanation', async ({ page }) => {
  await loginCompany(page)
  await page.goto('/company/workforce/leave/config', { waitUntil: 'load' })
  await page.waitForLoadState('networkidle')
  const chip = page.locator('[data-test="leave-type-origin-annual_leave"]')
  await expect(chip).toBeVisible({ timeout: 15000 })
  await expect(chip).toContainText('Liste de référence')
  await chip.hover()
  await expect(page.getByText('liste de référence historique de Leezr', { exact: false }).first()).toBeVisible()
  await page.screenshot({ path: 'docs/bmad/ui962-h5/adr96270-leave-type-origin.png', fullPage: false })
})
