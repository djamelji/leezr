// Mission 2 — strict reproduction of the owner's mock-up : the Command Center compared with the reference
// (docs/bmad/device-manager-live-cockpit/reference-maquette/maquette.html), scene by scene, at the SAME size, with the
// SAME values. The values are the mock-up's own : ISOLATED TEST FIXTURES injected into this test browser only (the
// metrics and events responses of the paired screen are intercepted here) — never written to any base, never served by
// the application, never in the build. The celebrations are triggered by a bare Reverb signal (keys only, no data).
//   DB_DATABASE=leezr_recipe_dm3 E2E_BASE_URL=https://localhost:8967 E2E_DB_DATABASE=leezr_recipe_dm3 \
//   AUDIT_PASSWORD_FILE=<recipe secret file> NODE_EXTRA_CA_CERTS=<recipe cert> npx playwright test tests/e2e/m2-reference-compare.spec.js
import fs from 'node:fs'
import path from 'node:path'
import { chromium, expect, test } from '@playwright/test'
import { control, controlsHidden, freshOtp, launch, login, newContext, php, waitState } from './dm3-devices.js'
import { recipePhp } from './recipe.js'

const OUT = 'docs/bmad/device-manager-live-cockpit/comparaison-maquette'
const VID = `${OUT}/videos`
const MOCK = `file://${path.resolve('docs/bmad/device-manager-live-cockpit/reference-maquette/maquette.html')}`

fs.mkdirSync(VID, { recursive: true })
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
echo json_encode(['s' => ['id' => $u->id, 'email' => $u->email, 'secret' => $q()->first()->secret], 'realtime' => \App\Modules\Platform\LiveCockpit\Live\CockpitTransport::realtimeEnabled()]);
`).trim().split('\n').pop())

const KEYS = ['billing.mrr', 'billing.mrr_history', 'billing.collected_daily_30d', 'users.logins_hourly_24h', 'companies.active', 'companies.total', 'users.company_accounts', 'billing.collected_month', 'sessions.company_5m', 'system.alerts_active']
const NAME = 'M2 Comparaison maquette'

// ── the mock-up's values (reference-maquette : mrr 8750, clients 128, users 2486, online 186, revenue 12480, +49 €) ──
const MRR_HISTORY = [520000, 548000, 571000, 590000, 633000, 652000, 701000, 718000, 742000, 760000, 775709, 875000] // last +12,8 %
const now = new Date()

const ym = k => { const d = new Date(now.getFullYear(), now.getMonth() - (11 - k), 1) 

  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}` }

const BARS = [25, 33, 20, 47, 38, 60, 44, 67, 53, 76, 66, 89, 78, 100, 85, 96, 72, 90, 82, 100, 88, 94, 79, 91] // the mock-up's 20, then 4 alike

const hour = k => { const d = new Date(now)

  d.setMinutes(0, 0, 0); d.setHours(d.getHours() - (23 - k)) 

  return `${d.toISOString().slice(0, 11)}${String(d.getHours()).padStart(2, '0')}:00` }

// the mock-up's curve (path through y 119 → 6 of 140) as a running total of 30 days ending at its 12 480 €, + 24,6 %
const SHAPE = [[0, 0], [43, 22], [89, 41], [130, 44], [170, 68], [210, 80], [254, 88], [298, 100], [336, 113]]

const at = x => { const i = SHAPE.findIndex(p => p[0] >= x); if (i <= 0) return SHAPE[0][1]; const [a, b] = [SHAPE[i - 1], SHAPE[i]] 

  return a[1] + (b[1] - a[1]) * (x - a[0]) / (b[0] - a[0]) }

const RUN = Array.from({ length: 30 }, (_, i) => Math.round((at((i / 29) * 336) / 113) * 1248000 / 100) * 100)
const DAILY = RUN.map((v, i) => v - (i ? RUN[i - 1] : 0))

const day = k => { const d = new Date(now)

  d.setDate(d.getDate() - (29 - k)) 

  return d.toISOString().slice(0, 10) }

