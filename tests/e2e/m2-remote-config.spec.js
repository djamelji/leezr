// Mission 2 (ADR-967.11 DM-4, ADR-967.12 LC-4, ADR-967.13 LC-5) — joint real recipe : remote configuration, display
// profiles, sounds, night mode, PWA. Marked clone only, NON super_admin operator with 2FA, screens in SEPARATE browser
// instances. Runs in polling (the remote DEV transport) ; Reverb is optional here (LC-2-3-recette.md).
//   DB_DATABASE=leezr_recipe_dm3 E2E_BASE_URL=https://localhost:8967 E2E_DB_DATABASE=leezr_recipe_dm3 \
//   AUDIT_PASSWORD_FILE=<recipe secret file> npx playwright test tests/e2e/m2-remote-config.spec.js
import fs from 'node:fs'
import { chromium, expect, test } from '@playwright/test'
import { control, freshOtp, launch, login, newContext, php, waitState } from './dm3-devices.js'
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
\App\Modules\Platform\LiveCockpit\Profiles\CockpitProfile::query()->delete(); // replay : the recipe's profiles only exist on this clone
echo json_encode(['s' => ['id' => $u->id, 'email' => $u->email, 'secret' => $q()->first()->secret]]);
`).trim().split('\n').pop())

const shot = (page, name, full = false) => page.screenshot({ path: `${OUT}/${name}.png`, fullPage: full })
const deviceId = name => php(`echo \\App\\Core\\Devices\\Models\\Device::where('name', '${name}')->where('status', '!=', 'revoked')->value('public_id');`)

let browser, op, tv, phone

// the screens : Chrome refuses to register a service worker on an untrusted certificate, even with ignoreHTTPSErrors —
// the LOCAL recipe certificate (self-signed, nginx 8967) is accepted by the flag ; DEV has a real certificate
const launchScreen = () => chromium.launch({ channel: 'chrome', headless: true, args: ['--ignore-certificate-errors'] })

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
  tv = await (await newContext(await launchScreen(), { viewport: { width: 1920, height: 1080 } })).newPage()
  phone = await (await newContext(await launchScreen(), { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true })).newPage()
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
  // (a fifth figure : its overview holds four, so the finance view has one of its own and the screen rotates)
  for (const k of ['companies.total', 'companies.active', 'billing.mrr', 'billing.collected_month', 'billing.invoiced_30d'])
    await op.locator(`[data-test="capability-cockpit.metric.${k}"] input`).check()
  await expect(op.locator('[data-test="capabilities-factor-reason"]')).toBeVisible()
  await expect(op.locator('[data-test="capabilities-factor-recent"]')).toBeVisible()
  // the code field stays visible, optional while the recent proof holds (owner : never hide it)
  await expect(op.locator('[data-test="action-otp"]')).toBeVisible()
  await expect(op.locator('#content-otp-hint')).toContainText('Facultatif')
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

// a night range around « now » in Paris (the profile's time zone), so the dimming is observable during the recipe
const parisNow = () => new Intl.DateTimeFormat('en-GB', { timeZone: 'Europe/Paris', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).format(Date.now())
const shift = (hhmm, min) => { const [h, m] = hhmm.split(':').map(Number); const t = (h * 60 + m + min + 1440) % 1440; return `${String(Math.floor(t / 60)).padStart(2, '0')}:${String(t % 60).padStart(2, '0')}` }
const slide = async (page, test, presses) => {
  const thumb = page.locator(`[data-test="${test}"] [role="slider"]`)
  await thumb.focus()
  for (let i = 0; i < Math.abs(presses); i++)
    await thumb.press(presses > 0 ? 'ArrowRight' : 'ArrowLeft')
}

test('3. one shared display profile drives two screens, each within its own grant ; a screen keeps its own override', async () => {
  // the phone becomes a Live Cockpit too, with a narrower grant (no finance)
  const phoneId = deviceId('M2 Téléphone')

  await op.goto(`/platform/live-cockpit/devices/${phoneId}/content`, { waitUntil: 'networkidle' })
  await op.locator('[data-test="capabilities-application"] .v-field').click()
  await op.locator('.v-overlay--active .v-list-item').filter({ hasText: 'Live Cockpit' }).first().click()
  // (five figures : its overview holds four, so it has pages to rotate through — a screen whose figures
  // all fit on one page has nothing to rotate)
  for (const k of ['companies.total', 'companies.active', 'companies.by_status', 'devices.online', 'system.alerts_active'])
    await op.locator(`[data-test="capability-cockpit.metric.${k}"] input`).check()
  if (await op.locator('[data-test="action-otp"]').count())
    await op.locator('[data-test="action-otp"] input').fill(await freshOtp(FIX, 's', op))
  await op.locator('[data-test="action-confirm"]').click()
  await expect(phone).toHaveURL(/\/display\/live-cockpit$/, { timeout: 60_000 })

  // the profile : views (activity hidden), rotation 45 s, sounds on, night range around now (Paris)
  await op.goto('/platform/live-cockpit/profiles', { waitUntil: 'networkidle' })
  await expect(op.locator('[data-test="live-cockpit-nav-profiles"]')).toHaveAttribute('aria-current', 'page')
  await op.locator('[data-test="profiles-new"]').click()
  await op.locator('[data-test="profile-name"] input').fill('Direction')
  await op.locator('[data-test="settings-view-shown-activity"] input').uncheck()
  await op.locator('[data-test="settings-view-up-finance"]').click() // finance before commercial
  await slide(op, 'settings-rotation-seconds', 5) // 20 → 45 s
  await op.locator('[data-test="settings-sounds-enabled"] input').check()
  await op.locator('[data-test="settings-night-enabled"] input').check()
  await op.locator('[data-test="settings-night-start"] input').fill(shift(parisNow(), -60))
  await op.locator('[data-test="settings-night-end"] input').fill(shift(parisNow(), 120))
  await op.locator('[data-test="profile-screen-M2 Mur accueil"] input').check()
  await op.locator('[data-test="profile-screen-M2 Téléphone"] input').check()
  await expect(op.locator('[data-test="profile-preview"] [data-test="cockpit-display"]')).toHaveAttribute('data-rotation', '45')
  await op.waitForTimeout(1200)
  await shot(op, '07-profile-editor-preview', true)
  await op.locator('[data-test="profile-save"]').click()
  await expect(op.locator('[data-test="profile-saved"]')).toContainText('Profil enregistré')
  await expect(op).toHaveURL(/\/platform\/live-cockpit\/profiles\/[0-9a-z]{26}\?saved=1$/)

  // both screens apply it by themselves ; the profile never gives the phone the finance indicators
  for (const page of [tv, phone]) {
    const cc = page.locator('[data-test="cockpit-display"]')

    await expect(cc).toHaveAttribute('data-rotation', '45', { timeout: 90_000 })
    await expect(cc).toHaveAttribute('data-night', 'on')
    await expect(page.locator('[data-test="cockpit-night"]')).toBeVisible()
    expect((await cc.getAttribute('data-views')).split(' ')).not.toContain('activity')
  }
  expect(await displayed(phone)).not.toContain('billing.mrr')
  expect(await displayed(tv)).toContain('billing.mrr')
  expect((await tv.locator('[data-test="cockpit-display"]').getAttribute('data-views')).split(' ').slice(0, 2)).toEqual(['overview', 'finance'])

  // sounds : on in the profile, but never claimed before the browser allows them (one tap) ; muted at night
  const tvSound = await tv.locator('[data-test="cockpit-display"]').getAttribute('data-sound')

  expect(['locked', 'ready']).toContain(tvSound)
  if (tvSound === 'locked')
    await expect(tv.locator('[data-test="cockpit-sound-unlock"]')).toHaveCount(0) // night : no sound, so no button either
  await tv.waitForTimeout(800)
  await shot(tv, '08-tv-profile-night')
  await shot(phone, '09-phone-profile-night')

  // the phone overrides its rotation (off) ; then the profile changes : the TV follows, the phone keeps its override
  await op.goto(`/platform/live-cockpit/devices/${phoneId}/content`, { waitUntil: 'networkidle' })
  const card = op.locator('[data-test="device-presentation"]')

  await expect(card.locator('[data-test="presentation-profile"]')).toContainText('Direction')
  await card.locator('[data-test="presentation-custom-rotation"] input').check()
  await card.locator('[data-test="settings-rotation-enabled"] input').uncheck()
  await card.locator('[data-test="presentation-save"]').click()
  await expect(card.locator('[data-test="presentation-saved"]')).toContainText('Présentation enregistrée')
  await expect(phone.locator('[data-test="cockpit-display"]')).toHaveAttribute('data-rotation', 'off', { timeout: 90_000 })
  await card.scrollIntoViewIfNeeded()
  await shot(op, '10-device-presentation-override', true)

  await op.goto('/platform/live-cockpit/profiles', { waitUntil: 'networkidle' })
  await op.locator('[data-test="profile-row-Direction"]').click()
  await slide(op, 'settings-rotation-seconds', 3) // 45 → 60 s
  await op.locator('[data-test="settings-night-enabled"] input').uncheck()
  await op.locator('[data-test="profile-save"]').click()
  await expect(op.locator('[data-test="profile-saved"]')).toContainText('Profil enregistré')
  await expect(tv.locator('[data-test="cockpit-display"]')).toHaveAttribute('data-rotation', '60', { timeout: 90_000 })
  await expect(tv.locator('[data-test="cockpit-display"]')).toHaveAttribute('data-night', 'off')
  await expect(phone.locator('[data-test="cockpit-display"]')).toHaveAttribute('data-night', 'off', { timeout: 90_000 })
  await expect(phone.locator('[data-test="cockpit-display"]')).toHaveAttribute('data-rotation', 'off') // its own override, kept

  // daytime now : the sound state is honest — a tap is required unless the browser already allows it
  const cc = tv.locator('[data-test="cockpit-display"]')
  if (await cc.getAttribute('data-sound') === 'locked') {
    await control(tv, 'cockpit-sound-unlock')
    await expect(cc).toHaveAttribute('data-sound', 'ready')
  }
  await expect(tv.locator('[data-test="cockpit-sound-on"]')).toBeVisible()
  await tv.waitForTimeout(800)
  await shot(tv, '11-tv-profile-day-sound-on')

  await op.goto('/platform/live-cockpit/profiles', { waitUntil: 'networkidle' })
  await expect(op.locator('[data-test="profile-row-Direction"]')).toContainText('2')
  await shot(op, '12-profiles-list', true)
  await op.setViewportSize({ width: 390, height: 844 })
  await shot(op, '13-profiles-list-mobile', true)
  await op.locator('[data-test="profile-row-Direction"]').click()
  await expect(op.locator('[data-test="profile-editor"]')).toBeVisible()
  await shot(op, '14-profile-editor-mobile', true)
  await op.setViewportSize({ width: 1440, height: 900 })
})

test('4. /display is an installable app with a service worker limited to static files ; an offline restart says « unavailable »', async () => {
  // installable : its own manifest, scoped to /display ; Platform keeps the general one and has no worker
  await tv.goto('/display', { waitUntil: 'networkidle' })
  await expect(tv).toHaveURL(/\/display\/live-cockpit$/, { timeout: 60_000 })
  expect(await tv.locator('link[rel="manifest"]').getAttribute('href')).toMatch(/\/display\.webmanifest$/)
  expect(await tv.locator('meta[name="apple-mobile-web-app-title"]').getAttribute('content')).toBe('Leezr Display')
  const manifest = await (await tv.request.get('/display.webmanifest')).json()

  expect(manifest.scope).toBe('/display')
  const scope = await tv.evaluate(() => Promise.race([navigator.serviceWorker.ready.then(r => r.scope), new Promise(r => setTimeout(() => r('no service worker after 30 s'), 30000))]))

  expect(new URL(scope).pathname).toBe('/display')
  await op.goto('/platform/live-cockpit/devices', { waitUntil: 'networkidle' })
  expect(await op.locator('link[rel="manifest"]').getAttribute('href')).toMatch(/\/manifest\.webmanifest$/)
  expect(await op.evaluate(async () => !!(await navigator.serviceWorker.getRegistration('/platform')))).toBe(false)

  // what is cached : hashed build files and the static offline page, nothing else (no API, no HTML with data)
  await tv.reload({ waitUntil: 'networkidle' })
  await expect(tv.locator('[data-test="cockpit-display"]')).toBeVisible({ timeout: 60_000 })
  const cached = await tv.evaluate(async () => {
    const out = []
    for (const key of await caches.keys()) {
      for (const r of await (await caches.open(key)).keys())
        out.push([key, new URL(r.url).pathname])
    }

    return out
  })

  expect(cached.length).toBeGreaterThan(1)
  for (const [key, path] of cached) {
    expect(key).toMatch(/^leezr-display-(assets|shell)-/)
    expect(path === '/display-offline.html' || path.startsWith('/build/assets/'), path).toBe(true)
  }

  // a deployment (new build version) : the new worker takes over and drops the previous build's caches
  const before = (await tv.evaluate(async () => caches.keys())).find(k => k.startsWith('leezr-display-assets-'))
  await tv.evaluate(() => navigator.serviceWorker.register('/display-sw.js?v=recipe-next', { scope: '/display', updateViaCache: 'none' }))
  await expect.poll(() => tv.evaluate(async () => (await navigator.serviceWorker.getRegistration('/display'))?.active?.scriptURL || ''), { timeout: 30_000 }).toContain('v=recipe-next')
  await expect.poll(() => tv.evaluate(async () => caches.keys()), { timeout: 30_000 }).not.toContain(before)

  // restart without network : the static « unavailable » page, never old figures ; back by itself with the network
  await tv.context().setOffline(true)
  await tv.reload().catch(() => {})
  await expect(tv.locator('[data-test="display-offline"]')).toBeVisible({ timeout: 30_000 })
  await expect(tv.locator('[data-test="cockpit-display"]')).toHaveCount(0)
  await tv.waitForTimeout(600)
  await shot(tv, '15-tv-offline-restart')
  await tv.context().setOffline(false)
  await expect(tv).toHaveURL(/\/display\/live-cockpit$/, { timeout: 90_000 })
  await expect(tv.locator('[data-test="cockpit-display"]')).toBeVisible({ timeout: 60_000 })

  await phone.context().setOffline(true)
  await phone.reload().catch(() => {})
  await expect(phone.locator('[data-test="display-offline"]')).toBeVisible({ timeout: 30_000 })
  await shot(phone, '16-phone-offline-restart')
  await phone.context().setOffline(false)
  await expect(phone).toHaveURL(/\/display\/live-cockpit$/, { timeout: 90_000 })
})
