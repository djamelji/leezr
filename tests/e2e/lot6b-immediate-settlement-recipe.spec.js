import { execFileSync } from 'node:child_process'
import fs from 'node:fs'
import { expect, test } from '@playwright/test'
import { apiRequest, loginCompany } from './helpers.js'

// Billing Lot 6b — REAL Stripe TEST recipe of the immediate settlement of a paid activation, on a MARKED clone
// (E2E_DB_DATABASE) served by scripts/audit842-serve.sh. E2E_LOT6B_CTL = the recipe driver (setup / price / confirm /
// state), refusing any unmarked database. The card confirmation the browser does with the Stripe card element is done
// by the driver with Stripe TEST payment methods (pm_card_visa, pm_card_chargeDeclined, pm_card_authenticationRequired).
const CTL = process.env.E2E_LOT6B_CTL
const OWNER = 'recette-stockage-5bis@recipe.test'
const secret = f => fs.readFileSync(f, 'utf8').trim()
const ctl = (...args) => JSON.parse(execFileSync('php', [CTL, ...args], {
  env: { ...process.env, DB_CONNECTION: 'mysql', DB_DATABASE: process.env.E2E_DB_DATABASE }, encoding: 'utf8',
}).trim().split('\n').pop())

const quote = async page => (await apiRequest(page, { method: 'GET', path: '/api/modules/quote?keys[]=workforce_leave' })).json
const accept = (page, hash) => apiRequest(page, { method: 'POST', path: '/api/modules/workforce_leave/settle', body: { quote_hash: hash } })
const confirm = (page, id) => apiRequest(page, { method: 'POST', path: `/api/billing/spend-intents/${id}/confirm` })

test.beforeEach(async ({ page }) => {
  test.setTimeout(3 * 60 * 1000)
  const setup = ctl('setup')
  expect(setup.driver).toBe('stripe')
  page.marker = setup.marker
  await loginCompany(page, OWNER, secret(process.env.E2E_OWNER_PW_FILE))
})

test('6b : paiement Stripe TEST réussi — double clic = une intention, activation unique, accepté = facturé = réglé', async ({ page }) => {
  const q = await quote(page)
  console.log(`[lot6b] quote ${JSON.stringify(q.payment)}`)
  expect(q.payment.immediate_available).toBe(true)

  const [a, b] = await Promise.all([accept(page, q.payment.quote_hash), accept(page, q.payment.quote_hash)])
  console.log(`[lot6b] accept ${a.status} intent=${a.json?.intent?.id} | ${b.status} intent=${b.json?.intent?.id}`)
  expect([a.status, b.status]).toEqual([201, 201])
  expect(a.json.intent.id).toBe(b.json.intent.id)
  const id = a.json.intent.id
  expect(a.json.intent.amount_ttc).toBe(q.payment.immediate_amount_ttc)

  // the standard activation stays refused (not deferrable) while the payment is pending
  expect((await apiRequest(page, { method: 'PUT', path: '/api/modules/workforce_leave/enable' })).status).toBe(422)

  const paid = ctl('confirm', String(id), 'pm_card_visa')
  console.log(`[lot6b] stripe ${JSON.stringify(paid)}`)
  expect(paid.status).toBe('succeeded')
  expect(paid.livemode).toBe(false)

  const [r1, r2] = await Promise.all([confirm(page, id), confirm(page, id)]) // return + a replay racing
  console.log(`[lot6b] confirm ${r1.json?.intent?.status} | ${r2.json?.intent?.status}`)
  const s = ctl('state', String(id), page.marker)
  console.log(`[lot6b] state ${JSON.stringify(s)}`)
  expect(s.intent.status).toBe('fulfilled')
  expect(s.active).toContain('workforce_leave')
  expect(s.invoice.status).toBe('paid')
  expect(s.invoice.amount).toBe(s.intent.amount_ttc)
  expect(s.stripe.amount_received).toBe(s.intent.amount_ttc)
  expect(s.payments).toHaveLength(1)
  expect(s.module_invoices).toBe(1)
  expect(s.intents).toBe(1)
})

test('6b : carte refusée puis 3-D Secure requis — rien d\'activé, le brouillon reste', async ({ page }) => {
  const q = await quote(page)
  const id = (await accept(page, q.payment.quote_hash)).json.intent.id

  console.log(`[lot6b-declined] stripe ${JSON.stringify(ctl('confirm', String(id), 'pm_card_chargeDeclined'))}`)
  const d = (await confirm(page, id)).json.intent
  console.log(`[lot6b-declined] intent ${JSON.stringify(d)}`)
  expect(d.status).toBe('failed')

  console.log(`[lot6b-sca] stripe ${JSON.stringify(ctl('confirm', String(id), 'pm_card_authenticationRequired'))}`)
  const r = (await confirm(page, id)).json.intent
  const s = ctl('state', String(id), page.marker)
  console.log(`[lot6b-sca] intent ${r.status} ; state ${JSON.stringify(s)}`)
  expect(r.status).toBe('requires_action')
  expect(s.active).not.toContain('workforce_leave')
  expect(s.draft_exists).toBe(true)
  expect(s.payments).toHaveLength(0)
})

test('6b : prix modifié après le devis — nouvelle acceptation exigée, rien envoyé à Stripe', async ({ page }) => {
  const q = await quote(page)
  ctl('price', '45')
  const r = await accept(page, q.payment.quote_hash)
  console.log(`[lot6b-price] ${r.status} ${r.json?.reason} new=${r.json?.quote?.total}`)
  expect(r.status).toBe(409)
  expect(r.json.reason).toBe('quote_changed')
  const q2 = await quote(page)
  expect(q2.payment.immediate_amount_ttc).toBeGreaterThan(q.payment.immediate_amount_ttc)
})
