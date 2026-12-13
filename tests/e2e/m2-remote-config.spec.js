// Mission 2 (ADR-967.11 DM-4, ADR-967.12 LC-4, ADR-967.13 LC-5) — joint real recipe : remote configuration, display
// profiles, sounds, night mode, PWA. Marked clone only, NON super_admin operator with 2FA, screens in SEPARATE browser
// instances. Runs in polling (the remote DEV transport) ; Reverb is optional here (LC-2-3-recette.md).
//   DB_DATABASE=leezr_recipe_dm3 E2E_BASE_URL=https://localhost:8967 E2E_DB_DATABASE=leezr_recipe_dm3 \
//   AUDIT_PASSWORD_FILE=<recipe secret file> npx playwright test tests/e2e/m2-remote-config.spec.js
import fs from 'node:fs'
import { expect, test } from '@playwright/test'
import { freshOtp, launch, login, newContext, php, waitState } from './dm3-devices.js'
import { recipePhp } from './recipe.js'

const OUT = 'docs/bmad/device-manager-live-cockpit/e2e-m2'

fs.mkdirSync(OUT, { recursive: true })
test.setTimeout(900_000)
test.describe.configure({ mode: 'serial' })

const FIX = JSON.parse(recipePhp(String.raw`<?php
use App\Platform\Models\PlatformUser; use App\Platform\Models\PlatformRole; use App\Platform\Models\PlatformPermission;
$pw = trim(file_get_contents(getenv('AUDIT_PASSWORD_FILE')));
$r = PlatformRole::firstOrCreate(['key' => 'm2_screens'], ['name' => 'Écrans (recette Mission 2)']);
$r->permissions()->sync(PlatformPermission::whereIn('key', ['view_devices', 'manage_devices', 'view_live_cockpit', 'view_companies', 'view_billing', 'view_alerts', 'security.alerts.view'])->pluck('id')->all());
$u = PlatformUser::updateOrCreate(['email' => 'm2.s@platform-recipe.invalid'], ['first_name' => 'Morgan', 'last_name' => 'Profils', 'password' => $pw]);
$u->roles()->sync([$r->id]);
$q = fn () => \App\Core\Auth\TwoFactorCredential::where('authenticatable_type', PlatformUser::class)->where('authenticatable_id', $u->id);
if (! ($q()->first()?->enabled)) { app(\App\Core\Auth\TwoFactorService::class)->enable($u); $q()->update(['enabled' => true, 'confirmed_at' => now()]); }
foreach (['platform.devices', 'platform.live_cockpit'] as $m) \App\Core\Modules\PlatformModule::where('key', $m)->update(['is_enabled_globally' => true]);
foreach (\App\Core\Devices\Models\Device::whereIn('status', ['active', 'suspended'])->get() as $old) app(\App\Core\Devices\DeviceLifecycle::class)->revoke($old, 'recipe replay', \App\Core\Devices\DeviceActor::system());
\App\Core\Devices\Models\DevicePairing::where('status', 'pending')->update(['status' => 'expired']);
echo json_encode(['s' => ['id' => $u->id, 'email' => $u->email, 'secret' => $q()->first()->secret]]);
`).trim().split('\n').pop())

const shot = (page, name, full = false) => page.screenshot({ path: `${OUT}/${name}.png`, fullPage: full })
const deviceId = name => php(`echo \\App\\Core\\Devices\\Models\\Device::where('name', '${name}')->where('status', '!=', 'revoked')->value('public_id');`)

let browser, op, tv, phone

/** Pairs $page with the GENERIC display (no application view) — the owner's iPhone situation on DEV. */
async function pairGeneric(page, name) {
  await page.goto('/display', { waitUntil: 'networkidle' })
  await waitState(page, 'pairing')

  const code = (await page.locator('[data-test="display-user-code"]').innerText()).trim()

  await op.goto('/platform/live-cockpit/devices/pair', { waitUntil: 'networkidle' })
  await op.locator('[data-test="pair-user-code"] input').fill(code)
  await op.locator('[data-test="pair-find"]').click()
  await op.locator('[data-test="pair-name"] input').fill(name)
  await op.locator('[data-test="pair-application"] .v-field').click()
  await op.locator('.v-overlay--active .v-list-item').filter({ hasText: 'Affichage générique' }).first().click()
  await op.locator('[data-test="pair-acknowledge"] input').check()
  await op.locator('[data-test="pair-code-matches"] input').check()
  await op.locator('[data-test="pair-otp"] input').fill(await freshOtp(FIX, 's', op))
  await op.locator('[data-test="pair-approve"]').click()
  await expect(op.getByText('Appareil approuvé')).toBeVisible()
}

test.beforeAll(async () => {
  browser = await launch()
  op = await (await newContext(browser, { viewport: { width: 1440, height: 900 } })).newPage()
  await login(op, FIX, 's')
  tv = await (await newContext(await launch(), { viewport: { width: 1920, height: 1080 } })).newPage()
  phone = await (await newContext(await launch(), { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true })).newPage()
})

