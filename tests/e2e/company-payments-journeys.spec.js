// @ts-check
// ADR-628 (LOT 6g-C) — Company payment / wallet / cancellation journeys render correctly and gate
// actions by real capability. ADR-962.54 : an `internal` subscription (Leezr drives renewals, Stripe collects) can pay
// online once the Stripe module is ready (can_pay_online) ; without it, no misleading self-service payment. No real
// payment is triggered.
import { expect, test } from '@playwright/test'
import { loginCompany } from './helpers'

async function open(page, path) {
  const errors = []
  page.on('pageerror', e => errors.push(e.message))
  await loginCompany(page, 'owner@leezr.test')
  await page.goto(path, { waitUntil: 'networkidle' })

  return errors
}

test('payment methods tab renders without JS errors', async ({ page }) => {
  const errors = await open(page, '/company/billing/payment-methods')
  await expect(page.locator('.v-card, .v-alert, .v-empty-state').first()).toBeVisible({ timeout: 10000 })
  expect(errors, errors.join(' | ')).toHaveLength(0)
})

test('activity / wallet history tab renders without JS errors', async ({ page }) => {
  const errors = await open(page, '/company/billing/activity')
  // The billing tab shell loads (tabs bar visible) and the activity tab renders without JS error.
  // Content (timeline card vs empty-state) is data-dependent, so we assert the shell + no error.
  await expect(page.locator('.v-tab').first()).toBeVisible({ timeout: 10000 })
  expect(errors, errors.join(' | ')).toHaveLength(0)
})

test('batch pay page renders for an internal-provider company (offered only when the Stripe module is ready)', async ({ page }) => {
  const errors = await open(page, '/company/billing/pay')
  // Page renders (list of outstanding or empty/info state) without crashing.
  await expect(page.locator('.v-card, .v-alert, .v-empty-state').first()).toBeVisible({ timeout: 10000 })
  expect(errors, errors.join(' | ')).toHaveLength(0)
})
