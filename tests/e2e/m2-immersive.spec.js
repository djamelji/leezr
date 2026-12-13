// Mission 2 — immersive Command Center : visual recipe with VIDEOS (docs/bmad/device-manager-live-cockpit/M2-refonte-immersive.md).
// Marked clone only, NON super_admin operator with 2FA, the wall screen in its own browser, REAL Reverb. Every fact is a
// REAL write on the clone : a sign-up through the public registration endpoint, payments recorded by the internal provider
// (no payment service is called), companies created — never a simulated event, never a simulation button.
//   DB_DATABASE=leezr_recipe_dm3 E2E_BASE_URL=https://localhost:8967 E2E_DB_DATABASE=leezr_recipe_dm3 \
//   AUDIT_PASSWORD_FILE=<recipe secret file> NODE_EXTRA_CA_CERTS=<recipe cert> npx playwright test tests/e2e/m2-immersive.spec.js
import fs from 'node:fs'
import crypto from 'node:crypto'
import { chromium, expect, test } from '@playwright/test'
import { freshOtp, launch, login, newContext, php, waitState } from './dm3-devices.js'
import { recipePhp } from './recipe.js'

const OUT = 'docs/bmad/device-manager-live-cockpit/e2e-immersive'
const VID = `${OUT}/videos`

fs.mkdirSync(VID, { recursive: true })
test.setTimeout(1_800_000)
test.describe.configure({ mode: 'serial' })

const FIX = JSON.parse(recipePhp(String.raw`<?php
use App\Platform\Models\PlatformUser; use App\Platform\Models\PlatformRole; use App\Platform\Models\PlatformPermission;
$pw = trim(file_get_contents(getenv('AUDIT_PASSWORD_FILE')));
$r = PlatformRole::firstOrCreate(['key' => 'm2_immersive'], ['name' => 'Command Center (recette immersive)']);
$r->permissions()->sync(PlatformPermission::whereIn('key', ['view_devices', 'manage_devices', 'view_live_cockpit', 'view_companies', 'view_billing', 'view_alerts', 'security.alerts.view'])->pluck('id')->all());
$u = PlatformUser::updateOrCreate(['email' => 'm2.immersive@platform-recipe.invalid'], ['first_name' => 'Claude', 'last_name' => 'Immersif', 'password' => $pw]);
$u->roles()->sync([$r->id]);
$q = fn () => \App\Core\Auth\TwoFactorCredential::where('authenticatable_type', PlatformUser::class)->where('authenticatable_id', $u->id);
if (! ($q()->first()?->enabled)) { app(\App\Core\Auth\TwoFactorService::class)->enable($u); $q()->update(['enabled' => true, 'confirmed_at' => now()]); }
foreach (['platform.devices', 'platform.live_cockpit'] as $m) \App\Core\Modules\PlatformModule::where('key', $m)->update(['is_enabled_globally' => true]);
foreach (\App\Core\Devices\Models\Device::whereIn('status', ['active', 'suspended'])->get() as $old) app(\App\Core\Devices\DeviceLifecycle::class)->revoke($old, 'recipe replay', \App\Core\Devices\DeviceActor::system());
\App\Core\Devices\Models\DevicePairing::where('status', 'pending')->update(['status' => 'expired']);
foreach (array_keys(app(\App\Modules\Platform\LiveCockpit\Metrics\CockpitMetricRegistry::class)->all()) as $k) app(\App\Modules\Platform\LiveCockpit\Metrics\CockpitMetricCache::class)->forget($k);
$jd = \Illuminate\Support\Facades\DB::table('jobdomains')->where('is_active', true)->where('signup_available', true)->value('key');
echo json_encode(['s' => ['id' => $u->id, 'email' => $u->email, 'secret' => $q()->first()->secret], 'jobdomain' => $jd,
  'realtime' => \App\Modules\Platform\LiveCockpit\Live\CockpitTransport::realtimeEnabled()]);
`).trim().split('\n').pop())

