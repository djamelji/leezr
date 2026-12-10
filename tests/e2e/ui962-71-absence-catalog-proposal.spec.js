// ADR-962.71 — the coded reference list of absence types is a PENDING Market proposal : visible to the Platform reviewers,
// published by no one yet (four eyes, legal review).
import { expect, test } from '@playwright/test'
import { loginPlatform } from './helpers.js'

const DB = process.env.E2E_DB_DATABASE

test.skip(!DB || !/^leezr_(audit|clone|recipe)/.test(DB), 'needs a marked recipe clone')

test('market FR : the absence type catalog waits for review', async ({ page }) => {
  await loginPlatform(page)
  await page.goto('/platform/markets/FR', { waitUntil: 'load' })
  await page.waitForLoadState('networkidle')
  await page.getByRole('tab', { name: /Règles/ }).click()
  const pending = page.locator('[data-test="market-rule-pending"]')
  await expect(pending).toBeVisible({ timeout: 15000 })
  const card = pending.locator('[data-test^="market-rule-proposal-"]', { hasText: 'absence_type_catalog' })
  await expect(card).toBeVisible()
  await expect(card).toContainText('Congés payés')
  await expect(card).toContainText('ADR-962.71')
  await card.scrollIntoViewIfNeeded()
  await page.screenshot({ path: 'docs/bmad/ui962-h5/adr96271-catalog-proposal.png', fullPage: false })
})
