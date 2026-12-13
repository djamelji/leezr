// ADR-967.10 (LC-2 + LC-3) — joint real recipe of the realtime Live Cockpit and the Platform Command Center.
// Marked clone only, NON super_admin operator with 2FA, screens in SEPARATE browser instances, REAL Reverb behind a
// local WSS proxy (the recipe environment sets BROADCAST_CONNECTION=reverb + LIVE_COCKPIT_REALTIME=true ; see
// docs/bmad/device-manager-live-cockpit/LC-2-3-recette.md). Facts are REAL business writes on the clone (payments,
// companies, invoices) — never a simulated event.
//   DB_DATABASE=leezr_recipe_dm3 E2E_BASE_URL=https://localhost:8967 E2E_DB_DATABASE=leezr_recipe_dm3 \
//   AUDIT_PASSWORD_FILE=<recipe secret file> REVERB_PID_FILE=<pid file of the local reverb:start> \
//   npx playwright test tests/e2e/adr96710-command-center.spec.js
import fs from 'node:fs'
import { execSync } from 'node:child_process'
import { expect, test } from '@playwright/test'
import { control, freshOtp, launch, login, newContext, php, waitState } from './dm3-devices.js'
import { recipePhp } from './recipe.js'

const OUT = 'docs/bmad/device-manager-live-cockpit/e2e-lc23'

fs.mkdirSync(OUT, { recursive: true })
test.setTimeout(1_200_000)
test.describe.configure({ mode: 'serial' })

const FIX = JSON.parse(recipePhp(String.raw`<?php
use App\Platform\Models\PlatformUser; use App\Platform\Models\PlatformRole; use App\Platform\Models\PlatformPermission;
$pw = trim(file_get_contents(getenv('AUDIT_PASSWORD_FILE')));
$r = PlatformRole::firstOrCreate(['key' => 'lc23_screens'], ['name' => 'Command Center (recette LC-2/3)']);
$r->permissions()->sync(PlatformPermission::whereIn('key', ['view_devices', 'manage_devices', 'view_live_cockpit', 'view_companies', 'view_billing', 'view_alerts', 'security.alerts.view'])->pluck('id')->all());
$u = PlatformUser::updateOrCreate(['email' => 'lc23.s@platform-recipe.invalid'], ['first_name' => 'Camille', 'last_name' => 'Cockpit', 'password' => $pw]);
$u->roles()->sync([$r->id]);
$q = fn () => \App\Core\Auth\TwoFactorCredential::where('authenticatable_type', PlatformUser::class)->where('authenticatable_id', $u->id);
if (! ($q()->first()?->enabled)) { app(\App\Core\Auth\TwoFactorService::class)->enable($u); $q()->update(['enabled' => true, 'confirmed_at' => now()]); }
foreach (['platform.devices', 'platform.live_cockpit'] as $m) \App\Core\Modules\PlatformModule::where('key', $m)->update(['is_enabled_globally' => true]);
// clone hygiene : screens of earlier recipes revoked (they would be signalled too and blur the measures)
foreach (\App\Core\Devices\Models\Device::whereIn('status', ['active', 'suspended'])->get() as $old) app(\App\Core\Devices\DeviceLifecycle::class)->revoke($old, 'recipe replay', \App\Core\Devices\DeviceActor::system());
\App\Core\Devices\Models\DevicePairing::where('status', 'pending')->update(['status' => 'expired']);
foreach (array_keys(app(\App\Modules\Platform\LiveCockpit\Metrics\CockpitMetricRegistry::class)->all()) as $k) app(\App\Modules\Platform\LiveCockpit\Metrics\CockpitMetricCache::class)->forget($k);
echo json_encode(['s' => ['id' => $u->id, 'email' => $u->email, 'secret' => $q()->first()->secret],
  'realtime' => \App\Modules\Platform\LiveCockpit\Live\CockpitTransport::realtimeEnabled()]);
`).trim().split('\n').pop())

// REAL business writes on the clone (fictitious companies, internal provider — no payment service is called)
const company = () => php(`$c = \\App\\Core\\Models\\Company::create(['name' => 'Recette LC23 '.\\Illuminate\\Support\\Str::random(5), 'slug' => 'recette-lc23-'.\\Illuminate\\Support\\Str::lower(\\Illuminate\\Support\\Str::random(8)), 'plan_key' => 'pro', 'jobdomain_key' => 'logistique']); echo $c->id;`)

