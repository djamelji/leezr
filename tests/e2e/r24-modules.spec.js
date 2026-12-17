import { execFileSync } from 'node:child_process'
import { expect, test } from './support/guarded.js'
import { loginCompany } from './helpers.js'
import { recipePhp } from './recipe.js'
import { REF } from './recipe-refs.js'
import { geometryAudit, stretchLabels } from './support/ui-geometry.js'

// R2.4 LEEZR ONE — Catalogue (« Découvrir ») + « Mes modules » acceptance. Contract : R2.4/FRAMING.md §6 + DECISIONS.md.
// Marked clone only (ADR-831) : E2E_BASE_URL=… npx playwright test tests/e2e/r24-modules.spec.js --workers=1
// Two personas are added to Leezr Logistics on the clone (administrative roles, one permission each), and Platform's
// editorial « En préparation » flag is set on Fleet + Discipline for the run, then restored.
test.describe.configure({ timeout: 300000 })

const RULES = ['overlaps', 'spills', 'truncated', 'clipped', 'placeholders', 'rows', 'icons', 'fonts']
const WIDTHS = [1280, 1440, 390]
const PRICE_TEXT = /€|£|\$|\bHT\b|par mois|per month|abonnement|subscription/i
const BILLING = 'r24-billing@leezr.test'
const MODULES = 'r24-modules@leezr.test'
const PAID = 'workforce_planning' // a seeded flat price (ModuleProductConfigSeeder)

test.beforeAll(() => {
  recipePhp(String.raw`<?php
use App\Company\RBAC\CompanyPermission;
use App\Company\RBAC\CompanyRole;
use App\Core\Models\Company;
use App\Core\Models\User;
use App\Core\System\SeedCredentials;
use Illuminate\Support\Facades\DB;
$c = Company::where('slug', 'leezr-logistics')->firstOrFail();
foreach (['r24-billing@leezr.test' => 'billing.manage', 'r24-modules@leezr.test' => 'modules.manage'] as $email => $perm) {
    $r = CompanyRole::updateOrCreate(['company_id' => $c->id, 'key' => 'r24-'.str_replace('.', '-', $perm)], ['name' => 'R2.4 '.$perm, 'is_system' => false, 'is_administrative' => true]);
    $r->syncPermissionsSafe(CompanyPermission::where('key', $perm)->pluck('id')->all());
    $u = SeedCredentials::upsert(User::class, ['email' => $email], ['first_name' => 'Erre', 'last_name' => 'Vingt-quatre', 'password' => SeedCredentials::NEW, 'password_set_at' => now()]);
    $c->memberships()->updateOrCreate(['user_id' => $u->id], ['role' => 'user', 'company_role_id' => $r->id]);
}
App\Core\Modules\PlatformModule::whereIn('key', ['logistics_fleet', 'workforce_discipline'])->update(['show_as_upcoming' => true]);
// a priced option to show and refuse : Planning (flat, seeded price) is put back to « available » for the run — its rows are
// snapshotted first and restored by afterAll, so the reference journeys keep their baseline
$t = ['company_modules', 'company_module_activation_reasons', 'company_addon_subscriptions'];
$snap = [];
foreach ($t as $table) {
    $snap[$table] = DB::table($table)->where('company_id', $c->id)->where('module_key', 'workforce_planning')->get()->map(fn ($r) => (array) $r)->all();
}
file_put_contents(storage_path('app/r24-planning-snapshot.json'), json_encode($snap));
echo "ok\n";
`)
  resetPlanning()
})

// the recipe fixture's two states : Planning put back to « available » (a real, sellable, priced option whose requirement —
// Workforce — runs) or restored to its snapshot (the seeded baseline)
const resetPlanning = () => execFileSync('php', ['artisan', 'e2e:reset-module-addon', `--company=${REF.company.logistics}`, `--module=${PAID}`], { cwd: process.cwd(), stdio: 'pipe' })
const restorePlanning = (forget = false) => recipePhp(String.raw`<?php
use Illuminate\Support\Facades\DB;
$c = App\Core\Models\Company::where('slug', 'leezr-logistics')->firstOrFail();
$snap = json_decode((string) @file_get_contents(storage_path('app/r24-planning-snapshot.json')), true) ?: [];
foreach ($snap as $table => $rows) {
    DB::table($table)->where('company_id', $c->id)->where('module_key', 'workforce_planning')->delete();
    foreach ($rows as $r) DB::table($table)->insert($r);
}
if (${forget ? 'true' : 'false'}) @unlink(storage_path('app/r24-planning-snapshot.json'));
echo "restored\n";
`)

