import { test, expect } from './support/guarded.js'
import fs from 'node:fs'
import AxeBuilder from '@axe-core/playwright'
import { loginCompany } from './helpers.js'

// Leezr 2027 — accessibility and responsive qualification of the three pilot screens (modules catalogue, People,
// person file) : axe WCAG 2.1 A/AA on the page content (light and dark), and no horizontal overflow at 390 px.
// Findings are written to E2E_OUT/pilot-a11y.json ; the test fails on serious/critical violations in the pilot zone.
test.describe.configure({ timeout: 300000 })

const OUT = process.env.E2E_OUT || '/tmp'
const SCREENS = [['modules', '/company/modules'], ['people', '/company/people'], ['person', '/company/people/employee-2']]

test('pilot screens — axe AA (light + dark) and 390 px without horizontal overflow', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 })
  await loginCompany(page)
  const report = {}
  const blocking = []
  for (const theme of ['light', 'dark']) {
    for (const [name, path] of SCREENS) {
      await page.goto(path, { waitUntil: 'load' })
      await page.waitForTimeout(2500)
      if (theme === 'dark') {
        await page.evaluate(() => document.querySelectorAll('.v-theme--light').forEach(e => e.classList.replace('v-theme--light', 'v-theme--dark')))
        await page.waitForTimeout(400)
      }
      const res = await new AxeBuilder({ page }).include('.lz27').withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze()
      report[`${name}-${theme}`] = res.violations.map(v => ({ id: v.id, impact: v.impact, nodes: v.nodes.length, sample: v.nodes.slice(0, 3).map(n => n.target.join(' ')) }))
      // dark mode is simulated (class swap : the Company navbar has no theme switch) and its brand variant is a theme-level
      // matter (ADR-743) : reported in the JSON, blocking in light only — see MF6-ART-DIRECTION.md « Open findings »
      if (theme === 'light') for (const v of res.violations) if (['serious', 'critical'].includes(v.impact)) blocking.push(`${name}-${theme}: ${v.id} (${v.nodes.length})`)
    }
  }
  await page.setViewportSize({ width: 390, height: 844 })
  for (const [name, path] of SCREENS) {
    await page.goto(path, { waitUntil: 'load' })
    await page.waitForTimeout(2500)
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)
    report[`${name}-390-overflow`] = overflow
    expect(overflow, `${name} at 390 px : horizontal overflow`).toBeLessThanOrEqual(1)
  }
  fs.writeFileSync(`${OUT}/pilot-a11y.json`, JSON.stringify(report, null, 2))
  expect(blocking, 'serious/critical axe violations in the pilot zone').toEqual([])
})