const payment = (companyId, cents) => php(`$i = \\App\\Core\\Billing\\Invoice::create(['company_id' => ${companyId}, 'number' => 'LC23-'.\\Illuminate\\Support\\Str::random(8), 'amount' => ${cents}, 'subtotal' => ${cents}, 'tax_amount' => 0, 'tax_rate_bps' => 0, 'currency' => 'EUR', 'status' => 'open', 'issued_at' => now()]);
  $p = \\App\\Core\\Billing\\Payment::create(['invoice_id' => $i->id, 'company_id' => ${companyId}, 'amount' => ${cents}, 'currency' => 'EUR', 'status' => 'succeeded', 'provider' => 'internal']); echo $p->id;`)

const granted = async page => (await page.locator('[data-test="cockpit-display"]').getAttribute('data-granted').catch(() => null))?.split(' ').filter(Boolean) ?? []
const live = page => page.locator('[data-test="cockpit-display"]').getAttribute('data-live')
const shot = (page, name) => page.screenshot({ path: `${OUT}/${name}.png` })
const latency = page => page.evaluate(() => window.__leezrCockpitLatency?.() ?? null)

let op, tv, phone, tvCtx, phoneCtx, companyId

async function pair(page, name, keys) {
  await page.goto('/display', { waitUntil: 'networkidle' })
  await waitState(page, 'pairing')

  const code = (await page.locator('[data-test="display-user-code"]').innerText()).trim()

  await op.goto('/platform/live-cockpit/devices/pair', { waitUntil: 'networkidle' })
  await op.locator('[data-test="pair-user-code"] input').fill(code)
  await op.locator('[data-test="pair-find"]').click()
  await op.locator('[data-test="pair-name"] input').fill(name)
  await expect(op.locator('[data-test="capability-picker"]')).toBeVisible()
  for (const k of keys)
    await op.locator(`[data-test="capability-cockpit.metric.${k}"] input`).check()
  await op.locator('[data-test="pair-acknowledge"] input').check()
  await op.locator('[data-test="pair-code-matches"] input').check()
  await op.locator('[data-test="pair-otp"] input').fill(await freshOtp(FIX, 's', op))
  await op.locator('[data-test="pair-approve"]').click()
  await expect(op.getByText('Appareil approuvé')).toBeVisible()
  await expect(page).toHaveURL(/\/display\/live-cockpit$/, { timeout: 60_000 })
}

test.beforeAll(async () => {
  expect(FIX.realtime, 'the recipe environment must enable Reverb (see the recipe doc)').toBe(true)
  op = await (await newContext(await launch(), { viewport: { width: 1440, height: 900 } })).newPage()
  await login(op, FIX, 's')
  tvCtx = await newContext(await launch(), { viewport: { width: 1920, height: 1080 } }) // wall TV
  phoneCtx = await newContext(await launch(), { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true, reducedMotion: 'reduce' })
  tv = await tvCtx.newPage()
  phone = await phoneCtx.newPage()
  companyId = company()
})

