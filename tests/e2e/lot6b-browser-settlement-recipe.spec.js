import { execFileSync } from 'node:child_process'
import fs from 'node:fs'
import { expect, test } from '@playwright/test'
// eslint-disable-next-line import/extensions -- Playwright runs these files as native ESM
import { apiRequest, loginCompany } from './helpers.js'

// Billing Lot 6b — REAL browser recipe (Stripe TEST) of the immediate settlement : the customer types the card in the
// Stripe iframe of the « Pay now » dialog, completes 3-D Secure, and the real Stripe webhook (Stripe CLI forwarding to
// the clone) converges on the same fulfiller. MARKED clone only (E2E_DB_DATABASE), driver E2E_LOT6B_CTL.
const CTL = process.env.E2E_LOT6B_CTL
const OWNER = 'recette-stockage-5bis@recipe.test'
const secret = f => fs.readFileSync(f, 'utf8').trim()

const ctl = (...args) => JSON.parse(execFileSync('php', [CTL, ...args], {
  env: { ...process.env, DB_CONNECTION: 'mysql', DB_DATABASE: process.env.E2E_DB_DATABASE }, encoding: 'utf8',
}).trim().split('\n').pop())

const stripeField = (page, name) => page.frameLocator('[data-test="module-settle-dialog"] iframe[name^="__privateStripeFrame"]').first().locator(`input[name="${name}"]`)

const openPayDialog = async page => {
  await page.goto('/company/modules')
  await page.locator('[data-test="module-activate-workforce_leave"]').click()
  await expect(page.locator('[data-test="quote-immediate-settlement"]')).toBeVisible({ timeout: 20000 })

  const accepted = page.waitForResponse(r => r.url().includes('/settle') && r.request().method() === 'POST')

  await page.locator('[data-test="module-quote-confirm"]').click() // the dialog accepts the quote when it opens

  const id = (await (await accepted).json()).intent.id

  await expect(page.locator('[data-test="module-settle-pay"]')).toBeVisible({ timeout: 20000 })

  return id
}

const typeCard = async (page, number) => {
  await stripeField(page, 'cardnumber').fill(number)
  await stripeField(page, 'exp-date').fill('12 / 34')
  await stripeField(page, 'cvc').fill('123')
}

// the success message the dialog shows once the server says activated
const DONE = /Paiement confirmé et .* activé/

test.beforeEach(async ({ page }) => {
  test.setTimeout(4 * 60 * 1000)

  const setup = ctl('setup')

  expect(setup.driver).toBe('stripe')
  page.marker = setup.marker
  await loginCompany(page, OWNER, secret(process.env.E2E_OWNER_PW_FILE))
})

test('6b navigateur : carte saisie dans l\'iframe Stripe → payé, module actif, webhook réel convergent', async ({ page }) => {
  const id = await openPayDialog(page)

  await expect(page.locator('[data-test="module-settle-pay"]')).toContainText('25,20')
  await typeCard(page, '4242 4242 4242 4242')
  await page.locator('[data-test="module-settle-pay"]').click()
  await expect(page.locator('[data-test="module-settle-status"]')).toContainText(DONE, { timeout: 60000 })

  let s
  for (let i = 0; i < 30; i++) { // the real webhook arrives asynchronously
    s = ctl('state', String(id), page.marker)
    if (s.paid_source.length && s.webhook_seen) break
    await page.waitForTimeout(2000)
  }
  console.log(`[lot6b-ui] state ${JSON.stringify(s)}`)
  expect(s.intent.status).toBe('fulfilled')
  expect(s.active).toContain('workforce_leave')
  expect(s.invoice.amount).toBe(s.stripe.amount_received)
  expect(s.payments).toHaveLength(1)
  expect(s.paid_source).toHaveLength(1) // settled ONCE whichever path came first
  expect(s.webhook_seen).toBe(true)
  await page.waitForTimeout(5000) // let every webhook of this payment land
  expect(ctl('state', String(id), page.marker).fulfilled_source).toHaveLength(1) // activated ONCE (MySQL snapshot regression)
})

test('6b navigateur : 3-D Secure complet dans le navigateur → payé puis activé', async ({ page }) => {
  const id = await openPayDialog(page)

  await typeCard(page, '4000 0025 0000 3155')
  await page.locator('[data-test="module-settle-pay"]').click()

  // the Stripe TEST authentication page lives in nested iframes : accept (« Complete ») until the dialog says activated —
  // retried because the challenge may not be interactive yet on the first attempt
  const status = page.locator('[data-test="module-settle-status"]')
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

  const s = ctl('state', String(id), page.marker)

  console.log(`[lot6b-ui-sca] state ${JSON.stringify(s)}`)
  expect(s.intent.status).toBe('fulfilled')
  expect(s.payments).toHaveLength(1)
})

test('6b webhook réel seul : sans retour synchrone, Stripe CLI → webhook → activé', async ({ page }) => {
  // eslint-disable-next-line camelcase -- API field
  const q = (await apiRequest(page, { method: 'GET', path: '/api/modules/quote?keys[]=workforce_leave' })).json
  const id = (await apiRequest(page, { method: 'POST', path: '/api/modules/workforce_leave/settle', body: { quote_hash: q.payment.quote_hash } })).json.intent.id

  console.log(`[lot6b-wh] stripe ${JSON.stringify(ctl('confirm', String(id), 'pm_card_visa'))}`)
  let s
  for (let i = 0; i < 30; i++) {
    s = ctl('state', String(id), page.marker)
    if (s.intent.status === 'fulfilled') break
    await page.waitForTimeout(2000)
  }
  console.log(`[lot6b-wh] state ${JSON.stringify(s)}`)
  expect(s.intent.status).toBe('fulfilled')
  expect(s.paid_source).toEqual(['webhook'])
  expect(s.payments).toHaveLength(1)
})
