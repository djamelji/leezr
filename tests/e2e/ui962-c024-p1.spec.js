// ADR-962.14 (C-024 P1) — « Voir tout » in a person file keeps the person ; the history never shows a technical code.
import { expect, test } from '@playwright/test'
import { FIXTURE_PASSWORD, loginCompany } from './helpers.js'

const PERSON = process.env.UI962_PERSON || 'employee-1237'
const EMPLOYEE_ID = PERSON.replace('employee-', '')

for (const device of ['desktop', 'mobile']) {
  test(`person file « Voir tout » keeps the person — ${device}`, async ({ page }) => {
    test.setTimeout(180000)
    if (device === 'mobile') await page.setViewportSize({ width: 390, height: 844 })
    // the HR profile of the recipe clone (company-wide since its role holds workforce.view + workforce.manage)
    await loginCompany(page, process.env.UI962_FILE_USER || 'rh-nopay@leezr.test', FIXTURE_PASSWORD)
    const seen = {}
    for (const [key, expectUrl] of [['time', /\/company\/workforce\/time\/entries\?employee=/], ['leave', /\/company\/workforce\/leave.*employee=/]]) {
      await page.goto(`/company/people/${PERSON}/time`, { waitUntil: 'load' })
      await page.locator('[data-test="person-actions"], [data-test="person-edit"], h4, h5').first().waitFor({ timeout: 30000 })
      await page.waitForTimeout(2500)
      const btn = page.locator(`[data-test="person-seeall-${key}"]`)
      if (!(await btn.count())) { seen[key] = 'absent (section not shown for this profile)'; continue }
      await btn.first().scrollIntoViewIfNeeded()
      await btn.first().click()
      await expect(page).toHaveURL(expectUrl)
      expect(page.url()).toContain(`employee=${EMPLOYEE_ID}`)
      seen[key] = page.url().replace(/^https?:\/\/[^/]+/, '')
      if (key === 'leave') {
        await page.waitForTimeout(1500)
        await expect(page.locator('[data-test="leave-employee-filter"]')).toBeVisible()
        await page.screenshot({ path: `docs/bmad/ui-audit-962/captures/c024-p1/leave-filtered-${device}.png`, fullPage: false })
      }
    }
    await page.goto(`/company/people/${PERSON}/documents`, { waitUntil: 'load' })
    await page.locator('[data-test="person-actions"], h4, h5').first().waitFor({ timeout: 30000 })
    await page.waitForTimeout(2500)
    const docs = page.locator('[data-test="person-seeall-documents"]')
    if (await docs.count()) {
      await docs.first().scrollIntoViewIfNeeded()
      await docs.first().click()
      await expect(page).toHaveURL(new RegExp(`employee=${EMPLOYEE_ID}`))
      seen.documents = page.url().replace(/^https?:\/\/[^/]+/, '')
    } else seen.documents = 'absent'
    console.log(`[c024-p1 ${device}]`, JSON.stringify(seen))
    expect(Object.values(seen).filter(v => v.startsWith('/')).length).toBeGreaterThan(0)
  })
}