test('1. a paired screen becomes the Command Center : LIVE on the real transport, clock, views and rotation', async () => {
  // overview cards : same height, aligned footers — empty first (the clone's screens were revoked), desktop + mobile
  const cards = async () => Promise.all(['overview-screens', 'overview-alerts'].map(k => op.locator(`[data-test="${k}"]`).boundingBox()))

  await op.goto('/platform/live-cockpit/overview', { waitUntil: 'networkidle' })
  await expect(op.locator('[data-test="overview-alerts-empty"]')).toBeVisible()
  let [a, b] = await cards()
  expect(Math.abs(a.height - b.height)).toBeLessThan(2)
  await shot(op, '00a-overview-empty-desktop')
  await op.setViewportSize({ width: 390, height: 844 })
  await op.reload({ waitUntil: 'networkidle' })
  await shot(op, '00b-overview-empty-mobile')
  await op.setViewportSize({ width: 1440, height: 900 })
  await op.reload({ waitUntil: 'networkidle' })
  await pair(tv, 'LC23 Mur direction', ['companies.total', 'companies.active', 'billing.collected_month', 'billing.mrr', 'billing.invoiced_30d', 'devices.online', 'system.alerts_active'])
  await expect(tv.locator('[data-test="cockpit-display"]')).toBeVisible()
  await expect.poll(() => live(tv), { timeout: 30_000 }).toBe('live')
  await expect(tv.locator('[data-test="cockpit-live"]')).toHaveAttribute('data-transport', 'reverb')
  await expect(tv.locator('[data-test="cockpit-live"]')).toContainText('LIVE')
  expect((await granted(tv)).sort()).toEqual(['billing.collected_month', 'billing.invoiced_30d', 'billing.mrr', 'companies.active', 'companies.total', 'devices.online', 'system.alerts_active'])


  // the clock moves every second
  const c1 = await tv.locator('[data-test="cockpit-clock"]').innerText()

  await tv.waitForTimeout(1500)
  expect(await tv.locator('[data-test="cockpit-clock"]').innerText()).not.toBe(c1)

  // the default views, only those with granted metrics and something of their own to show : overview, finance, systems
  // (no activity metric ; commercial would only repeat the overview's companies.active / companies.total — not shown)
  await expect(tv.locator('[data-test^="cockpit-view-"]')).toHaveCount(3)
  await expect(tv.locator('[data-test="cockpit-view-activity"]')).toHaveCount(0)
  await expect(tv.locator('[data-test="cockpit-view-commercial"]')).toHaveCount(0)
  await expect(tv.locator('[data-test="cockpit-rotation"]')).toBeVisible()

  const v1 = await tv.locator('[data-test="cockpit-grid"]').getAttribute('data-view')

  await expect.poll(() => tv.locator('[data-test="cockpit-grid"]').getAttribute('data-view'), { timeout: 30_000 }).not.toBe(v1)
  await control(tv, 'cockpit-view-overview')
  await tv.waitForTimeout(900) // the view's entrance animation
  await shot(tv, '01-command-center-tv-live')
  await op.goto('/platform/live-cockpit/overview', { waitUntil: 'networkidle' })
  ;[a, b] = await cards()
  expect(Math.abs(a.height - b.height)).toBeLessThan(2)
  await shot(op, '01a-overview-data-desktop')
  await op.setViewportSize({ width: 390, height: 844 })
  await op.reload({ waitUntil: 'networkidle' })
  await op.locator('[data-test="overview-screens"]').scrollIntoViewIfNeeded()
  await shot(op, '01b-overview-data-mobile')
  await op.setViewportSize({ width: 1440, height: 900 })
  await op.reload({ waitUntil: 'networkidle' })

  // no fake data, no simulation control
  await expect(tv.getByRole('button', { name: /simul|test|démo/i })).toHaveCount(0)
})

test('2. a real payment : signal, refreshed value, celebration — once', async () => {
  await control(tv, 'cockpit-view-overview')
  await expect(tv.locator('[data-test="cockpit-grid"]')).toHaveAttribute('data-settled', 'true', { timeout: 10_000 }) // the entry count-up is over

  const before = await tv.locator('[data-test="cockpit-tile-billing.collected_month"] [data-test="cockpit-value"]').innerText()
  const t0 = Date.now()

  payment(companyId, 12_345)
  await expect(tv.locator('[data-test="cockpit-celebration"]')).toBeVisible({ timeout: 5000 })
  console.log(`[LC23] payment → celebration on screen in ${Date.now() - t0} ms (includes the recipe's PHP process start)`)
  await expect(tv.locator('[data-test="cockpit-celebration"]')).toHaveAttribute('data-type', 'payment.succeeded')
  await expect(tv.locator('[data-test="cockpit-celebration"]')).toContainText('123,45')
  await tv.waitForTimeout(500) // the celebration's entrance
  await shot(tv, '02-payment-celebration')
  await control(tv, 'cockpit-view-overview')
  await expect.poll(() => tv.locator('[data-test="cockpit-tile-billing.collected_month"] [data-test="cockpit-value"]').innerText(), { timeout: 10_000 }).not.toBe(before)
  await expect(tv.locator('[data-test="cockpit-fact-payment.succeeded"]')).toHaveCount(1)
  await tv.waitForTimeout(16_000) // a polling reconciliation in between : still one
  await expect(tv.locator('[data-test="cockpit-fact-payment.succeeded"]')).toHaveCount(1)


  // no company name anywhere on the screen
  const name = php(`echo \\App\\Core\\Models\\Company::find(${companyId})->name;`)

  await expect(tv.locator('body')).not.toContainText(name)
})