test('1. the generic display waits professionally, then follows the assigned application by itself — code spared by a recent 2FA', async () => {
  await pairGeneric(tv, 'M2 Mur accueil')
  const waiting = tv.locator('[data-test="display-waiting"]')

  await expect(waiting).toBeVisible({ timeout: 60_000 })
  await expect(tv).toHaveURL(/\/display$/)
  await expect(tv.locator('[data-test="display-waiting-title"]')).toHaveText(/en attente de contenu/i)
  await expect(tv.locator('.brand-logo')).toBeVisible()
  await expect(tv.locator('[data-test="display-state"]')).toHaveAttribute('data-state', 'connected')
  await expect(tv.locator('[data-test="display-device-name"]')).toHaveText('M2 Mur accueil')
  await expect(waiting.getByRole('button')).toHaveCount(0) // nothing technical, no button, no form
  await expect(waiting.locator('input')).toHaveCount(0)
  await tv.waitForTimeout(800)
  await shot(tv, '01-waiting-screen-tv')

  await pairGeneric(phone, 'M2 Téléphone')
  await expect(phone.locator('[data-test="display-waiting"]')).toBeVisible({ timeout: 60_000 })
  await phone.waitForTimeout(800)
  await shot(phone, '02-waiting-screen-phone')

  // the operator assigns the Live Cockpit : an application change, but the 2FA passed at pairing (< 15 min, same
  // session) spares the code — the page says why, and never shows the code field
  const id = deviceId('M2 Mur accueil')

  await op.goto(`/platform/live-cockpit/devices/${id}/content`, { waitUntil: 'networkidle' })
  await op.locator('[data-test="capabilities-application"] .v-field').click()
  await op.locator('.v-overlay--active .v-list-item').filter({ hasText: 'Live Cockpit' }).first().click()
  for (const k of ['companies.total', 'companies.active', 'billing.mrr', 'billing.collected_month'])
    await op.locator(`[data-test="capability-cockpit.metric.${k}"] input`).check()
  await expect(op.locator('[data-test="capabilities-factor-reason"]')).toBeVisible()
  await expect(op.locator('[data-test="capabilities-factor-recent"]')).toBeVisible()
  await expect(op.locator('[data-test="action-otp"]')).toHaveCount(0)
  await shot(op, '03-content-recent-strong-auth', true)
  await op.locator('[data-test="action-confirm"]').click()
  await expect(op).toHaveURL(new RegExp(`/platform/live-cockpit/devices/${id}$`))

  // the TV leaves the waiting screen by itself, without reload
  const marker = await tv.evaluate(() => (window.__m2Marker = Math.random()))

  await expect(tv).toHaveURL(/\/display\/live-cockpit$/, { timeout: 60_000 })
  await expect(tv.locator('[data-test="cockpit-display"]')).toBeVisible()
  expect(await tv.evaluate(() => window.__m2Marker)).toBe(marker)
  await tv.waitForTimeout(900)
  await shot(tv, '04-tv-switched-to-live-cockpit')
})

// the indicators the screen shows (granted, in the effective order, hidden ones out)
const displayed = async page => (await page.locator('[data-test="cockpit-display"]').getAttribute('data-granted', { timeout: 5000 }).catch(() => null))?.split(' ').filter(Boolean) ?? []

test('2. a change made while the screen is offline is pending, then applied at the reconnection ; the history restores it safely', async () => {
  const id = deviceId('M2 Mur accueil')

  // the screen loses its network
  await tv.context().setOffline(true)
  await expect(tv.locator('[data-test="cockpit-display"]')).toBeVisible()

  // the operator hides an indicator (presentation : no code) while the screen is offline
  await op.goto(`/platform/live-cockpit/devices/${id}/content`, { waitUntil: 'networkidle' })
  await op.locator('[data-test="layout-shown-companies.total"] input').uncheck()
  await op.locator('[data-test="layout-save"]').click()
  await expect(op.locator('[data-test="layout-saved"]')).toBeVisible()
  await op.goto(`/platform/live-cockpit/devices/${id}`, { waitUntil: 'networkidle' })
  await expect(op.locator('[data-test="device-config"]')).toHaveAttribute('data-config', 'pending')
  await shot(op, '05-sheet-pending-while-offline', true)

  // back online : the screen applies it by itself, the sheet says « applied » without reload
  await tv.context().setOffline(false)
  await tv.evaluate(() => window.dispatchEvent(new Event('online')))
  await expect.poll(() => displayed(tv), { timeout: 90_000 }).not.toContain('companies.total')
  await expect(op.locator('[data-test="device-config"]')).toHaveAttribute('data-config', 'applied', { timeout: 60_000 })

  // history : every version, with its change ; restoring the version before the hide brings the indicator back
  const rows = op.locator('[data-test="device-revisions"] tbody tr')

  await expect(rows.first()).toContainText('Présentation')
  await expect(op.locator('[data-test="device-revisions"]')).toContainText("Changement d'application")
  await expect(op.locator('[data-test="device-revisions"]')).toContainText('Appairage')
  const before = op.locator('[data-test="device-revisions"] tbody tr').nth(1)

  await expect(before).toContainText("Changement d'application")
  await before.locator('[data-test^="revision-restore-"]').click()
  await expect(op.locator('[data-test="revision-restored"]')).toBeVisible()
  await expect(rows.first()).toContainText('Restauration')
  await expect.poll(() => displayed(tv), { timeout: 90_000 }).toContain('companies.total')
  await op.locator('[data-test="device-revisions"]').scrollIntoViewIfNeeded()
  await shot(op, '06-sheet-history-restored', true)
})
