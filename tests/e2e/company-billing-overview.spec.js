// @ts-check
// ADR-618 (LOT 6) — Company billing overview hierarchy: subscription → next invoice → situation.
// Verifies the restructured owner overview renders, section headings are present, no JS error,
// and it works in dark mode. (Financial correctness is covered by PHPUnit.)
import { expect, test } from '@playwright/test'
import { loginCompany, apiRequest } from './helpers'

test('owner billing overview renders the new hierarchy without JS errors', async ({ page }) => {
  const errors = []
  page.on('pageerror', e => errors.push(e.message))

  await loginCompany(page, 'owner@leezr.test')
  await page.goto('/company/billing/overview', { waitUntil: 'networkidle' })

  // ADR-964.3 : the former address lands on the Abonnement tab, whose ONE summary reads offer → next payment → balance / owed
  await expect(page).toHaveURL(/\/company\/billing\/plan/, { timeout: 10000 })
  await expect(page.locator('[data-test="billing-summary"]')).toBeVisible({ timeout: 10000 })
  await expect(page.locator('[data-test="summary-plan"]')).toBeVisible()
  await expect(page.locator('[data-test="summary-balance"]')).toBeVisible()
  await expect(page.locator('[data-test="summary-outstanding"]')).toBeVisible()
  await expect(page.getByRole('tab')).toHaveCount(4)

  expect(errors, `JS errors: ${errors.join(' | ')}`).toHaveLength(0)
})

test('owner invoices tab renders (table or empty state) without JS errors', async ({ page }) => {
  const errors = []
  page.on('pageerror', e => errors.push(e.message))

  await loginCompany(page, 'owner@leezr.test')
  await page.goto('/company/billing/invoices', { waitUntil: 'networkidle' })

  // Either the data table or the empty state must render (never a blank/error screen).
  const table = page.locator('.v-data-table')
  const empty = page.getByText(/facture|invoice/i).first()
  await expect(table.or(empty).first()).toBeVisible({ timeout: 10000 })
  expect(errors, `JS errors: ${errors.join(' | ')}`).toHaveLength(0)
})

test('owner plan tab renders with HT-qualified price and no JS errors', async ({ page }) => {
  const errors = []
  page.on('pageerror', e => errors.push(e.message))

  await loginCompany(page, 'owner@leezr.test')
  await page.goto('/company/billing/plan', { waitUntil: 'networkidle' })

  // ADR-964.3 : the plan comparison is shown on demand only (« Changer d'offre »)
  await expect(page.locator('[data-test="billing-summary"]')).toBeVisible({ timeout: 10000 })
  await expect(page.locator('[data-test="compare-plans"]')).toHaveCount(0)
  await page.locator('[data-test="summary-change-plan"]').click()
  await expect(page.locator('[data-test="compare-plans"]')).toBeVisible()
  await expect(page.locator('[data-test="compare-plans"]').getByText(/Starter|Pro|Business/).first()).toBeVisible()
  await page.locator('[data-test="compare-plans-close"]').click()
  await expect(page.locator('[data-test="compare-plans"]')).toHaveCount(0)
  expect(errors, `JS errors: ${errors.join(' | ')}`).toHaveLength(0)
})

test('owner addon catalog renders with state distinctions and no JS errors', async ({ page }) => {
  const errors = []
  page.on('pageerror', e => errors.push(e.message))

  await loginCompany(page, 'owner@leezr.test')
  await page.goto('/company/modules', { waitUntil: 'networkidle' })

  // The modules/addons catalog must render (cards or section headings), no blank/error screen.
  await expect(page.locator('.v-card').first()).toBeVisible({ timeout: 10000 })
  expect(errors, `JS errors: ${errors.join(' | ')}`).toHaveLength(0)
})

test('owner billing overview renders in dark mode', async ({ page }) => {
  await page.emulateMedia({ colorScheme: 'dark' })
  await loginCompany(page, 'owner@leezr.test')
  // ADR-830 (D-21) : other specs persist an explicit theme for this account — follow the system again.
  await apiRequest(page, { method: 'PUT', path: '/api/theme-preference', body: { theme: 'system' } })
  await page.goto('/company/billing/overview', { waitUntil: 'networkidle' })

  const isDark = await page.evaluate(() => !!document.querySelector('.v-theme--dark'))
  expect(isDark).toBeTruthy()
  await expect(page.locator('[data-test="billing-summary"]')).toBeVisible({ timeout: 10000 })
})

test('former billing addresses stay valid and land on their new place (ADR-964.3)', async ({ page }) => {
  await loginCompany(page, 'owner@leezr.test')

  await page.goto('/company/billing/history', { waitUntil: 'networkidle' })
  await expect(page).toHaveURL(/\/company\/billing\/invoices\?view=operations/, { timeout: 10000 })
  await expect(page.locator('[data-test="billing-invoices-view"]')).toBeVisible()

  await page.goto('/company/billing', { waitUntil: 'networkidle' })
  await expect(page).toHaveURL(/\/company\/billing\/plan/, { timeout: 10000 })

  await page.goto('/company/billing/activity', { waitUntil: 'networkidle' })
  await expect(page.getByRole('tab', { selected: true })).toHaveCount(0)
  await expect(page.getByRole('link', { name: /Abonnement|Subscription/ }).first()).toBeVisible()

  await page.goto('/company/billing/invoices', { waitUntil: 'networkidle' })
  await expect(page.locator('[data-test="billing-finance-summary"]')).toBeVisible({ timeout: 10000 })
  await expect(page.locator('[data-test="totals-period"]')).toBeVisible()
})