test('3. a new company : celebration ; no replay after a reload', async () => {
  company()
  await expect(tv.locator('[data-test="cockpit-celebration"][data-type="company.created"]')).toBeVisible({ timeout: 5000 })
  await shot(tv, '03-new-company')
  await tv.reload({ waitUntil: 'networkidle' })
  await expect.poll(() => live(tv), { timeout: 30_000 }).toBe('live')
  await tv.waitForTimeout(3000)
  await expect(tv.locator('[data-test="cockpit-celebration"]')).toHaveCount(0) // the past is never celebrated again
})

test('4. network cut and resume : never a false LIVE, facts caught up, back to realtime', async () => {
  await tvCtx.setOffline(true)
  await expect.poll(() => live(tv), { timeout: 60_000 }).not.toBe('live')
  await shot(tv, '04-network-cut')
  payment(companyId, 500) // happens while the screen is cut off
  await tvCtx.setOffline(false) // back at once : the fact is still RECENT, yet recovered by a resynchronisation
  await expect.poll(() => live(tv), { timeout: 90_000, intervals: [1000] }).toBe('live')

  // the strip shows the latest facts only : the fact made during the cut is identified by its amount
  await expect(tv.locator('[data-test="cockpit-fact-payment.succeeded"]', { hasText: '5,00' })).toHaveCount(1, { timeout: 30_000 }) // caught up by the cursor
  await expect(tv.locator('[data-test="cockpit-celebration"]')).toHaveCount(0) // recovered by a resync : listed, never celebrated, whatever its age
  await shot(tv, '05-back-live')
})

test('5. Reverb down : polling fallback said so, facts still arrive ; Reverb back : LIVE again', async () => {
  const pidFile = process.env.REVERB_PID_FILE

  test.skip(!pidFile, 'REVERB_PID_FILE not given')

  const pid = fs.readFileSync(pidFile, 'utf8').trim()

  execSync(`kill -STOP ${pid}`) // the socket server stops answering (frozen, as a crashed host would)
  try {
    await expect.poll(() => live(tv), { timeout: 150_000, intervals: [2000] }).not.toBe('live')
    await expect(tv.locator('[data-test="cockpit-live"]')).not.toContainText('LIVE')
    await expect(tv.locator('.scene-label', { hasText: 'temps réel' })).toHaveCount(0) // found on DEV : never « temps réel » while polling
    await shot(tv, '06-reverb-down-polling')
    payment(companyId, 700)
    await expect(tv.locator('[data-test="cockpit-fact-payment.succeeded"]', { hasText: '7,00' })).toHaveCount(1, { timeout: 40_000 }) // through polling
  }
  finally {
    execSync(`kill -CONT ${pid}`)
  }
  await expect.poll(() => live(tv), { timeout: 150_000, intervals: [2000] }).toBe('live')
})

