import { execFileSync } from 'node:child_process'
import fs from 'node:fs'
import { expect, test } from '@playwright/test'
import { apiRequest, loginCompany } from './helpers.js'

// ADR-964 final Billing recipe — reserve « duplicated, late or out-of-order webhooks ». A real card payment and a real
// partial refund on Stripe TEST, then the REAL Stripe events of that payment (retrieved from Stripe, signed with the
// clone's endpoint secret) are delivered again : all of them twice, in REVERSE order (the payment success arriving
// AFTER the refund). Nothing may change : same payments, same refund, same credit note, same ledger, same activation.
const CTL = process.env.E2E_LOT6B_CTL
const OWNER = 'recette-stockage-5bis@recipe.test'
const secret = f => fs.readFileSync(f, 'utf8').trim()

const ctl = (...args) => JSON.parse(execFileSync('php', [CTL, ...args], {
  env: { ...process.env, DB_CONNECTION: 'mysql', DB_DATABASE: process.env.E2E_DB_DATABASE }, encoding: 'utf8',
}).trim().split('\n').pop())

const snapshot = (id, marker, invoiceId) => {
  const s = ctl('state', String(id), marker)
  const r = ctl('refund-state', String(invoiceId))

  return {
    intent: s.intent.status, invoice: s.invoice, payments: s.payments, active: s.active, module_invoices: s.module_invoices,
    fulfilled: s.fulfilled_source.length, balance: s.balance,
    refunds: r.refunds.map(x => ({ status: x.status, amount: x.amount })), credit_notes: r.credit_notes, headroom: r.headroom,
    payment_status: r.payment_status, ledger_cash_net: r.ledger_cash_net,
  }
}

test('Webhooks Stripe réels rejoués en double et à l\'envers (succès après remboursement) : aucun effet', async ({ page }) => {
  test.setTimeout(5 * 60 * 1000)

  const setup = ctl('setup')

  await loginCompany(page, OWNER, secret(process.env.E2E_OWNER_PW_FILE))

  const q = (await apiRequest(page, { method: 'GET', path: '/api/modules/quote?keys[]=workforce_leave' })).json
  const id = (await apiRequest(page, { method: 'POST', path: '/api/modules/workforce_leave/settle', body: { quote_hash: q.payment.quote_hash } })).json.intent.id

  expect(ctl('confirm', String(id), 'pm_card_visa').status).toBe('succeeded')
  await apiRequest(page, { method: 'POST', path: `/api/billing/spend-intents/${id}/confirm` })

  const s0 = ctl('state', String(id), setup.marker)

  expect(s0.intent.status).toBe('fulfilled')

  const r = ctl('refund', String(s0.invoice.id), '1000', `wh-${Date.now()}`)

  expect(r.error).toBeUndefined()
  await expect.poll(() => ctl('refund-state', String(s0.invoice.id)).stripe_amount_refunded, { timeout: 60000 }).toBe(1000)
  await page.waitForTimeout(6000) // the live webhooks of the payment and the refund have been delivered once

  const before = snapshot(id, setup.marker, s0.invoice.id)
  const { events } = ctl('wh-events', s0.pi)

  console.log(`[wh] events ${JSON.stringify(events.map(e => e.type))}`)
  expect(events.some(e => e.type === 'payment_intent.succeeded')).toBe(true)
  expect(events.every(e => e.livemode === false)).toBe(true)

  // all of them, newest first (the success arrives after the refund), each twice
  const order = [...events].reverse().flatMap(e => [e.id, e.id])
  const posted = ctl('wh-post', order.join(','))

  console.log(`[wh] posted ${JSON.stringify(posted.posted.map(p => `${p.status}`))}`)
  for (const p of posted.posted)
    expect(p.status, `${p.id} ${p.body}`).toBeLessThan(500)
  await page.waitForTimeout(6000)

  const after = snapshot(id, setup.marker, s0.invoice.id)

  console.log(`[wh] before ${JSON.stringify(before)}`)
  console.log(`[wh] after  ${JSON.stringify(after)}`)
  expect(after).toEqual(before)
})

test('Contradiction de statut : les vrais échecs Stripe d\'une facture déjà payée, relivrés en retard et en double → la facture reste payée, ni recouvrement ni avis', async ({ page }) => {
  test.setTimeout(5 * 60 * 1000)

  const setup = ctl('setup')

  ctl('ui-state', 'reset')
  await loginCompany(page, OWNER, secret(process.env.E2E_OWNER_PW_FILE))
  try {
    // a real refusal at renewal, then the real retry falls back to the other saved card and pays
    ctl('failing-card')
    ctl('period-end')
    ctl('dunning-tick')
    await expect.poll(() => ctl('plan-state', setup.marker).invoices.at(-1)?.status, { timeout: 60000 }).toBe('paid')
    await page.waitForTimeout(6000)

    const before = ctl('plan-state', setup.marker)
    const failedPis = before.payments.filter(p => p.status === 'failed' && p.provider_payment_id?.startsWith('pi_')).map(p => p.provider_payment_id)

    console.log(`[wh-late] failed PIs ${JSON.stringify(failedPis)}`)
    expect(failedPis.length).toBeGreaterThan(0)

    const events = failedPis.flatMap(pi => ctl('wh-events', pi).events)

    console.log(`[wh-late] events ${JSON.stringify(events.map(e => e.type))}`)
    expect(events.some(e => e.type === 'payment_intent.payment_failed')).toBe(true)

    const posted = ctl('wh-post', events.flatMap(e => [e.id, e.id]).join(','))

    for (const p of posted.posted)
      expect(p.status, `${p.id} ${p.body}`).toBeLessThan(500)
    await page.waitForTimeout(6000)

    const after = ctl('plan-state', setup.marker)
    const keep = s => ({ sub: s.sub.status, invoices: s.invoices.map(i => ({ id: i.id, status: i.status, amount_due: i.amount_due })), payments: s.payments.map(p => p.status), notices: s.notices, wallet: s.wallet })

    console.log(`[wh-late] before ${JSON.stringify(keep(before))}`)
    console.log(`[wh-late] after  ${JSON.stringify(keep(after))}`)
    expect(keep(after)).toEqual(keep(before))
  }
  finally {
    ctl('ui-state', 'reset')
  }
})