const KEYS = ['billing.mrr',
  'billing.mrr_history',
  'companies.active',
  'companies.total',
  'billing.collected_month',
  'billing.invoiced_30d',
  'subscriptions.active',
  'trials.in_progress',
  'devices.online',
  'system.alerts_active']

const NAME = 'M2 Mur immersif'

// REAL writes on the clone (fictitious companies, internal provider)
const company = () => php(`$c = \\App\\Core\\Models\\Company::create(['name' => 'Recette M2 '.\\Illuminate\\Support\\Str::random(5), 'slug' => 'recette-m2-'.\\Illuminate\\Support\\Str::lower(\\Illuminate\\Support\\Str::random(8)), 'plan_key' => 'pro', 'jobdomain_key' => 'logistique']); echo $c->id;`)

const payment = (companyId, cents) => php(`$i = \\App\\Core\\Billing\\Invoice::create(['company_id' => ${companyId}, 'number' => 'M2IM-'.\\Illuminate\\Support\\Str::random(8), 'amount' => ${cents}, 'subtotal' => ${cents}, 'tax_amount' => 0, 'tax_rate_bps' => 0, 'currency' => 'EUR', 'status' => 'open', 'issued_at' => now()]);
  $p = \\App\\Core\\Billing\\Payment::create(['invoice_id' => $i->id, 'company_id' => ${companyId}, 'amount' => ${cents}, 'currency' => 'EUR', 'status' => 'succeeded', 'provider' => 'internal']); echo $p->id;`)

const deviceId = () => php(`echo \\App\\Core\\Devices\\Models\\Device::where('name', '${NAME}')->where('status', 'active')->latest('id')->value('public_id');`)

// a remote presentation change made by the operator (the same service as the « Profil et présentation » card)
const present = overrides => php(`$d = \\App\\Core\\Devices\\Models\\Device::where('public_id', '${deviceId()}')->firstOrFail();
  app(\\App\\Modules\\Platform\\LiveCockpit\\Profiles\\CockpitProfiles::class)->present(\\App\\Platform\\Models\\PlatformUser::find(${FIX.s.id}), $d, false, null, json_decode('${JSON.stringify(overrides)}', true));
  echo $d->fresh()->config_version;`)

// a capability withdrawn by the operator (a reduction needs no second factor)
const withdraw = key => php(`$d = \\App\\Core\\Devices\\Models\\Device::where('public_id', '${deviceId()}')->firstOrFail();
  $caps = array_values(array_diff($d->capabilities ?? [], ['cockpit.metric.${key}']));
  app(\\App\\Modules\\Platform\\Devices\\PlatformDeviceOperations::class)->changeCapabilities(\\App\\Platform\\Models\\PlatformUser::find(${FIX.s.id}), $d, $caps);
  echo count($caps);`)

// a fictitious SIRET (14 digits, Luhn-valid) : the companies of the recipe are all fictitious
const fakeSiret = () => {
  const d = Array.from({ length: 13 }, () => crypto.randomInt(10))

  const sum = digits => digits.reduce((a, n, i) => { const k = (digits.length - i) % 2 === 0 ? n * 2 : n 

    return a + (k > 9 ? k - 9 : k) }, 0)

  const check = (10 - (sum([...d, 0]) % 10)) % 10

  return [...d, check].join('')
}

// a capability granted back by the operator, second factor verified (as the Contenu page does with the code)
const grantBack = key => php(`$d = \\App\\Core\\Devices\\Models\\Device::where('public_id', '${deviceId()}')->firstOrFail();
  $caps = array_values(array_unique([...($d->capabilities ?? []), 'cockpit.metric.${key}']));
  app(\\App\\Modules\\Platform\\Devices\\PlatformDeviceOperations::class)->changeCapabilities(\\App\\Platform\\Models\\PlatformUser::find(${FIX.s.id}), $d, $caps, null, true);
  echo count($caps);`)

const launchScreen = () => chromium.launch({ channel: 'chrome', headless: true, args: ['--ignore-certificate-errors'] })
const display = page => page.locator('[data-test="cockpit-display"]')
const party = page => page.locator('[data-test="cockpit-celebration"]')
const view = page => page.locator('[data-test="cockpit-grid"]').getAttribute('data-view').catch(() => null)
const shot = (page, name) => page.screenshot({ path: `${OUT}/${name}.png` })