const FIXTURE = {
  'billing.collected_daily_30d': { value: { labels: DAILY.map((_, i) => day(i)), series: DAILY, currency: 'EUR', total: RUN[29], previous_total: Math.round(RUN[29] / 1.246), variation: 24.6, partial_last: true } },
  'users.logins_hourly_24h': { value: { labels: Array.from({ length: 24 }, (_, i) => hour(i)), series: BARS } },
  'billing.mrr': { by_currency: { EUR: 875000 }, value: null },
  'companies.active': { value: 128 },
  'companies.total': { value: 128 },
  'users.company_accounts': { value: 2486 },
  'billing.collected_month': { by_currency: { EUR: 1248000 }, value: null },
  'sessions.company_5m': { value: 186 },
  'system.alerts_active': { value: 0 },
  'billing.mrr_history': { value: { labels: MRR_HISTORY.map((_, i) => ym(i)), series: MRR_HISTORY, currency: 'EUR' } },
}


let op, deviceId
const errors = []

const pending = [] // fixture facts served by the next events read

async function intercept(page) {
  await page.route('**/api/device/cockpit/metrics', async route => {
    const res = await route.fetch()
    const body = await res.json()

    body.metrics = body.metrics.map(m => (FIXTURE[m.key] ? { ...m, ...FIXTURE[m.key], quality: 'canonical', error: null, freshness: 'fresh' } : m))
    await route.fulfill({ response: res, json: body })
  })
  await page.route('**/api/device/cockpit/events**', async route => {
    const res = await route.fetch()
    const body = await res.json()

    if (pending.length && new URL(route.request().url()).searchParams.get('since'))
      body.events = [...(body.events || []), ...pending.splice(0)]
    await route.fulfill({ response: res, json: body })
  })
}

// a bare realtime signal to the paired screen (keys only, no value) : it reads its feed, where the fixture fact waits
const signal = keys => php(`broadcast(new \\App\\Modules\\Platform\\LiveCockpit\\Live\\CockpitSignal(['device.${deviceId}'], 'events.available', ['head' => 0, 'metrics' => ${JSON.stringify(keys).replace(/"/g, '\'')}, 'emitted_at' => now()->getTimestampMs()])); echo 'ok';`)

const fact = (type, metrics, payload = {}, details = undefined) => {
  const seq = Date.now()

  pending.push({ id: `fixture-${seq}`, seq, type, priority: 'celebration', occurred_at: new Date().toISOString(), metrics, payload, ...(details ? { details } : {}) })
  signal(metrics)
}

const present = overrides => php(`$d = \\App\\Core\\Devices\\Models\\Device::where('public_id', '${deviceId}')->firstOrFail();
  app(\\App\\Modules\\Platform\\LiveCockpit\\Profiles\\CockpitProfiles::class)->present(\\App\\Platform\\Models\\PlatformUser::find(${FIX.s.id}), $d, false, null, json_decode('${JSON.stringify(overrides)}', true));
  echo $d->fresh()->config_version;`)

// ── the reference, at the same size ───────────────────────────────────────
const MOCK_BUTTON = { overview: null, graph: '#lcGraph', activity: '#lcUsers', client: '#lcNew', payment: '#lcPay' }

async function mockShot(browser, size, scene, file) {
  const page = await browser.newPage({ viewport: size })

  await page.goto(MOCK)
  await page.click('#lcAuto') // the mock-up's own pause : the same scene stays
  if (MOCK_BUTTON[scene])
    await page.click(MOCK_BUTTON[scene])
  await page.waitForTimeout(2600) // its animations done (lcDraw 2 s, count 1.1 s)
  if (file)
    await page.locator('#lc2').screenshot({ path: file })

  const box = await page.locator('#lc2').boundingBox()

  await page.close()

  return { width: Math.round(box.width), height: Math.round(box.height) }
}