test.afterAll(() => {
  recipePhp(String.raw`<?php
App\Core\Modules\PlatformModule::whereIn('key', ['logistics_fleet', 'workforce_discipline'])->update(['show_as_upcoming' => false]);
echo "ok\n";
`)
  restorePlanning(true)
})

async function openModules(browser, { who = 'owner@leezr.test', width = 1440, locale = 'fr', view = 'catalogue' } = {}) {
  const context = await browser.newContext({ locale: { en: 'en-GB', ar: 'ar' }[locale] ?? 'fr-FR', viewport: { width, height: width < 600 ? 844 : 900 } })
  if (locale !== 'fr')
    await context.addCookies([{ name: '-language', value: locale, url: process.env.E2E_BASE_URL }])
  const page = await context.newPage()
  await loginCompany(page, who)
  await page.goto(`/company/modules?view=${view}`, { waitUntil: 'load' })
  await page.waitForLoadState('networkidle').catch(() => {})
  await page.evaluate(() => document.fonts.ready)

  return { context, page }
}

const apiModules = page => page.evaluate(async () => {
  const get = n => (document.cookie.match(new RegExp(`${n}=([^;]+)`)) || [])[1]
  const r = await fetch('/api/modules', { credentials: 'include', headers: { Accept: 'application/json', 'X-XSRF-TOKEN': decodeURIComponent(get('XSRF-TOKEN') || ''), 'X-Company-Id': decodeURIComponent(get('currentCompanyId') || '') } })

  return { status: r.status, text: await r.text() }
})

test('two views, two tabs only (D-4) ; the « Mes modules » count = its rows', async ({ browser }) => {
  const { context, page } = await openModules(browser)
  await expect(page.locator('[data-test="r24-tab"]')).toHaveCount(2)
  const mine = page.locator('[data-test="r24-tab"][data-view="mine"]')
  const tabCount = Number(await mine.getAttribute('data-count'))
  await mine.click()
  await expect(page).toHaveURL(/view=mine/)
  await expect(page.locator('[data-test="r24-mine-row"]')).toHaveCount(tabCount)
  await context.close()
})

test('catalogue blocks : search, domains, sort, rows ≤ 6 ; no third-party integration (D-2)', async ({ browser }) => {
  const { context, page } = await openModules(browser)
  for (const id of ['r24-catalogue-search', 'r24-catalogue-domains', 'r24-catalogue-sort', 'r24-catalogue-list'])
    await expect(page.locator(`[data-test="${id}"]`)).toBeVisible()
  expect(await page.locator('[data-test="r24-catalogue-row"]').count()).toBeLessThanOrEqual(6)
  await expect(page.getByText(/Mobilic|Geotab|Webfleet|Amazon Logistics|Mentor|Intégrations|Nouveautés/)).toHaveCount(0)

  // a domain chip : its count = the rows it shows (before pagination)
  const chip = page.locator('[data-test^="r24-domain-"][data-count]').first()
  const n = Number(await chip.getAttribute('data-count'))
  await chip.click()
  await expect(page.locator('[data-test="r24-catalogue-shown"]')).toContainText(new RegExp(`${Math.min(n, 6)}\\D+${n}`))
  await context.close()
})

test('recommendation (Q5) : the banner names a real candidate — and is absent when there is none', async ({ browser }) => {
  const shots = process.env.R24_CAPTURES
  for (const width of WIDTHS) {
    const { context, page } = await openModules(browser, { width })
    const banner = page.locator('[data-test="r24-catalogue-banner"]')
    await expect(banner).toBeVisible()
    // the candidate is real : listed, not active, every requirement in service, an action this reader can take
    const modules = JSON.parse((await apiModules(page)).text).modules
    const named = modules.filter(m => !m.is_active && m.type !== 'core' && (m.requires || []).every(k => modules.find(x => x.key === k)?.is_active))
    const key = await banner.getAttribute('data-key')
    expect(named.map(m => m.key)).toContain(key)
    const m = modules.find(x => x.key === key)
    expect(m.purchasable || m.is_included || m.display_state === 'included').toBe(true)
    await expect(page.locator('[data-test="r24-catalogue-banner-cta"]')).toBeEnabled()
    await expect(banner).not.toContainText(/\d+\s*(conducteurs|drivers|collaborateurs)/i)
    // readable on the contrasted surface : the title takes the banner's own text colour (never a light-surface heading colour)
    const [titleColor, bannerColor] = await banner.evaluate(b => [getComputedStyle(b.querySelector('h2')).color, getComputedStyle(b).color])
    expect(titleColor).toBe(bannerColor)
    if (shots) await page.screenshot({ path: `${shots}/banner-present-${width}.png`, fullPage: true })
    await context.close()
  }
  restorePlanning()
  try {
    for (const width of WIDTHS) {
      const { context, page } = await openModules(browser, { width })
      await expect(page.locator('[data-test="r24-catalogue-list"][aria-busy="false"]')).toBeVisible()
      await expect(page.locator('[data-test="r24-catalogue-banner"]')).toHaveCount(0)
      if (shots) await page.screenshot({ path: `${shots}/banner-absent-${width}.png`, fullPage: true })
      await context.close()
    }
  }
  finally {
    resetPlanning()
  }
})

