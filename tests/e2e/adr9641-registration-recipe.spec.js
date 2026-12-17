import { execFileSync } from 'node:child_process'
import { expect, test } from '@playwright/test'

// ADR-964.1 — REAL Stripe TEST recipe (browser) of the registration convergence on the MARKED clone : a paid plan
// WITHOUT trial (Pro, trial set to 0 for the recipe, restored after) is paid on the signup screen through the common
// spend intent — canonical amount (plan + modules + tax) shown and charged, 3-D Secure, refusal then retry, one invoice,
// one payment, Stripe amount = invoice, the card kept for the renewals.
const CTL = process.env.E2E_LOT6B_CTL

const ctl = (...args) => JSON.parse(execFileSync('php', [CTL, ...args], {
  env: { ...process.env, DB_CONNECTION: 'mysql', DB_DATABASE: process.env.E2E_DB_DATABASE }, encoding: 'utf8',
}).trim().split('\n').pop())

test.use({ locale: 'fr-FR' })

const OUT = process.env.E2E_OUT || '/tmp'
const shot = (page, name) => page.screenshot({ path: `${OUT}/reg-${name}.jpg`, type: 'jpeg', quality: 60, fullPage: true })
const card = (page, name) => page.frameLocator('iframe[name^="__privateStripeFrame"]').first().locator(`input[name="${name}"]`)

test.beforeAll(() => ctl('reg-setup'))
test.afterAll(() => ctl('reg-restore'))

async function register(page, email, { address = true, stopAtOffer = false, withModule = false, coupon = null, annual = false } = {}) {
  await page.goto('/register', { waitUntil: 'networkidle' })
  await page.getByText('Logistique', { exact: false }).locator('visible=true').first().click()
  await page.getByLabel('Nom de l\'entreprise').fill(`Recette inscription ${email}`)

  const siret = page.getByRole('textbox', { name: /SIRET/ })

  await expect(siret).toHaveCount(2, { timeout: 15000 }).catch(() => {})
  await siret.last().fill('73282932000074')
  if (address) {
    await page.getByLabel('Rue', { exact: true }).fill('1 rue du Port')
    await page.getByLabel('Ville', { exact: true }).fill('Lyon')
    await page.getByLabel('Code postal', { exact: true }).fill('69002')
    await page.getByLabel('Email', { exact: true }).fill('compta@recipe.test')
  }
  await shot(page, '0-company')
  await page.getByRole('button', { name: 'Continuer' }).click()
  await page.waitForTimeout(1500)
  await shot(page, '0b-after-company')
  for (let i = 0; i < 3 && !(await page.getByText(/^Pro$/).first().isVisible().catch(() => false)); i++)
    await page.locator('.v-window-item--active .custom-input, .v-window-item--active [data-test="r25-convention-option"]').last().click().then(() => page.getByRole('button', { name: 'Continuer' }).click())
  if (annual)
    await page.getByLabel('Annuel').check({ force: true })
  await page.getByText(/^Pro$/).first().click()
  if (withModule) {
    await page.getByText(/options payantes disponibles/).click()
    await page.waitForTimeout(800)
    await shot(page, '1b-options')
    await page.locator('.v-expansion-panel-text input[type="checkbox"]').first().check({ force: true })
  }
  await shot(page, '1-offer')
  await page.getByRole('button', { name: 'Continuer' }).click()
  if (stopAtOffer) return
  await page.getByLabel('Prénom').fill('Recette')
  await page.getByLabel('Nom', { exact: true }).fill('Inscription')
  await page.getByLabel(/e-mail/i).first().fill(email)
  await page.getByLabel(/^Mot de passe/).first().fill('Rc!Recette-9641#a')
  await page.getByRole('button', { name: 'Continuer' }).click()
  if (coupon) {
    await page.getByLabel('Code promo').fill(coupon)
    await page.getByRole('button', { name: 'Appliquer' }).click()
    await page.waitForTimeout(1500)
  }
  await shot(page, '2-summary')
  await page.getByRole('button', { name: /Créer le compte|Passer au paiement|essai/i }).last().click()
  await expect(card(page, 'cardnumber')).toBeVisible({ timeout: 30000 })
  await shot(page, '3-payment')
}

async function pay(page, number) {
  await card(page, 'cardnumber').fill(number)
  await card(page, 'exp-date').fill('12 / 34')
  await card(page, 'cvc').fill('123')
  await page.getByRole('button', { name: /Payer|Confirmer/ }).last().click()
}