test('6. permissions : a phone granted only companies never sees a billing fact ; reduced motion ; phone layout', async () => {
  await pair(phone, 'LC23 Téléphone', ['companies.total', 'companies.active'])
  await expect.poll(() => live(phone), { timeout: 30_000 }).toBe('live')
  payment(companyId, 900)
  company()
  await expect(phone.locator('[data-test="cockpit-fact-company.created"]')).toHaveCount(1, { timeout: 10_000 })
  await expect(phone.locator('[data-test="cockpit-fact-payment.succeeded"]')).toHaveCount(0)
  await phone.waitForTimeout(1000)
  await shot(phone, '07-phone-reduced-motion')

  // OWNER'S CORRECTION — the operator WITHDRAWS an indicator from the TV in Contenu : no second factor field, no code,
  // the TV applies it at once (Reverb config.changed → heartbeat now), no reload ; later payments never reach it
  const tvId = php(`echo \\App\\Core\\Devices\\Models\\Device::where('name', 'LC23 Mur direction')->where('status', 'active')->value('public_id');`)

  await op.goto(`/platform/live-cockpit/devices/${tvId}/content`, { waitUntil: 'networkidle' })
  await op.locator('[data-test="capability-cockpit.metric.billing.collected_month"] input').uncheck()
  await expect(op.locator('[data-test="action-otp"]')).toHaveCount(0) // withdrawal : no 2FA asked
  await expect(op.locator('[data-test="capabilities-no-factor"]')).toBeVisible()
  await shot(op, '09-content-withdrawal-no-2fa')

  // an addition requires the second factor again — its code field, or the notice of a fresh proof of this session
  // (a 2FA validated a few minutes earlier : DM-4 recent step-up) — ; its removal hides both
  await op.locator('[data-test="capability-cockpit.metric.billing.arr"] input').check()
  await expect(op.locator('[data-test="action-otp"], [data-test="capabilities-factor-recent"]').first()).toBeVisible()
  await expect(op.locator('[data-test="capabilities-factor-reason"]')).toBeVisible()
  await op.locator('[data-test="capability-cockpit.metric.billing.arr"] input').uncheck()
  await expect(op.locator('[data-test="action-otp"]')).toHaveCount(0)
  await expect(op.locator('[data-test="capabilities-factor-reason"]')).toHaveCount(0)

  const t0 = Date.now()

  await op.locator('[data-test="action-confirm"]').click()
  await expect(op).toHaveURL(new RegExp(`/platform/live-cockpit/devices/${tvId}$`))
  await expect.poll(async () => (await granted(tv)).includes('billing.collected_month'), { timeout: 15_000, intervals: [250] }).toBe(false)
  console.log(`[LC23] withdrawal applied on the TV in ${Date.now() - t0} ms, no reload`)
  await expect(op.locator('[data-test="device-config"]')).toHaveAttribute('data-config', 'applied', { timeout: 15_000 }) // the sheet sees it confirmed, no reload
  payment(companyId, 1100)
  await tv.waitForTimeout(5000)
  await expect(tv.locator('[data-test="cockpit-fact-payment.succeeded"]', { hasText: '11,00' })).toHaveCount(0)

  // display layout (no 2FA at all) : MRR first, devices hidden — applied on the TV without reload
  await op.goto(`/platform/live-cockpit/devices/${tvId}/content`, { waitUntil: 'networkidle' })
  await expect(op.locator('[data-test="device-display-layout"]')).toBeVisible()
  while (await op.locator('[data-test="layout-up-billing.mrr"]').isEnabled())
    await op.locator('[data-test="layout-up-billing.mrr"]').click()
  await op.locator('[data-test="layout-shown-devices.online"] input').uncheck()
  await shot(op, '10-display-layout')
  await op.locator('[data-test="layout-save"]').click()
  await expect(op.locator('[data-test="layout-saved"]')).toBeVisible()
  await control(tv, 'cockpit-view-overview')
  await expect.poll(async () => tv.locator('[data-test="cockpit-grid"] [data-test^="cockpit-tile-"]').first().getAttribute('data-test'), { timeout: 15_000, intervals: [250] }).toBe('cockpit-tile-billing.mrr')
  await expect(tv.locator('[data-test="cockpit-tile-devices.online"]')).toHaveCount(0)
  await shot(tv, '11-tv-after-layout')
})

test('7. latency, 200 real events, three screens : p50 / p95 / p99 / max from the business commit to the screen', async () => {
  // a third screen (laptop) granted the invoice metric too
  const laptop = await (await newContext(await launch(), { viewport: { width: 1366, height: 768 } })).newPage()

  await pair(laptop, 'LC23 Portable', ['billing.invoiced_30d', 'companies.total'])
  for (const p of [tv, laptop])
    await expect.poll(() => live(p), { timeout: 120_000, intervals: [2000] }).toBe('live')
  const base = await Promise.all([tv, laptop].map(async p => (await latency(p))?.received ?? 0))

  // 200 invoices issued : real facts, each its OWN committed transaction (the recipe command runs a script in one
  // transaction : one process per invoice, so every fact is committed when written — latency counted from the commit)
  const t0 = Date.now()
  for (let n = 0; n < 200; n++)
    php(`\\App\\Core\\Billing\\Invoice::create(['company_id' => ${companyId}, 'number' => 'LC23L-${n}-'.\\Illuminate\\Support\\Str::random(6), 'amount' => 1000, 'subtotal' => 1000, 'tax_amount' => 0, 'tax_rate_bps' => 0, 'currency' => 'EUR', 'status' => 'open', 'issued_at' => now(), 'finalized_at' => now()]); echo 1;`)
  console.log(`[LC23] 200 invoices written (one commit each) in ${Date.now() - t0} ms`)

  const results = {}
  for (const [name, p] of [['tv', tv], ['laptop', laptop]]) {
    await expect.poll(async () => ((await latency(p))?.received ?? 0) - base[name === 'tv' ? 0 : 1], { timeout: 60_000 }).toBeGreaterThanOrEqual(200)

    const l = await latency(p)
    const s = l.samples.slice(-200).sort((a, b) => a - b)
    const at = q => s[Math.min(s.length - 1, Math.ceil(q * s.length) - 1)]

    results[name] = { n: s.length, p50: at(0.5), p95: at(0.95), p99: at(0.99), max: s.at(-1), transport: l.transport, status: l.status }
  }
  console.log(`[LC23] latency (ms, commit → screen) : ${JSON.stringify(results)}`)
  fs.writeFileSync(`${OUT}/latency.json`, JSON.stringify({ measuredAt: new Date().toISOString(), conditions: 'local clone (MySQL), nginx WSS proxy, Reverb on loopback, Valet php-fpm, 200 invoices each committed in its own process, 2 screens LIVE + 1 phone', results }, null, 2))
  for (const r of Object.values(results)) {
    expect(r.transport).toBe('reverb')
    expect(r.p95).toBeLessThan(1000)
  }
  await shot(laptop, '08-laptop-after-load')
})

