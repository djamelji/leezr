import { execFileSync } from 'node:child_process'
import fs from 'node:fs'
import { expect, test } from '@playwright/test'
// eslint-disable-next-line import/extensions -- Playwright runs these files as native ESM
import { loginCompany } from './helpers.js'

// Scratch capture matrix (not committed) : the Abonnement tab in each billing state, desktop + mobile, light + dark.
const OUT = process.env.E2E_OUT
const ctl = (...args) => JSON.parse(execFileSync('php', [process.env.E2E_LOT6B_CTL, ...args], {
  env: { ...process.env, DB_CONNECTION: 'mysql', DB_DATABASE: process.env.E2E_DB_DATABASE }, encoding: 'utf8',
}).trim().split('\n').pop())

const STATES = ['active', 'trial', 'payment-required', 'overdue', 'cancel-scheduled', 'no-card', 'no-credit']

test('billing states capture matrix', async ({ page }) => {
  test.setTimeout(10 * 60 * 1000)
  const errors = []
  page.on('pageerror', e => errors.push(e.message))
  await loginCompany(page, 'recette-stockage-5bis@recipe.test', fs.readFileSync(process.env.E2E_OWNER_PW_FILE, 'utf8').trim())
  try {
    for (const st of STATES) {
      ctl('ui-state', 'reset')
      ctl('ui-state', 'no-credit')
      if (st !== 'no-credit') ctl('wallet', '1000')
      if (st !== 'active') ctl('ui-state', st)
      for (const [vw, w, h] of [['desktop', 1440, 900], ['mobile', 390, 844]]) {
        for (const theme of ['light', 'dark']) {
          await page.setViewportSize({ width: w, height: h })
          await page.emulateMedia({ colorScheme: theme })
          await page.evaluate(() => { document.cookie = '-theme=system; path=/'; localStorage.setItem('-theme', 'system') }).catch(() => {})
          await page.goto('/company/billing/plan', { waitUntil: 'networkidle' })
          await expect(page.locator('[data-test="billing-summary"], [data-test="first-period-pending"]').first()).toBeVisible({ timeout: 20000 })
          const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth)
          expect(overflow, `${st} ${vw} ${theme} : no horizontal overflow`).toBeLessThanOrEqual(2)
          await page.waitForTimeout(500)
          await page.screenshot({ path: `${OUT}/s-${st}-${vw}-${theme}.jpg`, type: 'jpeg', quality: 55, fullPage: true })
        }
      }
    }
  }
  finally {
    ctl('ui-state', 'reset')
  }
  expect(errors, errors.join(' | ')).toHaveLength(0)
})
