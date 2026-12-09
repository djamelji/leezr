// ADR-962.19 (C-024 P4) — Temps & absences : absences first (to decide in place when allowed, history with partial
// hours and real duration), then planning, punches, working time. Read-only readers get one discreet line. Nothing decided.
import { expect, test } from '@playwright/test'
import { FIXTURE_PASSWORD, loginCompany } from './helpers.js'

const LEAVE_PERSON = process.env.UI962_TREAT || '7'
const PROFILES = ['owner', 'rh-nopay', 'manager', 'ops']

for (const device of ['desktop', 'mobile']) {
  for (const profile of PROFILES) {
    test(`person file time & absences — ${profile} — ${device}`, async ({ page }) => {
      test.setTimeout(180000)
      if (device === 'mobile') await page.setViewportSize({ width: 390, height: 844 })
      const forbidden = []
      page.on('response', r => { if (r.status() === 403) forbidden.push(r.url().replace(/^https?:\/\/[^/]+/, '')) })
      await loginCompany(page, `${profile}@leezr.test`, FIXTURE_PASSWORD)
      await page.goto(`/company/people/employee-${LEAVE_PERSON}/time`, { waitUntil: 'load' })
      await page.locator('[data-test="person-actions"], h4, h5').first().waitFor({ timeout: 30000 })
      await page.waitForTimeout(3500)
      const seen = {}
      if (await page.getByText('Fiche indisponible').count()) seen.file = 'out of perimeter'
      else {
        seen.order = await page.locator('section[data-test^="person-section-"]').evaluateAll(els => els.map(e => e.dataset.test.replace('person-section-', '')))
        seen.to_decide = await page.locator('[data-test="person-leave-to-decide"]').count()
        seen.decide_buttons = await page.locator('[data-test="person-leave-to-decide"] button:has-text("Valider")').count()
        seen.history = await page.locator('[data-test="person-leave-history"] .v-list-item').count()
        await page.screenshot({ path: `docs/bmad/ui-audit-962/captures/c024-p4/${profile}-time-${device}.png`, fullPage: false })
        await page.goto(`/company/people/employee-${LEAVE_PERSON}/profile`, { waitUntil: 'load' })
        await page.waitForTimeout(3000)
        seen.read_only_note = await page.locator('[data-test="employment-read-only"]').count()
      }
      seen.forbidden_calls = forbidden.filter(u => !u.includes('/company/people/'))
      console.log(`[c024-p4 ${profile} ${device}]`, JSON.stringify(seen))
      expect(seen.forbidden_calls).toEqual([])
      if (seen.order?.length) expect(seen.order[0], 'absences first').toBe('leave')
    })
  }
}