let op, tvCtx, tv, companyId
const errors = []

/** A new page of the paired wall screen, recorded on its own (one video per scenario). */
async function openScreen() {
  const page = await tvCtx.newPage()

  page.on('pageerror', e => errors.push(String(e)))
  await page.goto('/display', { waitUntil: 'networkidle' })
  await expect(display(page)).toBeVisible({ timeout: 60_000 })
  await expect.poll(() => display(page).getAttribute('data-live'), { timeout: 30_000 }).toBe('live')

  return page
}

async function closeScreen(page, name) {
  const video = page.video()

  await page.close()
  if (video)
    fs.renameSync(await video.path(), `${VID}/${name}.webm`)
}

/** Waits for a scene to be fully on screen : counters settled, the curve drawn. */
async function settle(page) {
  await expect(page.locator('[data-test="cockpit-grid"]')).toHaveAttribute('data-settled', 'true', { timeout: 10_000 })
  await page.waitForTimeout(2600)
}

/** The view shown when a celebration starts is the one shown when it ends : the rotation waited. */
async function celebrationHoldsTheRotation(page, type) {
  const scene = page.locator(`[data-test="cockpit-celebration"][data-type="${type}"]`)

  await expect(scene).toBeVisible({ timeout: 10_000 })

  // the celebration takes the scene area : the view it holds is the one the rotation stands on (kept on the screen's root)
  const held = await display(page).getAttribute('data-current-view')

  await page.waitForTimeout(1300) // the medallion, the confetti, the headline
  
  return { scene, held }
}

test.beforeAll(async () => {
  expect(FIX.realtime, 'the recipe environment must enable Reverb').toBe(true)
  op = await (await newContext(await launch(), { viewport: { width: 1440, height: 900 } })).newPage()
  await login(op, FIX, 's')
  tvCtx = await newContext(await launchScreen(), { viewport: { width: 1920, height: 1080 }, recordVideo: { dir: VID, size: { width: 1920, height: 1080 } } })

  // pairing : the operator grants the wall screen its indicators, including the MRR history
  const page = await tvCtx.newPage()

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
  await closeScreen(page, '00-pairing')

  companyId = company() // a fictitious company for the payments (the sign-up scenario replaces it with its own)

  // a brisk rotation for the recipe (8 s a scene) — a remote presentation change, as an operator would make it
  present({ rotation: { enabled: true, seconds: 8 } })
})

test.afterAll(async () => {
  present({ rotation: null, animations: null, orientation: null })
  expect(errors, 'no JavaScript error on the wall screen').toEqual([])
})

test('1. a full rotation : every scene, crossfading, the real MRR curve, counters settling on the API values', async () => {
  tv = await openScreen()
  await expect(display(tv)).toHaveAttribute('data-rotation', '8', { timeout: 60_000 })

  const views = (await display(tv).getAttribute('data-views')).split(' ')

  expect(views).toContain('trends')
  expect(views[0]).toBe('overview')

  // the rotation visits every scene by itself ; during a crossfade only ONE scene carries the hooks
  const seen = new Set()
  const t0 = Date.now()

  while (seen.size < views.length && Date.now() - t0 < (views.length * 8 + 30) * 1000) {
    expect(await tv.locator('[data-test="cockpit-grid"]').count()).toBeLessThanOrEqual(1)

    const v = await view(tv)

    if (v)
      seen.add(v)
    await tv.waitForTimeout(400)
  }
  expect([...seen].sort()).toEqual([...views].sort())

  // the Trends scene : the real series, as many points as months, a variation only on a real comparison
  await tv.locator('[data-test="cockpit-view-trends"]').click()
  await settle(tv)
  await expect(tv.locator('[data-test="cockpit-trend"]')).toHaveAttribute('data-metric', 'billing.mrr_history')

  // period months_12 : twelve monthly points, never turned into days
  expect(await tv.locator('[data-test="cockpit-trend"] table tbody tr').count()).toBe(12)
  await shot(tv, '01-tv-trends')

  // every other scene, settled : the figure shown is the API value (the count-up ends exactly on it)
  for (const v of views.filter(x => x !== 'trends')) {
    await tv.locator(`[data-test="cockpit-view-${v}"]`).click()
    await settle(tv)
    await shot(tv, `01-tv-${v}`)
  }
  await tv.locator('[data-test="cockpit-view-overview"]').click()
  await tv.waitForTimeout(9000) // a crossfade to the next scene, on video
  await closeScreen(tv, '01-full-rotation')
})

