import fs from 'node:fs'
import { test } from '@playwright/test'
// eslint-disable-next-line import/extensions -- Playwright runs these files as native ESM
import { loginCompany } from './helpers.js'

// Scratch audit (not committed) : screenshots of the Company billing tabs, desktop/mobile, light/dark.
const OUT = process.env.E2E_OUT
const TABS = ['plan', 'invoices', 'invoices?view=operations', 'payment-methods', 'closure', 'activity', 'plan?change=1']

for (const [vw, w, h] of [['desktop', 1440, 900], ['mobile', 390, 844]]) {
  test(`audit ${vw}`, async ({ page }) => {
    test.setTimeout(5 * 60 * 1000)
    await page.setViewportSize({ width: w, height: h })
    await loginCompany(page, 'recette-stockage-5bis@recipe.test', fs.readFileSync(process.env.E2E_OWNER_PW_FILE, 'utf8').trim())
    for (const theme of ['light', 'dark']) {
      for (const tab of TABS) {
        await page.goto(`/company/billing/${tab}`, { waitUntil: 'networkidle' })
        if (theme === 'dark') {
          await page.emulateMedia({ colorScheme: 'dark' })
          await page.evaluate(() => { document.cookie = '-theme=system; path=/'; localStorage.setItem('-theme', 'system') })
          await page.reload({ waitUntil: 'networkidle' })
        }
        await page.waitForTimeout(800)
        await page.screenshot({ path: `${OUT}/b-${vw}-${theme}-${tab.replace(/[?=]/g, '_')}.jpg`, type: 'jpeg', quality: 55, fullPage: true })
      }
      if (vw === 'mobile') break
    }
  })
}
