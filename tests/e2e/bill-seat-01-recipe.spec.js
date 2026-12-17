import { execFileSync } from 'node:child_process'
import { expect, expectRefused, test } from './support/guarded.js'
import { apiRequest, loginCompany } from './helpers.js'
import { recipeEval } from './recipe.js'
import { REF } from './recipe-refs.js'

/*
 * BILL-SEAT-01 — per-seat billing (Workforce « employees » metric), browser + MySQL recipe on the marked reference clone
 * (scripts/recipe/reference-env.sh ; ADR-830/831 : never the DEV, never PROD). DECISIONS.md D1, Q7, Q8 ; plan §2.5.
 *
 *   E2E_BASE_URL=http://127.0.0.1:<port> E2E_DB_DATABASE=leezr_recipe_<name> AUDIT_PASSWORD_FILE=<file> \
 *     pnpm exec playwright test tests/e2e/bill-seat-01-recipe.spec.js --workers=1
 *
 * Company : « Transports Fictifs 59 » (REF.company.p59 : Pro, active monthly subscription, no payment method, owner
 * owner59@leezr.test, plain member recipient59@leezr.test without any permission). Pro terms of `workforce` : 15
 * employees included, then 2 € per employee per month.
 *
 * Serial and re-runnable : the first test resets the `workforce` add-on of that company (e2e:reset-module-addon : add-on
 * row, activation reasons, enabled flag) and removes the employee files this spec created on an earlier run (last name
 * « BS1 Recette »). Invoices of earlier runs stay ; every invoice assertion counts the difference.
 */
test.skip(!process.env.E2E_BASE_URL, 'recipe clone only')
test.use({ locale: 'fr-FR' })
test.describe.configure({ mode: 'serial' })
test.setTimeout(4 * 60 * 1000)

const REPO = new URL('../..', import.meta.url).pathname
const OUT = process.env.E2E_OUT || 'test-results'
const shot = (page, name) => page.screenshot({ path: `${OUT}/bill-seat-01-${name}.jpg`, type: 'jpeg', quality: 60, fullPage: true })
const OWNER = 'owner59@leezr.test'
const MEMBER = 'recipient59@leezr.test'
const MARK = 'BS1 Recette'
const INCLUDED = 15
const UNIT_CENTS = 200
const TARGET = 17 // two employees above the included seats

/** PHP on the marked clone (e2e:php refuses any other base) ; the script prints one JSON line */
const php = code => JSON.parse(recipeEval(`use Illuminate\\Support\\Facades\\DB;\n${code}`))
const company = () => REF.company.p59

const addonRow = () => php(`echo json_encode(DB::table('company_addon_subscriptions')->where('company_id', ${company()})->where('module_key', 'workforce')
  ->whereNull('deactivated_at')->get(['id', 'amount_cents', 'pricing_model', 'pricing_metric', 'included_quantity', 'unit_amount_cents', 'billed_quantity', 'billed_period_start']));`)

const seatInvoices = () => php(`echo json_encode(DB::table('invoices as i')->join('invoice_lines as l', 'l.invoice_id', '=', 'i.id')
  ->where('i.company_id', ${company()})->where('l.module_key', 'workforce')->orderBy('i.id')
  ->get(['i.id', 'i.number', 'i.status', 'i.parent_invoice_id', 'i.amount', 'l.type', 'l.quantity', 'l.unit_amount', 'l.amount as line_amount', 'l.metadata']));`)

const counted = () => php(`echo json_encode(\\App\\Core\\Billing\\Metrics\\BusinessMetricRegistry::count(\\App\\Core\\Models\\Company::find(${company()}), 'employees', \\Carbon\\CarbonImmutable::now())?->quantity);`)

/** `php artisan billing:seat-recount` on the clone : the identity is proven first through the guarded e2e:php */
function recount() {
  const db = php('echo json_encode([DB::getDatabaseName(), DB::table(\'_recipe_clone_identity\')->value(\'database_name\')]);')

  expect(db[0], 'recount only on the marked clone').toBe(process.env.E2E_DB_DATABASE)
  expect(db[1]).toBe(db[0])

  return execFileSync('php', ['artisan', 'billing:seat-recount', `--company=${company()}`], { cwd: REPO, encoding: 'utf8' }).trim()
}