test('server price : every displayed amount equals GET /modules list_price', async ({ browser }) => {
  const { context, page } = await openModules(browser)
  const modules = JSON.parse((await apiModules(page)).text).modules
  const rows = page.locator('[data-test="r24-catalogue-row"]').filter({ has: page.locator('[data-test="r24-price"]') })
  expect(await rows.count()).toBeGreaterThan(0)
  for (const row of await rows.all()) {
    const key = await row.getAttribute('data-key')
    const m = modules.find(x => x.key === key)
    expect(m?.list_price, key).toBeTruthy()
    await expect(row.locator('[data-test="r24-price"]')).toHaveAttribute('data-amount-cents', String(m.list_price.amount_cents))
  }
  await context.close()
})

test('no purchase on a non purchasable row ; « En préparation » has no price nor action', async ({ browser }) => {
  const { context, page } = await openModules(browser)
  await expect(page.locator('[data-test="r24-catalogue-row"][data-purchasable="false"][data-paid="true"] [data-action="activate"]')).toHaveCount(0)
  const upcoming = page.locator('[data-test="r24-upcoming-row"]')
  await expect(upcoming.first()).toBeVisible()
  await expect(upcoming.locator('button, a, [data-action], [data-test="r24-price"]')).toHaveCount(0)
  expect(await page.locator('[data-test="r24-upcoming"]').innerText()).not.toMatch(/€|\d+,\d{2}/)
  await context.close()
})

test('persona modules.manage only : a paid CTA is disabled with its reason, no enable request', async ({ browser }) => {
  const { context, page } = await openModules(browser, { who: MODULES })
  const enableCalls = []
  page.on('request', r => { if (/\/modules\/[^/]+\/enable/.test(r.url())) enableCalls.push(r.url()) })
  const paid = page.locator(`[data-test="r24-catalogue-row"][data-key="${PAID}"]`)
  await expect(paid.locator('[data-action="activate"]')).toBeDisabled()
  await expect(paid.locator('[data-test="r24-action-reason"]')).toBeVisible()
  expect(enableCalls).toEqual([])
  await context.close()
})

test('persona billing.manage only : catalogue readable, a quote without commitment, never an activation', async ({ browser }) => {
  const { context, page } = await openModules(browser, { who: BILLING })
  await expect(page.locator('[data-test="r24-catalogue-list"]')).toBeVisible()
  await expect(page.locator('[data-action="activate"]:not([disabled])')).toHaveCount(0)
  const quote = page.locator(`[data-test="r24-catalogue-row"][data-key="${PAID}"] [data-test="r24-action-quote"]`)
  await expect(quote).toBeVisible()
  await quote.click()
  await expect(page.getByRole('dialog')).toBeVisible()
  await expect(page.locator('[data-test="module-quote-confirm"]')).toHaveCount(0)
  await context.close()
})