// side by side, overlay (50 %), difference, and the share of differing pixels — measured in the browser, no dependency
async function compare(browser, a, b, out) {
  const page = await browser.newPage({ viewport: { width: 1800, height: 1200 } })
  const uri = f => `data:image/png;base64,${fs.readFileSync(f).toString('base64')}`

  await page.setContent(`<body style="margin:0;background:#fff;font:14px system-ui">
    <div id="side" style="display:flex;gap:16px;padding:16px;align-items:flex-start"><figure><figcaption>Maquette</figcaption><img id="a" src="${uri(a)}"></figure><figure><figcaption>Leezr</figcaption><img id="b" src="${uri(b)}"></figure></div>
    <div id="over" style="position:relative;padding:16px"><img src="${uri(a)}"><img src="${uri(b)}" style="position:absolute;left:16px;top:16px;opacity:.5"></div>
    <canvas id="diff"></canvas></body>`)
  await page.waitForFunction(() => [...document.images].every(i => i.complete))

  const ratio = await page.evaluate(() => {
    const [ia, ib] = [document.getElementById('a'), document.getElementById('b')]
    const w = Math.min(ia.naturalWidth, ib.naturalWidth)
    const h = Math.min(ia.naturalHeight, ib.naturalHeight)
    const c = document.getElementById('diff')

    c.width = w
    c.height = h

    const x = c.getContext('2d')

    x.drawImage(ia, 0, 0)

    const da = x.getImageData(0, 0, w, h)

    x.drawImage(ib, 0, 0)

    const db = x.getImageData(0, 0, w, h)
    const out = x.createImageData(w, h)
    let differ = 0
    for (let i = 0; i < da.data.length; i += 4) {
      const d = Math.abs(da.data[i] - db.data[i]) + Math.abs(da.data[i + 1] - db.data[i + 1]) + Math.abs(da.data[i + 2] - db.data[i + 2])
      if (d > 48)
        differ++
      out.data[i] = Math.min(255, d)
      out.data[i + 1] = 0
      out.data[i + 2] = 0
      out.data[i + 3] = 255
    }
    x.putImageData(out, 0, 0)

    return differ / (w * h)
  })

  await page.locator('#side').screenshot({ path: `${out}-cote-a-cote.png` })
  await page.locator('#over').screenshot({ path: `${out}-superposition.png` })
  await page.locator('#diff').screenshot({ path: `${out}-difference.png` })
  await page.close()

  return Math.round(ratio * 1000) / 10
}

/** Pairs the screen open in `page` (a new device for each format : one device session per browser context). */
async function pair(page) {
  await page.goto('/display', { waitUntil: 'networkidle' })
  await waitState(page, 'pairing')

  const code = (await page.locator('[data-test="display-user-code"]').innerText()).trim()

  await op.goto('/platform/live-cockpit/devices/pair', { waitUntil: 'networkidle' })
  await op.locator('[data-test="pair-user-code"] input').fill(code)
  await op.locator('[data-test="pair-find"]').click()
  await op.locator('[data-test="pair-name"] input').fill(NAME)
  await expect(op.locator('[data-test="capability-picker"]')).toBeVisible()
  for (const k of KEYS)
    await op.locator(`[data-test="capability-cockpit.metric.${k}"] input`).check()
  await op.locator('[data-test="pair-acknowledge"] input').check()
  await op.locator('[data-test="pair-code-matches"] input').check()
  await op.locator('[data-test="pair-otp"] input').fill(await freshOtp(FIX, 's', op))
  await op.locator('[data-test="pair-approve"]').click()
  await expect(op.getByText('Appareil approuvé')).toBeVisible()
  await expect(page).toHaveURL(/\/display\/live-cockpit$/, { timeout: 60_000 })
  deviceId = php(`echo \\App\\Core\\Devices\\Models\\Device::where('name', '${NAME}')->where('status', 'active')->latest('id')->value('public_id');`)
  present({ rotation: { enabled: true, seconds: 60 } })
}

test.beforeAll(async () => {
  expect(FIX.realtime, 'the recipe environment must enable Reverb').toBe(true)
  op = await (await newContext(await launch(), { viewport: { width: 1440, height: 900 } })).newPage()
  op.setDefaultTimeout(30_000)
  await login(op, FIX, 's')
})

test.afterAll(() => {
  expect(errors, 'no JavaScript error on the screen').toEqual([])
})

const FORMATS = [
  { name: 'reference-768', size: { width: 768, height: 457 } },
  { name: 'tv-1920', size: { width: 1920, height: 1080 } },
  { name: 'iphone-portrait', size: { width: 390, height: 844 }, mobile: true },
  { name: 'tablette-portrait', size: { width: 820, height: 1180 }, mobile: true },
]

const results = []

