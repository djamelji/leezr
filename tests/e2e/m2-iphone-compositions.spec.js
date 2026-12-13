// Mission 2 (owner, 3rd review « non vraiment pas » on the real iPhone) — the screen with the owner's iPhone's EXACT
// capabilities (devices.online, sessions.platform_5m, billing.invoiced_30d, subscriptions.churn_30d), then the minimal
// configurations (1, 2, 3 indicators), in iPhone portrait and landscape. REAL values of the recipe clone — no fixture,
// no simulation : a page holds what the screen is allowed to show, laid out for its number of indicators (1 = hero).
// Checks : no page scroll, no figure overflowing its box, controls hidden on a screen nobody touches.
//   DB_DATABASE=leezr_recipe_dm3 E2E_BASE_URL=https://localhost:8967 E2E_DB_DATABASE=leezr_recipe_dm3 \
//   AUDIT_PASSWORD_FILE=<recipe secret file> NODE_EXTRA_CA_CERTS=<recipe cert> npx playwright test tests/e2e/m2-iphone-compositions.spec.js
import fs from 'node:fs'
import { chromium, expect, test } from '@playwright/test'
import { control, controlsHidden, freshOtp, launch, login, newContext, waitState } from './dm3-devices.js'
import { recipePhp } from './recipe.js'

const OUT = 'docs/bmad/device-manager-live-cockpit/comparaison-iphone'

fs.mkdirSync(OUT, { recursive: true })
test.setTimeout(1_800_000)
test.describe.configure({ mode: 'serial' })

const FIX = JSON.parse(recipePhp(String.raw`<?php
use App\Platform\Models\PlatformUser; use App\Platform\Models\PlatformRole; use App\Platform\Models\PlatformPermission;
$pw = trim(file_get_contents(getenv('AUDIT_PASSWORD_FILE')));
$r = PlatformRole::firstOrCreate(['key' => 'm2_compare'], ['name' => 'Command Center (comparaison maquette)']);
$r->permissions()->sync(PlatformPermission::whereIn('key', ['view_devices', 'manage_devices', 'view_live_cockpit', 'view_companies', 'view_billing', 'view_company_users', 'view_usage_monitoring', 'view_alerts', 'security.alerts.view'])->pluck('id')->all());
$u = PlatformUser::updateOrCreate(['email' => 'm2.compare@platform-recipe.invalid'], ['first_name' => 'Claude', 'last_name' => 'Comparaison', 'password' => $pw]);
$u->roles()->sync([$r->id]);
$q = fn () => \App\Core\Auth\TwoFactorCredential::where('authenticatable_type', PlatformUser::class)->where('authenticatable_id', $u->id);
if (! ($q()->first()?->enabled)) { app(\App\Core\Auth\TwoFactorService::class)->enable($u); $q()->update(['enabled' => true, 'confirmed_at' => now()]); }
foreach (['platform.devices', 'platform.live_cockpit'] as $m) \App\Core\Modules\PlatformModule::where('key', $m)->update(['is_enabled_globally' => true]);
foreach (\App\Core\Devices\Models\Device::whereIn('status', ['active', 'suspended'])->get() as $old) app(\App\Core\Devices\DeviceLifecycle::class)->revoke($old, 'recipe replay', \App\Core\Devices\DeviceActor::system());
\App\Core\Devices\Models\DevicePairing::where('status', 'pending')->update(['status' => 'expired']);
echo json_encode(['s' => ['id' => $u->id, 'email' => $u->email, 'secret' => $q()->first()->secret]]);
`).trim().split('\n').pop())

