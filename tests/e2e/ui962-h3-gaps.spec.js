// ADR-962.10 (H3) — the cockpit signals, « Temps › Écarts du jour » corrects : the link keeps the day and the person.
import { expect, test } from '@playwright/test'
import { FIXTURE_PASSWORD, loginCompany } from './helpers.js'

for (const device of ['desktop', 'mobile']) {
  test(`day's gaps open with their context — ${device}`, async ({ page }) => {
    test.setTimeout(120000)
    if (device === 'mobile') await page.setViewportSize({ width: 390, height: 844 })
    await loginCompany(page, 'ops@leezr.test', FIXTURE_PASSWORD)
    await page.goto('/company/workforce/time/cockpit?date=2026-12-01', { waitUntil: 'load' })
    await page.waitForTimeout(2000)
    await expect(page.getByText('Écarts du jour').first()).toBeVisible()
    await expect.poll(() => page.locator('input').evaluateAll(els => els.map(e => e.value))).toContain('01/12/2026')
    await page.screenshot({ path: `docs/bmad/ui-audit-962/captures/h3-after/day-gaps-${device}.png`, fullPage: true })
  })
}
