import { execFileSync } from 'node:child_process'
import fs from 'node:fs'
import { expect, test } from '@playwright/test'
import { apiRequest, loginCompany } from './helpers.js'

// ADR-964 final Billing recipe — R12 : a PAID monthly subscription is cancelled by the company (real UI action), keeps its
// rights until the term, then the real renewal job (billing:renew) ends it at the term : no new invoice, no new charge.
// MARKED clone only ; the driver moves the period end to « now » (time is the only staged step).
const CTL = process.env.E2E_LOT6B_CTL
const OWNER = 'recette-stockage-5bis@recipe.test'
const secret = f => fs.readFileSync(f, 'utf8').trim()

const ctl = (...args) => JSON.parse(execFileSync('php', [CTL, ...args], {
  env: { ...process.env, DB_CONNECTION: 'mysql', DB_DATABASE: process.env.E2E_DB_DATABASE }, encoding: 'utf8',
}).trim().split('\n').pop())

test('R12 : résiliation d\'un abonnement payé — droits conservés jusqu\'au terme, fin au terme sans facture ni prélèvement', async ({ page }) => {
  test.setTimeout(4 * 60 * 1000)

  const setup = ctl('setup')

  ctl('ui-state', 'reset')
  await loginCompany(page, OWNER, secret(process.env.E2E_OWNER_PW_FILE))

  // a paid module, bought by card, so that the end of the contract has something to take away
  const q = (await apiRequest(page, { method: 'GET', path: '/api/modules/quote?keys[]=workforce_leave' })).json
  const id = (await apiRequest(page, { method: 'POST', path: '/api/modules/workforce_leave/settle', body: { quote_hash: q.payment.quote_hash } })).json.intent.id

  expect(ctl('confirm', String(id), 'pm_card_visa').status).toBe('succeeded')
  await apiRequest(page, { method: 'POST', path: `/api/billing/spend-intents/${id}/confirm` })

  const before = ctl('sub-life', '0', setup.marker)
  const subId = before.current.id

  console.log(`[R12] before ${JSON.stringify(before)}`)
  expect(before.active_modules).toContain('workforce_leave')

  // the company cancels from « Données et fin de contrat » (real screen)
  await page.goto('/company/billing/closure', { waitUntil: 'networkidle' })

  const cancel = await apiRequest(page, { method: 'PUT', path: '/api/billing/subscription/cancel', body: { idempotency_key: `r12-${Date.now()}` } })

  console.log(`[R12] cancel ${cancel.status} ${JSON.stringify(cancel.json)}`)
  expect(cancel.status).toBeLessThan(300)
  expect(cancel.json.timing).toBe('end_of_period')

  // rights kept until the term
  const during = ctl('sub-life', String(subId), setup.marker)

  console.log(`[R12] during ${JSON.stringify(during)}`)
  expect(during.sub.status).toBe('active')
  expect(during.sub.cancel_at_period_end).toBe(true)
  expect(during.active_modules).toContain('workforce_leave')
  await page.goto('/company/billing/plan', { waitUntil: 'networkidle' })
  await expect(page.locator('[data-test="summary-ends"]')).toBeVisible({ timeout: 20000 })

  const invoicesBefore = during.invoices_since
  const paymentsBefore = during.payments_since

  // the term : the real renewal job ends it
  console.log(`[R12] renew ${JSON.stringify(ctl('period-end'))}`)

  const after = ctl('sub-life', String(subId), setup.marker)

  console.log(`[R12] after ${JSON.stringify(after)}`)
  expect(after.sub.status).toBe('cancelled')
  expect(after.sub.is_current).toBeNull()
  expect(after.invoices_since).toBe(invoicesBefore)
  expect(after.payments_since).toBe(paymentsBefore)
  expect(after.active_addons).not.toContain('workforce_leave')

  // after the term : restricted access (ADR-571 / ADR-845) — reads, billing and the data export stay, business writes refused
  const write = await apiRequest(page, { method: 'POST', path: '/api/shipments', body: {} })
  const read = await apiRequest(page, { method: 'GET', path: '/api/billing/overview' })
  const exports = await apiRequest(page, { method: 'GET', path: '/api/company/lifecycle' })

  console.log(`[R12] after term : write ${write.status} | billing read ${read.status} | lifecycle ${exports.status} ${exports.json?.state ?? exports.json?.lifecycle?.state ?? ''}`)
  expect(write.status).toBe(402)
  expect(read.status).toBe(200)
  expect(exports.status).toBe(200)

})