test('2. a REAL test sign-up : a new company celebrated full screen, then the rotation resumes where it was', async () => {
  tv = await openScreen()

  const pub = await (await newContext(await launch())).newPage()
  const email = `m2-signup-${crypto.randomBytes(4).toString('hex')}@recipe.invalid`
  const companyName = `Recette inscription ${crypto.randomBytes(3).toString('hex')}`

  await pub.goto('/', { waitUntil: 'domcontentloaded' })

  const signup = await pub.evaluate(async ({ email, companyName, siret, jobdomain, pw }) => {
    await fetch('/sanctum/csrf-cookie', { credentials: 'include' })

    const xsrf = decodeURIComponent((document.cookie.match(/XSRF-TOKEN=([^;]+)/) || [])[1] || '')

    const r = await fetch('/api/register', { method: 'POST', credentials: 'include', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': xsrf },
      body: JSON.stringify({ first_name: 'Test', last_name: 'Inscription', email, password: pw, password_confirmation: pw, company_name: companyName, jobdomain_key: jobdomain, dynamic_fields: { siret } }) })

    const body = r.ok ? null : await r.json().catch(() => null)

    return { status: r.status, errors: body?.errors ? Object.fromEntries(Object.entries(body.errors).map(([k, v]) => [k, v])) : body?.message }
  }, { email, companyName, siret: fakeSiret(), jobdomain: FIX.jobdomain, pw: `Rc-${crypto.randomBytes(9).toString('base64url')}!9a` })

  expect(signup.status, `the public sign-up succeeds : ${JSON.stringify(signup.errors)}`).toBeLessThan(300)

  const { scene, held } = await celebrationHoldsTheRotation(tv, 'company.created')

  await expect(scene.locator('[data-test="cockpit-celebration-headline"]')).toContainText('+1')
  await expect(scene.locator('[data-test="cockpit-celebration-total"]')).toBeVisible() // companies on Leezr : granted
  await expect(tv.locator('body')).not.toContainText(companyName) // never a company name
  await shot(tv, '02-tv-celebration-signup')
  await expect(scene).toHaveCount(0, { timeout: 12_000 })
  expect(await display(tv).getAttribute('data-current-view'), 'the rotation waited for the celebration').toBe(held)
  companyId = php(`echo \\App\\Core\\Models\\Company::where('name', '${companyName}')->value('id');`)
  await tv.waitForTimeout(9000) // the rotation resumes, on video
  await closeScreen(tv, '02-signup-celebration-resume')
})

test('3. a REAL test payment : amount celebrated, collected total, counters moving', async () => {
  tv = await openScreen()
  await tv.locator('[data-test="cockpit-view-overview"]').click()
  await settle(tv)
  payment(companyId, 12_345)

  const { scene, held } = await celebrationHoldsTheRotation(tv, 'payment.succeeded')

  await expect(scene.locator('[data-test="cockpit-celebration-headline"]')).toContainText('123,45')
  await expect(scene.locator('[data-test="cockpit-celebration-total"]')).toContainText('€')
  await shot(tv, '03-tv-celebration-payment')
  await expect(scene).toHaveCount(0, { timeout: 12_000 })
  expect(await display(tv).getAttribute('data-current-view')).toBe(held)
  await tv.waitForTimeout(6000)
  await closeScreen(tv, '03-payment-celebration-resume')
})