for (const f of FORMATS) {
  test(`the five scenes — ${f.name}`, async () => {
    const browser = await chromium.launch({ channel: 'chrome', args: ['--ignore-certificate-errors'] })
    const ctx = await browser.newContext({ baseURL: process.env.E2E_BASE_URL, ignoreHTTPSErrors: true, viewport: f.size, isMobile: !!f.mobile, hasTouch: !!f.mobile, deviceScaleFactor: 1, recordVideo: { dir: VID, size: f.size } })
    const page = await ctx.newPage()

    page.on('pageerror', e => errors.push(String(e)))
    page.setDefaultTimeout(30_000)
    await intercept(page)
    await pair(page).catch(async e => { await page.screenshot({ path: `${OUT}/${f.name}-echec.png` }); throw e })

    const screen = page.locator('[data-test="cockpit-display"]')

    await expect(screen).toBeVisible({ timeout: 60_000 })
    await expect.poll(() => screen.getAttribute('data-live'), { timeout: 30_000 }).toBe('live')
    await expect(screen).toHaveAttribute('data-rotation', '60', { timeout: 30_000 }).catch(async e => { await page.screenshot({ path: `${OUT}/${f.name}-echec.png` }); throw e })
    await control(page, 'cockpit-pause')

    const dir = `${OUT}/${f.name}`

    fs.mkdirSync(dir, { recursive: true })

    // the reference format : each scene at EXACTLY the mock-up's own size for it (its height changes with the scene)
    const sizes = {}

    if (f.name === 'reference-768') {
      for (const sc of ['overview', 'graph', 'activity', 'client', 'payment'])
        sizes[sc] = await mockShot(browser, f.size, sc, null)
    }

    const fit = async scene => { if (sizes[scene]) await page.setViewportSize(sizes[scene]) }

    const take = async (scene, file) => {
      await fit(scene)
      await Promise.all([page.waitForTimeout(2600), controlsHidden(page)]) // a screen nobody touches : no controls
      await page.screenshot({ path: file })
    }

    // 01 performance globale
    await control(page, 'cockpit-view-overview')
    await take('overview', `${dir}/01-leezr.png`)

    // 02 the graph
    await control(page, 'cockpit-view-trends')
    await expect(page.locator('[data-test="cockpit-trend"]')).toBeVisible()
    await take('graph', `${dir}/02-leezr.png`)

    // 03 the activity
    await control(page, 'cockpit-view-activity')
    await expect(page.locator('[data-test="cockpit-activity"]')).toBeVisible()
    await take('activity', `${dir}/03-leezr.png`)

    // 04 a new company (fixture fact, real signal)
    fact('company.created', ['companies.active', 'companies.total'], {}, { company: 'Nova Services', plan: 'Business' }) // the mock-up's own (fixture)
    await fit('client')
    await expect(page.locator('[data-test="cockpit-celebration"][data-type="company.created"]')).toBeVisible({ timeout: 20_000 })
    await page.waitForTimeout(2600) // the confetti mid-fall, as the reference below
    await page.screenshot({ path: `${dir}/04-leezr.png` })
    await expect(page.locator('[data-test="cockpit-celebration"]')).toHaveCount(0, { timeout: 15_000 })

    // 05 a payment (fixture fact, real signal)
    await fit('payment')
    fact('payment.succeeded', ['billing.collected_month'], { amount_cents: 4900, currency: 'EUR' }, { plan: 'Business', interval: 'monthly' })
    await expect(page.locator('[data-test="cockpit-celebration"][data-type="payment.succeeded"]')).toBeVisible({ timeout: 20_000 })
    await take('payment', `${dir}/05-leezr.png`)

    const video = page.video()

    await page.close()
    if (video)
      fs.renameSync(await video.path(), `${VID}/${f.name}.webm`)
    await ctx.close()

    // the reference at the same size, then the measures
    const scenes = ['overview', 'graph', 'activity', 'client', 'payment']

    for (const [i, s] of scenes.entries()) {
      const n = String(i + 1).padStart(2, '0')

      await mockShot(browser, sizes[s] ? { width: f.size.width, height: sizes[s].height } : f.size, s, `${dir}/${n}-maquette.png`)
      results.push({ format: f.name, scene: `${n}-${s}`, differing: await compare(browser, `${dir}/${n}-maquette.png`, `${dir}/${n}-leezr.png`, `${dir}/${n}`) })
    }
    await browser.close()
    fs.writeFileSync(`${OUT}/mesures.json`, JSON.stringify(results, null, 2))
  })
}
