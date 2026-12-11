import { execFileSync } from 'node:child_process'
import fs from 'node:fs'
import { expect, test } from '@playwright/test'
import { apiRequest, loginPlatform } from './helpers.js'

// ADR-964 final Billing recipe — R15 : a tariff migration (Pro 29,00 → 35,00 € HT) decided by a Platform operator
// (recipe Platform account, MARKED clone ; the Platform screen's own preview/apply API), then the REAL renewals with
// Stripe TEST. Staged : the period ends and the end of the notice period (time).
const CTL = process.env.E2E_LOT6B_CTL
const PLATFORM = 'recette-platform@recipe.test'
const secret = f => fs.readFileSync(f, 'utf8').trim()

const ctl = (...args) => JSON.parse(execFileSync('php', [CTL, ...args], {
  env: { ...process.env, DB_CONNECTION: 'mysql', DB_DATABASE: process.env.E2E_DB_DATABASE }, encoding: 'utf8',
}).trim().split('\n').pop())

test.use({ locale: 'fr-FR' })

test('R15 : hausse tarifaire notifiée → renouvellement pendant le préavis à l\'ancien prix → après le préavis au nouveau prix, un prélèvement chacun', async ({ page }) => {
  test.setTimeout(5 * 60 * 1000)

  const setup = ctl('setup')

  ctl('ui-state', 'reset')
  let st = ctl('plan-state', setup.marker)
  const subId = st.sub.id

  expect(st.sub.plan_price_cents).toBe(2900)
  try {
    // 1. the Platform operator previews then applies the increase « at renewal »
    await loginPlatform(page, PLATFORM, secret(process.env.E2E_PLATFORM_PW_FILE))

    const body = { subscription_ids: [subId], new_price_cents: 3500, timing: 'at_renewal' }
    const preview = await apiRequest(page, { method: 'POST', path: '/api/platform/pricing/migration/preview', body })

    console.log(`[R15] preview ${preview.status} ${JSON.stringify(preview.json).slice(0, 600)}`)
    expect(preview.status).toBe(200)

    const apply = await apiRequest(page, { method: 'POST', path: '/api/platform/pricing/migration/apply', body: { ...body, expected: { [subId]: 2900 } } })

    console.log(`[R15] apply ${apply.status} ${JSON.stringify(apply.json).slice(0, 600)}`)
    expect(apply.status).toBe(200)
    st = ctl('plan-state', setup.marker)

    const mig = st.sub.metadata.scheduled_price_migration

    console.log(`[R15] scheduled ${JSON.stringify(mig)} notices ${JSON.stringify(st.notices)}`)
    expect(mig.new_price_cents).toBe(3500)
    expect(mig.notified_at).toBeTruthy() // the company is told before anything changes
    expect(st.notices).toContain('billing.price_change_scheduled')
    expect(new Date(mig.effective_at).getTime()).toBeGreaterThan(Date.now() + 25 * 86400000) // the notice period runs
    expect(st.invoices).toHaveLength(0)

    // 2. a renewal DURING the notice : the contracted price (29,00 € HT) still applies
    ctl('period-end')
    await expect.poll(() => ctl('plan-state', setup.marker).invoices.at(-1)?.status, { timeout: 60000 }).toBe('paid')
    st = ctl('plan-state', setup.marker)
    console.log(`[R15] during notice ${JSON.stringify(st.invoices)}`)
    expect(st.invoices).toHaveLength(1)
    expect(st.invoices[0].lines.find(l => l.type === 'plan').amount).toBe(2900)
    expect(st.sub.plan_price_cents).toBe(2900)

    // 3. the notice has run : the next renewal applies 35,00 € HT and re-snapshots the contracted price
    console.log(`[R15] due ${JSON.stringify(ctl('mig-due'))}`)
    ctl('period-end', '-1') // another term (a renewal key is per period : the same day would be the same period)
    await expect.poll(() => ctl('plan-state', setup.marker).invoices.length, { timeout: 60000 }).toBe(2)
    await expect.poll(() => ctl('plan-state', setup.marker).invoices.at(-1)?.status, { timeout: 60000 }).toBe('paid')
    st = ctl('plan-state', setup.marker)
    console.log(`[R15] final ${JSON.stringify({ sub: st.sub, invoices: st.invoices, payments: st.payments })}`)
    expect(st.invoices[1].lines.find(l => l.type === 'plan').amount).toBe(3500)
    expect(st.invoices[1].amount).toBe(4200)
    expect(st.sub.plan_price_cents).toBe(3500)
    expect(st.sub.metadata?.scheduled_price_migration ?? null).toBeNull()

    const ok = st.payments.filter(p => p.status === 'succeeded')

    expect(ok).toHaveLength(2)
    expect(ok.map(p => p.amount)).toEqual([3480, 4200])
  }
  finally {
    ctl('ui-state', 'reset')
  }
})
