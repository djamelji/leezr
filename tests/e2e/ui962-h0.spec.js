// ADR-962.4 — lot H0 recipe (desktop + phone) : « delivered » confirmed then taken back ; unsubscribe only on explicit click.
// Accounts : UI962_ACCOUNTS (never printed). Needs an in-transit delivery assigned to the driver (UI962_DELIVERY = its reference).
import fs from 'node:fs'
import path from 'node:path'
import { expect, test } from '@playwright/test'
import { loginCompany } from './helpers.js'

const accounts = Object.fromEntries(fs.readFileSync(process.env.UI962_ACCOUNTS, 'utf8').trim().split('\n').map(l => {
  const [role, email, password] = l.trim().split(/\s+/)

  return [role, { email, password }]
}))
const OUT = path.resolve('docs/bmad/ui-audit-962/captures/h0')
fs.mkdirSync(OUT, { recursive: true })

for (const device of ['desktop', 'mobile']) {
  test.describe(`h0 ${device}`, () => {
    test.use(device === 'mobile' ? { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true } : { viewport: { width: 1440, height: 900 } })

    test('delivered is confirmed and can be taken back', async ({ page }) => {
      test.setTimeout(180000)
      await loginCompany(page, accounts.driver.email, accounts.driver.password)
      await page.goto('/company/my-deliveries', { waitUntil: 'networkidle' })
      await page.getByText(/En cours/).first().click()
      await page.waitForLoadState('networkidle')
      const card = page.locator(`text=${process.env.UI962_DELIVERY}`).first()
      await expect(card).toBeVisible()
      await page.getByRole('button', { name: /livrée/i }).first().click()
      await expect(page.locator('[data-test="confirm-delivered"]')).toBeVisible()
      await page.waitForTimeout(700)
      await page.screenshot({ path: path.join(OUT, `1-confirm-${device}.png`) })
      await page.locator('[data-test="confirm-delivered"]').click()
      await expect(page.locator('[data-test="undo-delivered"]')).toBeVisible()
      await page.waitForTimeout(700)
      await page.screenshot({ path: path.join(OUT, `2-undo-offered-${device}.png`) })
      await page.locator('[data-test="undo-delivered"]').click()
      await expect(page.getByText(/de nouveau en cours/)).toBeVisible()
      await page.waitForTimeout(700)
      await page.screenshot({ path: path.join(OUT, `3-taken-back-${device}.png`) })
    })

    test('unsubscribe waits for an explicit click', async ({ page }) => {
      await page.goto('/audience/unsubscribe?token=not-a-real-token', { waitUntil: 'networkidle' })
      await expect(page.locator('[data-test="confirm-unsubscribe"]')).toBeVisible()
      await page.waitForTimeout(700)
      await page.screenshot({ path: path.join(OUT, `4-unsubscribe-ask-${device}.png`) })
      await page.locator('[data-test="confirm-unsubscribe"]').click()
      await expect(page.locator('[data-test="confirm-unsubscribe"]')).toHaveCount(0)
    })
  })
}
