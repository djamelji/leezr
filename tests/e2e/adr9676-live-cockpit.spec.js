// ADR-967.6 (LC-1) — real recipe of Platform › Live Cockpit › Indicators on the marked clone, real Chrome, operators
// that are NOT super_admin and hold partial rights. Values are reconciled with the canonical Billing / Companies
// sources and with the existing Billing screen API. No database write during observation (fixtures only).
import fs from 'node:fs'
import { expect, test } from '@playwright/test'
import { recipePhp } from './recipe.js'
import { launch, login, newContext } from './dm3-devices.js'

const OUT = 'docs/bmad/device-manager-live-cockpit/e2e-lc1'
const php = code => recipePhp(`<?php\n${code}\n`).trim().split('\n').pop()

test.describe.configure({ mode: 'serial' })

let browser, fix

const fixtures = () => JSON.parse(php(String.raw`
use App\Platform\Models\PlatformUser; use App\Platform\Models\PlatformRole; use App\Platform\Models\PlatformPermission;
$pw = trim(file_get_contents(getenv('AUDIT_PASSWORD_FILE')));
$out = [];
foreach ([['f', 'Fanny', 'Finance', ['view_live_cockpit', 'view_billing']], ['s', 'Samir', 'Ventes', ['view_live_cockpit', 'view_companies', 'view_usage_monitoring']], ['n', 'Nora', 'Sans cockpit', ['view_billing', 'view_companies']]] as [$k, $f, $l, $perms]) {
  $r = PlatformRole::firstOrCreate(['key' => "lc1_$k"], ['name' => "Recette LC-1 $l"]);
  $r->permissions()->sync(PlatformPermission::whereIn('key', $perms)->pluck('id')->all());
  $u = PlatformUser::updateOrCreate(['email' => "lc1.$k@platform-recipe.invalid"], ['first_name' => $f, 'last_name' => $l, 'password' => $pw]);
  $u->roles()->sync([$r->id]);
  $out[$k] = ['id' => $u->id, 'email' => $u->email, 'secret' => null, 'super' => $u->isSuperAdmin()];
}
\App\Core\Modules\PlatformModule::where('key', 'platform.live_cockpit')->update(['is_enabled_globally' => true]);
// Data loaded outside business events (seeders) : start the observation from fresh computations (LC-2 will invalidate on events)
foreach (array_keys(app(\App\Modules\Platform\LiveCockpit\Metrics\CockpitMetricRegistry::class)->all()) as $k) app(\App\Modules\Platform\LiveCockpit\Metrics\CockpitMetricCache::class)->forget($k);
echo json_encode($out);`))

const apiValues = (page, keys = []) => page.evaluate(async k => {
  const q = k.map(x => `keys[]=${encodeURIComponent(x)}`).join('&')
  const r = await fetch(`/api/platform/cockpit/metrics${q ? `?${q}` : ''}`, { credentials: 'include', headers: { Accept: 'application/json' } })

  return { status: r.status, body: r.status === 200 ? await r.json() : null }
}, keys)

const shot = (page, name) => page.screenshot({ path: `${OUT}/${name}.png`, fullPage: true })

test.beforeAll(async () => {
  fs.mkdirSync(OUT, { recursive: true })
  fix = fixtures()
  for (const k of ['f', 's', 'n']) expect(fix[k].super).toBe(false)
  browser = await launch()
})

test.afterAll(async () => { await browser?.close() })

test('1. finance operator : finance metrics only, values reconciled with Billing, definitions and freshness', async () => {
  const ctx = await newContext(browser)
  const page = await ctx.newPage()
  await login(page, fix, 'f')
  await page.goto('/platform/live-cockpit/metrics', { waitUntil: 'networkidle' })
  await expect(page.getByRole('heading', { name: 'Indicateurs' })).toBeVisible()
  await expect(page.locator('[data-test="cockpit-row-billing.mrr"]')).toBeVisible()
  await expect(page.locator('[data-test="cockpit-row-companies.total"]')).toHaveCount(0) // no view_companies
  await expect(page.locator('[data-test="cockpit-row-system.scheduler"]')).toHaveCount(0)
  await shot(page, '01-finance-catalog')

  // Reconciliation : cockpit API = canonical source = existing Billing screen API
  const { body } = await apiValues(page)
  const v = Object.fromEntries(body.metrics.map(m => [m.key, m]))
  const src = JSON.parse(php(String.raw`
$p = app(\App\Core\Billing\BillingMetricsCalculationService::class)->recurringPortfolio();
$inv = collect(\App\Core\Billing\ReadModels\FinanceReconciliationService::revenueBreakdown(now()->subDays(30), now()))->mapWithKeys(fn ($r) => [$r['currency'] => $r['revenue_ht_cents']]);
$snap = app(\App\Core\Billing\ReadModels\ReceivablesReadService::class)->snapshot()['currencies'];
$ar = array_map(fn ($c) => $c['outstanding_cents'], $snap); $unpaid = array_map(fn ($c) => $c['past_due_cents'], $snap);
echo json_encode(['mrr' => $p['by_currency'], 'active' => $p['active_subscriptions'], 'invoiced' => $inv, 'receivables' => $ar, 'unpaid' => $unpaid]);`))
  console.log(`[LC1] source : ${JSON.stringify(src)}`)
  console.log(`[LC1] cockpit : ${JSON.stringify({ mrr: v['billing.mrr'].by_currency, invoiced: v['billing.invoiced_30d'].by_currency, receivables: v['billing.receivables'].by_currency, collected: v['billing.collected_30d'] })}`)
  expect(v['billing.mrr'].by_currency).toEqual(src.mrr)
  expect(v['billing.invoiced_30d'].by_currency).toEqual(src.invoiced)
  expect(v['billing.receivables'].by_currency).toEqual(src.receivables)
  const screen = await page.evaluate(async () => (await (await fetch('/api/platform/billing/metrics', { credentials: 'include', headers: { Accept: 'application/json' } })).json()))
  console.log(`[LC1] Billing screen /billing/metrics : mrr=${screen.mrr ?? screen.data?.mrr} currency=${screen.currency ?? screen.data?.currency}`)
  if (Object.keys(src.mrr).length === 1) expect(Object.values(v['billing.mrr'].by_currency)[0]).toBe(screen.mrr ?? screen.data?.mrr)

  // Monetary notions never summed, never presented as « this month »
  await expect(page.locator('[data-test="cockpit-row-billing.collected_30d"]')).toContainText('30 derniers jours')
  await page.locator('tr', { has: page.locator('[data-test="cockpit-row-billing.collected_30d"]') }).locator('button').last().click()
  const detail = page.locator('[data-test="cockpit-detail-billing.collected_30d"]')
  await expect(detail).toContainText('30 derniers jours (glissant)')
  await expect(detail).toContainText('Ce n\'est pas l\'encaissé du mois en cours')
  await expect(detail).toContainText('Source')
  await shot(page, '02-finance-collected-detail')
  // LC-1.1 : unpaid is canonical now (ADR-968.3), equal to the claims snapshot, per currency
  expect(v['billing.unpaid'].quality).toBe('canonical')
  expect(v['billing.unpaid'].by_currency).toEqual(src.unpaid)
  await expect(page.locator('[data-test="cockpit-value-billing.wallet_total"]')).toHaveText('Non mesuré')
  await ctx.close()
})

