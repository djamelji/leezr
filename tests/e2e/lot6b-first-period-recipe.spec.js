import { execFileSync } from 'node:child_process'
import fs from 'node:fs'
import { expect, test } from '@playwright/test'
// eslint-disable-next-line import/extensions -- Playwright runs these files as native ESM
import { apiRequest, loginCompany } from './helpers.js'

// Billing Lot 6b step 2 — REAL Stripe TEST recipe (browser) : the first period of a subscription awaiting its payment,
// paid from Billing with the shared « pay now » dialog (card typed in the Stripe iframe, full 3-D Secure, real webhook via
// the Stripe CLI). MARKED clone only (E2E_DB_DATABASE), driver E2E_LOT6B_CTL (setup-sub / sub-state / confirm).
const CTL = process.env.E2E_LOT6B_CTL
const OWNER = 'recette-stockage-5bis@recipe.test'
const secret = f => fs.readFileSync(f, 'utf8').trim()
const ctl = (...args) => JSON.parse(execFileSync('php', [CTL, ...args], {
  env: { ...process.env, DB_CONNECTION: 'mysql', DB_DATABASE: process.env.E2E_DB_DATABASE }, encoding: 'utf8',
}).trim().split('\n').pop())

const DONE = /Paiement confirmé et abonnement .* activé/
const frameInput = (page, name) => page.frameLocator('[data-test="first-period-settle-dialog"] iframe[name^="__privateStripeFrame"]').first().locator(`input[name="${name}"]`)

const openPayDialog = async page => {
  await page.goto('/company/billing/plan')
  await expect(page.locator('[data-test="first-period-pending"]')).toBeVisible({ timeout: 30000 })
  const accepted = page.waitForResponse(r => r.url().includes('/billing/subscription/settle') && r.request().method() === 'POST')
  await page.locator('[data-test="first-period-pay"]').click()
  const id = (await (await accepted).json()).intent.id
  await expect(page.locator('[data-test="first-period-settle-pay"]')).toBeVisible({ timeout: 20000 })

  return id
}

const typeCard = async (page, number) => {
  await frameInput(page, 'cardnumber').fill(number)
  await frameInput(page, 'exp-date').fill('12 / 34')
  await frameInput(page, 'cvc').fill('123')
}

const settledState = async (id, marker, until) => {
  let s
  for (let i = 0; i < 30; i++) {
    s = ctl('sub-state', String(id), marker)
    if (until(s)) break
    await new Promise(resolve => setTimeout(resolve, 2000))
  }

  return s
}

test.beforeEach(async ({ page }) => {
  test.setTimeout(4 * 60 * 1000)
  page.marker = ctl('setup-sub').marker
  await loginCompany(page, OWNER, secret(process.env.E2E_OWNER_PW_FILE))
})

test('6b-2 navigateur : bandeau « attend son paiement » → carte → abonnement actif, une facture, webhook réel convergent', async ({ page }) => {
  const id = await openPayDialog(page)
  await typeCard(page, '4242 4242 4242 4242')
  await page.locator('[data-test="first-period-settle-pay"]').click()
  await expect(page.locator('[data-test="first-period-settle-status"]')).toContainText(DONE, { timeout: 60000 })

  const s = await settledState(id, page.marker, x => x.paid_source.length && x.fulfilled_source.length)
  await page.waitForTimeout(5000) // every webhook of this payment lands

  const f = ctl('sub-state', String(id), page.marker)
  console.log(`[lot6b2-ui] state ${JSON.stringify(f)}`)
  expect(f.intent.status).toBe('fulfilled')
  expect(f.subscription.status).toBe('active')
  expect(f.invoice.status).toBe('paid')
  expect(f.invoice.subscription_id).toBe(f.subscription.id)
  expect(f.invoice.amount).toBe(f.stripe.amount_received)
  expect(f.stripe.livemode).toBe(false)
  expect(f.payments).toHaveLength(1)
  expect(f.sub_invoices).toBe(1)
  expect(f.paid_source).toHaveLength(1)
  expect(f.fulfilled_source).toHaveLength(1)
  expect(s.intent.status).toBe('fulfilled')

  // the banner is gone once the server says active
  await page.reload()
  await expect(page.locator('[data-test="first-period-pending"]')).toHaveCount(0, { timeout: 20000 })
})

test('6b-2 navigateur : carte refusée puis 3-D Secure complet → actif', async ({ page }) => {
  const id = await openPayDialog(page)
  await typeCard(page, '4000 0000 0000 0002')
  await page.locator('[data-test="first-period-settle-pay"]').click()
  await expect(page.locator('[data-test="first-period-settle-error"]')).toBeVisible({ timeout: 30000 })
  expect(ctl('sub-state', String(id), page.marker).subscription.status).toBe('pending_payment')

  await typeCard(page, '4000 0025 0000 3155')
  await page.locator('[data-test="first-period-settle-pay"]').click()
  const status = page.locator('[data-test="first-period-settle-status"]')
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
  const f = ctl('sub-state', String(id), page.marker)
  console.log(`[lot6b2-sca] state ${JSON.stringify(f)}`)
  expect(f.subscription.status).toBe('active')
  expect(f.payments).toHaveLength(1)
  expect(f.sub_invoices).toBe(1)
})

test('6b-2 : double acceptation = une intention ; remplacement refusé pendant l\'authentification', async ({ page }) => {
  const s = (await apiRequest(page, { method: 'GET', path: '/api/billing/subscription/settlement' })).json
  expect(s.needed).toBe(true)
  expect(s.immediate_available).toBe(true)

  // eslint-disable-next-line camelcase -- API field
  const body = { quote_hash: s.quote_hash }

  const [a, b] = await Promise.all([
    apiRequest(page, { method: 'POST', path: '/api/billing/subscription/settle', body }),
    apiRequest(page, { method: 'POST', path: '/api/billing/subscription/settle', body }),
  ])

  console.log(`[lot6b2-double] ${a.status}/${b.status} intent ${a.json?.intent?.id}/${b.json?.intent?.id}`)
  expect(a.json.intent.id).toBe(b.json.intent.id)
  const id = a.json.intent.id

  console.log(`[lot6b2-replace] stripe ${JSON.stringify(ctl('confirm', String(id), 'pm_card_authenticationRequired'))}`)

  // eslint-disable-next-line camelcase -- API field
  const r = await apiRequest(page, { method: 'POST', path: '/api/billing/checkout', body: { plan_key: 'business', billing_interval: 'monthly' } })

  console.log(`[lot6b2-replace] checkout ${r.status} ${r.json?.reason}`)
  expect(r.status).toBe(409)
  expect(r.json.reason).toBe('spend_already_in_progress')
  expect(ctl('sub-state', String(id), page.marker).subscription.is_current).toBe(1)
})