test('8. durable journal under REAL concurrency (MySQL) and a brutal interruption : contiguous sequence, nothing lost, nothing phantom', async () => {
  const { spawn } = await import('node:child_process')
  const { mkdtempSync, writeFileSync } = await import('node:fs')
  const { tmpdir } = await import('node:os')
  const { join } = await import('node:path')
  const head = Number(php('echo \\App\\Core\\Live\\Platform\\PlatformLiveEvents::head();'))
  const dir = mkdtempSync(join(tmpdir(), 'leezr-lc23-'))
  const RUN = Math.random().toString(36).slice(2, 8) // this run's writes only
  const run = file => new Promise(resolve => spawn('php', ['artisan', 'e2e:php', file], { cwd: process.cwd(), stdio: 'ignore' }).on('exit', resolve))

  const script = (tag, i) => {
    const file = join(dir, `w-${tag}-${i}.php`)

    writeFileSync(file, `<?php
\\App\\Core\\Billing\\Invoice::create(['company_id' => ${companyId}, 'number' => 'LC23C-${RUN}-${tag}-${i}-'.\\Illuminate\\Support\\Str::random(5), 'amount' => 100, 'subtotal' => 100, 'tax_amount' => 0, 'tax_rate_bps' => 0, 'currency' => 'EUR', 'status' => 'open', 'issued_at' => now(), 'finalized_at' => now()]);
usleep(random_int(0, 30000)); // the transaction stays open a little : commits of the 4 writers interleave
echo "done";`)

    return file
  }


  // four writers at once, 25 committed transactions each (one process per transaction)
  const writers = ['a', 'b', 'c', 'd'].map(async tag => { for (let i = 0; i < 25; i++) await run(script(tag, i)) })

  // a fifth one killed brutally IN its transaction (SIGKILL : no shutdown) : its writes must never surface
  const victimFile = join(dir, 'w-k.php')

  writeFileSync(victimFile, `<?php
for ($i = 0; $i < 50; $i++) { \\App\\Core\\Billing\\Invoice::create(['company_id' => ${companyId}, 'number' => 'LC23K-${RUN}-'.$i.'-'.\\Illuminate\\Support\\Str::random(5), 'amount' => 100, 'subtotal' => 100, 'tax_amount' => 0, 'tax_rate_bps' => 0, 'currency' => 'EUR', 'status' => 'open', 'issued_at' => now(), 'finalized_at' => now()]); usleep(100000); }`)

  const victim = spawn('php', ['artisan', 'e2e:php', victimFile], { cwd: process.cwd(), stdio: 'ignore' })

  await new Promise(resolve => setTimeout(resolve, 2500))
  victim.kill('SIGKILL')
  await Promise.all(writers)

  // the beat recovers whatever a process left committed but not yet numbered / dispatched, then everything is checked
  php('\\Illuminate\\Support\\Facades\\Artisan::call("cockpit:refresh"); echo 1;')

  const check = JSON.parse(php(`$rows = \\App\\Core\\Live\\Platform\\PlatformLiveEvent::where('seq', '>', ${head})->orderBy('seq')->get(['seq', 'dedup_key', 'payload']);
  $inv = \\App\\Core\\Billing\\Invoice::where('number', 'like', 'LC23C-${RUN}-%')->pluck('id')->all();
  $killed = \\App\\Core\\Billing\\Invoice::where('number', 'like', 'LC23K-${RUN}-%')->count();
  $factIds = $rows->filter(fn ($r) => str_starts_with($r->dedup_key, 'invoice:'))->map(fn ($r) => (int) explode(':', $r->dedup_key)[1])->all();
  $seqs = $rows->pluck('seq')->all();
  echo json_encode(['n' => count($seqs), 'contiguous' => $seqs === range(${head} + 1, ${head} + count($seqs)),
    'pending' => \\App\\Core\\Live\\Platform\\PlatformLiveEvent::where(fn ($q) => $q->whereNull('seq')->orWhereNull('dispatched_at'))->count(),
    'invoices' => count($inv), 'missing_facts' => count(array_diff($inv, $factIds)), 'phantom_facts' => count(array_diff($factIds, \\App\\Core\\Billing\\Invoice::whereIn('id', $factIds)->pluck('id')->all())), 'killed_writes' => $killed]);`))

  console.log(`[LC23] concurrency : ${JSON.stringify(check)}`)
  expect(check.contiguous).toBe(true) // no gap, no duplicate under concurrent commits
  expect(check.pending).toBe(0) // every committed fact numbered and dispatched
  expect(check.invoices).toBe(100)
  expect(check.missing_facts).toBe(0) // every committed invoice has its fact
  expect(check.phantom_facts).toBe(0) // no fact for a write that was rolled back
  expect(check.killed_writes).toBe(0) // the killed transaction left nothing
})

