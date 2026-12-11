import { execFileSync } from 'node:child_process'
import fs from 'node:fs'
import { expect, test } from '@playwright/test'
import { apiRequest, loginCompany } from './helpers.js'

// ADR-964 final Billing recipe — R11 : unpaid renewal, REAL Stripe TEST refusals, the REAL dunning job (billing:process-
// dunning). MARKED clone only. Staged : the period end and the retry clock (time) ; the failing card is a Stripe TEST card
// (pm_card_chargeCustomerFail : attaches, every charge refused) ; in R11b the other saved cards are parked so the failing
// card is the only method, and the « new card » is put back by the driver. Everything else is the production path.
const CTL = process.env.E2E_LOT6B_CTL
const OWNER = 'recette-stockage-5bis@recipe.test'
const secret = f => fs.readFileSync(f, 'utf8').trim()

const ctl = (...args) => JSON.parse(execFileSync('php', [CTL, ...args], {
  env: { ...process.env, DB_CONNECTION: 'mysql', DB_DATABASE: process.env.E2E_DB_DATABASE }, encoding: 'utf8',
}).trim().split('\n').pop())

const fresh = async page => {
  const setup = ctl('setup')

  ctl('ui-state', 'reset')
  await loginCompany(page, OWNER, secret(process.env.E2E_OWNER_PW_FILE))

  return setup
}

test('R11a : renouvellement refusé sur la carte par défaut → la relance réelle se rabat sur une autre carte enregistrée (ADR-336) — un seul prélèvement réussi', async ({ page }) => {
  test.setTimeout(4 * 60 * 1000)

  const setup = await fresh(page)
  try {
    ctl('failing-card')
    ctl('period-end')
    let st = ctl('dunning-state', setup.marker)
    console.log(`[R11a] after renewal ${JSON.stringify(st)}`)
    expect(st.invoice.status).toBe('overdue')
    expect(st.failed_notices).toBe(1)
    console.log(`[R11a] tick ${ctl('dunning-tick').dunning.replace(/\n/g, ' | ')}`)
    await expect.poll(() => ctl('dunning-state', setup.marker).invoice.status, { timeout: 60000 }).toBe('paid')
    st = ctl('dunning-state', setup.marker)
    console.log(`[R11a] final ${JSON.stringify(st)}`)
    expect(st.payments.filter(p => p.status === 'succeeded')).toHaveLength(1)
    expect(st.payments.find(p => p.status === 'succeeded').amount).toBe(st.invoice.amount)
    expect(st.sub.status).toBe('active')
    expect(st.business_access).toBe(true)
  }
  finally {
    ctl('ui-state', 'reset')
  }
})

test('R11b : seule carte refusée → relances réelles jusqu\'à la suspension → nouvelle carte + « Réessayer le paiement » → réactivation automatique', async ({ page }) => {
  test.setTimeout(6 * 60 * 1000)

  const setup = await fresh(page)
  try {
    console.log(`[R11b] card ${JSON.stringify(ctl('failing-card', 'only'))}`)
    ctl('period-end')
    let st = ctl('dunning-state', setup.marker)
    console.log(`[R11b] after renewal ${JSON.stringify(st)}`)
    expect(st.invoice.amount_due).toBeGreaterThan(0)

    for (let i = 0; i < 6 && st.company.status !== 'suspended'; i++) {
      const tick = ctl('dunning-tick')

      st = ctl('dunning-state', setup.marker)
      console.log(`[R11b] tick ${i + 1} ${tick.dunning.replace(/\n/g, ' | ')} → ${JSON.stringify({ inv: st.invoice, sub: st.sub, co: st.company, access: st.business_access })}`)
    }

    // retries exhausted : the Platform failure action (suspend) — the invoice is written off as uncollectible, still payable
    expect(st.invoice.status).toBe('uncollectible')
    expect(st.invoice.retry_count).toBe(3)
    expect(st.company.status).toBe('suspended')
    expect(st.business_access).toBe(false)
    expect(st.failed_notices).toBe(1) // told once, never once per retry
    expect(st.payments.some(p => p.status === 'succeeded')).toBe(false)

    // the company pays from « Payer » (/company/billing/pay) with a new card : the real batch payment path
    ctl('good-card')
    await page.goto('/company/billing/pay', { waitUntil: 'networkidle' })

    const intent = await apiRequest(page, { method: 'POST', path: '/api/billing/invoices/pay', body: { invoice_ids: [st.invoice.id], use_wallet: false } })

    console.log(`[R11b] intent ${intent.status} ${JSON.stringify({ mode: intent.json?.mode, total: intent.json?.total, remaining: intent.json?.remaining })}`)
    expect(intent.status).toBe(200)
    expect(intent.json.mode).toBe('payment_required')
    expect(intent.json.remaining).toBe(st.invoice.amount_due)

    const card = ctl('confirm-pi', intent.json.payment_intent_id, 'pm_card_visa')

    console.log(`[R11b] stripe ${JSON.stringify(card)}`)
    expect(card.status).toBe('succeeded')
    expect(card.livemode).toBe(false)

    const pay = await apiRequest(page, { method: 'POST', path: '/api/billing/invoices/pay/confirm', body: { payment_intent_id: intent.json.payment_intent_id } })

    console.log(`[R11b] confirm ${pay.status} ${JSON.stringify(pay.json)}`)
    await expect.poll(() => ctl('dunning-state', setup.marker).invoice.status, { timeout: 60000 }).toBe('paid')
    await expect.poll(() => ctl('dunning-state', setup.marker).company.status, { timeout: 60000 }).toBe('active')
    st = ctl('dunning-state', setup.marker)
    console.log(`[R11b] final ${JSON.stringify(st)}`)
    expect(st.business_access).toBe(true)
    expect(st.payments.filter(p => p.status === 'succeeded')).toHaveLength(1)
    expect(st.payments.find(p => p.status === 'succeeded').amount).toBe(st.invoice.amount)
  }
  finally {
    ctl('ui-state', 'reset')
  }
})
