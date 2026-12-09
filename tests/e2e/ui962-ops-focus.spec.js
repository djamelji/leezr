// ADR-962.18 (C-024, operations view) — an operations profile (time company-wide, no HR file) follows ONE person from
// Temps › Présences : their punches, then their planning and their day's gaps — with their existing rights only.
import { expect, test } from '@playwright/test'
import { FIXTURE_PASSWORD, loginCompany } from './helpers.js'

const PERSON = process.env.UI962_TODAY || '6'

for (const device of ['desktop', 'mobile']) {
  test(`operations follow one person from Présences — ${device}`, async ({ page }) => {
    test.setTimeout(180000)
    if (device === 'mobile') await page.setViewportSize({ width: 390, height: 844 })
    const forbidden = []
    page.on('response', r => { if (r.status() === 403) forbidden.push(r.url().replace(/^https?:\/\/[^/]+/, '')) })
    await loginCompany(page, 'ops@leezr.test', FIXTURE_PASSWORD)
    await page.goto('/company/workforce/time/entries', { waitUntil: 'load' })
    await page.waitForTimeout(3000)
    const name = page.locator(`[data-test="entries-person-${PERSON}"]:visible`).first()
    await expect(name).toBeVisible({ timeout: 20000 })
    await name.click()
    await expect(page.locator('[data-test="entries-person-focus"]')).toBeVisible()
    const focus = (await page.locator('[data-test="entries-person-focus"]').innerText()).replace(/\s+/g, ' ')
    await page.screenshot({ path: `docs/bmad/ui-audit-962/captures/c024-p3/ops-focus-${device}.png`, fullPage: false })
    const links = { planning: await page.locator('[data-test="entries-person-planning"]').count(), gaps: await page.locator('[data-test="entries-person-gaps"]').count() }
    if (links.planning) {
      await page.locator('[data-test="entries-person-planning"]').click()
      await expect(page).toHaveURL(/\/company\/workforce\/planning\?search=/)
    }
    console.log(`[ops-focus ${device}]`, JSON.stringify({ focus, links, forbidden }))
    expect(forbidden).toEqual([])
  })
}