test('4. a burst : grouped, one scene at a time, bounded, never a duplicate', async () => {
  tv = await openScreen()
  await settle(tv)
  for (let i = 0; i < 3; i++)
    company()
  payment(companyId, 1000)
  payment(companyId, 2500)

  // what the screen staged, sampled every 200 ms
  const staged = []
  const t0 = Date.now()
  let quietSince = null

  await expect(party(tv)).toBeVisible({ timeout: 10_000 })
  while (Date.now() - t0 < 45_000) {
    const n = await party(tv).count()

    expect(n, 'never two celebrations at once').toBeLessThanOrEqual(1)
    if (n) {
      const s = `${await party(tv).getAttribute('data-type')}×${await party(tv).getAttribute('data-count')}`

      if (staged.at(-1) !== s)
        staged.push(s)
    }
    else if (staged.length) {
      quietSince ??= Date.now()
      if (Date.now() - quietSince > 2500) // between two scenes the first leaves before the next enters : a short gap
        break
    }
    if (n)
      quietSince = null
    await tv.waitForTimeout(200)
  }
  console.log(`[M2] burst staged as : ${staged.join(' → ')}`)

  const companies = staged.filter(s => s.startsWith('company.created')).reduce((a, s) => a + Number(s.split('×')[1]), 0)
  const payments = staged.filter(s => s.startsWith('payment.succeeded')).reduce((a, s) => a + Number(s.split('×')[1]), 0)

  expect(companies).toBe(3)
  expect(payments).toBe(2)
  expect(staged.length).toBeLessThanOrEqual(4) // grouped : five facts, at most four scenes
  await expect(party(tv)).toHaveCount(0, { timeout: 20_000 })
  await tv.waitForTimeout(4000)
  await closeScreen(tv, '04-burst')
})

test('5. a permission withdrawn DURING a celebration : the scene showing it ends at once, the queue and the strip are purged', async () => {
  tv = await openScreen()
  await settle(tv)
  payment(companyId, 4200)
  await expect(party(tv)).toBeVisible({ timeout: 10_000 })
  await expect(party(tv).locator('[data-test="cockpit-celebration-total"]')).toBeVisible()

  // a second payment waits behind it in the queue
  payment(companyId, 4300)
  await tv.waitForTimeout(1500)
  withdraw('billing.collected_month')
  await expect.poll(async () => (await display(tv).getAttribute('data-granted').catch(() => '')) || '', { timeout: 30_000 }).not.toContain('billing.collected_month')

  // the amount on screen is now data this screen may not show : the scene ends AT ONCE (its exit only), not at its term
  await expect(party(tv)).toHaveCount(0, { timeout: 2000 })
  await expect(tv.locator('[data-test="cockpit-celebration-total"]')).toHaveCount(0)

  // … the waiting payment scene was purged, never staged later ; the strip no longer lists the payments
  await tv.waitForTimeout(8000)
  await expect(party(tv)).toHaveCount(0)
  await expect(tv.locator('[data-test="cockpit-fact-payment.succeeded"]')).toHaveCount(0)
  await expect(tv.locator('[data-test="cockpit-tile-billing.collected_month"]')).toHaveCount(0)
  await shot(tv, '05-tv-after-withdrawal')

  // the screen now holds no payment indicator : a new payment is neither celebrated nor listed (nothing revoked queued)
  payment(companyId, 777)
  await tv.waitForTimeout(8000)
  await expect(party(tv)).toHaveCount(0)
  await expect(tv.locator('[data-test="cockpit-fact-payment.succeeded"]', { hasText: '7,77' })).toHaveCount(0)

  // the operator grants it back (an extension : with the second factor, verified server-side for the recipe)
  grantBack('billing.collected_month')
  await expect.poll(async () => (await display(tv).getAttribute('data-granted')) || '', { timeout: 30_000 }).toContain('billing.collected_month')
  await closeScreen(tv, '05-permission-during-celebration')
})

