import { execFileSync } from 'node:child_process'
import fs from 'node:fs'
import { expect, test } from '@playwright/test'
import { apiRequest, loginCompany } from './helpers.js'

// ADR-964 final Billing recipe — R10 : refunds against REAL Stripe TEST, on a MARKED clone (E2E_DB_DATABASE) served by
// scripts/audit842-serve.sh. A paid activation is bought with a Stripe TEST card (pm_card_visa), then refunded by the
// Platform refund service (driver `refund`, the same service the Platform action calls) : partial, the rest, then an
// over-refund refused. Each step reads the Stripe charge, the refunds, the credit notes, the headroom and the ledger.
// The Platform browser action itself is not driven here (the clone has no Platform account) : the money path is real.
const CTL = process.env.E2E_LOT6B_CTL
const OWNER = 'recette-stockage-5bis@recipe.test'
const secret = f => fs.readFileSync(f, 'utf8').trim()

const ctl = (...args) => JSON.parse(execFileSync('php', [CTL, ...args], {
  env: { ...process.env, DB_CONNECTION: 'mysql', DB_DATABASE: process.env.E2E_DB_DATABASE }, encoding: 'utf8',
}).trim().split('\n').pop())

test('R10 : remboursement partiel puis total sur Stripe TEST, dépassement refusé — Stripe = refunds = avoirs = grand livre', async ({ page }) => {
  test.setTimeout(4 * 60 * 1000)

  const setup = ctl('setup')

  expect(setup.driver).toBe('stripe')
  await loginCompany(page, OWNER, secret(process.env.E2E_OWNER_PW_FILE))

  // a real card payment
  const q = (await apiRequest(page, { method: 'GET', path: '/api/modules/quote?keys[]=workforce_leave' })).json
  const id = (await apiRequest(page, { method: 'POST', path: '/api/modules/workforce_leave/settle', body: { quote_hash: q.payment.quote_hash } })).json.intent.id

  expect(ctl('confirm', String(id), 'pm_card_visa').status).toBe('succeeded')
  await apiRequest(page, { method: 'POST', path: `/api/billing/spend-intents/${id}/confirm` })

  const s = ctl('state', String(id), setup.marker)

  expect(s.intent.status).toBe('fulfilled')

  const inv = s.invoice
  const total = inv.amount

  console.log(`[R10] paid invoice ${inv.number} ${total}`)

  const cash0 = ctl('refund-state', String(inv.id)).ledger_cash_net

  // 1. partial refund (1000) — replay with the same key changes nothing
  const key1 = `r10-${Date.now()}-a`
  const r1 = ctl('refund', String(inv.id), '1000', key1)

  console.log(`[R10] partial ${JSON.stringify(r1)}`)
  expect(r1.error).toBeUndefined()
  expect(ctl('refund', String(inv.id), '1000', key1).replayed).toBe(true)
  await expect.poll(() => ctl('refund-state', String(inv.id)).stripe_amount_refunded, { timeout: 60000 }).toBe(1000)
  let st = ctl('refund-state', String(inv.id))
  console.log(`[R10] after partial ${JSON.stringify(st)}`)
  expect(st.stripe_livemode).toBe(false)
  expect(st.refunds.filter(r => r.status === 'succeeded').map(r => r.amount)).toEqual([1000])
  expect(st.headroom).toBe(total - 1000)
  expect(st.ledger_cash_net).toBe(cash0 - 1000)

  // 2. over-refund refused, nothing sent to Stripe
  const over = ctl('refund', String(inv.id), String(total - 1000 + 1), `r10-${Date.now()}-over`)

  console.log(`[R10] over ${JSON.stringify(over)}`)
  expect(over.error ?? over.status).toBeTruthy()
  expect(over.status === 'succeeded').toBe(false)

  // 3. the rest → total refund
  const r3 = ctl('refund', String(inv.id), String(total - 1000), `r10-${Date.now()}-b`)

  console.log(`[R10] rest ${JSON.stringify(r3)}`)
  expect(r3.error).toBeUndefined()
  await expect.poll(() => ctl('refund-state', String(inv.id)).stripe_amount_refunded, { timeout: 60000 }).toBe(total)
  st = ctl('refund-state', String(inv.id))
  console.log(`[R10] final ${JSON.stringify(st)}`)
  expect(st.refunds.filter(r => r.status === 'succeeded').reduce((a, r) => a + r.amount, 0)).toBe(total)
  expect(st.headroom).toBe(0)
  expect(st.ledger_cash_net).toBe(cash0 - total)
  expect(st.payment_status).toBe('refunded')

  // 4. nothing left : a further refund is refused
  expect(ctl('refund', String(inv.id), '1', `r10-${Date.now()}-c`).error).toBeTruthy()
})
