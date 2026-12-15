import { test } from './support/guarded.js'
import { loginCompany, loginPlatform } from './helpers.js'

// Leezr 2027 theme — before/after captures of the key screens (desktop + phone), to judge a theme change on real
// screens, not on one page. E2E_THEME_TAG names the series (before / after).
test.describe.configure({ timeout: 300000 })

const OUT = process.env.E2E_OUT || '/tmp'
const TAG = process.env.E2E_THEME_TAG || 'after'

const COMPANY = ['/company/people', '/company/documents', '/company/roles', '/company/roles/jobs/3', '/company/settings']
const PLATFORM = ['/platform/dashboard/overview', '/platform/jobdomains/1/overview', '/platform/companies']

const name = p => p.replace(/^\//, '').replace(/[/]/g, '-')

for (const width of [1440, 390]) {
  test(`theme captures ${TAG} at ${width}px`, async ({ page, browser }) => {
    await page.setViewportSize({ width, height: 900 })
    await loginCompany(page)
    for (const p of COMPANY) {
      await page.goto(p, { waitUntil: 'load' })
      await page.waitForTimeout(2500)
      await page.screenshot({ path: `${OUT}/theme-${TAG}-${width}-${name(p)}.jpg`, type: 'jpeg', quality: 55 })
    }
    // dark mode : the same open surfaces must read in dark
    for (const p of ['/company/people', '/company/documents']) {
      await page.goto(p, { waitUntil: 'load' })
      await page.waitForTimeout(2000)
      await page.evaluate(() => document.querySelectorAll('.v-theme--light').forEach(e => e.classList.replace('v-theme--light', 'v-theme--dark')))
      await page.waitForTimeout(600)
      await page.screenshot({ path: `${OUT}/theme-${TAG}-${width}-dark-${name(p)}.jpg`, type: 'jpeg', quality: 55 })
    }

    const platform = await (await browser.newContext({ locale: 'fr-FR', viewport: { width, height: 900 } })).newPage()
    await loginPlatform(platform)
    for (const p of PLATFORM) {
      await platform.goto(p, { waitUntil: 'load' })
      await platform.waitForTimeout(2500)
      await platform.screenshot({ path: `${OUT}/theme-${TAG}-${width}-${name(p)}.jpg`, type: 'jpeg', quality: 55 })
    }
  })
}
