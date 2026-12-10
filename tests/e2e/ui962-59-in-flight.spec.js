// ADR-962.59 — Company billing never shows « à payer » an invoice the bank is already paying.
// Six states on a marked recipe clone (company F2E_COMPANY, Stripe module active) : future due, SEPA processing, paid,
// refused, in recovery, suspended — desktop + phone ; a member without financial access sees no billing page.
import { execFileSync } from 'node:child_process'
import { expect, test } from '@playwright/test'
import { FIXTURE_PASSWORD, loginCompany } from './helpers.js'

const DB = process.env.E2E_DB_DATABASE
const COMPANY = Number(process.env.F2E_COMPANY || 109)
const EMAIL = process.env.F2E_EMAIL || 'recette-stripe-e2@leezr.test'
const NOFIN = 'recette-sans-finance@leezr.test'
const tinker = (php, extraEnv = {}) => execFileSync('php', ['artisan', 'tinker', `--execute=${php}`], { env: { ...process.env, DB_DATABASE: DB, ...extraEnv }, encoding: 'utf8' }).trim().split('\n').pop()
const sql = q => execFileSync('mysql', ['-uroot', DB, '-N', '-e', q], { encoding: 'utf8' }).trim()
const shot = (page, name) => page.screenshot({ path: `docs/bmad/billing-stripe-recipe-962/959-${name}.png`, fullPage: false })

test.describe.configure({ mode: 'serial' })
test.skip(!DB || !/^leezr_(audit|clone|recipe)/.test(DB), 'needs a marked recipe clone')

const reset = () => {
  sql(`delete from payments where provider_payment_id like 'e2e959-%'; delete from invoices where number like 'E2E959-%' and company_id=${COMPANY}; update subscriptions set status='active' where company_id=${COMPANY} and is_current=1`)
}

// one invoice per scenario, with the payment row of that state
const scenario = ({ status = 'overdue', due = -3, payment = null, retry = null, sub = null }) => {
  reset()
  sql(`insert into invoices (company_id, number, subtotal, tax_amount, tax_rate_bps, amount, amount_due, wallet_credit_applied, currency, status, issued_at, finalized_at, due_at, next_retry_at, retry_count, paid_at, created_at, updated_at)
       values (${COMPANY}, 'E2E959-${status}', 1000, 200, 2000, 1200, ${status === 'paid' ? 0 : 1200}, 0, 'EUR', '${status}', now(), now(), date_add(now(), interval ${due} day), ${retry === null ? 'null' : `date_add(now(), interval ${retry} day)`}, ${retry === null ? 0 : 1}, ${status === 'paid' ? 'now()' : 'null'}, now(), now())`)
  const id = Number(sql(`select id from invoices where number='E2E959-${status}' and company_id=${COMPANY}`))
  if (payment)
    sql(`insert into payments (company_id, invoice_id, amount, currency, status, provider, provider_payment_id, created_at, updated_at) values (${COMPANY}, ${id}, 1200, 'EUR', '${payment}', 'stripe', 'e2e959-${payment}-${id}', now(), now())`)
  if (sub)
    sql(`update subscriptions set status='${sub}' where company_id=${COMPANY} and is_current=1`)

  return id
}

test.beforeAll(() => {
  expect(Number(sql(`select count(*) from invoices where company_id=${COMPANY} and status in ('open','overdue') and number not like 'E2E959-%'`))).toBe(0)
  tinker(`\\App\\Core\\Models\\User::where('email','${EMAIL}')->update(['password'=>\\Illuminate\\Support\\Facades\\Hash::make(getenv('RECIPE_PW'))]);
    $u=\\App\\Core\\Models\\User::firstOrCreate(['email'=>'${NOFIN}'],['first_name'=>'Sans','last_name'=>'Finance','password'=>\\Illuminate\\Support\\Facades\\Hash::make(getenv('RECIPE_PW'))]);
    $u->forceFill(['password'=>\\Illuminate\\Support\\Facades\\Hash::make(getenv('RECIPE_PW')),'email_verified_at'=>now()])->save();
    \\App\\Core\\Models\\Membership::firstOrCreate(['user_id'=>$u->id,'company_id'=>${COMPANY}],['role'=>'user','company_role_id'=>\\Illuminate\\Support\\Facades\\DB::table('company_roles')->where('company_id',${COMPANY})->where('key','driver')->value('id')]); echo 1;`, { RECIPE_PW: FIXTURE_PASSWORD })
})
test.afterAll(() => reset())