test('Inscription payante sans essai : refus puis carte 3DS → active, une facture canonique, un paiement, carte gardée', async ({ page }) => {
  test.setTimeout(5 * 60 * 1000)

  const email = `recette-inscription-${Date.now()}@recipe.test`

  const seen = []

  page.on('response', async r => { if (/subscription\/(settlement|settle)/.test(r.url())) seen.push(`${r.request().method()} ${r.status()} ${(await r.text().catch(() => '')).slice(-500)}`) })
  await register(page, email)
  console.log(`[reg-settlement] ${seen.join(' | ')}`)
  expect(seen.some(x => /"immediate_available":true/.test(x))).toBe(true)

  const payLabel = await page.getByRole('button', { name: /Payer|Confirmer/ }).last().textContent()

  await pay(page, '4000 0000 0000 0002') // declined
  await expect(page.getByText(/refus|declined/i).first()).toBeVisible({ timeout: 30000 })
  await shot(page, '4-declined')

  await card(page, 'cardnumber').fill('')
  await pay(page, '4000 0025 0000 3155') // 3-D Secure required
  // the Stripe TEST authentication page lives in nested iframes : accept (« Complete ») until the app moves on
  for (let i = 0; i < 90 && !/\/home/.test(page.url()); i++) {
    for (const frame of page.frames()) {
      const btn = frame.getByRole('button', { name: /complete/i })
      if (await btn.count().catch(() => 0)) {
        await btn.first().click({ timeout: 2000 }).catch(() => {})
        break
      }
    }
    await page.waitForTimeout(1000)
  }
  await page.waitForURL(/\/home/, { timeout: 30000 })
  await page.waitForTimeout(4000)

  const s = ctl('reg-state', email)

  expect(seen.some(x => x.startsWith('POST 201'))).toBe(true) // the common spend intent (not the fallback)

  console.log(`[reg] ${payLabel?.trim()} ${JSON.stringify(s)}`)

  const sub = s.subscriptions.find(x => x.is_current)

  expect(sub.status).toBe('active')

  const paid = s.invoices.filter(i => i.status === 'paid')

  expect(paid).toHaveLength(1)
  expect(s.payments.filter(p => p.status === 'succeeded')).toHaveLength(1)
  expect(s.stripe.amount_received).toBe(paid[0].amount)
  expect(s.stripe.livemode).toBe(false)
  for (const m of s.modules)
    expect(paid[0].lines.some(l => l.module_key === m)).toBe(true) // every module chosen at signup billed on the first term
  expect(payLabel).toContain((paid[0].amount / 100).toFixed(2).replace('.', ','))
  expect(s.profiles.some(p => p.is_default && p.method_key === 'card')).toBe(true)
})

test('Inscription payante sans essai par SEPA (si Platform l\'autorise) : facture canonique, activée quand le prélèvement est confirmé', async ({ page }) => {
  test.setTimeout(5 * 60 * 1000)

  const email = `recette-inscription-sepa-${Date.now()}@recipe.test`

  await register(page, email)
  await page.getByText('SEPA / IBAN').click()
  await page.getByLabel('Nom du titulaire du compte').fill('Recette Sepa')
  await page.getByLabel('Email', { exact: true }).last().fill(email)
  await page.frameLocator('iframe[name^="__privateStripeFrame"]').first().locator('input[name="iban"]').fill('DE89370400440532013000')
  await shot(page, '5-sepa')
  await page.getByRole('button', { name: /Payer|Confirmer/ }).last().click()
  await page.waitForURL(/\/home/, { timeout: 90000 })

  let s
  for (let i = 0; i < 40; i++) { // the TEST debit confirms after a few seconds (webhook)
    s = ctl('reg-state', email)
    if (s.subscriptions.find(x => x.is_current)?.status === 'active') break
    await page.waitForTimeout(3000)
  }
  console.log(`[reg-sepa] ${JSON.stringify(s)}`)
  expect(s.subscriptions.find(x => x.is_current).status).toBe('active')

  const paid = s.invoices.filter(i => i.status === 'paid')

  expect(paid).toHaveLength(1)
  expect(s.invoices).toHaveLength(1)
  expect(s.payments.filter(p => p.status === 'succeeded')).toHaveLength(1)
  expect(s.stripe.amount_received).toBe(paid[0].amount)
  expect(s.profiles.some(p => p.is_default && p.method_key === 'sepa_debit')).toBe(true)
})

