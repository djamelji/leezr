import { execFileSync } from 'node:child_process'
import fs from 'node:fs'
import { expect, test } from '@playwright/test'
import { apiRequest, loginCompany } from './helpers.js'

// ADR-964 final Billing recipe — R08 : downgrade Business → Pro scheduled at the period end (Platform policy
// downgrade_timing = end_of_period), on the MARKED clone, Stripe TEST. Staged : the starting plan (Business) and the
// period end (time). The request, the cancellation, the renewal job and the charge are the production path.
const CTL = process.env.E2E_LOT6B_CTL
const OWNER = 'recette-stockage-5bis@recipe.test'
const OUT = process.env.E2E_OUT || '/tmp'
const secret = f => fs.readFileSync(f, 'utf8').trim()

const ctl = (...args) => JSON.parse(execFileSync('php', [CTL, ...args], {
  env: { ...process.env, DB_CONNECTION: 'mysql', DB_DATABASE: process.env.E2E_DB_DATABASE }, encoding: 'utf8',
}).trim().split('\n').pop())

test.use({ locale: 'fr-FR' })

test('R08 : downgrade programmé au terme — droits Business gardés, annulable, appliqué par le renouvellement au prix Pro, sans remboursement', async ({ page }) => {
  test.setTimeout(4 * 60 * 1000)

  const setup = ctl('setup')

  ctl('ui-state', 'reset')
  ctl('sub-plan', 'business')
  await loginCompany(page, OWNER, secret(process.env.E2E_OWNER_PW_FILE))
  try {
    // 1. the request : scheduled at the term, nothing billed, nothing refunded, Business kept
    const ask = async key => apiRequest(page, { method: 'POST', path: '/api/billing/plan-change', body: { idempotency_key: key, to_plan_key: 'pro', to_interval: 'monthly' } })
    const r1 = await ask(`r08-${Date.now()}-a`)

    console.log(`[R08] request ${r1.status} ${JSON.stringify(r1.json?.intent)}`)
    expect(r1.status).toBeLessThan(300)
    let st = ctl('plan-state', setup.marker)

    expect(st.intents.at(-1).timing).toBe('end_of_period')
    expect(st.intents.at(-1).status).toBe('scheduled')
    expect(st.sub.plan_key).toBe('business')
    expect(st.company_plan).toBe('business')
    expect(st.invoices).toHaveLength(0)
    expect(st.payments).toHaveLength(0)
    expect(st.credit_notes).toBe(0)
    await page.goto('/company/billing/plan', { waitUntil: 'networkidle' })
    await expect(page.getByText('Changement de plan programmé')).toHaveCount(1) // told once, not twice
    await expect(page.getByText(/Passage au plan Pro \(mensuel\)/)).toBeVisible() // the offer's name, not its key
    await page.screenshot({ path: `${OUT}/r08-1-scheduled.jpg`, type: 'jpeg', quality: 60, fullPage: true })

    // 2. the company changes its mind : the scheduled change is cancelled ; asked again
    const del = await apiRequest(page, { method: 'DELETE', path: '/api/billing/plan-change' })

    expect(del.status).toBeLessThan(300)
    st = ctl('plan-state', setup.marker)
    expect(st.intents.at(-1).status).toBe('cancelled')
    expect(st.sub.plan_key).toBe('business')

    const key2 = `r08-${Date.now()}-b`

    expect((await ask(key2)).status).toBeLessThan(300)
    expect((await ask(key2)).status).toBeLessThan(300) // replay : same intent, not a second one
    st = ctl('plan-state', setup.marker)
    expect(st.intents.filter(i => i.status === 'scheduled')).toHaveLength(1)

    // 3. the term : the real renewal applies the downgrade first, then bills Pro (never Business), one charge
    console.log(`[R08] renew ${JSON.stringify(ctl('period-end'))}`)
    await expect.poll(() => ctl('plan-state', setup.marker).invoices.at(-1)?.status, { timeout: 60000 }).toBe('paid')
    st = ctl('plan-state', setup.marker)
    console.log(`[R08] final ${JSON.stringify(st)}`)
    expect(st.intents.filter(i => i.status === 'executed')).toHaveLength(1)
    expect(st.sub.plan_key).toBe('pro')
    expect(st.company_plan).toBe('pro')
    expect(st.invoices).toHaveLength(1)
    expect(st.invoices[0].lines.find(l => l.type === 'plan').amount).toBe(2900)
    expect(st.invoices[0].amount).toBe(3480)
    expect(st.payments.filter(p => p.status === 'succeeded')).toHaveLength(1)
    expect(st.payments.find(p => p.status === 'succeeded').amount).toBe(3480)
    expect(st.credit_notes).toBe(0) // a downgrade at term refunds nothing : Business was used to its end
    await page.goto('/company/billing/plan', { waitUntil: 'networkidle' })
    await page.screenshot({ path: `${OUT}/r08-2-after.jpg`, type: 'jpeg', quality: 60, fullPage: true })
  }
  finally {
    ctl('ui-state', 'reset')
  }
})