test('plain member never sees the page nor a price', async ({ browser }) => {
  const { context, page } = await openModules(browser, { who: 'bob@leezr.test' })
  await expect(page.locator('[data-test="r24-modules-header"]')).toHaveCount(0)
  const { text } = await apiModules(page)
  expect(text).not.toMatch(/"(addon_pricing|list_price|contracted_amount_cents)":\s*[{\d]/)
  expect(await page.locator('body').innerText()).not.toMatch(PRICE_TEXT)
  await context.close()
})

test('Mes modules : counters sum to the row count, at most one primary action per row, no « dernière activité »', async ({ browser }) => {
  const { context, page } = await openModules(browser, { view: 'mine' })
  await expect(page.locator('[data-test="r24-mine-row"]').first()).toBeVisible()
  let sum = 0
  for (const c of await page.locator('[data-test="r24-mine-counter"]').all())
    sum += Number(await c.getAttribute('data-count'))
  expect(sum).toBe(await page.locator('[data-test="r24-mine-row"]').count())
  for (const r of await page.locator('[data-test="r24-mine-row"]').all())
    expect(await r.locator('[data-test="r24-primary-action"]').count()).toBeLessThanOrEqual(1)
  await expect(page.getByText(/Dernière activité|Last activity|Aujourd’hui, \d|Hier, \d/)).toHaveCount(0)
  await context.close()
})

test('error keeps the box and offers « Réessayer »', async ({ browser }) => {
  const context = await browser.newContext({ viewport: { width: 1440, height: 900 } })
  const page = await context.newPage()
  await loginCompany(page, 'owner@leezr.test')
  await page.route('**/api/modules', r => r.fulfill({ status: 500, contentType: 'application/json', body: '{}' }))
  await page.goto('/company/modules?view=catalogue')
  const box = page.locator('[data-test="r24-catalogue-list"]')
  await expect(box.locator('[data-test="r24-retry"]')).toBeVisible({ timeout: 20000 })
  expect((await box.boundingBox()).height).toBeGreaterThan(400)
  await context.close()
})

test('loading : CLS < 0.05 at 390 and 1440 on a slow network', async ({ browser }) => {
  for (const width of [390, 1440]) {
    const context = await browser.newContext({ viewport: { width, height: width < 600 ? 844 : 900 }, deviceScaleFactor: 2 })
    const page = await context.newPage()
    await loginCompany(page, 'owner@leezr.test')
    await page.addInitScript(() => {
      window.__cls = 0
      new PerformanceObserver(l => { for (const e of l.getEntries()) if (!e.hadRecentInput) window.__cls += e.value }).observe({ type: 'layout-shift', buffered: true })
    })
    await page.route('**/api/modules', async r => { await new Promise(res => setTimeout(res, 800)); await r.continue() })
    await page.goto('/company/modules?view=catalogue')
    await expect(page.locator('[data-test="r24-catalogue-list"][aria-busy="false"]')).toBeVisible({ timeout: 20000 })
    await page.waitForTimeout(800)
    expect(await page.evaluate(() => window.__cls)).toBeLessThan(0.05)
    await context.close()
  }
})

test('two sessions : an activation in A reaches B without reload', async ({ browser }) => {
  const KEY = 'workforce_contract'
  execFileSync('php', ['artisan', 'e2e:reset-module-addon', `--company=${REF.company.logistics}`, `--module=${KEY}`], { cwd: process.cwd(), stdio: 'pipe' })
  const a = await openModules(browser)
  const b = await openModules(browser)
  const before = Number(await b.page.locator('[data-test="r24-tab"][data-view="mine"]').getAttribute('data-count'))
  await expect(b.page.locator(`[data-test="r24-catalogue-row"][data-key="${KEY}"]`)).toHaveCount(1)
  await a.page.locator(`[data-test="module-activate-${KEY}"]`).click()
  const confirm = a.page.locator('[data-test="module-quote-confirm"], [data-test="activation-confirm"]').first()
  await expect(confirm).toBeEnabled({ timeout: 15000 })
  await confirm.click()
  // B : the row leaves « Découvrir » and « Mes modules » counts it — no reload (realtime, or the polling fallback)
  await expect(b.page.locator(`[data-test="r24-catalogue-row"][data-key="${KEY}"]`)).toHaveCount(0, { timeout: 90000 })
  await expect(b.page.locator('[data-test="r24-tab"][data-view="mine"]')).toHaveAttribute('data-count', String(before + 1))
  await a.context.close()
  await b.context.close()
})

for (const view of ['catalogue', 'mine']) {
  for (const width of WIDTHS) {
    for (const locale of ['fr', 'en', 'ar']) {
      for (const long of [false, true]) {
        test(`geometry guard /company/modules?view=${view} — ${width} ${locale}${long ? ' long labels' : ''}`, async ({ browser }) => {
          const { context, page } = await openModules(browser, { width, locale, view })
          await expect(page.locator(`[data-test="r24-${view}-root"]`)).toBeVisible()
          if (locale === 'ar')
            await expect(page.locator('html')).toHaveAttribute('dir', 'rtl')
          if (long)
            await page.evaluate(stretchLabels)
          const found = await page.evaluate(geometryAudit)
          const findings = Object.fromEntries(RULES.filter(r => found[r].length).map(r => [r, found[r]]))
          expect(findings).toEqual({})
          expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)
          await context.close()
        })
      }
    }
  }
}
