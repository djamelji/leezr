// ADR-962.21 (C-024 P6-A) — on a phone every table of the person file reads WITHOUT horizontal scrolling and keeps
// its actions reachable (the defect met on timesheets : readable cards without their main button).
import { expect, test } from '@playwright/test'
import { FIXTURE_PASSWORD, loginCompany } from './helpers.js'

// people with what the tables show : documents (7, 1237, 6), an amendment (2), payslips (user-1)
const PEOPLE = (process.env.UI962_P6_PEOPLE || 'employee-7,employee-1237,employee-6,employee-2,user-1').split(',')
const SECTIONS = ['', '/profile', '/contract', '/documents', '/payslips', '/time', '/access']

test('person file tables on a phone', async ({ page }) => {
  test.setTimeout(400000)
  await page.setViewportSize({ width: 390, height: 844 })
  await loginCompany(page, 'owner@leezr.test', FIXTURE_PASSWORD)
  const issues = []
  const seen = {}
  for (const person of PEOPLE) {
    for (const section of SECTIONS) {
      await page.goto(`/company/people/${person}${section}`, { waitUntil: 'load' })
      await page.waitForTimeout(3500)
      // open lazy panels by scrolling to the end
      await page.evaluate(() => window.scrollTo(0, document.body.scrollHeight))
      await page.waitForTimeout(1500)
      const found = await page.evaluate(() => {
        const out = []
        const vw = document.documentElement.clientWidth
        for (const t of document.querySelectorAll('main .v-table, main table')) {
          const wrap = t.querySelector('.v-table__wrapper') || t
          if (!t.offsetParent) continue
          const title = (t.closest('[data-test]')?.dataset.test || '') + ' ' + (t.querySelector('th')?.innerText || '').slice(0, 20)
          const overflow = wrap.scrollWidth - wrap.clientWidth
          const offscreen = [...t.querySelectorAll('button, a')].filter(b => { const r = b.getBoundingClientRect(); return r.width && (r.right > vw + 1 || r.left < -1) }).length
          out.push({ title: title.trim(), overflow, offscreen })
        }
        out.push({ title: 'page', overflow: document.documentElement.scrollWidth - vw, offscreen: 0 })

        return out
      })
      seen[`${person}${section || '/'}`] = found.filter(f => f.title !== 'page').map(f => f.title)
      for (const f of found) if (f.overflow > 4 || f.offscreen) issues.push({ at: `${person}${section || '/'}`, ...f })
    }
  }
  console.log('[c024-p6a tables]', JSON.stringify(seen))
  console.log('[c024-p6a issues]', JSON.stringify(issues))
  expect(issues).toEqual([])
})
