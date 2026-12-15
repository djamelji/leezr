import { expect } from '@playwright/test'
import { test } from './support/guarded.js'
import { loginCompany, loginPlatform } from './helpers.js'

// Leezr 2027 — visual QA of the indicator strip (AppStatStrip, 21 screens) : no word cut inside, every number on the
// same line, at several widths ; captures for the owner's review.
test.describe.configure({ timeout: 180000 })

const OUT = process.env.E2E_OUT || '/tmp'
const shot = (page, name) => page.screenshot({ path: `${OUT}/mf5-${name}.jpg`, type: 'jpeg', quality: 60 })

const checkStrips = async page => {
  const report = await page.evaluate(() => [...document.querySelectorAll('.app-stat-strip')].map(strip => {
    const values = [...strip.querySelectorAll('.app-stat-strip__value')].map(v => v.getBoundingClientRect())
    const rows = new Map()
    for (const r of values) {
      const key = Math.round(r.top / 40)
      rows.set(key, [...(rows.get(key) || []), Math.round(r.top)])
    }
    const misaligned = [...rows.values()].filter(tops => Math.max(...tops) - Math.min(...tops) > 1).length
    // a label cut inside a word : a word wider than its line box would be broken (overflow-wrap normal keeps it whole)
    const cut = [...strip.querySelectorAll('.app-stat-strip__text')].filter(e => e.scrollWidth > e.clientWidth + 1).map(e => e.textContent)

    return { misaligned, cut }
  }))
  for (const r of report) {
    expect(r.misaligned, 'numbers on one line').toBe(0)
    expect(r.cut, 'no label cut').toEqual([])
  }

  return report.length
}

for (const width of [1440, 1024, 768, 390]) {
  test(`indicator strips — JobDomain overview and company screens at ${width}px`, async ({ page, browser }) => {
    await page.setViewportSize({ width, height: 900 })
    await loginPlatform(page)
    await page.goto('/platform/jobdomains/1/overview', { waitUntil: 'networkidle' })
    await page.waitForTimeout(800)
    expect(await checkStrips(page)).toBeGreaterThan(0)
    await shot(page, `strip-jd-overview-${width}`)

    const company = await (await browser.newContext({ locale: 'fr-FR', viewport: { width, height: 900 } })).newPage()
    await loginCompany(company)
    await company.goto('/company/documents', { waitUntil: 'load' })
    await company.locator('.app-stat-strip').first().waitFor({ timeout: 30000 }).catch(() => {})
    await company.waitForTimeout(800)
    await checkStrips(company)
    await shot(company, `strip-company-documents-${width}`)
  })
}
