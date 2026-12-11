import { execFileSync } from 'node:child_process'
import fs from 'node:fs'
import { expect, test } from '@playwright/test'
// eslint-disable-next-line import/extensions -- Playwright runs these files as native ESM
import { apiRequest, loginCompany } from './helpers.js'

// ADR-964.2 — REAL recipe of the mixed settlement wallet + card (MySQL clone, Stripe TEST, browser) : the wallet part is
// shown before acceptance and reserved at acceptance, the card is asked only the rest, one invoice carries both
// settlements ; a refusal keeps the reservation until the cancellation is confirmed, then gives it back once ; two
// concurrent acceptances reserve once ; a wallet changed after the quote needs a new acceptance. MARKED clone only.
const CTL = process.env.E2E_LOT6B_CTL
const OWNER = 'recette-stockage-5bis@recipe.test'
const secret = f => fs.readFileSync(f, 'utf8').trim()

const ctl = (...args) => JSON.parse(execFileSync('php', [CTL, ...args], {
  env: { ...process.env, DB_CONNECTION: 'mysql', DB_DATABASE: process.env.E2E_DB_DATABASE }, encoding: 'utf8',
}).trim().split('\n').pop())

const stripeField = (page, name) => page.frameLocator('[data-test="module-settle-dialog"] iframe[name^="__privateStripeFrame"]').first().locator(`input[name="${name}"]`)
const quote = async page => (await apiRequest(page, { method: 'GET', path: '/api/modules/quote?keys[]=workforce_leave' })).json.payment
const accept = (page, hash) => apiRequest(page, { method: 'POST', path: '/api/modules/workforce_leave/settle', body: { quote_hash: hash } })
const euros = cents => (cents / 100).toFixed(2).replace('.', ',')

test.beforeEach(async ({ page }) => {
  test.setTimeout(4 * 60 * 1000)

  const setup = ctl('setup')

  expect(setup.driver).toBe('stripe')
  page.marker = setup.marker
  expect(ctl('wallet', '1000').balance).toBe(1000)
  await loginCompany(page, OWNER, secret(process.env.E2E_OWNER_PW_FILE))
})

test('Mixte navigateur : part solde et part carte affichées, carte débitée du reste, une facture, solde utilisé une fois', async ({ page }) => {
  await page.goto('/company/modules')
  await page.locator('[data-test="module-activate-workforce_leave"]').click()
  await expect(page.locator('[data-test="quote-immediate-settlement"]')).toContainText('10,00', { timeout: 20000 })

  const accepted = page.waitForResponse(r => r.url().includes('/settle') && r.request().method() === 'POST')

  await page.locator('[data-test="module-quote-confirm"]').click()

  const intent = (await (await accepted).json()).intent

  await expect(page.locator('[data-test="module-settle-split"]')).toBeVisible({ timeout: 20000 })
  await expect(page.locator('[data-test="module-settle-wallet"]')).toContainText('10,00')
  await expect(page.locator('[data-test="module-settle-card-amount"]')).toContainText(euros(intent.card_amount))
  await expect(page.locator('[data-test="module-settle-pay"]')).toContainText(euros(intent.card_amount))
  await page.screenshot({ path: `${process.env.E2E_OUT || '/tmp'}/mixed-1-dialog.jpg`, type: 'jpeg', quality: 60 })
  expect(ctl('state', String(intent.id), page.marker).balance).toBe(0) // reserved at acceptance

  await stripeField(page, 'cardnumber').fill('4242 4242 4242 4242')
  await stripeField(page, 'exp-date').fill('12 / 34')
  await stripeField(page, 'cvc').fill('123')
  await page.locator('[data-test="module-settle-pay"]').click()
  await expect(page.locator('[data-test="module-settle-status"]')).toContainText(/Paiement confirmé et .* activé/, { timeout: 60000 })
  await page.waitForTimeout(5000) // the real webhook lands too

  const s = ctl('state', String(intent.id), page.marker)

  console.log(`[mixed-ui] ${JSON.stringify(s)}`)
  expect(s.intent.status).toBe('fulfilled')
  expect(s.invoice.amount).toBe(s.intent.amount_ttc)
  expect(s.invoice.wallet_credit_applied).toBe(1000)
  expect(s.invoice.amount_due).toBe(0)
  expect(s.stripe.amount_received).toBe(s.intent.amount_ttc - 1000)
  expect(s.stripe.livemode).toBe(false)
  expect(s.payments).toEqual([{ amount: s.intent.amount_ttc - 1000, status: 'succeeded' }])
  expect(s.balance).toBe(0)
  expect(s.wallet_tx).toEqual([{ type: 'debit', amount: 1000, source_type: 'invoice_payment', source_id: s.invoice.id }])
  expect(s.paid_source).toHaveLength(1)
  expect(s.fulfilled_source).toHaveLength(1)
  expect(s.module_invoices).toBe(1)
})