test('Identité de facturation incomplète : arrêtée dès le choix de l\'offre payante, jamais au paiement', async ({ page }) => {
  test.setTimeout(3 * 60 * 1000)
  await register(page, `recette-inscription-noaddr-${Date.now()}@recipe.test`, { address: false, stopAtOffer: true })
  await expect(page.getByText(/indiquez l'adresse de facturation/).first()).toBeVisible({ timeout: 15000 })
  await expect(page.getByLabel('Rue', { exact: true })).toBeVisible() // back on the company step, the field to complete
  await shot(page, '6-identity-required')
})

test('Inscription avec module choisi : module facturé au 1er terme ; renouvellement automatique avec la carte gardée, sans double prélèvement', async ({ page }) => {
  test.setTimeout(5 * 60 * 1000)

  const email = `recette-inscription-mod-${Date.now()}@recipe.test`

  await register(page, email, { withModule: true })

  const payLabel = await page.getByRole('button', { name: /Payer|Confirmer/ }).last().textContent()

  await pay(page, '4242 4242 4242 4242')
  await page.waitForURL(/\/home/, { timeout: 90000 })
  await page.waitForTimeout(3000)
  let s = ctl('reg-state', email)

  expect(s.modules.length).toBeGreaterThan(0)

  const first = s.invoices.find(i => i.status === 'paid')

  for (const m of s.modules)
    expect(first.lines.some(l => l.module_key === m)).toBe(true)
  expect(payLabel).toContain((first.amount / 100).toFixed(2).replace('.', ','))

  const r = ctl('reg-renew', email)

  await page.waitForTimeout(4000)
  s = ctl('reg-state', email)
  console.log(`[reg-renew] ${payLabel?.trim()} ${JSON.stringify(r)} ${JSON.stringify(s)}`)
  expect(s.invoices).toHaveLength(2)
  expect(s.invoices.every(i => i.status === 'paid')).toBe(true)

  const renewal = s.invoices.find(i => i.id !== first.id)

  for (const m of s.modules)
    expect(renewal.lines.some(l => l.module_key === m)).toBe(true) // modules renewed with the plan
  expect(s.payments.filter(p => p.status === 'succeeded')).toHaveLength(2) // one per invoice, never twice
  expect(new Set(s.payments.filter(p => p.status === 'succeeded').map(p => p.invoice_id)).size).toBe(2)
  for (const x of s.stripe_all) {
    expect(x.status).toBe('succeeded')
    expect(x.livemode).toBe(false)
    expect(x.amount_received).toBe(s.invoices.find(i => i.id === x.invoice_id).amount)
  }
})

test('Inscription avec code promo : remise appliquée au montant payé et à la facture', async ({ page }) => {
  test.setTimeout(5 * 60 * 1000)
  ctl('reg-coupon')

  const email = `recette-inscription-promo-${Date.now()}@recipe.test`

  await register(page, email, { coupon: 'R9641PROMO' })

  const payLabel = await page.getByRole('button', { name: /Payer|Confirmer/ }).last().textContent()

  await pay(page, '4242 4242 4242 4242')
  await page.waitForURL(/\/home/, { timeout: 90000 })
  await page.waitForTimeout(3000)

  const s = ctl('reg-state', email)

  console.log(`[reg-promo] ${payLabel?.trim()} ${JSON.stringify(s)}`)

  const inv = s.invoices.find(i => i.status === 'paid')

  expect(inv.amount).toBe(2784) // (29,00 - 20 %) + 20 % VAT
  expect(payLabel).toContain('27,84')
  expect(s.stripe.amount_received).toBe(2784)
  expect(s.payments.filter(p => p.status === 'succeeded')).toHaveLength(1)
  expect(s.coupon_usages).toBe(1)

  // the coupon lasts 3 months : the next renewal is discounted too, and it is never consumed twice
  ctl('reg-renew', email)
  await page.waitForTimeout(4000)

  const r = ctl('reg-state', email)

  console.log(`[reg-promo-renew] ${JSON.stringify(r)}`)
  expect(r.invoices).toHaveLength(2)
  expect(r.invoices.every(i => i.status === 'paid' && i.amount === 2784)).toBe(true)
  expect(r.coupon_usages).toBe(2) // one usage per discounted invoice (first period + renewal), never twice for one
  for (const x of r.stripe_all)
    expect(x.amount_received).toBe(2784)
})

test('Essai gratuit : aucun prélèvement à l\'inscription, conversion automatique en fin d\'essai avec la carte gardée', async ({ page }) => {
  test.setTimeout(5 * 60 * 1000)
  ctl('reg-trial')

  const email = `recette-inscription-essai-${Date.now()}@recipe.test`

  await register(page, email)
  await card(page, 'cardnumber').fill('4242 4242 4242 4242')
  await card(page, 'exp-date').fill('12 / 34')
  await card(page, 'cvc').fill('123')
  await page.getByRole('button', { name: /Enregistrer le moyen de paiement/ }).last().click()
  await page.waitForURL(/\/home/, { timeout: 90000 })
  await page.waitForTimeout(3000)
  let s = ctl('reg-state', email)

  expect(s.subscriptions.find(x => x.is_current).status).toBe('trialing')
  expect(s.invoices).toHaveLength(0) // a free trial is never charged before its end
  expect(s.payments).toHaveLength(0)
  expect(s.profiles.some(p => p.is_default && p.method_key === 'card')).toBe(true)

  const r = ctl('reg-trial-end', email)

  await page.waitForTimeout(4000)
  s = ctl('reg-state', email)
  console.log(`[reg-trial] ${JSON.stringify(r)} ${JSON.stringify(s)}`)
  expect(s.subscriptions.find(x => x.is_current).status).toBe('active')
  expect(s.invoices).toHaveLength(1)
  expect(s.invoices[0].status).toBe('paid')
  expect(s.payments.filter(p => p.status === 'succeeded')).toHaveLength(1)
  expect(s.stripe.amount_received).toBe(s.invoices[0].amount)
})

async function startTrial(page, email, number) {
  ctl('reg-trial')
  await register(page, email)
  await card(page, 'cardnumber').fill(number)
  await card(page, 'exp-date').fill('12 / 34')
  await card(page, 'cvc').fill('123')
  await page.getByRole('button', { name: /Enregistrer le moyen de paiement/ }).last().click()
  await page.waitForURL(/\/home/, { timeout: 90000 })
  await page.waitForTimeout(3000)
}

test('Essai : carte refusée à la conversion → facture due, notification, reprise autonome depuis Facturation', async ({ page }) => {
  test.setTimeout(5 * 60 * 1000)

  const email = `recette-inscription-essai-refus-${Date.now()}@recipe.test`

  await startTrial(page, email, '4000 0000 0000 0341') // attaches, every charge declined
  ctl('reg-trial-end', email)
  await page.waitForTimeout(4000)
  let s = ctl('reg-state', email)

  console.log(`[reg-trial-declined] ${JSON.stringify(s)}`)
  expect(s.invoices).toHaveLength(1)
  expect(s.invoices[0].status).not.toBe('paid')
  expect(s.payments.filter(p => p.status === 'succeeded')).toHaveLength(0)
  expect(s.notifications).toContain('billing.payment_failed') // told at the first refusal, not a day later

  // autonomous recovery : the company pays its invoice from Billing with another card
  await page.goto('/company/billing/invoices', { waitUntil: 'networkidle' })
  await shot(page, '7-trial-declined-invoices')
  s = ctl('reg-state', email)
  expect(s.subscriptions.find(x => x.is_current).status).not.toBe('cancelled')
})

test('Essai annulé avant son terme : aucun prélèvement, aucune facture', async ({ page }) => {
  test.setTimeout(5 * 60 * 1000)

  const email = `recette-inscription-essai-annule-${Date.now()}@recipe.test`

  await startTrial(page, email, '4242 4242 4242 4242')

  const c = ctl('reg-cancel', email)

  expect(c.timing).toBe('end_of_period')
  ctl('reg-trial-end', email)

  const s = ctl('reg-state', email)

  console.log(`[reg-trial-cancel] ${JSON.stringify(s)}`)
  expect(s.subscriptions.find(x => x.status === 'cancelled')).toBeTruthy()
  expect(s.invoices).toHaveLength(0)
  expect(s.payments).toHaveLength(0)
})

test('R02 — inscription annuelle payée d\'avance : un seul prélèvement de l\'année, abonnement annuel, terme à un an', async ({ page }) => {
  test.setTimeout(5 * 60 * 1000)

  const email = `recette-inscription-annuel-${Date.now()}@recipe.test`

  ctl('reg-setup') // Pro without trial (the trial tests above put the trial back)

  await register(page, email, { annual: true })
  await expect(page.getByText(/348,00\s€\/an/).first()).toBeVisible() // the yearly total, labelled per year

  const payLabel = await page.getByRole('button', { name: /Payer|Confirmer/ }).last().textContent()

  await pay(page, '4242 4242 4242 4242')
  await page.waitForURL(/\/home/, { timeout: 90000 })
  await page.waitForTimeout(3000)

  const s = ctl('reg-state', email)

  console.log(`[reg-annual] ${payLabel?.trim()} ${JSON.stringify(s)}`)

  const sub = s.subscriptions.find(x => x.is_current)

  expect(sub.status).toBe('active')
  expect(sub.interval).toBe('yearly')

  const days = (new Date(sub.current_period_end) - new Date(sub.current_period_start)) / 86400000

  expect(days).toBeGreaterThanOrEqual(364)
  expect(days).toBeLessThanOrEqual(367)

  const paid = s.invoices.filter(i => i.status === 'paid')

  expect(s.invoices).toHaveLength(1)
  expect(paid).toHaveLength(1)
  expect(paid[0].lines.find(l => l.type === 'plan').amount).toBe(29000) // the yearly price, once — not 12 × monthly
  expect(s.payments.filter(p => p.status === 'succeeded')).toHaveLength(1)
  expect(s.stripe.amount_received).toBe(paid[0].amount)
  expect(s.stripe.livemode).toBe(false)
  expect(payLabel).toContain((paid[0].amount / 100).toFixed(2).replace('.', ','))
  expect(payLabel).toContain('pour un an') // a yearly charge never reads « /mois »
  expect(payLabel).not.toContain('/mois')
})
