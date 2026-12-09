// ADR-962.17 (C-024 P3) — the employment is said once (header) and edited from one action ; contract creation is one
// form, offered by the server capability (right AND perimeter). Profiles owner, HR, manager, operations ; desktop + phone.
// Nothing is saved : the edit form is opened then left.
import { expect, test } from '@playwright/test'
import { FIXTURE_PASSWORD, loginCompany } from './helpers.js'

const PERSON = process.env.UI962_PERSON || '6'
const PROFILES = ['owner', 'rh-nopay', 'manager', 'ops']

for (const device of ['desktop', 'mobile']) {
  for (const profile of PROFILES) {
    test(`person file employment once — ${profile} — ${device}`, async ({ page }) => {
      test.setTimeout(180000)
      if (device === 'mobile') await page.setViewportSize({ width: 390, height: 844 })
      const forbidden = []
      page.on('response', r => { if (r.status() === 403) forbidden.push(r.url().replace(/^https?:\/\/[^/]+/, '')) })
      await loginCompany(page, `${profile}@leezr.test`, FIXTURE_PASSWORD)
      await page.goto(`/company/people/employee-${PERSON}`, { waitUntil: 'load' })
      await page.locator('[data-test="person-actions"], h4, h5').first().waitFor({ timeout: 30000 })
      await page.waitForTimeout(3000)
      const seen = {}
      if (await page.getByText('Fiche indisponible').count()) {
        seen.file = 'out of perimeter'
      }
      else {
        const edit = page.locator('[data-test="person-edit"]')
        seen.primary = (await edit.count()) ? (await edit.innerText()).trim() : 'none'
        seen.overview_position_rows = await page.locator('[data-test="person-overview-employment"] .tabler-briefcase, [data-test="person-overview-employment"] .tabler-sitemap').count()
        if (seen.primary === "Modifier l'emploi") {
          await edit.click()
          await expect(page.locator('[data-test="employment-save"]').first()).toBeVisible({ timeout: 15000 })
          seen.edit_opens = 'Infos › Emploi, form open'
          await page.screenshot({ path: `docs/bmad/ui-audit-962/captures/c024-p3/${profile}-edit-${device}.png`, fullPage: false })
        }
        await page.goto(`/company/people/employee-${PERSON}/time`, { waitUntil: 'load' })
        await page.waitForTimeout(3000)
        seen.time_tab_employment_edit = await page.locator('[data-test="glance-edit-employment"]').count()
        await page.goto(`/company/people/employee-${PERSON}/documents`, { waitUntil: 'load' })
        await page.waitForTimeout(3000)
        seen.contract_add = await page.locator('[data-test="contract-add"]').count()
      }
      seen.forbidden_calls = forbidden.filter(u => !u.includes('/company/people/'))
      console.log(`[c024-p3 ${profile} ${device}]`, JSON.stringify(seen))
      expect(seen.forbidden_calls).toEqual([])
      if (seen.file !== 'out of perimeter') {
        expect(seen.overview_position_rows, 'position not repeated in the overview').toBe(0)
        expect(seen.time_tab_employment_edit, 'no employment edit in the Time tab').toBe(0)
      }
    })
  }
}
