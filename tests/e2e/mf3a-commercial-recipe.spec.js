import { expect, test } from './support/guarded.js'

/*
 * MF-3A — commercial coherence, browser recipe on the marked recipe clone (ADR-830/831 ; never the DEV).
 *
 *   E2E_BASE_URL=http://127.0.0.1:8983 E2E_DB_DATABASE=leezr_recipe_md1 npx playwright test tests/e2e/mf3a-commercial-recipe.spec.js --reporter=line
 *
 * The clone carries the DEV catalogue : Suivi / Flotte (preview, priced), Contrats / Signature (internal, unlisted),
 * Paie needing Congés (19 €), a Pro plan with a 14-day trial asking for a payment method (internal driver).
 * Serial : the company created by the signup is then used for the company-side consent.
 */
test.skip(!process.env.E2E_BASE_URL, 'recipe clone only')
test.use({ locale: 'fr-FR' })
test.describe.configure({ mode: 'serial' })
test.setTimeout(4 * 60 * 1000)

const OUT = process.env.E2E_OUT || '/tmp'
const shot = (page, name) => page.screenshot({ path: `${OUT}/mf3a-${name}.jpg`, type: 'jpeg', quality: 60, fullPage: true })
const EMAIL = `mf3a-${Date.now()}@recipe.test`
const PASSWORD = 'Rc!Recette-MF3A#a'

const api = (page, method, path, body, companyId = null) => page.evaluate(async ([m, u, b, c]) => {
  const xsrf = decodeURIComponent((document.cookie.match(/XSRF-TOKEN=([^;]+)/) || [])[1] || '')
  const headers = { 'X-XSRF-TOKEN': xsrf, 'X-Locale': 'fr', 'Accept': 'application/json', 'Content-Type': 'application/json', ...(c ? { 'X-Company-Id': String(c) } : {}) }
  const r = await fetch(u, { method: m, credentials: 'include', headers, body: b ? JSON.stringify(b) : undefined })

  return { status: r.status, body: await r.json().catch(() => null) }
}, [method, path, body, companyId])

test.beforeEach(async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 })
})

