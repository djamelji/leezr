// ADR-962.51/52 (F2e) — the REAL Company card form, on the Stripe TEST recipe clone (docs/bmad/billing-stripe-recipe-962/RECETTE.md).
// E2 (#109) owes an overdue invoice after refusals. The form shows the exact invoices and amount ; « Régler maintenant » is
// unchecked by default and nothing is charged without it ; when the amount changes between display and confirmation the
// charge is refused, the new amount shown, and only a new confirmation settles it (Stripe TEST, real PaymentIntents).
import { execFileSync } from 'node:child_process'
import { expect, test } from '@playwright/test'
import { FIXTURE_PASSWORD, loginCompany } from './helpers.js'

const DB = process.env.E2E_DB_DATABASE
const COMPANY = Number(process.env.F2E_COMPANY || 109)
const EMAIL = process.env.F2E_EMAIL || 'recette-stripe-e2@leezr.test'
const tinker = (php, extraEnv = {}) => execFileSync('php', ['artisan', 'tinker', `--execute=${php}`], { env: { ...process.env, DB_DATABASE: DB, ...extraEnv }, encoding: 'utf8' }).trim().split('\n').pop()
const sql = q => execFileSync('mysql', ['-uroot', DB, '-N', '-e', q], { encoding: 'utf8' }).trim()

test.describe.configure({ mode: 'serial' })
test.skip(!DB || !/^leezr_(audit|clone|recipe)/.test(DB), 'needs a marked recipe clone')

const shot = (page, name) => page.screenshot({ path: `docs/bmad/billing-stripe-recipe-962/${name}.png`, fullPage: false })
const payments = () => Number(sql(`select count(*) from payments where company_id=${COMPANY}`))
const owed = () => Number(sql(`select ifnull(sum(amount_due),0) from invoices where company_id=${COMPANY} and status in ('open','overdue') and amount_due>0`))

test.beforeAll(() => {
  tinker(`\\App\\Core\\Models\\User::where('email','${EMAIL}')->update(['password'=>\\Illuminate\\Support\\Facades\\Hash::make(getenv('RECIPE_PW'))]); echo 1;`, { RECIPE_PW: FIXTURE_PASSWORD })
})

const openCardForm = async page => {
  await page.goto('/company/billing/payment-methods', { waitUntil: 'load' })
  await page.waitForLoadState('networkidle')
  // empty state : a button ; with saved methods : the dashed « add another » tile
  await page.getByText(/Ajouter un (autre )?moyen de paiement|Add (another )?payment method/).first().click()
  await page.getByRole('button', { name: /^Carte$|^Card$/ }).click()
  const consent = page.locator('[data-test="billing-outstanding-consent"]')
  await expect(consent).toBeVisible({ timeout: 20000 })

  return consent
}

const typeCard = async (page, number) => {
  const frame = page.frameLocator('iframe[name^="__privateStripeFrame"]').first()
  await frame.locator('[name="cardnumber"]').fill(number)
  await frame.locator('[name="exp-date"]').fill('12 / 34')
  await frame.locator('[name="cvc"]').fill('123')
}

const save = async page => {
  const [resp] = await Promise.all([
    page.waitForResponse(r => r.url().includes('/api/billing/confirm-setup-intent'), { timeout: 60000 }),
    page.getByRole('button', { name: /Enregistrer la carte|Save card/ }).click(),
  ])

  return resp.json()
}

test('the form shows what is owed and charges nothing without consent', async ({ page }) => {
  test.setTimeout(240000)
  const before = payments()
  const due = owed()
  expect(due).toBeGreaterThan(0)
  await loginCompany(page, EMAIL, FIXTURE_PASSWORD)

  const consent = await openCardForm(page)
  await expect(consent).toContainText(/34,80|34\.80/)
  await expect(consent).toContainText(/INV-/)
  await expect(consent.locator('input[type="checkbox"]')).not.toBeChecked()
  await shot(page, 'f2e-1-consent-shown')

  await typeCard(page, '4242424242424242')
  const r = await save(page)
  expect(r.settlement).toBeNull()
  await page.waitForTimeout(4000)
  expect(payments()).toBe(before)
  expect(owed()).toBe(due)
})

test('a changed amount is refused, refreshed, and settled only after a new confirmation', async ({ page }) => {
  test.setTimeout(300000)
  await loginCompany(page, EMAIL, FIXTURE_PASSWORD)
  const consent = await openCardForm(page)
  const shown = owed()
  await consent.locator('input[type="checkbox"]').check()

  // meanwhile a new invoice is issued (a 5 € add-on) : the amount the customer saw is no longer the amount due
  tinker(`$c = \\App\\Core\\Models\\Company::find(${COMPANY}); $d = \\App\\Core\\Billing\\InvoiceIssuer::createDraft($c, null); \\App\\Core\\Billing\\InvoiceIssuer::addLine($d, 'addon', 'Recette F2e — module complémentaire', 500); \\App\\Core\\Billing\\InvoiceIssuer::finalize($d); echo 1;`)
  const now = owed()
  expect(now).toBeGreaterThan(shown)
  const before = payments()

  await typeCard(page, '4000056655665556') // another test card (a card already saved is a duplicate, never a settlement)
  const r = await save(page)
  expect(r.settlement.status).toBe('amount_changed')
  await page.waitForTimeout(3000)
  expect(payments()).toBe(before)

  const again = page.locator('[data-test="billing-outstanding-reconfirm"]')
  await expect(again).toBeVisible()
  await expect(again).toContainText(new Intl.NumberFormat('fr-FR', { minimumFractionDigits: 2 }).format(now / 100))
  await shot(page, 'f2e-2-amount-changed')

  const [resp] = await Promise.all([
    page.waitForResponse(x => x.url().includes('/api/billing/settle-outstanding'), { timeout: 60000 }),
    again.locator('[data-test="billing-outstanding-reconfirm-btn"]').click(),
  ])
  expect((await resp.json()).settlement.status).toBe('queued')
  await expect(again).toBeHidden()

  // Stripe TEST charges, the webhook settles
  await expect.poll(owed, { timeout: 90000, intervals: [3000] }).toBe(0)
  await shot(page, 'f2e-3-settled')
})
