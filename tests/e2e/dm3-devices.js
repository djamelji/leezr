// ADR-967.5 (DM-3) — shared pieces of the Device Manager recipes (marked clone only, fixtures through `e2e:php`).
import crypto from 'node:crypto'
import fs from 'node:fs'
import os from 'node:os'
import path from 'node:path'
import { chromium, expect } from '@playwright/test'
import { FIXTURE_PASSWORD } from './helpers.js'
import { recipePhp } from './recipe.js'

export const OUT = 'docs/bmad/device-manager-live-cockpit/e2e-dm3'
export const BASE = process.env.E2E_BASE_URL

/** Idempotent : operators A and B (fleet + 2FA) and R (read-only) on the recipe secret ; module on ; earlier devices named $names revoked. */
export function fixtures(names = []) {
  return JSON.parse(recipePhp(String.raw`<?php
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
    $q = fn () => \App\Core\Auth\TwoFactorCredential::where('authenticatable_type', PlatformUser::class)->where('authenticatable_id', $u->id);
    if (! ($q()->first()?->enabled)) { app(\App\Core\Auth\TwoFactorService::class)->enable($u); $q()->update(['enabled' => true, 'confirmed_at' => now()]); }
    $secret = $q()->first()->secret;
  }
  $out[$k] = ['id' => $u->id, 'email' => $u->email, 'secret' => $secret, 'super' => $u->isSuperAdmin()];
}
\App\Core\Modules\PlatformModule::where('key', 'platform.devices')->update(['is_enabled_globally' => true]);
foreach (\App\Core\Devices\Models\Device::whereIn('name', json_decode('${JSON.stringify(names)}', true))->get() as $old) {
  if (in_array($old->status, ['active', 'suspended'], true)) app(\App\Core\Devices\DeviceLifecycle::class)->revoke($old, 'recipe replay', \App\Core\Devices\DeviceActor::system());
  $old->forceFill(['name' => $old->name.' (passage précédent)'])->save(); }
\App\Core\Devices\Models\DevicePairing::where('status', 'pending')->update(['status' => 'expired']);
echo json_encode($out);
`).trim().split('\n').pop())
}

// ── RFC 6238 (SHA-1, 30 s, 6 digits) ; a step is never used twice (the server may refuse a replay, ADR-966.20) ──
const b32 = s => { const a = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'; let bits = ''; for (const ch of s.replace(/=+$/, '').toUpperCase()) bits += a.indexOf(ch).toString(2).padStart(5, '0') 

  return Buffer.from(bits.match(/.{8}/g).map(b => parseInt(b, 2))) }

const totpAt = (secret, step) => { const m = Buffer.alloc(8)

  m.writeBigUInt64BE(BigInt(step))

  const h = crypto.createHmac('sha1', b32(secret)).update(m).digest(); const o = h[h.length - 1] & 15 

  return String((h.readUInt32BE(o) & 0x7fffffff) % 1e6).padStart(6, '0') }

// used steps are remembered ACROSS recipe processes (one spec after another reuses the same operators)
const STEPS = path.join(os.tmpdir(), 'leezr-recipe-totp-steps.json')
const readSteps = () => { try { return JSON.parse(fs.readFileSync(STEPS, 'utf8')) } catch { return {} } }
export async function freshOtp(fix, who, page) {
  const id = fix[who].email
  const used = readSteps()[id]
  let step = Math.floor(Date.now() / 30000)
  if (used !== undefined && step <= used) { await page.waitForTimeout((used + 1) * 30000 - Date.now() + 1500); step = Math.floor(Date.now() / 30000) }
  fs.writeFileSync(STEPS, JSON.stringify({ ...readSteps(), [id]: step }))

  return totpAt(fix[who].secret, step)
}

/**
 * Mission 2 (owner) : extending a device's access accepts a strong authentication passed < 15 min ago in this session
 * (shown as « capabilities-factor-recent ») ; otherwise a fresh code. The code is computed only once its field is
 * there — never one that expired while the field was not shown.
 */
export async function extensionProof(fix, who, page) {
  const otp = page.locator('[data-test="action-otp"] input')
  const recent = page.locator('[data-test="capabilities-factor-recent"]')

  await expect(otp.or(recent).first()).toBeVisible()
  if (await recent.isVisible())
    return
  await otp.fill(await freshOtp(fix, who, page))
}

export const php = code => recipePhp(`<?php\n${code}\n`).trim().split('\n').pop()

export const launch = () => chromium.launch({ channel: 'chrome', headless: true })
export const newContext = (browser, extra = {}) => browser.newContext({ baseURL: BASE, ignoreHTTPSErrors: true, viewport: { width: 1280, height: 720 }, locale: 'fr-FR', ...extra })