test('1 — signup : the per-seat terms are on the summary, no per-seat module is started free', async ({ page, request }) => {
  // what the company would be started with (free) on Pro for Logistique : never a per-seat module
  const preview = await request.get('/api/public/plans/preview?jobdomain=logistique&plan=pro')

  expect(preview.status()).toBe(200)

  const started = (await preview.json()).modules.map(m => m.key)

  for (const perSeat of ['workforce', 'workforce_payroll', 'logistics_fleet'])
    expect(started, `${perSeat} is never started free`).not.toContain(perSeat)

  // offered as options with their terms ; Fleet (metric nobody counts) is not offered
  const addons = await (await request.get('/api/public/addons?jobdomain=logistique&plan=pro')).json()
  const workforce = addons.addons.find(a => a.key === 'workforce')

  expect(workforce, 'workforce is an option').toBeTruthy()
  expect(workforce.seat_pricing).toEqual({ included: INCLUDED, then_cents: UNIT_CENTS })
  expect(addons.addons.map(a => a.key)).not.toContain('logistics_fleet')

  // the estimate carries the terms, and they are in the accepted fingerprint
  const estimate = body => request.post('/api/public/plans/estimate-registration', { data: { plan_key: 'pro', interval: 'monthly', market_key: 'FR', jobdomain_key: 'logistique', ...body } })
  const withSeat = await (await estimate({ addon_keys: ['workforce'] })).json()
  const without = await (await estimate({ addon_keys: [] })).json()

  expect(withSeat.seat_terms).toEqual({ workforce: { metric: 'employees', included: INCLUDED, unit_cents: UNIT_CENTS } })
  expect(withSeat.quote_hash).not.toBe(without.quote_hash)

  // the browser journey : Logistique → company → Pro → option « RH & Effectifs » → account → summary
  await page.setViewportSize({ width: 1440, height: 900 })
  await page.goto('/register', { waitUntil: 'networkidle' })
  await page.getByText('Logistique', { exact: false }).locator('visible=true').first().click()
  await page.getByLabel('Nom de l\'entreprise').fill('Recette BS1 Transports')

  const siret = page.getByRole('textbox', { name: /SIRET/ })

  await expect(siret).toHaveCount(2, { timeout: 15000 }).catch(() => {})
  await siret.last().fill('73282932000074')
  await page.getByLabel('Rue', { exact: true }).fill('1 rue du Port')
  await page.getByLabel('Ville', { exact: true }).fill('Lyon')
  await page.getByLabel('Code postal', { exact: true }).fill('69002')
  await page.getByLabel('Email', { exact: true }).fill('compta@bs1.test')
  await page.getByRole('button', { name: 'Continuer' }).click()

  // « Votre configuration » : needs, what is prepared, the plans and the options on one step
  await expect(page.getByText(/^Pro$/).first()).toBeVisible({ timeout: 15000 })
  await page.getByText(/^Pro$/).first().click()
  await page.locator('[data-test="register-addons-panel"]').getByText(/options payantes disponibles/).click()

  const option = page.locator('[data-test="register-addon-workforce"]')

  await expect(option).toBeVisible()

  // the whole card toggles the option (its switch inside would toggle twice)
  await option.locator('h6').click()
  await expect(option).toHaveClass(/border-primary/)
  await expect(option.locator('[data-test="register-addon-seat-pricing"]')).toContainText(`${INCLUDED} salariés`)
  await page.getByRole('button', { name: 'Continuer' }).click()
  await page.getByLabel('Prénom').fill('Recette')
  await page.getByLabel('Nom', { exact: true }).fill('BS1')
  await page.getByLabel(/e-mail/i).first().fill(`bs1-${Date.now()}@recipe.test`)
  await page.getByLabel(/^Mot de passe/).first().fill('Rc!Recette-BS1#a')
  await page.getByRole('button', { name: 'Continuer' }).click()

  const terms = page.locator('[data-test="register-summary-seat-terms-workforce"]')

  await expect(terms).toBeVisible({ timeout: 15000 })
  await expect(terms).toContainText(`jusqu'à ${INCLUDED} salariés`)
  await expect(terms).toContainText(/2,00\s?€ par salarié et par mois/)

  // 0 € today : no billed line for it, never shown as « free »
  await expect(page.locator('[data-test="register-summary-line-workforce"]')).toHaveCount(0)
  await shot(page, '1-summary')

  // nothing is created : the account is never submitted
})

