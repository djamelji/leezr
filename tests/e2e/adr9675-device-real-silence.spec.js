// ADR-967.5 (DM-3) — a REAL availability cycle, without touching the database (ChatGPT DM-3 review, point 3) :
// the device loses the network for more than ten minutes, the scheduled supervision raises the alert by itself,
// the network comes back, the device reconnects by itself and the alert resolves by itself.
// The supervision must run every minute during the recipe : the real scheduled event, ONLY that one (schedule:work
// would also fetch an IMAP inbox, sync FX rates, deliver webhooks… on the clone) :
//   while true; do php artisan schedule:test --name=devices:evaluate-presence; sleep 60; done
// Start that loop at least `devices.availability.alert_after` (10 min) BEFORE the recipe : the first sweep after a pause
// is a supervision gap, which opens a grace of alert_after during which presence is « unknown » (ADR-967.4).
//   DB_DATABASE=leezr_recipe_dm3 E2E_BASE_URL=https://localhost:8967 E2E_DB_DATABASE=leezr_recipe_dm3 \
//   AUDIT_PASSWORD_FILE=<recipe secret file> npx playwright test tests/e2e/adr9675-device-real-silence.spec.js
// Reads the database to observe ; writes nothing but the fixtures (operators, and the revocation of screens left active
// by earlier recipes on the clone) before the cycle starts.
import fs from 'node:fs'
import { expect, test } from '@playwright/test'
import { OUT, approve, deviceIdNamed, fixtures, launch, login, newContext, php, waitState } from './dm3-devices.js'

fs.mkdirSync(OUT, { recursive: true })
test.setTimeout(1_800_000)

const NAME = 'Écran silence réel (recette)'
const FIX = fixtures([NAME])

const observe = id => JSON.parse(php(`$d = \\App\\Core\\Devices\\Models\\Device::where('public_id', '${id}')->first();
  $a = \\App\\Core\\Security\\SecurityAlert::where('alert_type', 'device.offline')->where('evidence', 'like', '%${id}%');
  echo json_encode(['presence' => \\App\\Core\\Devices\\DevicePresence::of($d->last_seen_at, \\App\\Core\\Devices\\DeviceAvailability::supervisionReliable()),
    'alerts' => (clone $a)->count(), 'open' => (clone $a)->where('status', 'open')->count(),
    'sessions' => \\App\\Core\\Devices\\Models\\DeviceSession::where('device_id', $d->id)->get(['ended_at', 'end_reason'])->toArray()]);`))

test('real silence of more than ten minutes, scheduled alert, automatic recovery', async () => {
  const opBrowser = await launch()
  const devBrowser = await launch()
  const op = await (await newContext(opBrowser, { viewport: { width: 1440, height: 900 } })).newPage()
  const devCtx = await newContext(devBrowser)
  const dev = await devCtx.newPage()
  try {
    // clone hygiene : screens left ACTIVE by earlier recipes are silent now ; with them, this single cut would be read
    // as a MASS outage (one fleet alert, ADR-967.4) instead of this device's own alert. The E2E suite runs only on a marked
    // clone (global-setup), whose screens all come from recipes.
    const retired = php(`echo \\App\\Core\\Devices\\Models\\Device::where('status', 'active')->update(['status' => 'revoked', 'revoked_at' => now()]);`)
    console.log(`[R] leftover recipe screens revoked before the cycle : ${retired}`)
    await dev.goto('/display', { waitUntil: 'networkidle' })
    await waitState(dev, 'pairing', 30_000)
    await login(op, FIX, 'a')
    await approve(op, dev, FIX, NAME)
    await waitState(dev, 'connected', 30_000)
    const id = deviceIdNamed(NAME)
    // after any interruption of supervision, presence is « unknown » during the grace (alert_after) : wait until reliable
    await expect.poll(() => observe(id).presence, { timeout: 300_000, intervals: [10_000] }).toBe('online')
    expect(observe(id).alerts).toBe(0)

    const cutAt = Date.now()
    await devCtx.setOffline(true)
    await waitState(dev, 'interrupted', 60_000)
    // unstable after 90 s, offline after 5 min, alert after 10 min of silence (+ up to one minute of scheduling)
    await expect.poll(() => observe(id).presence, { timeout: 200_000, intervals: [10_000] }).toBe('unstable')
    await expect.poll(() => observe(id).presence, { timeout: 330_000, intervals: [15_000] }).toBe('offline')
    await op.goto('/platform/devices', { waitUntil: 'networkidle' })
    await op.screenshot({ path: `${OUT}/r1-real-silence-offline.png`, fullPage: true })
    await expect.poll(() => observe(id).open, { timeout: 480_000, intervals: [15_000] }).toBe(1)
    const raisedAfter = Math.round((Date.now() - cutAt) / 1000)
    console.log(`[R] alert raised ${raisedAfter} s after the cut`)
    expect(raisedAfter).toBeGreaterThanOrEqual(600)
    await dev.screenshot({ path: `${OUT}/r2-real-silence-device.png` })
    await op.goto('/platform/operations/security', { waitUntil: 'networkidle' })
    await op.waitForTimeout(1500)
    await op.screenshot({ path: `${OUT}/r3-real-silence-alert.png`, fullPage: true })

    await devCtx.setOffline(false)
    await waitState(dev, 'connected', 120_000)
    await expect.poll(() => observe(id).open, { timeout: 120_000, intervals: [5_000] }).toBe(0)
    const end = observe(id)
    expect(end.alerts).toBe(1) // one episode, one alert
    expect(end.presence).toBe('online')
    expect(end.sessions.some(s => s.end_reason === 'timeout')).toBe(true) // the silent episode was closed by supervision
    await op.goto(`/platform/devices/${id}`, { waitUntil: 'networkidle' })
    await op.screenshot({ path: `${OUT}/r4-real-silence-history.png`, fullPage: true })
  }
  finally {
    await opBrowser.close()
    await devBrowser.close()
  }
})
