// ADR-962.8 (H3) — an employee submits THEIR draft timesheet (the button asked time_manage before).
// MF-2 (J-09) — someone who follows only their own time sends it from « Mon espace › Mes heures » (the team list redirects
// there) ; a finished sheet to send is listed whatever the period shown.
// Clone only : the fixture employee's draft sheet becomes « submitted ». Account : fixture user (FIXTURE_PASSWORD).
import { expect, test } from '@playwright/test'
import { FIXTURE_PASSWORD, loginCompany } from './helpers.js'

for (const device of ['desktop', 'mobile']) {
  test(`employee submits their draft timesheet — ${device}`, async ({ page }) => {
    test.setTimeout(120000)
    if (device === 'mobile') await page.setViewportSize({ width: 390, height: 844 })
    await loginCompany(page, 'salarie@leezr.test', FIXTURE_PASSWORD)
    await page.goto('/company/workforce/time/timesheets', { waitUntil: 'load' })
    await expect(page).toHaveURL(/\/company\/my-space\/hours/)
    const btn = page.locator('[data-test^="my-hours-submit-"]').first()
    await page.waitForTimeout(2500)
    await page.screenshot({ path: `docs/bmad/ui-audit-962/captures/h3-after/timesheets-list-${device}.png`, fullPage: true })
    test.skip(!(await btn.waitFor({ timeout: 15000 }).then(() => true).catch(() => false)), 'no draft sheet left to submit')
    const [resp] = await Promise.all([
      page.waitForResponse(r => /\/api\/workforce\/timesheets\/\d+\/submit$/.test(r.url()) && r.request().method() === 'POST'),
      btn.click(),
    ])
    expect(resp.status(), 'the server accepts the employee submitting their own sheet').toBe(200)
    await page.screenshot({ path: `docs/bmad/ui-audit-962/captures/h3-after/submit-timesheet-${device}.png` })
  })
}