const open = async (page, path) => {
  await page.goto(path, { waitUntil: 'load' })
  await page.waitForLoadState('networkidle')
}
const row = page => page.locator('tr', { hasText: /E2E959-/ })
const payBtn = page => row(page).getByRole('button', { name: /^\s*(Payer|Pay)\s*$/ })

test('SEPA debit processing : « paiement en cours », no « Payer », not offered on the payment page', async ({ page }) => {
  const id = scenario({ status: 'overdue', payment: 'processing' })
  await loginCompany(page, EMAIL, FIXTURE_PASSWORD)
  await open(page, '/company/billing/overview')
  await expect(page.locator('[data-test="billing-in-flight"]')).toBeVisible({ timeout: 20000 })
  await shot(page, '1-processing-overview')
  await open(page, '/company/billing/invoices')
  await expect(row(page).locator('[data-test="invoice-in-flight"]')).toBeVisible({ timeout: 20000 })
  await expect(payBtn(page)).toHaveCount(0)
  await shot(page, '2-processing-invoices')
  await open(page, `/company/billing/invoices/${id}`)
  await expect(page.locator('[data-test="invoice-detail-in-flight"]')).toBeVisible({ timeout: 20000 })
  await open(page, '/company/billing/pay')
  await expect(page.locator('[data-test="pay-in-flight"]')).toBeVisible({ timeout: 20000 })
  await shot(page, '3-processing-pay')
})

test('phone : the processing state reads the same', async ({ page }) => {
  scenario({ status: 'overdue', payment: 'processing' })
  await page.setViewportSize({ width: 390, height: 844 })
  await loginCompany(page, EMAIL, FIXTURE_PASSWORD)
  await open(page, '/company/billing/overview')
  await expect(page.locator('[data-test="billing-in-flight"]')).toBeVisible({ timeout: 20000 })
  await shot(page, '4-processing-phone')
})

test('future due, paid, refused, in recovery, suspended', async ({ page }) => {
  test.setTimeout(180000)
  await loginCompany(page, EMAIL, FIXTURE_PASSWORD)

  scenario({ status: 'open', due: 10 })
  await open(page, '/company/billing/invoices')
  await expect(payBtn(page)).toBeVisible({ timeout: 20000 })
  await expect(page.locator('[data-test="invoice-in-flight"]')).toHaveCount(0)
  await shot(page, '5-future')

  scenario({ status: 'paid', due: -1, payment: 'succeeded' })
  await open(page, '/company/billing/invoices')
  await expect(row(page)).toBeVisible({ timeout: 20000 })
  await expect(payBtn(page)).toHaveCount(0)
  await shot(page, '6-paid')

  for (const [name, s] of [['refused', { payment: 'failed' }], ['recovery', { payment: 'failed', retry: 2 }], ['suspended', { payment: 'failed', sub: 'suspended' }]]) {
    scenario({ status: 'overdue', ...s })
    await open(page, '/company/billing/overview')
    await expect(page.locator('[data-test="billing-in-flight"]')).toHaveCount(0)
    await shot(page, `7-${name}-overview`)
    await open(page, '/company/billing/invoices')
    await expect(row(page)).toBeVisible({ timeout: 20000 })
    await expect(row(page).locator('[data-test="invoice-in-flight"]')).toHaveCount(0)
    await expect(payBtn(page)).toBeVisible()
  }
})

test('a member without financial access sees no billing page', async ({ page }) => {
  scenario({ status: 'overdue', payment: 'processing' })
  await loginCompany(page, NOFIN, FIXTURE_PASSWORD)
  await open(page, '/company/billing/overview')
  await expect(page.locator('[data-test="billing-in-flight"]')).toHaveCount(0)
  await expect(page.getByText('E2E959-overdue')).toHaveCount(0)
  await shot(page, '8-no-finance')
})