test('Mixte : carte refusée → solde gardé réservé ; annulation confirmée → solde rendu une seule fois', async ({ page }) => {
  const q = await quote(page)
  const id = (await accept(page, q.quote_hash)).json.intent.id

  console.log(`[mixed-declined] stripe ${JSON.stringify(ctl('confirm', String(id), 'pm_card_chargeDeclined'))}`)
  await apiRequest(page, { method: 'POST', path: `/api/billing/spend-intents/${id}/confirm` })
  let s = ctl('state', String(id), page.marker)

  expect(s.intent.status).toBe('failed')
  expect(s.balance).toBe(0) // a refusal can be retried : nothing released

  const e = ctl('expire', String(id))

  s = ctl('state', String(id), page.marker)
  console.log(`[mixed-declined] ${JSON.stringify(e)} ${JSON.stringify(s)}`)
  expect(e.status).toBe('expired')
  expect(s.stripe.status).toBe('canceled')
  expect(s.balance).toBe(1000)
  expect(s.wallet_tx.map(t => t.type).sort()).toEqual(['credit', 'debit']) // given back ONCE
  expect(s.draft_exists).toBe(false)
  expect(s.active).not.toContain('workforce_leave')
})

test('Mixte MySQL concurrent : deux acceptations simultanées → une intention, une réservation', async ({ page }) => {
  const q = await quote(page)
  const [a, b] = await Promise.all([accept(page, q.quote_hash), accept(page, q.quote_hash)])
  const ids = [a.json?.intent?.id, b.json?.intent?.id].filter(Boolean)
  const s = ctl('state', String(ids[0]), page.marker)

  console.log(`[mixed-concurrent] ${a.status} ${b.status} ${JSON.stringify(ids)} ${JSON.stringify(s)}`)
  expect(new Set(ids).size).toBe(1)
  expect(s.intents).toBe(1)
  expect(s.wallet_tx).toHaveLength(1)
  expect(s.balance).toBe(0)
  ctl('expire', String(ids[0])) // leaves the clone clean (nothing handed to the card : released, given back)
})

test('Mixte : solde modifié après le devis → nouvelle acceptation, jamais une carte plus chère', async ({ page }) => {
  const q = await quote(page)

  ctl('wallet', '-300')

  const r = await accept(page, q.quote_hash)

  console.log(`[mixed-changed] ${r.status} ${JSON.stringify(r.json)}`)
  expect(r.status).toBe(409)
  expect(r.json.reason).toBe('quote_changed')

  const q2 = await quote(page)

  expect([q2.immediate_wallet_amount, q2.immediate_card_amount]).toEqual([700, q.immediate_amount_ttc - 700])
})

test('Mixte navigateur : fenêtre fermée sans payer → paiement Stripe annulé, solde rendu aussitôt', async ({ page }) => {
  await page.goto('/company/modules')
  await page.locator('[data-test="module-activate-workforce_leave"]').click()
  await expect(page.locator('[data-test="quote-immediate-settlement"]')).toBeVisible({ timeout: 20000 })

  const accepted = page.waitForResponse(r => r.url().includes('/settle') && r.request().method() === 'POST')

  await page.locator('[data-test="module-quote-confirm"]').click()

  const id = (await (await accepted).json()).intent.id

  await expect(page.locator('[data-test="module-settle-pay"]')).toBeVisible({ timeout: 20000 })
  expect(ctl('state', String(id), page.marker).balance).toBe(0)

  const abandoned = page.waitForResponse(r => r.url().includes('/abandon'))

  await page.getByRole('button', { name: 'Annuler' }).click()
  expect((await abandoned).status()).toBe(200)

  const s = ctl('state', String(id), page.marker)

  console.log(`[mixed-abandon] ${JSON.stringify(s)}`)
  expect(s.intent.status).toBe('expired')
  expect(s.stripe.status).toBe('canceled')
  expect(s.balance).toBe(1000)
  expect(s.draft_exists).toBe(false)
})

test('Mixte MySQL concurrent : deux dépenses DISTINCTES sur le même solde → jamais plus que le solde réservé', async ({ page }) => {
  const get = async key => (await apiRequest(page, { method: 'GET', path: `/api/modules/quote?keys[]=${key}` })).json.payment
  const [leave, planning] = [await get('workforce_leave'), await get('workforce_planning')]

  expect([leave.immediate_wallet_amount, planning.immediate_wallet_amount]).toEqual([1000, 1000]) // both quoted on the whole balance

  const [a, b] = await Promise.all([
    accept(page, leave.quote_hash),
    apiRequest(page, { method: 'POST', path: '/api/modules/workforce_planning/settle', body: { quote_hash: planning.quote_hash } }),
  ])
  const winner = [a, b].find(r => r.status === 201)
  const s = ctl('state', String(winner.json.intent.id), page.marker)

  console.log(`[mixed-distinct] ${a.status} ${b.status} ${JSON.stringify({ a: a.json?.reason, b: b.json?.reason })} balance=${s.balance}`)
  expect([a.status, b.status].sort()).toEqual([201, 409]) // the second one was quoted on a balance the first reserved
  expect([a, b].find(r => r.status === 409).json.reason).toBe('quote_changed')
  expect(s.balance).toBe(0)
  expect(s.intents).toBe(1)
  ctl('expire', String(winner.json.intent.id))
})
