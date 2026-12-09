// ADR-962.6 — lot H1 recipe (desktop + phone) : unknown addresses stay inside the application, help errors are said,
// legacy addresses land on their canonical page. Accounts : UI962_ACCOUNTS (never printed).
import fs from 'node:fs'
import path from 'node:path'
import { expect, test } from '@playwright/test'
import { loginCompany, loginPlatform } from './helpers.js'

const accounts = Object.fromEntries(fs.readFileSync(process.env.UI962_ACCOUNTS, 'utf8').trim().split('\n').map(l => {
  const [role, email, password] = l.trim().split(/\s+/)

  return [role, { email, password }]
}))
const OUT = path.resolve('docs/bmad/ui-audit-962/captures/h1')
fs.mkdirSync(OUT, { recursive: true })

const LEGACY = [
  ['/company/plan', /\/company\/billing\/plan/],
  ['/company/billing?tab=invoices', /\/company\/billing\/invoices/],
  ['/company/members', /\/company\/people/],
  ['/company/workforce/employees?q=a', /\/company\/people\?q=a/],
  ['/company/workforce/signature', /\/company\/documents\/(signatures|todo)/], // todo when the signature module is off
  ['/company/workforce/contract/templates', /\/company\/documents\/templates/],
  ['/company/workforce', /\/home/],
  ['/dashboard', /\/home/],
]

for (const device of ['desktop', 'mobile']) {
  test.describe(`h1 ${device}`, () => {
    test.use(device === 'mobile' ? { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true } : { viewport: { width: 1440, height: 900 } })

    test('company : unknown address inside the layout, legacy addresses redirect', async ({ page }) => {
      test.setTimeout(240000)
      await loginCompany(page, accounts.owner.email, accounts.owner.password)
      await page.goto('/company/does-not-exist', { waitUntil: 'networkidle' })
      await expect(page.getByTestId('company-not-found')).toBeVisible()
      await page.waitForTimeout(600)
      await page.screenshot({ path: path.join(OUT, `1-company-404-${device}.png`) })
      for (const [from, to] of LEGACY) {
        await page.goto(from, { waitUntil: 'networkidle' })
        await expect(page, `${from} → ${to}`).toHaveURL(to)
      }
      await page.goto('/company/notifications', { waitUntil: 'networkidle' })
      await page.getByTestId('notification-preferences-link').or(page.locator('[data-test="notification-preferences-link"]')).first().click()
      await expect(page).toHaveURL(/\/account-settings\/notifications/)
      await page.waitForTimeout(600)
      await page.screenshot({ path: path.join(OUT, `4-account-notifications-${device}.png`) })
      await page.goto('/help-center/sujet-qui-nexiste-pas', { waitUntil: 'networkidle' })
      await expect(page.getByTestId('help-load-error')).toBeVisible()
      await page.waitForTimeout(600)
      await page.screenshot({ path: path.join(OUT, `2-help-not-found-${device}.png`) })
    })

    test('platform : unknown address inside the layout', async ({ page }) => {
      test.setTimeout(180000)
      await loginPlatform(page, accounts.platform.email, accounts.platform.password)
      await page.goto('/platform/does-not-exist', { waitUntil: 'networkidle' })
      await expect(page.getByTestId('platform-not-found')).toBeVisible()
      await page.waitForTimeout(600)
      await page.screenshot({ path: path.join(OUT, `3-platform-404-${device}.png`) })
    })

    test('public : unknown address goes back to the public page', async ({ page }) => {
      await page.goto('/nowhere-at-all', { waitUntil: 'networkidle' })
      await expect(page.getByText('404')).toBeVisible()
      await expect(page.getByRole('link', { name: /accueil/i })).toHaveAttribute('href', '/')
    })
  })
}
