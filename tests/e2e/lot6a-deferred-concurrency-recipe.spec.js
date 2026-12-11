import { execFileSync } from 'node:child_process'
import fs from 'node:fs'
import { expect, test } from '@playwright/test'
import { apiRequest, loginCompany } from './helpers.js'

// Billing Lot 6a — real MySQL concurrency on a MARKED clone (E2E_DB_DATABASE), served by scripts/audit842-serve.sh
// (6 PHP workers, database cache store : the spend lock is a real cross-process lock). E2E_LOT6_CTL = the recipe driver
// (setup / state), refusing any unmarked database. The recipe company only.
const CTL = process.env.E2E_LOT6_CTL
const OWNER = 'recette-stockage-5bis@recipe.test'
const secret = f => fs.readFileSync(f, 'utf8').trim()

const ctl = (...args) => JSON.parse(execFileSync('php', [CTL, ...args], {
  env: { ...process.env, DB_CONNECTION: 'mysql', DB_DATABASE: process.env.E2E_DB_DATABASE }, encoding: 'utf8',
}).trim().split('\n').pop())

test('paiement différé : deux activations simultanées sous un plafond qui n\'en permet qu\'une, puis activation + upgrade simultanés', async ({ page }) => {
  test.setTimeout(4 * 60 * 1000)

  const setup = ctl('setup')

  console.log(`[lot6a] setup ${JSON.stringify(setup)}`)
  await loginCompany(page, OWNER, secret(process.env.E2E_OWNER_PW_FILE))

  // 1. two different paid options at the same instant : each fits the limit alone, never both
  const [a, b] = await Promise.all([
    apiRequest(page, { method: 'PUT', path: '/api/modules/workforce_leave/enable' }),
    apiRequest(page, { method: 'PUT', path: '/api/modules/workforce_planning/enable' }),
  ])

  console.log(`[lot6a] concurrent activations ${a.status} ${JSON.stringify(a.json?.reason ?? a.json?.message)} | ${b.status} ${JSON.stringify(b.json?.reason ?? b.json?.message)}`)

  const s1 = ctl('state', setup.marker)

  console.log(`[lot6a] state after activations ${JSON.stringify(s1)}`)
  expect([a.status, b.status].sort()).toEqual([200, 422])
  expect([a.json?.reason, b.json?.reason]).toContain('outstanding_limit')
  expect(s1.active).toHaveLength(1)
  expect(s1.invoices).toHaveLength(1)
  expect(s1.outstanding).toBeLessThanOrEqual(s1.cap)

  // 2. a paid option and an immediate upgrade at the same instant : serialised by the same spend lock, no deadlock,
  //    the upgrade is observed (not blocked before 6b), the option is decided on the outstanding that includes it or not
  const [c, d] = await Promise.all([
    apiRequest(page, { method: 'PUT', path: `/api/modules/${s1.active[0] === 'workforce_leave' ? 'workforce_planning' : 'workforce_leave'}/enable` }),
    apiRequest(page, { method: 'POST', path: '/api/billing/plan-change', body: { idempotency_key: `lot6a-${Date.now()}`, to_plan_key: 'business' } }),
  ])

  const s2 = ctl('state', setup.marker)

  console.log(`[lot6a] activation + upgrade ${c.status} ${JSON.stringify(c.json?.reason ?? c.json?.message)} | ${d.status} ${JSON.stringify(d.json?.message)} ; state ${JSON.stringify(s2)}`)
  expect(c.status).toBe(422)
  expect(c.json?.reason).toBe('outstanding_limit')

  // since Lot 6b step 3 the deferral decision of an immediate upgrade is ENFORCED (no longer only observed) : with the
  // outstanding cap reached it cannot be deferred → 402 payment_required, NOTHING changes (current offer kept)
  expect(d.status).toBe(402)
  expect(d.json?.reason).toBe('payment_required')
  expect(s2.plan).toBe('pro')
  expect(s2.active).toHaveLength(1)
})

test('6a-bis : deux réabonnements simultanés après expiration — un seul abonnement actif, une seule facture de première période', async ({ page }) => {
  test.setTimeout(3 * 60 * 1000)

  const setup = ctl('resub')

  console.log(`[lot6a-bis] setup ${JSON.stringify(setup)}`)
  await loginCompany(page, OWNER, secret(process.env.E2E_OWNER_PW_FILE))

  const [a, b] = await Promise.all([
    apiRequest(page, { method: 'POST', path: '/api/billing/checkout', body: { plan_key: 'pro', billing_interval: 'monthly' } }),
    apiRequest(page, { method: 'POST', path: '/api/billing/checkout', body: { plan_key: 'pro', billing_interval: 'monthly' } }),
  ])

  const s = ctl('resubstate', setup.marker)

  console.log(`[lot6a-bis] checkouts ${a.status} ${JSON.stringify(a.json?.message)} | ${b.status} ${JSON.stringify(b.json?.message)} ; state ${JSON.stringify(s)}`)
  expect([a.status, b.status]).toEqual([200, 200])
  expect(s.current).toHaveLength(1)
  expect(s.current[0].status).toBe('active')
  expect(s.first_invoices).toBe(1)
  expect(s.plan).toBe('pro')
})

test('6b (H) : deux checkouts Stripe TEST simultanés — un seul abonnement en attente de règlement, aucune erreur brute', async ({ page }) => {
  test.setTimeout(3 * 60 * 1000)

  const setup = ctl('resub', 'stripe')

  console.log(`[lot6b-H] setup ${JSON.stringify(setup)}`)
  expect(setup.driver).toBe('stripe')
  await loginCompany(page, OWNER, secret(process.env.E2E_OWNER_PW_FILE))

  const body = { plan_key: 'pro', billing_interval: 'monthly' }

  const [a, b] = await Promise.all([
    apiRequest(page, { method: 'POST', path: '/api/billing/checkout', body }),
    apiRequest(page, { method: 'POST', path: '/api/billing/checkout', body }),
  ])

  const s = ctl('resubstate', setup.marker)

  console.log(`[lot6b-H] checkouts ${a.status} sub=${a.json?.subscription_id} | ${b.status} sub=${b.json?.subscription_id} ; same SetupIntent=${a.json?.client_secret === b.json?.client_secret} ; state ${JSON.stringify(s)}`)
  expect([a.status, b.status]).toEqual([200, 200])
  expect(a.json?.subscription_id).toBe(b.json?.subscription_id)
  expect(a.json?.client_secret).toBe(b.json?.client_secret)
  expect(s.created).toBe(1)
  expect(s.current).toHaveLength(1)
  expect(s.current[0].status).toBe('pending_payment')
  expect(s.first_invoices).toBe(0)
})