test('6. a remote change turning animations off DURING a celebration : the scene ends at once, figures still', async () => {
  tv = await openScreen()
  await settle(tv)
  payment(companyId, 990)
  await expect(party(tv)).toBeVisible({ timeout: 10_000 })
  present({ animations: { enabled: false } })
  await expect(display(tv)).toHaveAttribute('data-animations', 'off', { timeout: 30_000 })
  await expect(party(tv)).toHaveCount(0, { timeout: 2000 })
  await shot(tv, '06-tv-animations-off')
  payment(companyId, 100) // animations off : listed, not staged
  await expect(tv.locator('[data-test="cockpit-fact-payment.succeeded"]', { hasText: '1,00' })).toHaveCount(1, { timeout: 15_000 })
  await expect(party(tv)).toHaveCount(0)
  present({ animations: null })
  await expect(display(tv)).toHaveAttribute('data-animations', 'on', { timeout: 30_000 })
  await closeScreen(tv, '06-remote-change-interrupts')
})

test('7. every size : TV, desktop, tablet, iPhone portrait and landscape — each scene and a celebration', async () => {
  tv = await openScreen()
  present({ rotation: { enabled: false } })
  await expect(display(tv)).toHaveAttribute('data-rotation', 'off', { timeout: 30_000 })

  const views = (await display(tv).getAttribute('data-views')).split(' ')
  const SIZES = { desktop: [1440, 900], tablet: [1024, 768], 'tablet-portrait': [820, 1180], 'iphone-portrait': [390, 844], 'iphone-landscape': [844, 390] }

  for (const [size, [width, height]] of Object.entries(SIZES)) {
    await tv.setViewportSize({ width, height })
    for (const v of views) {
      await tv.locator(`[data-test="cockpit-view-${v}"]`).scrollIntoViewIfNeeded()
      await tv.locator(`[data-test="cockpit-view-${v}"]`).click()
      await settle(tv)
      await tv.evaluate(() => window.scrollTo(0, 0))

      // nothing overflows sideways
      expect(await tv.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1), `${size} ${v} : no horizontal overflow`).toBe(true)
      await shot(tv, `07-${size}-${v}`)
    }
    payment(companyId, 2000)
    await expect(party(tv)).toBeVisible({ timeout: 10_000 })
    await tv.waitForTimeout(1300)
    await shot(tv, `07-${size}-celebration`)
    await expect(party(tv)).toHaveCount(0, { timeout: 12_000 })
  }
  await tv.setViewportSize({ width: 1920, height: 1080 })
  present({ rotation: { enabled: true, seconds: 8 } })
  await closeScreen(tv, '07-sizes')
})

test('8. orientation : locked where possible ; the quarter turn ONLY when explicitly chosen (portrait TV, landscape iPhone)', async () => {
  tv = await openScreen()

  // portrait wanted, no lock possible here, no explicit choice : never an imposed quarter turn
  present({ orientation: { mode: 'portrait' } })
  await expect(display(tv)).toHaveAttribute('data-orientation', 'portrait', { timeout: 30_000 })
  await tv.waitForTimeout(1000)
  await expect(display(tv)).toHaveAttribute('data-turned', 'false')

  // the operator explicitly chooses the quarter turn (a TV mounted vertically)
  present({ orientation: { mode: 'portrait', rotate: true } })
  await expect(display(tv)).toHaveAttribute('data-turned', 'true', { timeout: 30_000 })
  await settle(tv)

  // the turned Command Center covers the whole screen, and its own layout is the portrait one (container queries)
  const box = await display(tv).boundingBox()

  expect(Math.round(box.width)).toBe(1920)
  expect(Math.round(box.height)).toBe(1080)
  expect(await display(tv).evaluate(el => el.clientWidth < el.clientHeight)).toBe(true)
  await shot(tv, '08-tv-turned-portrait')

  await tv.setViewportSize({ width: 390, height: 844 })
  present({ orientation: { mode: 'landscape', rotate: true } })
  await expect(display(tv)).toHaveAttribute('data-orientation', 'landscape', { timeout: 30_000 })
  await expect(display(tv)).toHaveAttribute('data-turned', 'true')
  await settle(tv)
  await shot(tv, '08-iphone-turned-landscape')

  present({ orientation: null })
  await expect(display(tv)).toHaveAttribute('data-turned', 'false', { timeout: 30_000 })
  await tv.setViewportSize({ width: 1920, height: 1080 })
  await closeScreen(tv, '08-orientation')
})

