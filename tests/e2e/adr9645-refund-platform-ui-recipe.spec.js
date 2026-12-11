import { execFileSync } from 'node:child_process'
import fs from 'node:fs'
import { expect, test } from '@playwright/test'
import { apiRequest, loginCompany, loginPlatform } from './helpers.js'

// ADR-964 final Billing recipe — R10 (Platform screen) : the refund made by a Platform operator in the Platform
// invoices screen (recipe Platform account of the MARKED clone), against REAL Stripe TEST. Lifts the R10 UI reserve.
const CTL = process.env.E2E_LOT6B_CTL
const OWNER = 'recette-stockage-5bis@recipe.test'
const PLATFORM = 'recette-platform@recipe.test'
const OUT = process.env.E2E_OUT || '/tmp'
const secret = f => fs.readFileSync(f, 'utf8').trim()

const ctl = (...args) => JSON.parse(execFileSync('php', [CTL, ...args], {
  env: { ...process.env, DB_CONNECTION: 'mysql', DB_DATABASE: process.env.E2E_DB_DATABASE }, encoding: 'utf8',
}).trim().split('\n').pop())

test.use({ locale: 'fr-FR' })

async function refundFromScreen(platform, number, euros, reason) {
  await platform.goto(`/platform/billing/invoices?q=${encodeURIComponent(number)}`, { waitUntil: 'networkidle' })

  const row = platform.locator('tr', { hasText: number }).first()

  await expect(row).toBeVisible({ timeout: 15000 })
  await row.locator('button').last().click()
  await platform.getByRole('listitem').filter({ hasText: 'Rembourser…' }).click()

  const dialog = platform.getByRole('dialog')

  await expect(dialog.getByText('Émettre un remboursement')).toBeVisible()
  await dialog.getByLabel(/^Montant/).fill(euros)
  await dialog.getByLabel('Motif interne').fill(reason)
  await platform.screenshot({ path: `${OUT}/r10ui-${euros}-dialog.jpg`, type: 'jpeg', quality: 60, fullPage: true })
  await dialog.getByRole('button', { name: 'Rembourser' }).click()
  await expect(dialog).toBeHidden({ timeout: 30000 })
}

test('R10 écran Platform : remboursement partiel puis du solde depuis la liste des factures Platform → Stripe TEST = remboursements = avoirs = grand livre', async ({ browser }) => {
  test.setTimeout(5 * 60 * 1000)

  const setup = ctl('setup')

  // a real card payment by the company
  const cctx = await browser.newContext({ locale: 'fr-FR' })
  const page = await cctx.newPage()

  await loginCompany(page, OWNER, secret(process.env.E2E_OWNER_PW_FILE))

  const q = (await apiRequest(page, { method: 'GET', path: '/api/modules/quote?keys[]=workforce_leave' })).json
  const id = (await apiRequest(page, { method: 'POST', path: '/api/modules/workforce_leave/settle', body: { quote_hash: q.payment.quote_hash } })).json.intent.id

  expect(ctl('confirm', String(id), 'pm_card_visa').status).toBe('succeeded')
  await apiRequest(page, { method: 'POST', path: `/api/billing/spend-intents/${id}/confirm` })

  const inv = ctl('state', String(id), setup.marker).invoice
  const total = inv.amount
  const cash0 = ctl('refund-state', String(inv.id)).ledger_cash_net

  await cctx.close()
  console.log(`[R10ui] paid ${inv.number} ${total}`)

  // the Platform operator refunds from the screen : 10,00 € then the rest
  const pctx = await browser.newContext({ locale: 'fr-FR' })
  const platform = await pctx.newPage()

  await loginPlatform(platform, PLATFORM, secret(process.env.E2E_PLATFORM_PW_FILE))
  await refundFromScreen(platform, inv.number, '10', 'Recette R10 — geste partiel')
  await expect.poll(() => ctl('refund-state', String(inv.id)).stripe_amount_refunded, { timeout: 60000 }).toBe(1000)

  const rest = ((total - 1000) / 100).toFixed(2)

  await refundFromScreen(platform, inv.number, rest, 'Recette R10 — solde')
  await expect.poll(() => ctl('refund-state', String(inv.id)).stripe_amount_refunded, { timeout: 60000 }).toBe(total)

  const st = ctl('refund-state', String(inv.id))

  console.log(`[R10ui] final ${JSON.stringify(st)}`)
  expect(st.stripe_livemode).toBe(false)
  expect(st.refunds.filter(r => r.status === 'succeeded').map(r => r.amount).sort((a, b) => a - b)).toEqual([1000, total - 1000].sort((a, b) => a - b))
  expect(st.headroom).toBe(0)
  expect(st.ledger_cash_net).toBe(cash0 - total)

  // nothing left : the action is no longer offered
  await platform.goto(`/platform/billing/invoices?q=${encodeURIComponent(inv.number)}`, { waitUntil: 'networkidle' })
  await platform.locator('tr', { hasText: inv.number }).first().locator('button').last().click()
  await expect(platform.getByRole('listitem').filter({ hasText: 'Rembourser…' })).toHaveClass(/v-list-item--disabled/)
  await platform.screenshot({ path: `${OUT}/r10ui-after.jpg`, type: 'jpeg', quality: 60, fullPage: true })
  await pctx.close()
})
