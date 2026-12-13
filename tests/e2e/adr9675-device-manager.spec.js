// ADR-967.5 (DM-3) — real end-to-end recipe of the Device Manager : TWO independent browser instances (the operator
// workstation and the device screen), a NON super_admin operator with two-factor authentication, on a MARKED clone.
//   DB_DATABASE=leezr_recipe_dm3 E2E_BASE_URL=https://leezr-cockpit.test E2E_DB_DATABASE=leezr_recipe_dm3 \
//   AUDIT_PASSWORD_FILE=<recipe secret file> npx playwright test tests/e2e/adr9675-device-manager.spec.js
// Covers : pairing (RFC 8628) · approval + fresh 2FA · token rotation · heartbeat · presence · telemetry · history ·
// availability alert raised then resolved · suspension · re-pairing · transfer · revocation · scope isolation
// (read-only operator, device outside the platform API) · module off · network cut and reconnection.
// Silence is simulated by back-dating last_seen_at and running the same evaluation the scheduler runs every minute
// (devices:evaluate-presence) : waiting 10 real minutes would prove nothing more.
import crypto from 'node:crypto'
import fs from 'node:fs'
import { chromium, expect, test } from '@playwright/test'
import { FIXTURE_PASSWORD } from './helpers.js'
import { recipePhp } from './recipe.js'
import { freshOtp as sharedFreshOtp } from './dm3-devices.js'

const OUT = 'docs/bmad/device-manager-live-cockpit/e2e-dm3'
fs.mkdirSync(OUT, { recursive: true })
test.setTimeout(900_000)
test.describe.configure({ mode: 'serial' })

const BASE = process.env.E2E_BASE_URL

// ── fixtures (idempotent) : three platform operators on the recipe secret ; A and B manage devices with 2FA, R reads ──
const FIX = JSON.parse(recipePhp(String.raw`<?php
use App\Platform\Models\PlatformUser; use App\Platform\Models\PlatformRole; use App\Platform\Models\PlatformPermission;
$pw = trim(file_get_contents(getenv('AUDIT_PASSWORD_FILE')));
$role = function (string $key, string $name, array $perms) {
  $r = PlatformRole::firstOrCreate(['key' => $key], ['name' => $name]);
  $r->permissions()->sync(PlatformPermission::whereIn('key', $perms)->pluck('id')->all()); return $r; };
$fleet = $role('dm3_fleet', 'Gestion du parc (recette DM-3)', ['view_devices', 'manage_devices', 'security.alerts.view']);
$reader = $role('dm3_reader', 'Lecture du parc (recette DM-3)', ['view_devices']);
$out = [];
foreach ([['a', 'Alice', 'Parc', $fleet, true], ['b', 'Bruno', 'Relève', $fleet, true], ['r', 'Rita', 'Lecture', $reader, false]] as [$k, $f, $l, $r, $tfa]) {
  $u = PlatformUser::updateOrCreate(['email' => "dm3.$k@platform-recipe.invalid"], ['first_name' => $f, 'last_name' => $l, 'password' => $pw]);
  $u->roles()->sync([$r->id]);
  $secret = null;
  if ($tfa) {
    $c = \App\Core\Auth\TwoFactorCredential::where('authenticatable_type', PlatformUser::class)->where('authenticatable_id', $u->id)->first();
    if (! $c || ! $c->enabled) { $s = app(\App\Core\Auth\TwoFactorService::class)->enable($u)['secret'];
      \App\Core\Auth\TwoFactorCredential::where('authenticatable_type', PlatformUser::class)->where('authenticatable_id', $u->id)->update(['enabled' => true, 'confirmed_at' => now()]);
      $c = \App\Core\Auth\TwoFactorCredential::where('authenticatable_type', PlatformUser::class)->where('authenticatable_id', $u->id)->first(); }
    $secret = $c->secret;
  }
  $out[$k] = ['id' => $u->id, 'email' => $u->email, 'secret' => $secret, 'super' => $u->isSuperAdmin()];
}
\App\Core\Modules\PlatformModule::where('key', 'platform.devices')->update(['is_enabled_globally' => true]);
// replayable : devices of an earlier run are revoked through the lifecycle (credentials cut) and renamed
foreach (\App\Core\Devices\Models\Device::where('name', 'Écran accueil (recette)')->get() as $old) {
  if (in_array($old->status, ['active', 'suspended'], true)) app(\App\Core\Devices\DeviceLifecycle::class)->revoke($old, 'recipe replay', \App\Core\Devices\DeviceActor::system());
  $old->forceFill(['name' => 'Écran accueil (passage précédent)'])->save(); }
\App\Core\Devices\Models\DevicePairing::where('status', 'pending')->update(['status' => 'expired']);
echo json_encode($out);
`).trim().split('\n').pop())