export async function login(page, fix, who) {
  await page.goto('/platform/login', { waitUntil: 'networkidle' })
  await page.fill('input[type="email"]', fix[who].email)
  await page.fill('input[type="password"]', FIXTURE_PASSWORD)
  await page.keyboard.press('Enter')
  await page.waitForTimeout(1500)
  if (fix[who].secret) {
    const code = await freshOtp(fix, who, page)

    await page.locator('input').first().click()
    await page.keyboard.type(code)
    await page.waitForTimeout(800)
    if (page.url().endsWith('/login')) await page.keyboard.press('Enter')
  }
  await page.waitForURL(u => !u.pathname.endsWith('/login'), { timeout: 20000 })
}

export const stateOf = page => page.locator('[data-test="display-state"]').getAttribute('data-state')
export const waitState = (page, state, timeout = 90_000) => expect.poll(() => stateOf(page), { timeout, intervals: [1000] }).toBe(state)

/** Approves the pairing shown on $device by typing its code on the operator page (operator A, fresh 2FA). */
export async function approve(op, device, fix, name) {
  const code = (await device.locator('[data-test="display-user-code"]').innerText()).trim()

  await op.goto('/platform/devices/pair', { waitUntil: 'networkidle' })
  await op.locator('[data-test="pair-user-code"] input').fill(code)
  await op.locator('[data-test="pair-find"]').click()
  await expect(op.locator('[data-test="pair-name"]')).toBeVisible()
  await op.locator('[data-test="pair-name"] input').fill(name)

  // ADR-967.8 : the Live Cockpit is preselected when several applications exist ; this recipe pairs the generic shell
  await op.locator('[data-test="pair-application"] .v-field').click()
  await op.locator('.v-overlay--active .v-list-item').filter({ hasText: 'Affichage générique' }).first().click()
  await op.locator('[data-test="pair-acknowledge"] input').check()
  await op.locator('[data-test="pair-otp"] input').fill(await freshOtp(fix, 'a', op))
  await op.locator('[data-test="pair-code-matches"] input').check()
  await op.locator('[data-test="pair-approve"]').click()
  await expect(op.getByText('Appareil approuvé')).toBeVisible()
}

/** Refresh tokens, live families, status and reuse alerts of a device (read only). */
export function tokenState(publicId) {
  return JSON.parse(php(`$d = \\App\\Core\\Devices\\Models\\Device::where('public_id', '${publicId}')->first();
    $t = \\App\\Core\\Devices\\Models\\DeviceToken::where('device_id', $d->id)->where('type', 'refresh');
    echo json_encode(['status' => $d->status, 'refresh' => (clone $t)->count(),
      'live' => (clone $t)->whereNull('revoked_at')->whereNull('used_at')->count(),
      'reuse_alerts' => \\App\\Core\\Security\\SecurityAlert::where('alert_type', 'device.refresh_reuse')->where('evidence', 'like', '%${publicId}%')->count()]);`))
}

export const deviceIdNamed = name => php(`echo \\App\\Core\\Devices\\Models\\Device::where('name', '${name}')->where('status', 'active')->latest('id')->value('public_id');`)

/**
 * Mission 2 (owner, 3rd review) : the Command Center's controls are hidden until a touch, a mouse move or the keyboard.
 * Operates one as a person would : moves the pointer over the screen (it shows them), then presses the control.
 */
export async function control(page, test) {
  const button = page.locator(`[data-test="${test}"]`)

  await expect(async () => {
    const box = await page.locator('[data-test="cockpit-display"]').boundingBox()

    await page.mouse.move(box.x + box.width / 2, box.y + box.height / 3)
    await page.mouse.move(box.x + box.width / 2 + 4, box.y + box.height / 3 + 4)
    await button.click({ timeout: 2500 })
  }).toPass({ timeout: 30_000 })
}

/** Waits until the controls hid themselves again (a screen nobody touches) — before a capture. */
export async function controlsHidden(page) {
  await expect(page.locator('[data-test="cockpit-display"]')).not.toHaveClass(/command-center--controls/, { timeout: 10_000 })
  await page.waitForTimeout(400) // their fade
}

// Pairing : the chosen profile (Standard by default) ticks its indicators ; a recipe that needs EXACT indicators
// unticks them all, then ticks its own (the profile stays the chosen one)
export async function onlyIndicators(op, keys) {
  const picker = op.locator('[data-test="capability-picker"]')

  const ticked = picker.locator('input[type="checkbox"]:checked')

  // one at a time, re-queried : the ticked set shrinks as it goes
  while (await ticked.count())
    await ticked.first().uncheck()
  for (const k of keys)
    await op.locator(`[data-test="capability-cockpit.metric.${k}"] input`).check()
}