test('2 — activation in a seeded company records the per-seat contract at a zero supplement', async ({ page }) => {
  // baseline : workforce available again for the company, the files of an earlier run removed
  execFileSync('php', ['artisan', 'e2e:reset-module-addon', `--company=${company()}`, '--module=workforce'], { cwd: REPO, encoding: 'utf8' })
  php(`$ids = DB::table('workforce_employees')->where('company_id', ${company()})->where('last_name', '${MARK}')->pluck('id');
    \\App\\Core\\Workforce\\Employee::withoutGlobalScopes()->whereIn('id', $ids)->get()->each->forceDelete();
    echo json_encode($ids->count());`)
  expect(addonRow()).toEqual([])

  const invoicesBefore = seatInvoices().length

  await loginCompany(page, OWNER)

  const quote = await apiRequest(page, { path: '/api/modules/quote?keys[]=workforce' })

  expect(quote.status, JSON.stringify(quote.json).slice(0, 300)).toBe(200)
  expect(quote.json.quote_hash).toHaveLength(64)

  const enabled = await apiRequest(page, { method: 'PUT', path: '/api/modules/workforce/enable', body: { quote_hash: quote.json.quote_hash } })

  expect(enabled.status, JSON.stringify(enabled.json).slice(0, 300)).toBe(200)

  const [row] = addonRow()

  expect(row, 'the add-on row exists at a zero supplement').toBeTruthy()
  expect(row).toMatchObject({ amount_cents: 0, pricing_model: 'per_seat', pricing_metric: 'employees', included_quantity: INCLUDED, unit_amount_cents: UNIT_CENTS })
  expect(seatInvoices().length, 'no invoice at a zero supplement').toBe(invoicesBefore)
})

test('3 — seats above the included units : one prorated invoice from billing:seat-recount, none on a rerun', async ({ page }) => {
  await loginCompany(page, OWNER)

  const already = counted()

  for (let i = already; i < TARGET; i++) {
    const r = await apiRequest(page, { method: 'POST', path: '/api/workforce/employees', body: { first_name: `Salarié ${i + 1}`, last_name: MARK, hire_date: '2027-01-05' } })

    expect(r.status, JSON.stringify(r.json).slice(0, 300)).toBe(201)
  }
  expect(counted(), 'the employees metric counts the files').toBe(TARGET)

  const before = seatInvoices()
  const out1 = recount()

  expect(out1).toMatch(/1 billed/)

  const created = seatInvoices().filter(l => !before.some(b => b.id === l.id))

  expect(created, 'exactly one invoice line for the added seats').toHaveLength(1)

  const [line] = created
  const proof = JSON.parse(line.metadata)

  expect(line.type).toBe('addon')
  expect(line.quantity).toBe(TARGET - INCLUDED)
  expect(line.unit_amount, 'prorated to the end of the period').toBeGreaterThan(0)
  expect(line.unit_amount).toBeLessThan(UNIT_CENTS)
  expect(line.line_amount).toBe(line.unit_amount * (TARGET - INCLUDED))
  expect(proof).toMatchObject({ metric: 'employees', counted: TARGET, included: INCLUDED, previously_billed: 0, added_seats: TARGET - INCLUDED })
  expect(addonRow()[0]).toMatchObject({ billed_quantity: TARGET, amount_cents: (TARGET - INCLUDED) * UNIT_CENTS })
  console.log(`[bill-seat-01] recount : ${out1} — invoice ${line.id} (${line.number ?? 'no number'}, ${line.status}) : ${line.quantity} × ${line.unit_amount} = ${line.line_amount}`)

  // idempotent : a rerun bills nothing more
  const out2 = recount()

  expect(out2).toMatch(/0 billed/)
  expect(seatInvoices().length).toBe(before.length + 1)
  expect(addonRow()[0].billed_quantity).toBe(TARGET)

  // the invoice is billing data : visible with billing.manage (the owner)
  const list = await apiRequest(page, { path: '/api/billing/invoices?per_page=50' })

  expect(list.status).toBe(200)
  expect(JSON.stringify(list.json)).toContain(`"id":${line.id}`)

  const detail = await apiRequest(page, { path: `/api/billing/invoices/${line.id}` })

  expect(detail.status).toBe(200)
  await page.goto('/company/billing', { waitUntil: 'networkidle' })
  await shot(page, '3-owner-billing')
})

test('4 — a plain member sees no price and no invoice', async ({ page }) => {
  const [invoice] = seatInvoices().slice(-1)

  await loginCompany(page, MEMBER)

  const list = await apiRequest(page, { path: '/api/billing/invoices' })
  const detail = await apiRequest(page, { path: `/api/billing/invoices/${invoice.id}` })

  expect(list.status, 'invoice list refused without billing.manage').toBe(403)
  expect(detail.status, 'invoice detail refused without billing.manage').toBe(403)

  const modules = await apiRequest(page, { path: '/api/modules' })

  if (modules.status === 200) {
    expect(modules.json.addon_subscriptions, 'no contracted amount for a member').toEqual([])

    const wf = modules.json.modules.find(m => m.key === 'workforce')

    expect(wf?.contracted_amount_cents ?? null).toBeNull()
  }
  else {
    expect(modules.status).toBe(403)
  }

  await expectRefused(page, '/company/billing')
  await page.goto('/home', { waitUntil: 'networkidle' })
  await expect(page.locator('body')).not.toContainText(/€/)
  await shot(page, '4-member-home')
})
