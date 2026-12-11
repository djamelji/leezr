import { execFile, execFileSync } from 'node:child_process'
import fs from 'node:fs'
import { expect, test } from '@playwright/test'
import { apiRequest, loginCompany } from './helpers.js'

// ADR-964 final Billing recipe — reserve « MySQL concurrency renewal × wallet × upgrade ». On the MARKED clone (real
// MySQL, 6 PHP workers, database cache lock), at the same instant : TWO renewal jobs for the due period, a module
// activation paid from the wallet and an immediate upgrade (both HTTP, the company's real calls). Stripe TEST pays the
// rest. Staged : the period end and the wallet funds. Checked afterwards : every financial invariant.
const CTL = process.env.E2E_LOT6B_CTL
const OWNER = 'recette-stockage-5bis@recipe.test'
const secret = f => fs.readFileSync(f, 'utf8').trim()
const env = { ...process.env, DB_CONNECTION: 'mysql', DB_DATABASE: process.env.E2E_DB_DATABASE }
const ctl = (...args) => JSON.parse(execFileSync('php', [CTL, ...args], { env, encoding: 'utf8' }).trim().split('\n').pop())

const renewJob = subId => new Promise(resolve => execFile('php', ['artisan', 'billing:renew', `--ids=${subId}`], { env }, (err, out) => resolve(err ? `ERR ${err.message}` : out.trim().replace(/\n/g, ' | '))))

test('Course réelle : 2 renouvellements + activation payée par le portefeuille + upgrade immédiat au même instant — invariants financiers tenus', async ({ page }) => {
  test.setTimeout(5 * 60 * 1000)

  const setup = ctl('setup')

  ctl('ui-state', 'reset')
  await loginCompany(page, OWNER, secret(process.env.E2E_OWNER_PW_FILE))
  try {
    ctl('wallet-credit', '5000') // 50,00 € of funds

    const q = (await apiRequest(page, { method: 'GET', path: '/api/modules/quote?keys[]=workforce_leave' })).json

    console.log(`[race] quote ${JSON.stringify(q.payment)}`)
    expect(q.payment.settlement).toBe('wallet') // 25,20 € fits the 50,00 € … but not together with the 34,80 € renewal

    const { sub } = ctl('period-due')

    const [r1, r2, mod, up] = await Promise.all([
      renewJob(sub),
      renewJob(sub),
      apiRequest(page, { method: 'PUT', path: '/api/modules/workforce_leave/enable' }),
      apiRequest(page, { method: 'POST', path: '/api/billing/plan-change', body: { idempotency_key: `race-${Date.now()}`, to_plan_key: 'business', to_interval: 'monthly' } }),
    ])

    console.log(`[race] renew1 ${r1}`)
    console.log(`[race] renew2 ${r2}`)
    console.log(`[race] module ${mod.status} ${JSON.stringify(mod.json).slice(0, 400)}`)
    console.log(`[race] upgrade ${up.status} ${JSON.stringify(up.json).slice(0, 400)}`)
    for (const r of [mod, up])
      expect(r.status, 'no raw server error under contention').toBeLessThan(500)

    // let the webhooks and the queued fulfilments settle
    await page.waitForTimeout(8000)

    const st = ctl('plan-state', setup.marker)

    console.log(`[race] state ${JSON.stringify({ sub: st.sub, invoices: st.invoices, payments: st.payments, wallet: st.wallet, wallet_tx: st.wallet_tx })}`)

    // 1. one renewal for the period, never two
    expect(st.invoices.filter(i => i.lines.some(l => /Renouvellement/.test(l.description)))).toHaveLength(1)

    // 2. the wallet never goes negative and its ledger adds up
    expect(st.wallet).toBeGreaterThanOrEqual(0)

    const tx = st.wallet_tx.filter(t => t.description !== 'recipe reset') // the driver's reset of the previous run
    const signed = tx.reduce((a, t) => a + (t.type === 'credit' ? t.amount : -t.amount), 0)

    expect(st.wallet).toBe(signed) // since the marker the wallet started at 0 (setup empties it)

    // 3. each invoice : billed = wallet applied + collected (+ what is still due), each payment once
    for (const inv of st.invoices.filter(i => i.status !== 'void')) {
      const collected = st.payments.filter(p => p.invoice_id === inv.id && p.status === 'succeeded').reduce((a, p) => a + p.amount, 0)

      expect(inv.wallet_credit_applied + collected + inv.amount_due, `invoice ${inv.id}`).toBe(inv.amount)
      expect(st.payments.filter(p => p.invoice_id === inv.id && p.status === 'succeeded').length, `invoice ${inv.id} paid once`).toBeLessThanOrEqual(1)
    }

    // 4. wallet applied on invoices = wallet debits for invoices
    const appliedOnInvoices = st.invoices.reduce((a, i) => a + i.wallet_credit_applied, 0)
    const walletDebits = tx.filter(t => t.type === 'debit').reduce((a, t) => a + t.amount, 0)

    expect(walletDebits).toBe(appliedOnInvoices)

    // 5. a module is billed once per period, and nobody is told of a refusal that never happened
    const moduleLines = st.invoices.filter(i => i.status !== 'void').flatMap(i => i.lines.filter(l => l.type === 'addon'))

    expect(moduleLines, 'workforce_leave billed once for this period').toHaveLength(1)
    expect(st.payments.filter(p => p.status === 'failed'), 'no refusal recorded for a concurrent attempt').toHaveLength(0)
    expect(st.notices).not.toContain('billing.payment_failed')
  }
  finally {
    ctl('ui-state', 'reset')
  }
})
