// ADR-962.16 (C-024 P2) — the person file answers « today » and « what waits for me » at once, per profile.
// Recipe clone data (UI962_TODAY / UI962_TREAT) : employee 6 has a published shift today with its place and a running
// clock-in ; employee 7 has a pending leave request ; both report to the manager. Nothing is decided here.
import { expect, test } from '@playwright/test'
import { FIXTURE_PASSWORD, loginCompany } from './helpers.js'

const TODAY = process.env.UI962_TODAY || '6'
const TREAT = process.env.UI962_TREAT || '7'
const OUTSIDER = process.env.UI962_OUTSIDER || '9'
const PROFILES = ['rh-nopay', 'manager', 'ops']

const open = async (page, id) => {
  await page.goto(`/company/people/employee-${id}`, { waitUntil: 'load' })
  await page.locator('[data-test="person-actions"], h4, h5').first().waitFor({ timeout: 30000 })
  await page.waitForTimeout(3000)
}

for (const device of ['desktop', 'mobile']) {
  for (const profile of PROFILES) {
    test(`person file today + to treat — ${profile} — ${device}`, async ({ page }) => {
      test.setTimeout(180000)
      if (device === 'mobile') await page.setViewportSize({ width: 390, height: 844 })
      const forbidden = []
      page.on('response', r => { if (r.status() === 403) forbidden.push(r.url().replace(/^https?:\/\/[^/]+/, '')) })
      await loginCompany(page, `${profile}@leezr.test`, FIXTURE_PASSWORD)
      const seen = {}

      await open(page, TODAY)
      const unavailable = await page.getByText('Fiche indisponible').count()
      seen.today_file = unavailable ? 'out of perimeter' : 'open'
      if (!unavailable) {
        const today = page.locator('[data-test="person-today"]')
        seen.today = (await today.count()) ? (await today.innerText()).replace(/\s+/g, ' ').trim() : 'no block'
        await page.screenshot({ path: `docs/bmad/ui-audit-962/captures/c024-p2/${profile}-today-${device}.png`, fullPage: false })
      }

      await open(page, TREAT)
      if (!(await page.getByText('Fiche indisponible').count())) {
        const treat = page.locator('[data-test="person-to-treat"]')
        seen.to_treat = (await treat.count()) ? (await treat.innerText()).replace(/\s+/g, ' ').slice(0, 160) : 'no block'
        await page.screenshot({ path: `docs/bmad/ui-audit-962/captures/c024-p2/${profile}-to-treat-${device}.png`, fullPage: false })
      } else seen.to_treat = 'out of perimeter'

      await open(page, OUTSIDER)
      seen.outsider = (await page.getByText('Fiche indisponible').count()) ? 'out of perimeter' : 'open'
      seen.forbidden_calls = forbidden.filter(u => !u.includes('/company/people/'))
      console.log(`[c024-p2 ${profile} ${device}]`, JSON.stringify(seen))
      expect(seen.forbidden_calls, 'no call without the right').toEqual([])
    })
  }
}
