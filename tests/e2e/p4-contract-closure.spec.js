// @ts-check
// P4 — end of contract and reversibility, end to end on a marked clone (ADR-831) : the contract ends (recovery window,
// final extraction offered), the window runs out (only billing, support and the archives requested in time remain, its
// own words — not a suspension), Platform sees the deadline, a valid subscription reopens everything. Nothing billed,
// nothing deleted : the clone's dates are moved by the recipe, never a real payment.
import { expect, test } from '@playwright/test'
import { FIXTURE_PASSWORD, loginCompany, loginPlatform } from './helpers.js'
import { recipeEval } from './recipe.js'

const OWNER = 'owner59@leezr.test'
const PLATFORM = 'p4.e2e@platform.test'

test.describe.configure({ mode: 'serial' })

const state = () => JSON.parse(recipeEval(`
  $c = App\\Core\\Models\\Company::find(1);
  $cl = App\\Core\\Billing\\Closure\\ContractClosure::where('company_id', 1)->latest('id')->first();
  echo json_encode(['phase' => App\\Core\\Billing\\Closure\\ContractClosureService::phase($c), 'state' => $cl?->state,
    'invoices' => DB::table('invoices')->where('company_id', 1)->count(), 'members' => DB::table('memberships')->where('company_id', 1)->count()]);
`))

test.beforeAll(() => {
  const pw = JSON.stringify(FIXTURE_PASSWORD)

  // the campaign's own secret on the clone's accounts ; the contract of company 1 ends yesterday at the end of its period
  const out = JSON.parse(recipeEval(`
    $u = App\\Core\\Models\\User::where('email', '${OWNER}')->firstOrFail(); $u->password = ${pw}; $u->save();
    $p = App\\Platform\\Models\\PlatformUser::firstOrCreate(['email' => '${PLATFORM}'], ['first_name' => 'P4', 'last_name' => 'E2E', 'password' => ${pw}]);
    $p->password = ${pw}; $p->save();
    $p->roles()->syncWithoutDetaching([App\\Platform\\Models\\PlatformRole::where('key', 'super_admin')->value('id')]);
    // the recipe company has no subscription : one ending today at the end of its paid period (no invoice, no payment)
    $sub = App\\Core\\Billing\\Subscription::create(['company_id' => 1, 'plan_key' => 'pro', 'interval' => 'monthly', 'status' => 'active', 'provider' => 'internal',
      'is_current' => 1, 'cancel_at_period_end' => true, 'current_period_start' => now()->subMonth(), 'current_period_end' => now()->subDay()]);
    App\\Core\\Billing\\SubscriptionLifecycle::because('end_of_period', fn () => $sub->update(['status' => 'cancelled', 'is_current' => null,
      'cancel_at_period_end' => false]));
    $cl = App\\Core\\Billing\\Closure\\ContractClosureService::openFor($sub->fresh());
    echo json_encode(['window' => $cl->window_days, 'invoices' => DB::table('invoices')->where('company_id', 1)->count()]);
  `))

  expect(out.window).toBe(30)
  process.env.P4_INVOICES = String(out.invoices)
})

const companyApi = async (page, path) => page.evaluate(async path => {
  const r = await fetch(`/api${path}`, { credentials: 'include', headers: { 'Accept': 'application/json', 'X-Company-Id': '1' } })

  return { status: r.status, code: (await r.json().catch(() => ({}))).code }
}, path)

test('company : the contract has ended — deadline, history readable, final extraction offered', async ({ page }) => {
  await loginCompany(page, OWNER)
  await page.goto('/company/billing/closure', { waitUntil: 'networkidle' })

  const window = page.locator('[data-test="closure-window-recovery"]')

  await expect(window).toContainText('Récupérez vos données avant le')
  await expect(window).toContainText('encore 29 jour(s)')
  expect((await companyApi(page, '/company/members')).status, 'history readable during the window').toBe(200)

  await window.getByRole('link', { name: 'Préparer mon extraction finale' }).click()
  await page.waitForURL(/\/company\/data/)
  await expect(page.getByRole('button', { name: /Demander|extraction/i }).first()).toBeVisible()
})

test('company : the window is over — only billing, support and the handover remain, a subscription reopens', async ({ page }) => {
  // logged in BEFORE the window closes : the session's cached state is the running window (the real case of a person
  // working when the deadline passes)
  await loginCompany(page, OWNER)
  await page.goto('/company/billing/closure', { waitUntil: 'networkidle' })
  await expect(page.locator('[data-test="closure-window-recovery"]')).toBeVisible()

  // the window runs out : the clone's deadline is moved (the rights a real company had are never shortened by Leezr)
  recipeEval(`
    $past = now()->subMinute();
    App\\Core\\Billing\\Closure\\ContractClosure::where('company_id', 1)->update(['recovery_until' => $past]);
    App\\Core\\Models\\Company::where('id', 1)->update(['contract_recovery_until' => $past]);
  `)
  await page.goto('/company/members', { waitUntil: 'load' })
  await page.waitForURL(/\/company\/billing\/closure/, { timeout: 20000 })

  const closed = page.locator('[data-test="closure-window-closed"]')

  await expect(closed).toContainText('Période de récupération terminée')
  await expect(closed).toContainText('Vos factures, vos paiements et le support restent accessibles')
  await expect(page.getByText('Entreprise suspendue')).toHaveCount(0)

  expect(await companyApi(page, '/company/members')).toEqual({ status: 403, code: 'contract_closed' })
  expect((await companyApi(page, '/billing/invoices')).status).toBe(200)
  expect((await companyApi(page, '/support/tickets')).status).toBe(200)
  expect((await companyApi(page, '/company/data-extracts')).status).toBe(200)
  expect((await companyApi(page, '/company/data-extracts/options')).status).toBe(403)

  // the data page : the archives stay listed, no new request
  await page.goto('/company/data', { waitUntil: 'networkidle' })
  await expect(page.getByRole('button', { name: /^Demander/ })).toHaveCount(0)

  let s = state()

  expect(s.phase).toBe('closed')
  expect(String(s.invoices), 'nothing deleted').toBe(process.env.P4_INVOICES)

  // a valid new subscription reopens on the spot
  recipeEval(`
    App\\Core\\Billing\\Subscription::create(['company_id' => 1, 'plan_key' => 'pro', 'interval' => 'monthly', 'status' => 'active', 'provider' => 'internal',
      'is_current' => 1, 'current_period_start' => now(), 'current_period_end' => now()->addMonth()]);
  `)
  expect((await companyApi(page, '/company/members')).status).toBe(200)
  s = state()
  expect(s.phase).toBeNull()
  expect(s.state).toBe('reopened')
})

test('platform : the deadline is shown on the company and the window is a Market setting', async ({ page }) => {
  // a second, still running closure for the Platform view (the first one was reopened)
  recipeEval(`
    $sub = App\\Core\\Models\\Company::find(1)->governingSubscription();
    App\\Core\\Billing\\SubscriptionLifecycle::because('end_of_period', fn () => $sub->update(['status' => 'cancelled', 'is_current' => null,
      'current_period_end' => now()->subDay()]));
    App\\Core\\Billing\\Closure\\ContractClosureService::openFor($sub->fresh());
  `)
  await loginPlatform(page, PLATFORM)
  await page.goto('/platform/companies/1/billing', { waitUntil: 'networkidle' })
  await expect(page.locator('[data-testid="lifecycle-closure"]')).toContainText('Récupération des données jusqu')

  await page.goto('/platform/markets/FR', { waitUntil: 'networkidle' })
  await expect(page.locator('[data-test="market-recovery-window"]')).toBeVisible()
})