test('9. a request that never answers (iPhone suspension) no longer stops the screen : it recovers by itself', async () => {
  // the next heartbeat of the phone hangs forever (as a request caught by a suspended Safari page)
  let hung = 0
  await phone.route('**/api/device/heartbeat', async route => {
    if (hung++ === 0)
      return new Promise(() => {}) // never answered
    await route.continue()
  })

  const beatsBefore = php(`echo \\App\\Core\\Devices\\Models\\Device::where('name', 'LC23 Téléphone')->where('status', 'active')->value('last_seen_at');`)

  await expect.poll(() => hung, { timeout: 60_000, intervals: [1000] }).toBeGreaterThan(0)

  // bounded request (15 s) → interrupted → beat again : the device is seen again without any reload
  await expect.poll(() => php(`echo \\App\\Core\\Devices\\Models\\Device::where('name', 'LC23 Téléphone')->where('status', 'active')->value('last_seen_at');`),
    { timeout: 90_000, intervals: [2000] }).not.toBe(beatsBefore)
  expect(hung).toBeGreaterThan(1)
  await phone.unroute('**/api/device/heartbeat')

  // a change of APPLICATION (sensitive : fresh 2FA) reaches the screen at once : it leaves the cockpit by itself
  const phoneId = php(`echo \\App\\Core\\Devices\\Models\\Device::where('name', 'LC23 Téléphone')->where('status', 'active')->value('public_id');`)

  await op.goto(`/platform/live-cockpit/devices/${phoneId}/content`, { waitUntil: 'networkidle' })
  await op.locator('[data-test="capabilities-application"] .v-field').click()
  await op.getByRole('option').filter({ hasNotText: 'Live Cockpit' }).first().click()
  // sensitive : the second factor is required — its code, unless this session holds a fresh proof (DM-4 recent step-up,
  // 15 min) which the page then states ; either way the server verifies it
  await expect(op.locator('[data-test="capabilities-factor-reason"]')).toBeVisible()
  await expect(op.locator('[data-test="action-otp"], [data-test="capabilities-factor-recent"]').first()).toBeVisible()
  if (await op.locator('[data-test="action-otp"]').count())
    await op.locator('[data-test="action-otp"] input').fill(await freshOtp(FIX, 's', op))

  const t0 = Date.now()

  await op.locator('[data-test="action-confirm"]').click()
  await expect(phone).toHaveURL(/\/display$/, { timeout: 15_000 })
  console.log(`[LC23] application change reached the phone in ${Date.now() - t0} ms, no reload`)
  await shot(phone, '12-phone-after-application-change')
})
