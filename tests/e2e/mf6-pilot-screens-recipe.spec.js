import { test } from './support/guarded.js'
import { loginCompany } from './helpers.js'

// Leezr 2027 — the three pilot screens of the new art direction (Company modules catalogue, People list, person
// file), captured at 1440 / 1024 / 390 and in dark mode. E2E_THEME_TAG names the series (before / after).
test.describe.configure({ timeout: 300000 })

const OUT = process.env.E2E_OUT || '/tmp'
const TAG = process.env.E2E_THEME_TAG || 'after'
const SCREENS = [['modules', '/company/modules'], ['people', '/company/people'], ['person', '/company/people/employee-2']]

test(`pilot screens ${TAG}`, async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 })
  await loginCompany(page)
  for (const width of [1440, 1024, 390]) {
    await page.setViewportSize({ width, height: 900 })
    for (const [name, path] of SCREENS) {
      await page.goto(path, { waitUntil: 'load' })
      await page.waitForTimeout(2500)
      await page.screenshot({ path: `${OUT}/pilot-${TAG}-${name}-${width}.jpg`, type: 'jpeg', quality: 60, fullPage: width === 1440 })
    }
  }
  await page.setViewportSize({ width: 1440, height: 900 })
  for (const [name, path] of SCREENS) {
    await page.goto(path, { waitUntil: 'load' })
    await page.waitForTimeout(2000)
    await page.evaluate(() => document.querySelectorAll('.v-theme--light').forEach(e => e.classList.replace('v-theme--light', 'v-theme--dark')))
    await page.waitForTimeout(500)
    await page.screenshot({ path: `${OUT}/pilot-${TAG}-${name}-dark.jpg`, type: 'jpeg', quality: 60 })
  }
})