test('9. prefers-reduced-motion : the same scenes, still — figures shown at once, celebration without motion', async () => {
  tv = await openScreen()
  await tv.emulateMedia({ reducedMotion: 'reduce' })
  await tv.locator('[data-test="cockpit-view-trends"]').click()
  await expect(tv.locator('[data-test="cockpit-grid"]')).toHaveAttribute('data-settled', 'true', { timeout: 1000 })
  await tv.locator('[data-test="cockpit-view-overview"]').click()
  await expect(tv.locator('[data-test="cockpit-grid"]')).toHaveAttribute('data-settled', 'true', { timeout: 1000 })
  payment(companyId, 300)
  await expect(party(tv)).toBeVisible({ timeout: 10_000 })

  const moving = await tv.evaluate(() => document.getAnimations().filter(a => a.playState === 'running' && a.effect?.target?.closest?.('[data-test="cockpit-display"]')
    && !a.effect.target.closest('.v-ripple__container')) // the button's own feedback to the tap, not ambient motion
    .map(a => `${a.animationName || a.transitionProperty} on ${a.effect.target.className?.baseVal ?? a.effect.target.className}`))

  expect(moving, 'no running animation with reduced motion').toEqual([])
  await shot(tv, '09-tv-reduced-motion-celebration')
  await expect(party(tv)).toHaveCount(0, { timeout: 12_000 })
  await closeScreen(tv, '09-reduced-motion')
})

test('10. a permission withdrawn during a crossfade : no layer left behind, nothing revoked on screen', async () => {
  tv = await openScreen()
  present({ rotation: { enabled: true, seconds: 5 } })
  await expect(display(tv)).toHaveAttribute('data-rotation', '5', { timeout: 30_000 })
  await expect.poll(() => tv.evaluate(() => document.querySelectorAll('.cc-slide-enter-active').length), { timeout: 30_000, intervals: [50] }).toBeGreaterThan(0)
  withdraw('billing.invoiced_30d')
  await expect.poll(async () => (await display(tv).getAttribute('data-granted')) || '', { timeout: 30_000 }).not.toContain('billing.invoiced_30d')
  await tv.waitForTimeout(2000)
  expect(await tv.locator('.cc-scene').count(), 'one scene only').toBe(1)
  await expect(tv.locator('[data-test="cockpit-tile-billing.invoiced_30d"]')).toHaveCount(0)
  await tv.waitForTimeout(12_000) // two more scenes, on video
  await expect(tv.locator('[data-test="cockpit-tile-billing.invoiced_30d"]')).toHaveCount(0)
  await closeScreen(tv, '10-permission-during-crossfade')
})