// ── RFC 6238 (SHA-1, 30 s, 6 digits) ; a step is never used twice (the server may refuse a replay, ADR-966.20) ──
const b32 = s => { const a = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'; let bits = ''; for (const ch of s.replace(/=+$/, '').toUpperCase()) bits += a.indexOf(ch).toString(2).padStart(5, '0'); return Buffer.from(bits.match(/.{8}/g).map(b => parseInt(b, 2))) }
const totpAt = (secret, step) => { const m = Buffer.alloc(8); m.writeBigUInt64BE(BigInt(step)); const h = crypto.createHmac('sha1', b32(secret)).update(m).digest(); const o = h[h.length - 1] & 15; return String((h.readUInt32BE(o) & 0x7fffffff) % 1e6).padStart(6, '0') }
const freshOtp = (who, page) => sharedFreshOtp(FIX, who, page) // steps shared across recipe processes

const php = code => recipePhp(`<?php\n${code}\n`).trim().split('\n').pop()
const evaluate = () => php(`echo json_encode(app(\\App\\Core\\Devices\\DeviceAvailability::class)->evaluate());`)
const shot = (page, name) => page.screenshot({ path: `${OUT}/${name}.png`, fullPage: true })

let opBrowser, devBrowser, op, dev, devCtx, deviceId

const login = async (page, who) => {
  await page.goto('/platform/login', { waitUntil: 'networkidle' })
  await page.fill('input[type="email"]', FIX[who].email)
  await page.fill('input[type="password"]', FIXTURE_PASSWORD)
  await page.keyboard.press('Enter')
  await page.waitForTimeout(1500)
  if (FIX[who].secret) { // two-step verification screen
    const code = await freshOtp(who, page)
    await page.locator('input').first().click()
    await page.keyboard.type(code)
    await page.waitForTimeout(800)
    if (page.url().endsWith('/login')) await page.keyboard.press('Enter')
  }
  await page.waitForURL(u => !u.pathname.endsWith('/login'), { timeout: 20000 })
}

const deviceState = () => dev.locator('[data-test="display-state"]').getAttribute('data-state')
const waitDeviceState = (state, timeout = 90_000) => expect.poll(deviceState, { timeout, intervals: [1000] }).toBe(state)

const approveOnPlatform = async ({ name, repairOf = null, viaLink = false }) => {
  const code = (await dev.locator('[data-test="display-user-code"]').innerText()).trim()
  if (viaLink) { // the QR code of the device carries verification_uri_complete : the code arrives pre-filled
    await op.goto(`/platform/devices/pair?code=${encodeURIComponent(code)}`, { waitUntil: 'networkidle' })
    await expect(op.locator('[data-test="pair-from-link"]')).toBeVisible()
  }
  else {
    await op.goto('/platform/devices/pair', { waitUntil: 'networkidle' })
    await op.locator('[data-test="pair-user-code"] input').fill(code)
    await op.locator('[data-test="pair-find"]').click()
  }
  await expect(op.locator('[data-test="pair-name"]')).toBeVisible()
  await op.locator('[data-test="pair-name"] input').fill(name)
  // ADR-967.8 : the Live Cockpit is preselected when several applications exist ; this recipe pairs the generic shell
  await op.locator('[data-test="pair-application"] .v-field').click()
  await op.locator('.v-overlay--active .v-list-item').filter({ hasText: 'Affichage générique' }).first().click()
  if (repairOf) {
    await op.locator('[data-test="pair-repair"] .v-field').click()
    await op.locator('.v-overlay--active .v-list-item').filter({ hasText: repairOf }).first().click()
  }
  await op.locator('[data-test="pair-acknowledge"] input').check()
  await shot(op, repairOf ? '07-repair-request' : '02-pair-request')
  await op.locator('[data-test="pair-otp"] input').fill(await freshOtp('a', op))
  // ADR-967.5 : the operator compares the code and confirms explicitly (also required by the server, any path)
  await expect(op.locator('[data-test="pair-approve"]')).toBeDisabled()
  await op.locator('[data-test="pair-code-matches"] input').check()
  await op.locator('[data-test="pair-approve"]').click()
  await expect(op.getByText('Appareil approuvé')).toBeVisible()
}

test.beforeAll(async () => {
  expect(FIX.a.super).toBe(false) // the recipe operator is NOT a super admin
  const launch = () => chromium.launch({ channel: 'chrome', headless: true })
  opBrowser = await launch()
  devBrowser = await launch() // a second, independent browser process : no shared cookie, storage nor lock
  op = await (await opBrowser.newContext({ baseURL: BASE, ignoreHTTPSErrors: true, viewport: { width: 1440, height: 900 }, locale: 'fr-FR' })).newPage()
  devCtx = await devBrowser.newContext({ baseURL: BASE, ignoreHTTPSErrors: true, viewport: { width: 1280, height: 720 }, locale: 'fr-FR' })
  dev = await devCtx.newPage()
})

test.afterAll(async () => {
  php(`\\App\\Core\\Modules\\PlatformModule::where('key', 'platform.devices')->update(['is_enabled_globally' => true]); echo 'ok';`)
  await opBrowser?.close()
  await devBrowser?.close()
})

test('1. pairing, approval with fresh 2FA, first heartbeat', async () => {
  await dev.goto('/display', { waitUntil: 'networkidle' })
  await waitDeviceState('pairing', 30_000)
  await expect(dev.locator('[data-test="display-user-code"]')).toHaveText(/^[A-Z0-9]{4}-[A-Z0-9]{4}$/)
  await expect(dev.locator('[data-test="display-qr"] svg')).toBeVisible() // RFC 8628 verification_uri_complete
  await shot(dev, '01-device-waiting')

  await login(op, 'a')
  await approveOnPlatform({ name: 'Écran accueil (recette)' })
  await shot(op, '03-pair-approved')

  await waitDeviceState('connected', 30_000)
  await expect(dev.locator('[data-test="display-device-name"]')).toHaveText('Écran accueil (recette)')
  // DM-4 (ADR-967.11) : nothing granted to show yet — the professional waiting screen, its discreet connection state
  await expect(dev.locator('[data-test="display-waiting"]')).toBeVisible()
  await expect(dev.locator('[data-test="display-waiting-title"]')).toHaveText('En attente de contenu')
  // the first heartbeat reached the platform (it is what the waiting screen no longer prints)
  await expect.poll(() => php(`echo \\App\\Core\\Devices\\Models\\Device::where('name', 'Écran accueil (recette)')->where('status', 'active')->latest('id')->value('last_seen_at') ? 'seen' : 'never';`), { timeout: 20_000 }).toBe('seen')
  await shot(dev, '04-device-connected')

  deviceId = php(`echo \\App\\Core\\Devices\\Models\\Device::where('name', 'Écran accueil (recette)')->where('status', 'active')->latest('id')->value('public_id');`)
  expect(deviceId).toMatch(/^[0-9a-z]{26}$/)
  // the refresh token never reaches page script (HttpOnly) ; the access token is not stored either
  expect(await dev.evaluate(() => document.cookie)).not.toContain('lzd_rt')
  expect(await dev.evaluate(() => JSON.stringify({ ...localStorage }) + JSON.stringify({ ...sessionStorage }))).not.toMatch(/lzd_|access_token/)
  const cookie = (await devCtx.cookies()).find(c => c.name === 'lzd_rt')
  expect(cookie).toMatchObject({ httpOnly: true, secure: true, sameSite: 'Strict', path: '/api/device/token' })
})

test('2. overview, inventory, sheet with presence, telemetry and history', async () => {
  // after an interruption of the supervision (scheduler stopped > 3 min), presence is honestly « unknown » for one
  // alert_after period (ADR-967.4) : wait for the supervision to be reliable again, never force it
  test.setTimeout(900_000)
  await expect.poll(() => php(`echo \\App\\Core\\Devices\\DeviceAvailability::supervisionReliable() ? 'yes' : 'no';`), { timeout: 720_000, intervals: [15_000] }).toBe('yes')
  await op.goto('/platform/devices', { waitUntil: 'networkidle' })
  await expect(op.getByRole('link', { name: 'Écran accueil (recette)' })).toBeVisible()
  await expect(op.locator('tr', { hasText: 'Écran accueil (recette)' }).getByText('En ligne')).toBeVisible()
  await shot(op, '05-fleet-overview')

  await op.getByRole('link', { name: 'Écran accueil (recette)' }).click()
  await expect(op.getByText('Télémétrie')).toBeVisible()
  await expect(op.getByText('display-shell/1.1').first()).toBeVisible()
  await expect(op.getByText('En cours')).toBeVisible() // open connection episode
  await shot(op, '06-device-sheet')
})

test('3. token rotation : a reload resumes from the cookie, the family rotates, no second pairing', async () => {
  const before = Number(php(`echo \\App\\Core\\Devices\\Models\\DeviceToken::where('device_id', \\App\\Core\\Devices\\Models\\Device::where('public_id', '${deviceId}')->value('id'))->where('type', 'refresh')->count();`))
  await dev.reload({ waitUntil: 'networkidle' })
  await waitDeviceState('connected', 30_000)
  const after = JSON.parse(php(`$d = \\App\\Core\\Devices\\Models\\Device::where('public_id', '${deviceId}')->value('id');
    echo json_encode(['refresh' => \\App\\Core\\Devices\\Models\\DeviceToken::where('device_id', $d)->where('type', 'refresh')->count(),
      'live' => \\App\\Core\\Devices\\Models\\DeviceToken::where('device_id', $d)->where('type', 'refresh')->whereNull('revoked_at')->whereNull('used_at')->count(),
      'families' => \\App\\Core\\Devices\\Models\\DeviceToken::where('device_id', $d)->distinct()->count('family_id'),
      'pairings' => \\App\\Core\\Devices\\Models\\DevicePairing::where('device_id', $d)->count()]);`))
  expect(after.refresh).toBeGreaterThan(before)
  expect(after.live).toBe(1)
  expect(after.families).toBe(1)
  expect(after.pairings).toBe(1)
})

test('4. network cut : presence degrades, alert raised, reconnection resolves it, history keeps the episode', async () => {
  await devCtx.setOffline(true)
  await waitDeviceState('interrupted', 60_000)
  await shot(dev, '08-device-network-cut')

  // 2 min of silence : unstable
  php(`\\App\\Core\\Devices\\Models\\Device::where('public_id', '${deviceId}')->update(['last_seen_at' => now()->subMinutes(2)]); echo 1;`)
  await op.goto('/platform/devices', { waitUntil: 'networkidle' })
  await expect(op.locator('tr', { hasText: 'Écran accueil (recette)' }).getByText('Instable')).toBeVisible()
  await shot(op, '09-fleet-unstable')

  // devices left by earlier recipe runs on the clone : their own alerts are settled now, while THIS device is only
  // unstable (it can not alert yet) — the count below is then the alert of this episode only
  php(`\\Illuminate\\Support\\Facades\\Cache::put('devices:availability:last_run', now()->subSeconds(60)->getTimestamp(), 3600);
    \\Illuminate\\Support\\Facades\\Cache::forget('devices:availability:grace_until'); echo 1;`)
  evaluate()

  // 11 min of silence, supervision running every minute : offline + one alert for the episode
  php(`\\App\\Core\\Devices\\Models\\Device::where('public_id', '${deviceId}')->update(['last_seen_at' => now()->subMinutes(11)]);
    \\Illuminate\\Support\\Facades\\Cache::put('devices:availability:last_run', now()->subSeconds(60)->getTimestamp(), 3600);
    \\Illuminate\\Support\\Facades\\Cache::forget('devices:availability:grace_until'); echo 1;`)
  const first = JSON.parse(evaluate())
  expect(first.alerts_raised).toBe(1)
  expect(JSON.parse(evaluate()).alerts_raised).toBe(0) // the same episode never alerts twice
  await op.reload({ waitUntil: 'networkidle' })
  await expect(op.locator('tr', { hasText: 'Écran accueil (recette)' }).getByText('Hors ligne')).toBeVisible()
  await shot(op, '10-fleet-offline')
  await op.goto('/platform/operations/security', { waitUntil: 'networkidle' })
  await op.waitForTimeout(1500)
  await shot(op, '11-alert-raised')

  await devCtx.setOffline(false) // the shell retries at once on the « online » event
  await waitDeviceState('connected', 90_000)
  await expect.poll(() => php(`echo \\App\\Core\\Security\\SecurityAlert::where('alert_type', 'device.offline')->where('evidence', 'like', '%${deviceId}%')->value('status');`), { timeout: 60_000, intervals: [2000] }).not.toBe('open')
  await shot(dev, '12-device-reconnected')

  await op.goto(`/platform/devices/${deviceId}`, { waitUntil: 'networkidle' })
  await expect(op.getByText('Silence').first()).toBeVisible() // the silent episode was closed (timeout), a new one opened
  await expect(op.getByText('En cours')).toBeVisible()
  await shot(op, '13-history-after-reconnection')
})

test('5. scope isolation : read-only operator, device outside the platform API', async () => {
  const reader = await (await opBrowser.newContext({ baseURL: BASE, ignoreHTTPSErrors: true, viewport: { width: 1440, height: 900 }, locale: 'fr-FR' })).newPage()
  await login(reader, 'r')
  await reader.goto('/platform/devices', { waitUntil: 'networkidle' })
  await expect(reader.getByRole('link', { name: 'Écran accueil (recette)' })).toBeVisible()
  await expect(reader.locator('[data-test="devices-pair"]')).toHaveCount(0)
  await reader.goto(`/platform/devices/${deviceId}`, { waitUntil: 'networkidle' })
  await expect(reader.locator('[data-test="device-suspend"]')).toHaveCount(0)
  await expect(reader.locator('[data-test="device-revoke"]')).toHaveCount(0)
  await shot(reader, '14-reader-sheet-no-action')
  // the refusal is the server's, not only the interface's : the same call the screen would make, from the reader's browser
  const refused = await reader.evaluate(async id => {
    const xsrf = decodeURIComponent(document.cookie.split('; ').find(c => c.startsWith('XSRF-TOKEN='))?.split('=')[1] || '')
    return (await fetch(`/api/platform/devices/${id}/suspend`, { method: 'POST', credentials: 'include',
      headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': xsrf }, body: JSON.stringify({ reason: 'x' }) })).status
  }, deviceId)
  expect(refused).toBe(403)
  await reader.goto('/platform/devices/pair', { waitUntil: 'networkidle' })
  expect(new URL(reader.url()).pathname).toBe('/platform/403') // the route guard refuses the pairing screen
  await reader.context().close()

  // the device browser holds no platform session : the platform API is closed to it
  const probe = await dev.evaluate(async () => (await fetch('/api/platform/devices', { headers: { Accept: 'application/json' } })).status)
  expect(probe).toBe(401)
})

test('6. transfer of responsibility with fresh 2FA', async () => {
  await op.goto(`/platform/devices/${deviceId}`, { waitUntil: 'networkidle' })
  await op.locator('[data-test="device-transfer"]').click()
  await op.locator('[data-test="transfer-operator"] .v-field').click()
  await op.locator('.v-overlay--active .v-list-item').filter({ hasText: 'Bruno' }).first().click()
  await op.locator('[data-test="action-otp"] input').fill(await freshOtp('a', op))
  await shot(op, '15-transfer-dialog')
  await op.locator('[data-test="action-confirm"]').click()
  await expect(op.getByText('Responsabilité transférée.')).toBeVisible()
  await expect(op.getByText('Bruno Relève')).toBeVisible()
  await shot(op, '16-transferred')
})

test('7. suspension cuts the device ; it only learns that re-pairing is needed', async () => {
  await op.locator('[data-test="device-suspend"]').click()
  await op.locator('[data-test="action-reason"] textarea').fill('Maintenance de l\'écran (recette)')
  await op.locator('[data-test="action-confirm"]').click()
  await expect(op.getByText('Appareil suspendu.')).toBeVisible()
  await shot(op, '17-suspended-sheet')
  await waitDeviceState('repair', 60_000) // next heartbeat : refused like an unknown device, never « suspended »
  await expect(dev.getByText(/suspendu/i)).toHaveCount(0)
  await shot(dev, '18-device-repair-needed')
})

test('8. re-pairing restores the same device identity', async () => {
  await dev.locator('[data-test="display-repair"]').click()
  await waitDeviceState('pairing', 30_000)
  await approveOnPlatform({ name: 'Écran accueil (recette)', repairOf: 'Écran accueil (recette)', viaLink: true })
  await waitDeviceState('connected', 30_000)
  await shot(dev, '19-device-repaired')
  const state = JSON.parse(php(`$d = \\App\\Core\\Devices\\Models\\Device::where('public_id', '${deviceId}')->first();
    echo json_encode(['status' => $d->status, 'devices' => \\App\\Core\\Devices\\Models\\Device::where('name', 'Écran accueil (recette)')->count(),
      'families_live' => \\App\\Core\\Devices\\Models\\DeviceToken::where('device_id', $d->id)->where('type', 'refresh')->whereNull('revoked_at')->whereNull('used_at')->count()]);`))
  expect(state).toEqual({ status: 'active', devices: 1, families_live: 1 })
  await op.goto(`/platform/devices/${deviceId}`, { waitUntil: 'networkidle' })
  await expect(op.getByText('Suspension').first()).toBeVisible()
  await shot(op, '20-sheet-after-repair')
})

test('9. module off : the device reports the service unavailable, the platform hides the screens ; back on : reconnects', async () => {
  php(`app(\\App\\Modules\\Platform\\Modules\\UseCases\\TogglePlatformModuleUseCase::class)->execute('platform.devices'); echo 1;`)
  await dev.reload({ waitUntil: 'networkidle' })
  await waitDeviceState('unavailable', 30_000)
  await shot(dev, '21-device-module-off')
  const status = await op.evaluate(async () => (await fetch('/api/platform/devices', { headers: { Accept: 'application/json' }, credentials: 'include' })).status)
  expect(status).toBe(403)

  php(`app(\\App\\Modules\\Platform\\Modules\\UseCases\\TogglePlatformModuleUseCase::class)->execute('platform.devices'); echo 1;`)
  await dev.reload({ waitUntil: 'networkidle' })
  await waitDeviceState('connected', 30_000)
})

test('10. revocation with fresh 2FA is terminal', async () => {
  await op.goto(`/platform/devices/${deviceId}`, { waitUntil: 'networkidle' })
  await op.locator('[data-test="device-revoke"]').click()
  await op.locator('[data-test="action-reason"] textarea').fill('Écran retiré (recette)')
  await op.locator('[data-test="action-otp"] input').fill(await freshOtp('a', op))
  await shot(op, '22-revoke-dialog')
  await op.locator('[data-test="action-confirm"]').click()
  await expect(op.getByText('Appareil révoqué.')).toBeVisible()
  await expect(op.locator('[data-test="device-transfer"]')).toHaveCount(0)
  await shot(op, '23-revoked-sheet')
  await waitDeviceState('repair', 60_000)
  await shot(dev, '24-device-after-revocation')

  // a revoked device is no longer offered for re-pairing
  await dev.locator('[data-test="display-repair"]').click()
  await waitDeviceState('pairing', 30_000)
  const code = (await dev.locator('[data-test="display-user-code"]').innerText()).trim()
  await op.goto('/platform/devices/pair', { waitUntil: 'networkidle' })
  await op.locator('[data-test="pair-user-code"] input').fill(code)
  await op.locator('[data-test="pair-find"]').click()
  await op.locator('[data-test="pair-repair"] .v-field').click()
  await expect(op.locator('.v-overlay--active .v-list-item').filter({ hasText: 'Écran accueil (recette)' })).toHaveCount(0)
  await op.keyboard.press('Escape')
  // the confirmation is enforced by the SERVER : a direct API call without it is refused, even with a valid 2FA code
  const otp = await freshOtp('a', op)
  const refused = await op.evaluate(async ({ code, otp }) => {
    const xsrf = decodeURIComponent(document.cookie.split('; ').find(c => c.startsWith('XSRF-TOKEN='))?.split('=')[1] || '')
    const headers = { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': xsrf }
    const { pairing } = await (await fetch('/api/platform/devices/pairings/lookup', { method: 'POST', credentials: 'include', headers, body: JSON.stringify({ user_code: code }) })).json()
    const r = await fetch(`/api/platform/devices/pairings/${pairing.id}/approve`, { method: 'POST', credentials: 'include', headers,
      body: JSON.stringify({ user_code: code, code: otp, name: 'Sans confirmation', application_key: 'display_shell', auth_mode: pairing.auth_mode }) })
    return { status: r.status, errors: Object.keys((await r.json()).errors || {}) }
  }, { code, otp })
  expect(refused).toEqual({ status: 422, errors: ['code_confirmed'] })
  await op.locator('[data-test="pair-deny"]').click()
  await expect(op.getByText('Demande refusée')).toBeVisible()
  await waitDeviceState('denied', 30_000)
  await shot(dev, '25-device-denied')
})