const IPHONE = ['devices.online', 'sessions.platform_5m', 'billing.invoiced_30d', 'subscriptions.churn_30d'] // the owner's device, read on DEV
const CONFIGS = [
  { name: 'iphone-exact', keys: IPHONE },
  { name: '1-indicateur', keys: ['devices.online'] },
  { name: '2-indicateurs', keys: ['devices.online', 'sessions.platform_5m'] },
  { name: '3-indicateurs', keys: ['devices.online', 'sessions.platform_5m', 'subscriptions.churn_30d'] },
  // multi-currency (owner arbitration, option A) : the clone only has euros, so the money values are ISOLATED TEST
  // FIXTURES injected in this browser only (never written, never served) — one figure and one graph per currency
  { name: 'multi-devises', keys: ['billing.invoiced_30d', 'billing.collected_month', 'billing.collected_daily_30d', 'devices.online'], fixture: true },
]

const DAYS = Array.from({ length: 30 }, (_, i) => { const d = new Date()
  d.setDate(d.getDate() - (29 - i))

  return d.toISOString().slice(0, 10) })
const curve = (base, k) => Array.from({ length: 30 }, (_, i) => Math.round(base * (0.6 + 0.4 * Math.sin((i + k) / 5) ** 2)) * 100)
const MULTI = {
  'billing.invoiced_30d': { by_currency: { EUR: 2485000, USD: 1242000, MAD: 18500000 }, value: null },
  'billing.collected_month': { by_currency: { EUR: 1248000, USD: 640000 }, value: null },
  'billing.collected_daily_30d': { value: { labels: DAYS, partial_last: true, by_currency: {
    EUR: { series: curve(400, 0), currency: 'EUR', total: curve(400, 0).reduce((a, b) => a + b, 0), previous_total: 0, variation: null },
    USD: { series: curve(200, 7), currency: 'USD', total: curve(200, 7).reduce((a, b) => a + b, 0), previous_total: 0, variation: null },
  } } },
}

async function multiCurrency(page) {
  await page.route('**/api/device/cockpit/metrics', async route => {
    const res = await route.fetch()
    const body = await res.json()

    body.metrics = body.metrics.map(m => (MULTI[m.key] ? { ...m, ...MULTI[m.key], quality: 'canonical', error: null, reason: null, freshness: 'fresh' } : m))
    await route.fulfill({ response: res, json: body })
  })
}
const SIZES = [
  { name: 'portrait', size: { width: 390, height: 844 } },
  { name: 'paysage', size: { width: 844, height: 390 } },
]

let op
const errors = []
const report = []

test.beforeAll(async () => {
  op = await (await newContext(await launch(), { viewport: { width: 1440, height: 900 } })).newPage()
  op.setDefaultTimeout(30_000)
  await login(op, FIX, 's')
})

test.afterAll(() => {
  fs.writeFileSync(`${OUT}/mesures.json`, `${JSON.stringify(report, null, 2)}\n`)
  expect(errors, 'no JavaScript error on the screen').toEqual([])
})

