import { execFileSync } from 'node:child_process'
import fs from 'node:fs'
import { expect, test } from '@playwright/test'
import { apiRequest, loginCompany, loginPlatform } from './helpers.js'

// ADR-964.5 closure condition — the Platform commercial gestures BEYOND the wallet credit, made in the Platform screens by
// the recipe Platform account of the MARKED clone, against REAL Stripe TEST :
//   1. a credit note (avoir) on a really paid invoice, credited to the company's wallet — double-clicked : issued once ;
//   2. the deferred-payment derogation : a company with no payment method is refused a paid option, Platform grants the
//      derogation (reason, audit), the same activation is then invoiced at term with no charge, Platform withdraws it.
const CTL = process.env.E2E_LOT6B_CTL
const OWNER = 'recette-stockage-5bis@recipe.test'
const PLATFORM = 'recette-platform@recipe.test'
const OUT = process.env.E2E_OUT || '/tmp'
const secret = f => fs.readFileSync(f, 'utf8').trim()

const ctl = (...args) => JSON.parse(execFileSync('php', [CTL, ...args], {
  env: { ...process.env, DB_CONNECTION: 'mysql', DB_DATABASE: process.env.E2E_DB_DATABASE }, encoding: 'utf8',
}).trim().split('\n').pop())

test.use({ locale: 'fr-FR' })

test('Geste commercial Platform : avoir de 10,00 € sur une facture payée, crédité au portefeuille — double-clic = un seul avoir', async ({ browser }) => {
  test.setTimeout(5 * 60 * 1000)

  const setup = ctl('setup')

  ctl('ui-state', 'reset')

  // a real card payment by the company
  const cctx = await browser.newContext({ locale: 'fr-FR' })
  const page = await cctx.newPage()

  await loginCompany(page, OWNER, secret(process.env.E2E_OWNER_PW_FILE))

  const q = (await apiRequest(page, { method: 'GET', path: '/api/modules/quote?keys[]=workforce_leave' })).json
  const id = (await apiRequest(page, { method: 'POST', path: '/api/modules/workforce_leave/settle', body: { quote_hash: q.payment.quote_hash } })).json.intent.id

  expect(ctl('confirm', String(id), 'pm_card_visa').status).toBe('succeeded')
  await apiRequest(page, { method: 'POST', path: `/api/billing/spend-intents/${id}/confirm` })

  const inv = ctl('state', String(id), setup.marker).invoice
  const before = ctl('plan-state', setup.marker)

  await cctx.close()
  console.log(`[avoir] paid ${inv.number} ${inv.amount} wallet ${before.wallet}`)

  const pctx = await browser.newContext({ locale: 'fr-FR' })
  const platform = await pctx.newPage()

  await loginPlatform(platform, PLATFORM, secret(process.env.E2E_PLATFORM_PW_FILE))
  await platform.goto(`/platform/billing/invoices?q=${encodeURIComponent(inv.number)}`, { waitUntil: 'networkidle' })

  const row = platform.locator('tr', { hasText: inv.number }).first()

  await expect(row).toBeVisible({ timeout: 15000 })
  await row.locator('button').last().click()
  await platform.getByRole('listitem').filter({ hasText: 'Émettre un avoir…' }).click()

  const dialog = platform.getByRole('dialog')

  await expect(dialog.getByText('Émettre un avoir').first()).toBeVisible()
  await dialog.getByLabel('Montant (EUR)').fill('10') // euros, like the refund dialog (no longer cents)
  await dialog.getByLabel('Motif').fill('Geste commercial recette — avoir')
  await dialog.getByLabel('Créditer sur le portefeuille de l\'entreprise').check()
  await platform.screenshot({ path: `${OUT}/avoir-1-dialog.jpg`, type: 'jpeg', quality: 60, fullPage: true })
  await dialog.getByRole('button', { name: 'Émettre l\'avoir' }).dblclick() // a double submit issues once (key fixed at opening)
  await expect(dialog).toBeHidden({ timeout: 30000 })
  await platform.screenshot({ path: `${OUT}/avoir-2-after.jpg`, type: 'jpeg', quality: 60, fullPage: true })
  await pctx.close()

  const after = ctl('plan-state', setup.marker)

  console.log(`[avoir] after credit_notes=${after.credit_notes} wallet=${after.wallet}`)
  expect(after.credit_notes - before.credit_notes).toBe(1)
  expect(after.wallet - before.wallet).toBe(1000)
  expect(after.payments.length).toBe(before.payments.length) // no money moved through Stripe
})