test('2. commercial operator : companies, no finance ; a finance metric asked explicitly is not even mentioned', async () => {
  const ctx = await newContext(browser)
  const page = await ctx.newPage()
  await login(page, fix, 's')
  await page.goto('/platform/live-cockpit/metrics', { waitUntil: 'networkidle' })
  await expect(page.locator('[data-test="cockpit-row-companies.total"]')).toBeVisible()
  await expect(page.locator('[data-test="cockpit-row-billing.mrr"]')).toHaveCount(0)
  const total = Number(php(`echo \\App\\Core\\Models\\Company::count();`))
  await expect(page.locator('[data-test="cockpit-value-companies.total"]')).toHaveText(new Intl.NumberFormat('fr-FR').format(total))
  const asked = await apiValues(page, ['companies.total', 'billing.mrr', 'billing.receivables'])
  expect(asked.body.metrics.map(m => m.key)).toEqual(['companies.total'])
  const catalog = await page.evaluate(async () => (await (await fetch('/api/platform/cockpit/metrics/catalog', { credentials: 'include', headers: { Accept: 'application/json' } })).json()).metrics)
  expect(catalog.map(m => m.permission).filter(p => p === 'view_billing')).toEqual([])
  await shot(page, '03-commercial-catalog')

  // Quality filter through the strip : « Non mesuré » shows the reason of each
  await page.locator('[data-test="cockpit-strip-unavailable"]').click()
  await expect(page.locator('[data-test="cockpit-row-companies.total"]')).toHaveCount(0)
  await expect(page.locator('[data-test="cockpit-row-users.human_presence"]')).toBeVisible()
  await page.locator('tr', { has: page.locator('[data-test="cockpit-row-users.human_presence"]') }).locator('button').last().click()
  await expect(page.locator('[data-test="cockpit-detail-users.human_presence"]')).toContainText('ne sont pas une présence humaine')
  await shot(page, '04-commercial-unavailable-reason')
  await ctx.close()
})

test('3. an operator without view_live_cockpit : no menu entry, the page is refused, the API too', async () => {
  const ctx = await newContext(browser)
  const page = await ctx.newPage()
  await login(page, fix, 'n')
  await expect(page.getByRole('link', { name: 'Live Cockpit' })).toHaveCount(0)
  await page.goto('/platform/live-cockpit/metrics', { waitUntil: 'networkidle' })
  await expect.poll(() => new URL(page.url()).pathname).toBe('/platform/403')
  expect((await apiValues(page)).status).toBe(403)
  await shot(page, '05-no-access')
  await ctx.close()
})

test('4. cost and latency : cold and warm, measured', async () => {
  const cost = JSON.parse(php(String.raw`
\Illuminate\Support\Facades\DB::enableQueryLog();
$t = microtime(true); $n = 0;
foreach (app(\App\Modules\Platform\LiveCockpit\Metrics\CockpitMetricRegistry::class)->all() as $m) { if ($m->resolve) { ($m->resolve)(); $n++; } }
echo json_encode(['metrics' => $n, 'queries' => count(\Illuminate\Support\Facades\DB::getQueryLog()), 'ms' => round((microtime(true) - $t) * 1000)]);`))
  console.log(`[LC1] full cold computation : ${JSON.stringify(cost)}`)

  const ctx = await newContext(browser)
  const page = await ctx.newPage()
  await login(page, fix, 'f')
  const times = await page.evaluate(async () => {
    const out = []
    for (let i = 0; i < 20; i++) {
      const t = performance.now()
      await fetch('/api/platform/cockpit/metrics', { credentials: 'include', headers: { Accept: 'application/json' } })
      out.push(Math.round(performance.now() - t))
    }

    return out
  })
  const sorted = [...times].sort((a, b) => a - b)
  const p95 = sorted[Math.ceil(0.95 * sorted.length) - 1]
  console.log(`[LC1] /cockpit/metrics (finance operator, 20 calls) : first=${times[0]} ms, median=${sorted[10]} ms, p95=${p95} ms`)
  expect(p95).toBeLessThan(1000)
  await ctx.close()
})
