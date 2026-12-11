import { execFileSync } from 'node:child_process'
import fs from 'node:fs'
import { expect, test } from '@playwright/test'
// eslint-disable-next-line import/extensions -- Playwright runs these files as native ESM
import { apiRequest, loginCompany } from './helpers.js'

// Billing Lot 6b step 3 — REAL Stripe TEST recipe (browser) : an immediate upgrade Pro → Business that cannot be deferred
// answers « pay the supplement now » ; the current offer is kept until the card payment (Stripe iframe, 3-D Secure)
// is confirmed, then PlanChangeExecutor applies it on the prepaid invoice. MARKED clone only, driver E2E_LOT6B_CTL.
const CTL = process.env.E2E_LOT6B_CTL
const OWNER = 'recette-stockage-5bis@recipe.test'
const secret = f => fs.readFileSync(f, 'utf8').trim()
const ctl = (...args) => JSON.parse(execFileSync('php', [CTL, ...args], {
  env: { ...process.env, DB_CONNECTION: 'mysql', DB_DATABASE: process.env.E2E_DB_DATABASE }, encoding: 'utf8',
}).trim().split('\n').pop())

const DONE = /Paiement confirmé : vous êtes passé à l'offre/
const frameInput = (page, name) => page.frameLocator('[data-test="plan-change-settle-dialog"] iframe[name^="__privateStripeFrame"]').first().locator(`input[name="${name}"]`)

const openPayDialog = async page => {
  await page.goto('/company/billing/plan?change=1') // ADR-964.3 : the comparison opens on demand
  await page.locator('[data-test="plan-select-business"]').click()
  await expect(page.locator('[data-test="plan-change-confirm"]')).toBeEnabled({ timeout: 30000 })

  const refused = page.waitForResponse(r => r.url().endsWith('/billing/plan-change') && r.request().method() === 'POST')
  const accepted = page.waitForResponse(r => r.url().includes('/billing/plan-change/settle') && r.request().method() === 'POST')

  await page.locator('[data-test="plan-change-confirm"]').click()
  expect((await refused).status()).toBe(402) // not deferrable : nothing changed, pay the supplement
  const id = (await (await accepted).json()).intent.id
  await expect(page.locator('[data-test="plan-change-settle-pay"]')).toBeVisible({ timeout: 20000 })

  return id
}

const typeCard = async (page, number) => {
  await frameInput(page, 'cardnumber').fill(number)
  await frameInput(page, 'exp-date').fill('12 / 34')
  await frameInput(page, 'cvc').fill('123')
}

test.beforeEach(async ({ page }) => {
  test.setTimeout(4 * 60 * 1000)
  page.marker = ctl('setup-change').marker
  await loginCompany(page, OWNER, secret(process.env.E2E_OWNER_PW_FILE))
})

test('6b-3 navigateur : upgrade non différable → supplément payé par carte → Business, une facture de prorata', async ({ page }) => {
  const id = await openPayDialog(page)

  expect(ctl('chg-state', String(id), page.marker).company_plan).toBe('pro') // offer kept until the payment is confirmed
  await typeCard(page, '4242 4242 4242 4242')
  await page.locator('[data-test="plan-change-settle-pay"]').click()
  await expect(page.locator('[data-test="plan-change-settle-status"]')).toContainText(DONE, { timeout: 60000 })
  await page.waitForTimeout(5000) // the real webhooks of this payment land

  const s = ctl('chg-state', String(id), page.marker)

  console.log(`[lot6b3-ui] state ${JSON.stringify(s)}`)
  expect(s.intent.status).toBe('fulfilled')
  expect(s.company_plan).toBe('business')
  expect(s.subscription.plan_key).toBe('business')
  expect(s.invoice.status).toBe('paid')
  expect(s.invoice.amount).toBe(s.stripe.amount_received)
  expect(s.stripe.livemode).toBe(false)
  expect(s.payments).toHaveLength(1)
  expect(s.proration_invoices).toBe(1)
  expect(s.plan_changes).toEqual([['executed', 'business', s.intent.invoice_id]])
  expect(s.paid_source).toHaveLength(1)
  expect(s.fulfilled_source).toHaveLength(1)
})

test('6b-3 navigateur : 3-D Secure complet → Business', async ({ page }) => {
  const id = await openPayDialog(page)

  await typeCard(page, '4000 0025 0000 3155')
  await page.locator('[data-test="plan-change-settle-pay"]').click()
  const status = page.locator('[data-test="plan-change-settle-status"]')
  let clicks = 0
  for (let i = 0; i < 60; i++) {
    if (DONE.test((await status.textContent().catch(() => '')) || '')) break
    for (const frame of page.frames()) {
      const btn = frame.getByRole('button', { name: /complete/i })
      if (await btn.count().catch(() => 0)) {
        await btn.first().click({ timeout: 2000 }).then(() => clicks++).catch(() => {})
        break
      }
    }
    await page.waitForTimeout(1000)
  }
  expect(clicks).toBeGreaterThan(0)
  await expect(status).toContainText(DONE, { timeout: 60000 })

  const s = ctl('chg-state', String(id), page.marker)

  console.log(`[lot6b3-sca] state ${JSON.stringify(s)}`)
  expect(s.company_plan).toBe('business')
  expect(s.payments).toHaveLength(1)
  expect(s.proration_invoices).toBe(1)
})

test('6b-3 : carte refusée → offre actuelle conservée ; webhook réel seul → changement appliqué une fois', async ({ page }) => {
  const r = await apiRequest(page, { method: 'POST', path: '/api/billing/plan-change', body: { idempotency_key: `rcp-${Date.now()}`, to_plan_key: 'business', to_interval: 'monthly' } }) // eslint-disable-line camelcase

  expect(r.status).toBe(402)

  // eslint-disable-next-line camelcase -- API fields
  const a = await apiRequest(page, { method: 'POST', path: '/api/billing/plan-change/settle', body: { quote_hash: r.json.quote_hash, to_plan_key: 'business', to_interval: 'monthly' } })
  const id = a.json.intent.id

  console.log(`[lot6b3-declined] ${JSON.stringify(ctl('confirm', String(id), 'pm_card_chargeDeclined'))}`)
  await page.waitForTimeout(3000)
  expect(ctl('chg-state', String(id), page.marker).company_plan).toBe('pro')

  console.log(`[lot6b3-wh] ${JSON.stringify(ctl('confirm', String(id), 'pm_card_visa'))}`)
  let s
  for (let i = 0; i < 30; i++) {
    s = ctl('chg-state', String(id), page.marker)
    if (s.intent.status === 'fulfilled') break
    await page.waitForTimeout(2000)
  }
  console.log(`[lot6b3-wh] state ${JSON.stringify(s)}`)
  expect(s.intent.status).toBe('fulfilled')
  expect(s.paid_source).toEqual(['webhook'])
  expect(s.company_plan).toBe('business')
  expect(s.proration_invoices).toBe(1)
})