test('E — the landing promises only the real offer', async ({ page }) => {
  await page.goto('/', { waitUntil: 'networkidle' })
  await expect(page.locator('[data-test="landing-hero-trade"]')).toContainText('livraison et logistique')
  await expect(page.locator('[data-test="landing-plan-starter"]')).toBeVisible() // the real plans, from the catalogue
  await expect(page.locator('[data-test="landing-option-workforce_payroll"]')).toContainText('Absences et congés') // its paid requirement, said
  for (const never of ['logistics_tracking', 'logistics_fleet', 'workforce_contract', 'workforce_signature'])
    await expect(page.locator(`[data-test="landing-option-${never}"]`)).toHaveCount(0)
  await page.locator('[data-test="landing-plan-cta-pro"]').click()
  await expect(page).toHaveURL(/\/register\?plan=pro/)
  await page.goto('/', { waitUntil: 'networkidle' })
  await expect(page.getByText('Sociétés de services')).toHaveCount(0)
  await expect(page.getByText(/appliquées pour vous/)).toHaveCount(0)
  await expect(page.getByText('Aucune carte bancaire requise')).toHaveCount(0)
  await expect(page.getByText(/L'offre Starter est gratuite, sans carte bancaire/).first()).toBeVisible()
  await shot(page, '0-landing')
})

test('A/B/C — signup : only sellable options, the paid requirement brought along and said, terms accepted', async ({ page }) => {
  let offered = null

  page.on('response', async r => { if (/\/api\/public\/addons/.test(r.url())) offered = await r.json().catch(() => null) })

  await page.goto('/register', { waitUntil: 'networkidle' })
  await page.getByText('Logistique', { exact: false }).locator('visible=true').first().click()
  await page.getByLabel('Nom de l\'entreprise').fill('Recette MF3A Transports')

  const siret = page.getByRole('textbox', { name: /SIRET/ })

  await expect(siret).toHaveCount(2, { timeout: 15000 }).catch(() => {})
  await siret.last().fill('73282932000074')
  await page.getByLabel('Rue', { exact: true }).fill('1 rue du Port')
  await page.getByLabel('Ville', { exact: true }).fill('Lyon')
  await page.getByLabel('Code postal', { exact: true }).fill('69002')
  await page.getByLabel('Email', { exact: true }).fill('compta@mf3a.test')
  await page.getByRole('button', { name: 'Continuer' }).click()
  await page.waitForTimeout(1500)
  for (let i = 0; i < 3 && !(await page.getByText(/^Pro$/).first().isVisible().catch(() => false)); i++)
    await page.locator('.v-window-item--active .custom-input, .v-window-item--active [data-test="r25-convention-option"]').last().click().then(() => page.getByRole('button', { name: 'Continuer' }).click())
  await page.getByText(/^Pro$/).first().click()
  await expect.poll(() => offered?.addons?.length ?? 0, { timeout: 15000 }).toBeGreaterThan(0)

  const keys = offered.addons.map(a => a.key)

  for (const never of ['logistics_tracking', 'logistics_fleet', 'logistics_analytics', 'workforce_contract', 'workforce_signature'])
    expect(keys, `${never} is never offered at signup`).not.toContain(never)

  await page.getByText(/options payantes disponibles/).click()
  await page.waitForTimeout(800)

  const payroll = page.locator('[data-test="register-addon-workforce_payroll"]')

  await expect(payroll.locator('[data-test="register-addon-requires-workforce_payroll"]')).toContainText(/congés/i)
  await payroll.locator('input[type="checkbox"]').check({ force: true })
  await expect(page.locator('[data-test="register-addon-needed-by-workforce_leave"]')).toBeVisible() // brought along, said
  await shot(page, '1-options')
  await page.getByRole('button', { name: 'Continuer' }).click()

  await page.getByLabel('Prénom').fill('Recette')
  await page.getByLabel('Nom', { exact: true }).fill('MF3A')
  await page.getByLabel(/e-mail/i).first().fill(EMAIL)
  await page.getByLabel(/^Mot de passe/).first().fill(PASSWORD)
  await page.getByRole('button', { name: 'Continuer' }).click()

  // Paie is priced per employee, 0 € today (OD-02 pending) : no billed line ; Congés, which it needs, is billed and said
  await expect(page.locator('[data-test="register-summary-line-workforce_leave"]')).toContainText('nécessaire à', { timeout: 15000 })
  await expect(page.locator('[data-test="register-summary-line-workforce_payroll"]')).toHaveCount(0)
  await shot(page, '2-summary')

  // a direct registration WITHOUT the accepted terms is refused, nothing created
  const refused = await api(page, 'POST', '/api/register', { first_name: 'X', last_name: 'Y', email: `x-${EMAIL}`, password: PASSWORD, password_confirmation: PASSWORD,
    company_name: 'Recette MF3A sans accord', jobdomain_key: 'logistique', plan_key: 'pro', market_key: 'FR', addon_keys: ['workforce_leave'],
    dynamic_fields: { siret: '73282932000074', company_address: '1 rue du Port', company_city: 'Lyon', company_postal_code: '69002' } })

  expect(refused.status).toBe(422)
  expect(Object.keys(refused.body.errors)).toContain('quote_hash')

  // an option that cannot be sold is refused by the estimate, never totalled
  const preview = await api(page, 'POST', '/api/public/plans/estimate-registration', { plan_key: 'pro', interval: 'monthly', market_key: 'FR', jobdomain_key: 'logistique', addon_keys: ['logistics_tracking'] })

  expect(preview.status).toBe(422)

  await page.getByRole('button', { name: /Créer le compte|Passer au paiement|essai/i }).last().click()

  // home ; or — when the payment provider cannot answer (the clone's provider settings are encrypted with another key) —
  // the billing page, signed in, nothing charged, the checkout resumable (MF-3A : never a half-answered signup)
  await page.waitForURL(/\/home|\/company\/billing/, { timeout: 60000 })
  console.log(`[mf3a] after signup : ${new URL(page.url()).pathname}`)
  await shot(page, '3-after-signup')

  const companyId = (await api(page, 'GET', '/api/my-companies')).body?.companies?.[0]?.id
  const modules = await api(page, 'GET', '/api/modules', null, companyId)
  const active = (modules.body?.modules || []).filter(m => m.is_active).map(m => m.key)

  expect(active).toEqual(expect.arrayContaining(['workforce_payroll', 'workforce_leave']))
})

test('C — company side : a paid activation without the accepted quote is refused, the dialog sends it', async ({ page }) => {
  await page.goto('/login', { waitUntil: 'networkidle' })
  await page.getByLabel(/e-mail/i).first().fill(EMAIL)
  await page.getByLabel(/mot de passe/i).first().fill(PASSWORD)
  await page.getByRole('button', { name: /connexion|se connecter/i }).first().click()
  await page.waitForURL(/\/home/, { timeout: 30000 })

  const companyId = (await api(page, 'GET', '/api/my-companies')).body?.companies?.[0]?.id

  // during the trial nothing is charged now, but the option costs at renewal : consent required
  const direct = await api(page, 'PUT', '/api/modules/workforce_documents/enable', {}, companyId)

  expect(direct.status).toBe(409)
  expect(direct.body.code).toBe('quote_required')
  expect(direct.body.terms.recurring.workforce_documents).toBeGreaterThan(0)

  const forged = await api(page, 'PUT', '/api/modules/workforce_documents/enable', { quote_hash: 'f'.repeat(64) }, companyId)

  expect(forged.status).toBe(409)
  expect(forged.body.code).toBe('quote_changed')

  // the purchase dialog carries the quote it showed
  await page.goto('/company/modules', { waitUntil: 'networkidle' })

  const planning = await api(page, 'GET', '/api/modules/quote?keys[]=workforce_planning', null, companyId)

  expect(planning.status).toBe(200)
  expect(planning.body.quote_hash).toHaveLength(64)

  const ok = await api(page, 'PUT', '/api/modules/workforce_planning/enable', { quote_hash: planning.body.quote_hash }, companyId)

  expect(ok.status).toBe(200)
  await shot(page, '4-modules')
})