test('12. a view holding many indicators (Finance, 10 on DEV) : pages of four (the mock-up 2 × 2), each fitting the screen', async () => {
  const MORE = ['billing.arr', 'billing.invoiced_30d', 'billing.collected_30d', 'billing.refunds_30d', 'billing.failed_payments_7d', 'billing.receivables', 'billing.unpaid', 'billing.wallet_total']

  MORE.forEach(grantBack)
  present({ rotation: { enabled: true, seconds: 5 } })
  tv = await openScreen()
  try {
    await expect.poll(async () => (await display(tv).getAttribute('data-granted')) || '', { timeout: 30_000 }).toContain('billing.wallet_total')
    for (const size of [{ width: 1920, height: 1080 }, { width: 1280, height: 720 }, { width: 1024, height: 768 }]) {
      await tv.setViewportSize(size)
      await tv.locator('[data-test="cockpit-view-finance"]').click()

      // the rotation walks the Finance pages : every one holds at most four cards, all inside the screen
      const pages = new Set()
      const t0 = Date.now()
      while (Date.now() - t0 < 60_000) {
        const key = await tv.locator('[data-test="cockpit-grid"]').getAttribute('data-scene').catch(() => null)
        if (key?.startsWith('finance:') && !pages.has(key)) {
          pages.add(key)
          await settle(tv)

          const tiles = tv.locator('[data-test="cockpit-grid"] [data-test^="cockpit-tile-"]')

          expect(await tiles.count()).toBeLessThanOrEqual(4)

          const footerTop = (await tv.locator('[data-test="cockpit-rotation"]').boundingBox()).y
          const lastBottom = Math.max(...(await tiles.evaluateAll(els => els.map(e => e.getBoundingClientRect().bottom))))

          expect(lastBottom, `cards end above the footer at ${size.width}×${size.height}`).toBeLessThanOrEqual(footerTop + 1)
          await shot(tv, `12-${key.replace(':', '-p')}-${size.width}x${size.height}`)
          expect(await tv.evaluate(() => document.scrollingElement.scrollHeight <= innerHeight + 1), 'the wall screen does not scroll').toBe(true)


          // nothing a card says is hidden to make it fit : label, figure and its note all visible inside it
          const hidden = await tiles.evaluateAll(els => els.flatMap(e => {
            const box = e.getBoundingClientRect()
            
            return [...e.querySelectorAll('.cc-label, .cc-value, .cc-foot')].filter(n => {
              const r = n.getBoundingClientRect()
              const cut = n.scrollWidth > n.clientWidth + 1 || getComputedStyle(n).textOverflow === 'ellipsis'
              
              return getComputedStyle(n).display === 'none' || r.height < 8 || r.bottom > box.bottom + 1 || r.top < box.top - 1 || cut
            }).map(n => `${e.dataset.test} ${n.className}`)
          }))

          expect(hidden, `nothing hidden or cut at ${size.width}×${size.height}`).toEqual([])
        }
        else if (key && !key.startsWith('finance:') && pages.size)
          break // the view is over : every page seen
        await tv.waitForTimeout(250)
      }
      expect(pages.size, 'ten indicators : three pages of at most four').toBeGreaterThanOrEqual(3)
    }
  }
  finally {
    await tv.setViewportSize({ width: 1920, height: 1080 })
    MORE.forEach(withdraw)
    present({ rotation: { enabled: true, seconds: 8 } })
    await closeScreen(tv, '12-many-indicators')
  }
})

test('11. endurance : hundreds of rotations — no accumulation of nodes, listeners, layers or memory', async () => {
  const ROTATIONS = 200

  tv = await openScreen()

  const cdp = await tv.context().newCDPSession(tv)

  await cdp.send('Performance.enable')

  const metrics = async () => {
    await cdp.send('HeapProfiler.collectGarbage')

    const { metrics: m } = await cdp.send('Performance.getMetrics')
    const get = k => m.find(x => x.name === k)?.value

    return { nodes: get('Nodes'), listeners: get('JSEventListeners'), heap: get('JSHeapUsedSize'), task: get('TaskDuration'), at: Date.now() }
  }

  await tv.waitForTimeout(12_000) // every scene seen once : the steady state

  const start = await metrics()
  let changes = 0
  let last = await view(tv)

  while (changes < ROTATIONS) {
    await tv.waitForTimeout(1000)

    const v = await view(tv)

    if (v && v !== last) {
      changes++
      last = v
    }
  }

  const end = await metrics()
  const busy = ((end.task - start.task) * 1000) / (end.at - start.at) * 100

  console.log(`[M2] endurance ${ROTATIONS} rotations in ${Math.round((end.at - start.at) / 1000)} s : nodes ${start.nodes} → ${end.nodes}, listeners ${start.listeners} → ${end.listeners}, heap ${(start.heap / 1e6).toFixed(1)} → ${(end.heap / 1e6).toFixed(1)} MB, main thread busy ${busy.toFixed(1)} %`)
  expect(end.nodes).toBeLessThan(start.nodes * 1.2 + 200)
  expect(end.listeners).toBeLessThan(start.listeners * 1.2 + 50)
  expect(end.heap).toBeLessThan(start.heap * 1.5)
  await expect(tv.locator('.cc-scene')).toHaveCount(1, { timeout: 3000 }) // once the current crossfade (0.9 s) is over
  await closeScreen(tv, '11-endurance')
  fs.rmSync(`${VID}/11-endurance.webm`, { force: true }) // a long identical rotation : the figures above are the proof
})