for (const c of CONFIGS) {
  test(`${c.name} — iPhone portrait and landscape`, async () => {
    const browser = await chromium.launch({ channel: 'chrome', args: ['--ignore-certificate-errors'] })
    const ctx = await browser.newContext({ baseURL: process.env.E2E_BASE_URL, ignoreHTTPSErrors: true, viewport: SIZES[0].size, isMobile: true, hasTouch: true, deviceScaleFactor: 2 })
    const page = await ctx.newPage()

    page.on('pageerror', e => errors.push(String(e)))
    page.setDefaultTimeout(30_000)
    if (c.fixture)
      await multiCurrency(page)

    // pairing, with exactly these capabilities
    await page.goto('/display', { waitUntil: 'networkidle' })
    await waitState(page, 'pairing')
    const code = (await page.locator('[data-test="display-user-code"]').innerText()).trim()

    await op.goto('/platform/live-cockpit/devices/pair', { waitUntil: 'networkidle' })
    await op.locator('[data-test="pair-user-code"] input').fill(code)
    await op.locator('[data-test="pair-find"]').click()
    await op.locator('[data-test="pair-name"] input').fill(`M2 iPhone ${c.name}`)
    await expect(op.locator('[data-test="capability-picker"]')).toBeVisible()
    for (const k of c.keys)
      await op.locator(`[data-test="capability-cockpit.metric.${k}"] input`).check()
    await op.locator('[data-test="pair-acknowledge"] input').check()
    await op.locator('[data-test="pair-code-matches"] input').check()
    await op.locator('[data-test="pair-otp"] input').fill(await freshOtp(FIX, 's', op))
    await op.locator('[data-test="pair-approve"]').click()
    await expect(op.getByText('Appareil approuvé')).toBeVisible()
    await expect(page).toHaveURL(/\/display\/live-cockpit$/, { timeout: 60_000 })

    const screen = page.locator('[data-test="cockpit-display"]')

    await expect(screen).toBeVisible({ timeout: 60_000 })
    await expect.poll(async () => ((await screen.getAttribute('data-views')) || '').length, { timeout: 30_000 }).toBeGreaterThan(0)

    if (c.fixture) {
      // each currency on its own : never a joined « € · $ » figure, never a sum ; one graph per currency
      await expect.poll(() => page.locator('.cc-label').allInnerTexts(), { timeout: 30_000 }).toEqual(expect.arrayContaining([expect.stringMatching(/· EUR$/)]))
      for (const v of await page.locator('[data-test="cockpit-value"]').allInnerTexts())
        expect(v, 'one currency per figure').not.toMatch(/·/)
      expect(await screen.getAttribute('data-scenes')).not.toBe('1')
    }

    // a screen nobody touches : no controls
    await controlsHidden(page)
    await expect(page.locator('nav.controls')).toHaveCSS('opacity', '0')

    for (const s of SIZES) {
      await page.setViewportSize(s.size)

      const views = ((await screen.getAttribute('data-views')) || '').split(' ').filter(Boolean)

      for (const v of views) {
        const pause = page.locator('[data-test="cockpit-pause"]')
        if (await pause.count() && (await pause.getAttribute('aria-pressed')) === 'false')
          await control(page, 'cockpit-pause')
        await control(page, `cockpit-view-${v}`)
        await expect(screen).toHaveAttribute('data-current-view', v)
        await Promise.all([page.waitForTimeout(2600), controlsHidden(page)])

        const m = await page.evaluate(() => {
          const root = document.querySelector('[data-test="cockpit-display"]')
          const tiles = root.querySelector('.tiles')
          const values = [...root.querySelectorAll('.cc-value')]
          const box = el => el.getBoundingClientRect()

          return {
            composition: tiles?.dataset.composition || null,
            pageScrolls: document.scrollingElement.scrollHeight > innerHeight + 1 || document.scrollingElement.scrollWidth > innerWidth + 1,
            overflowing: values.filter(e => e.scrollWidth > e.clientWidth + 1).map(e => e.textContent.trim()),

            // the figure's share of its card's area (a giant card around a small figure : a few %)
            fill: [...root.querySelectorAll('.tile')].map(t => {
              const tb = box(t)
              const value = t.querySelector('.cc-value')
              const vb = value ? box(value) : null

              return vb ? Math.round(((vb.width * vb.height) / (tb.width * tb.height)) * 100) : null
            }),
            figurePx: values.map(e => Math.round(parseFloat(getComputedStyle(e).fontSize))),
          }
        })

        report.push({ config: c.name, size: s.name, view: v, ...m })
        expect(m.pageScrolls, `${c.name} ${s.name} ${v} : the page never scrolls`).toBe(false)
        expect(m.overflowing, `${c.name} ${s.name} ${v} : no figure overflows its box`).toEqual([])
        await page.screenshot({ path: `${OUT}/apres-${c.name}-${s.name}-${v}.png` })
        if (c.fixture && v === 'trends') // the first graph is ONE currency's, with its own scale
          await expect(page.locator('[data-test="cockpit-trend"]')).toHaveAttribute('data-metric', /^billing\.collected_daily_30d@(EUR|USD)$/)

      }
    }
    await browser.close()
  })
}