test('Dérogation Platform : paiement différé accordé puis retiré — refus sans moyen de paiement, activation facturée à terme sans prélèvement, journalisée', async ({ browser }) => {
  test.setTimeout(5 * 60 * 1000)

  const setup = ctl('setup')

  ctl('ui-state', 'reset')
  ctl('no-card')

  const cctx = await browser.newContext({ locale: 'fr-FR' })
  const company = await cctx.newPage()

  await loginCompany(company, OWNER, secret(process.env.E2E_OWNER_PW_FILE))

  const pctx = await browser.newContext({ locale: 'fr-FR' })
  const platform = await pctx.newPage()

  await loginPlatform(platform, PLATFORM, secret(process.env.E2E_PLATFORM_PW_FILE))

  const toggle = async (reason, title) => {
    await platform.goto(`/platform/companies/${setup.company}/billing`, { waitUntil: 'networkidle' })

    const card = platform.locator('[data-test="company-deferred-payment"]')

    await expect(card).toBeVisible({ timeout: 15000 })
    await card.locator('[data-test="company-deferred-payment-switch"] input').click()

    const dialog = platform.getByRole('dialog')

    await expect(dialog.getByText(title)).toBeVisible()
    await dialog.locator('[data-test="company-deferred-payment-reason"] textarea, [data-test="company-deferred-payment-reason"] input').first().fill(reason)
    await platform.screenshot({ path: `${OUT}/derog-${title.split(' ')[0]}.jpg`, type: 'jpeg', quality: 60, fullPage: true })
    await dialog.locator('[data-test="company-deferred-payment-save"]').click()
    await expect(dialog).toBeHidden({ timeout: 15000 })
  }

  try {
    // 1. without the derogation : refused, nothing invoiced
    const refused = await apiRequest(company, { method: 'PUT', path: '/api/modules/workforce_leave/enable' })

    console.log(`[derog] before ${refused.status} ${JSON.stringify(refused.json).slice(0, 200)}`)
    expect(refused.status).toBe(422)
    expect(ctl('deferred-state', setup.marker).invoices).toHaveLength(0)

    // 2. Platform grants it, with a reason (audited)
    await toggle('Dérogation recette — client historique', 'Autoriser le paiement différé')
    let st = ctl('deferred-state', setup.marker)

    expect(st.company.deferred_payment_allowed).toBe(true)

    // 3. the same activation now goes through : invoiced at term, no charge attempted
    const ok = await apiRequest(company, { method: 'PUT', path: '/api/modules/workforce_leave/enable' })

    expect(ok.status, JSON.stringify(ok.json).slice(0, 300)).toBe(200)
    st = ctl('deferred-state', setup.marker)
    console.log(`[derog] granted ${JSON.stringify(st)}`)
    expect(st.module_active).toBe(true)
    expect(st.invoices).toHaveLength(1)
    expect(st.invoices[0].status).toBe('open')
    expect(st.invoices[0].amount_due).toBeGreaterThan(0)
    expect(st.payments).toBe(0)

    // 4. Platform withdraws it : audited both ways, the open invoice is unchanged
    await toggle('Fin de la dérogation recette', 'Retirer le paiement différé')
    st = ctl('deferred-state', setup.marker)
    console.log(`[derog] withdrawn ${JSON.stringify(st)}`)
    expect(st.company.deferred_payment_allowed).toBe(false)
    expect(st.audit.filter(a => a === 'company.deferred_payment_changed')).toHaveLength(2)
    expect(st.invoices[0].status).toBe('open')
  }
  finally {
    await cctx.close()
    await pctx.close()
    ctl('good-card')
    ctl('ui-state', 'reset')
  }
})
