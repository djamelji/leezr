import { execFileSync } from 'node:child_process'
import fs from 'node:fs'
import { expect, test } from '@playwright/test'
import { loginCompany, loginPlatform } from './helpers.js'

// ADR-964 final Billing recipe — R09 : a Platform commercial gesture, made in the Platform screens by a recipe Platform
// account of the MARKED clone, then consumed by the REAL renewal with Stripe TEST. Staged : the period end (time).
const CTL = process.env.E2E_LOT6B_CTL
const OWNER = 'recette-stockage-5bis@recipe.test'
const PLATFORM = 'recette-platform@recipe.test'
const OUT = process.env.E2E_OUT || '/tmp'
const secret = f => fs.readFileSync(f, 'utf8').trim()

const ctl = (...args) => JSON.parse(execFileSync('php', [CTL, ...args], {
  env: { ...process.env, DB_CONNECTION: 'mysql', DB_DATABASE: process.env.E2E_DB_DATABASE }, encoding: 'utf8',
}).trim().split('\n').pop())

test.use({ locale: 'fr-FR' })

test('R09 : geste commercial Platform (crédit 10,00 €) → visible côté Company → consommé par le renouvellement réel : Stripe ne prélève que le reste', async ({ browser }) => {
  test.setTimeout(4 * 60 * 1000)

  const setup = ctl('setup')

  ctl('ui-state', 'reset')

  // 1. Platform : the gesture, from the company's billing tab
  const pctx = await browser.newContext({ locale: 'fr-FR' })
  const platform = await pctx.newPage()

  await loginPlatform(platform, PLATFORM, secret(process.env.E2E_PLATFORM_PW_FILE))
  await platform.goto(`/platform/companies/${setup.company}/billing`, { waitUntil: 'networkidle' })
  await platform.getByRole('button', { name: 'Ajouter' }).first().click()

  const dialog = platform.getByRole('dialog')

  await expect(dialog.getByText('Ajustement du portefeuille')).toBeVisible()
  await dialog.getByLabel('Montant (€)').fill('10')
  await dialog.getByLabel('Motif').fill('Geste commercial recette R09')
  await platform.screenshot({ path: `${OUT}/r09-1-platform-dialog.jpg`, type: 'jpeg', quality: 60, fullPage: true })

  const toastSeen = platform.locator('.v-snackbar').first()

  await dialog.getByRole('button', { name: 'Appliquer' }).dblclick() // a double submit credits once (idempotency key)
  await expect(dialog).toBeHidden({ timeout: 15000 })

  const toastText = await toastSeen.textContent({ timeout: 5000 }).catch(() => '')

  console.log(`[R09] platform toast « ${toastText?.trim()} »`)
  expect(toastText).toMatch(/Crédit de 10,00\s€ appliqué/) // in the operator's language, with the amount
  await platform.screenshot({ path: `${OUT}/r09-2-platform-after.jpg`, type: 'jpeg', quality: 60, fullPage: true })
  let st = ctl('plan-state', setup.marker)

  expect(st.wallet).toBe(1000)
  expect(st.wallet_tx.filter(t => t.type === 'credit' && t.source_type === 'admin_adjustment' && t.amount === 1000)).toHaveLength(1)
  await pctx.close()

  // 2. Company : the credit is visible in its billing summary
  const cctx = await browser.newContext({ locale: 'fr-FR' })
  const company = await cctx.newPage()

  await loginCompany(company, OWNER, secret(process.env.E2E_OWNER_PW_FILE))
  await company.goto('/company/billing/plan', { waitUntil: 'networkidle' })
  await expect(company.locator('[data-test="summary-balance"]')).toContainText('10,00')
  await company.screenshot({ path: `${OUT}/r09-3-company.jpg`, type: 'jpeg', quality: 60, fullPage: true })
  await cctx.close()

  // 3. the real renewal : the wallet pays 10,00 €, Stripe TEST charges only the rest
  try {
    console.log(`[R09] renew ${JSON.stringify(ctl('period-end'))}`)
    await expect.poll(() => ctl('plan-state', setup.marker).invoices.at(-1)?.status, { timeout: 60000 }).toBe('paid')
    st = ctl('plan-state', setup.marker)
    console.log(`[R09] final ${JSON.stringify(st)}`)

    const inv = st.invoices.at(-1)

    expect(inv.amount).toBe(3480)
    expect(inv.wallet_credit_applied).toBe(1000)

    const charged = st.payments.filter(p => p.status === 'succeeded')

    expect(charged).toHaveLength(1)
    expect(charged[0].amount).toBe(2480) // invoice − gesture
    expect(st.wallet).toBe(0)
    expect(st.credit_notes).toBe(0)

    // Platform reads the renewal invoice with its total (34,80 €) and nothing left to pay
    const p2 = await browser.newContext({ locale: 'fr-FR' })
    const pf = await p2.newPage()

    await loginPlatform(pf, PLATFORM, secret(process.env.E2E_PLATFORM_PW_FILE))
    await pf.goto(`/platform/companies/${setup.company}/billing`, { waitUntil: 'networkidle' })

    const row = pf.locator('tr', { hasText: /34,80/ }).first()

    await expect(row).toBeVisible()
    await expect(row).toContainText(/0,00/)
    await row.screenshot({ path: `${OUT}/r09-4-platform-invoice-row.png` })
    await p2.close()
  }
  finally {
    ctl('ui-state', 'reset')
  }
})
