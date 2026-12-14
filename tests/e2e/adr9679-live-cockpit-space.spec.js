// ADR-967.9 (LC-1.3) — real recipe of the single Platform › Live Cockpit space. Marked clone only, NON super_admin
// operators with partial rights, operator workstation and the screen in SEPARATE browser instances.
//   DB_DATABASE=leezr_recipe_dm3 E2E_BASE_URL=https://localhost:8967 E2E_DB_DATABASE=leezr_recipe_dm3 \
//   AUDIT_PASSWORD_FILE=<recipe secret file> npx playwright test tests/e2e/adr9679-live-cockpit-space.spec.js
import fs from 'node:fs'
import { expect, test } from '@playwright/test'
import { extensionProof, freshOtp, launch, login, newContext, php, waitState } from './dm3-devices.js'
import { recipePhp } from './recipe.js'

const OUT = 'docs/bmad/device-manager-live-cockpit/e2e-lc13'

fs.mkdirSync(OUT, { recursive: true })
test.setTimeout(900_000)
test.describe.configure({ mode: 'serial' })

// F : everything (fleet + metrics + alerts) ; M : metrics only ; D : fleet only — all with 2FA, none super_admin
const FIX = JSON.parse(recipePhp(String.raw`<?php
use App\Platform\Models\PlatformUser; use App\Platform\Models\PlatformRole; use App\Platform\Models\PlatformPermission;
$pw = trim(file_get_contents(getenv('AUDIT_PASSWORD_FILE')));
$out = [];
foreach ([
  ['f', 'Fanny', ['view_devices', 'manage_devices', 'view_live_cockpit', 'view_companies', 'view_billing', 'security.alerts.view']],
  ['m', 'Marc', ['view_live_cockpit', 'view_companies']],
  ['d', 'Dora', ['view_devices', 'manage_devices']],
] as [$k, $first, $perms]) {
  $r = PlatformRole::firstOrCreate(['key' => "lc13_$k"], ['name' => "LC-1.3 recette ($k)"]);
  $r->permissions()->sync(PlatformPermission::whereIn('key', $perms)->pluck('id')->all());
  $u = PlatformUser::updateOrCreate(['email' => "lc13.$k@platform-recipe.invalid"], ['first_name' => $first, 'last_name' => 'Espace', 'password' => $pw]);
  $u->roles()->sync([$r->id]);
  $q = fn () => \App\Core\Auth\TwoFactorCredential::where('authenticatable_type', PlatformUser::class)->where('authenticatable_id', $u->id);
  if (! ($q()->first()?->enabled)) { app(\App\Core\Auth\TwoFactorService::class)->enable($u); $q()->update(['enabled' => true, 'confirmed_at' => now()]); }
  $out[$k] = ['id' => $u->id, 'email' => $u->email, 'secret' => $q()->first()->secret, 'super' => $u->isSuperAdmin()];
}
foreach (['platform.devices', 'platform.live_cockpit', 'platform.security'] as $m) \App\Core\Modules\PlatformModule::where('key', $m)->update(['is_enabled_globally' => true]);
foreach (\App\Core\Devices\Models\Device::where('name', 'like', 'LC13 %')->get() as $old) {
  if (in_array($old->status, ['active', 'suspended'], true)) app(\App\Core\Devices\DeviceLifecycle::class)->revoke($old, 'recipe replay', \App\Core\Devices\DeviceActor::system());
  $old->forceFill(['name' => 'Ancien '.$old->name])->save(); }
\App\Core\Devices\Models\DevicePairing::where('status', 'pending')->update(['status' => 'expired']);
foreach (array_keys(app(\App\Modules\Platform\LiveCockpit\Metrics\CockpitMetricRegistry::class)->all()) as $k) app(\App\Modules\Platform\LiveCockpit\Metrics\CockpitMetricCache::class)->forget($k);
echo json_encode($out);
`).trim().split('\n').pop())

const NAME = 'LC13 Tablette accueil'
const moduleOn = (key, on) => php(`\\App\\Core\\Modules\\PlatformModule::where('key', '${key}')->update(['is_enabled_globally' => ${on ? 'true' : 'false'}]); \\App\\Core\\Modules\\ModuleRegistry::clearCache(); echo 1;`)
const deviceId = () => php(`echo \\App\\Core\\Devices\\Models\\Device::where('name', '${NAME}')->latest('id')->value('public_id');`)
const tiles = page => page.locator('[data-test="display-app"] [data-test^="cockpit-tile-"]')

// LC-3 (ADR-967.10) : the Command Center shows one VIEW at a time ; the metrics granted to the screen (every view) are
// listed in registry order on the display itself
const tileKeys = async page => (await page.locator('[data-test="display-app"] [data-test="cockpit-display"]').getAttribute('data-granted', { timeout: 5000 }).catch(() => null))?.split(' ').filter(Boolean) ?? []
const sidebar = page => page.locator('.layout-vertical-nav')
const navSections = page => page.locator('[data-test^="live-cockpit-nav-"]').evaluateAll(els => els.map(e => e.dataset.test.replace('live-cockpit-nav-', '')))

let browser, opCtx, op, screenCtx, screen
const shot = (page, name) => page.screenshot({ path: `${OUT}/${name}.png`, fullPage: true })

test.beforeAll(async () => {
  expect(Object.values(FIX).some(f => f.super)).toBe(false)
  browser = await launch()
  opCtx = await newContext(browser, { viewport: { width: 1440, height: 900 } })
  op = await opCtx.newPage()
  await login(op, FIX, 'f')
  screenCtx = await newContext(await launch(), { viewport: { width: 1280, height: 800 } })
  screen = await screenCtx.newPage()
})

test.afterAll(async () => {
  moduleOn('platform.devices', true)
  moduleOn('platform.live_cockpit', true)
  await browser?.close()
})

test('1. one menu entry, three sections ; the overview is the entry point', async () => {
  await op.goto('/platform', { waitUntil: 'networkidle' })
  await expect(sidebar(op).getByRole('link', { name: 'Live Cockpit' })).toHaveCount(1)
  await expect(sidebar(op).getByRole('link', { name: 'Appareils' })).toHaveCount(0) // no second entry in System
  await sidebar(op).getByRole('link', { name: 'Live Cockpit' }).click()
  await expect(op).toHaveURL(/\/platform\/live-cockpit\/overview$/) // one page, one canonical clean URL
  expect(await navSections(op)).toEqual(['overview', 'devices', 'profiles', 'metrics']) // LC-4 added the shared profiles
  await expect(op.locator('[data-test="live-cockpit-nav-overview"]')).toHaveAttribute('aria-current', 'page')
  await expect(op.locator('[data-test="overview-screens"]')).toBeVisible()
  await expect(op.locator('[data-test="overview-alerts"]')).toBeVisible()
  await expect(op.locator('[data-test="overview-metrics"]')).toBeVisible()
  await shot(op, '01-overview-desktop')
  await op.setViewportSize({ width: 390, height: 844 })
  await op.reload({ waitUntil: 'networkidle' }) // the layout decides its navigation at load : a real mobile render
  await shot(op, '02-overview-mobile')
  await op.setViewportSize({ width: 1440, height: 900 })
})

test('2. partial rights : each section, counter and action keeps its own permission', async () => {
  const ctx = await newContext(browser)
  const m = await ctx.newPage()

  await login(m, FIX, 'm')
  await m.goto('/platform/live-cockpit', { waitUntil: 'networkidle' })
  await expect(m).toHaveURL(/\/platform\/live-cockpit\/overview$/)
  expect(await navSections(m)).toEqual(['overview', 'metrics'])
  await expect(m.locator('[data-test="overview-screens"]')).toHaveCount(0) // metrics only : no fleet
  await expect(m.locator('[data-test="overview-metrics"]')).toBeVisible()
  await expect(m.locator('[data-test="overview-pair"]')).toHaveCount(0)
  await shot(m, '03-overview-metrics-only')
  await m.goto('/platform/live-cockpit/devices', { waitUntil: 'networkidle' })
  await expect(m).toHaveURL(/\/platform\/403\?from=\/platform\/live-cockpit\/devices/) // refused, explicitly

  const d = await (await newContext(browser)).newPage()

  await login(d, FIX, 'd')
  await d.goto('/platform/live-cockpit', { waitUntil: 'networkidle' })
  expect(await navSections(d)).toEqual(['overview', 'devices', 'profiles']) // LC-4 : the profiles with the fleet rights
  await expect(d.locator('[data-test="overview-metrics"]')).toHaveCount(0) // fleet only : no metrics
  await expect(d.locator('[data-test="overview-alerts"]')).toHaveCount(0) // nor security alerts
  await expect(d.locator('[data-test="overview-screens"]')).toBeVisible()
  await shot(d, '04-overview-fleet-only')
  await d.goto('/platform/live-cockpit/metrics', { waitUntil: 'networkidle' })
  await expect(d).toHaveURL(/\/platform\/403\?from=\/platform\/live-cockpit\/metrics/)
  await ctx.close()
})

test('3. old addresses and printed QR codes land on the canonical pages ; the QR carries the canonical address', async () => {
  await op.goto('/platform/devices', { waitUntil: 'networkidle' })
  await expect(op).toHaveURL(/\/platform\/live-cockpit\/devices$/)

  await screen.goto('/display', { waitUntil: 'networkidle' })
  await waitState(screen, 'pairing')
  await expect(screen.getByText('/platform/live-cockpit/devices/pair')).toBeVisible() // the address shown with the QR

  const code = (await screen.locator('[data-test="display-user-code"]').innerText()).trim()


  // a QR code printed before LC-1.3 : old address with the code → the pairing page, code read, address cleaned
  await op.goto(`/platform/devices/pair?code=${encodeURIComponent(code)}`, { waitUntil: 'networkidle' })
  await expect(op).toHaveURL(/\/platform\/live-cockpit\/devices\/pair$/)
  await expect(op.locator('[data-test="pair-from-link"]')).toBeVisible()

  // M-A (2026-12-14) : the QR now carries the code in the FRAGMENT — a browser never sends it : no request URL (hence no
  // web-server, proxy or monitoring log, no Referer) ever contains it ; the page reads it then cleans the address
  const urls = []
  const record = r => urls.push(r.url())
  await op.goto('/platform/live-cockpit/devices', { waitUntil: 'networkidle' })
  op.on('request', record)
  await op.goto(`/platform/live-cockpit/devices/pair#${encodeURIComponent(code)}`, { waitUntil: 'networkidle' })
  await expect(op.locator('[data-test="pair-from-link"]')).toBeVisible()
  await expect(op).toHaveURL(/\/platform\/live-cockpit\/devices\/pair$/) // read, then gone from the address bar
  op.off('request', record)
  expect(urls.length).toBeGreaterThan(0)
  expect(urls.filter(u => u.includes(code))).toEqual([])

  // … also when the operator scanned it signed out : the login brings them back to it, the code never in a URL
  const outCtx = await newContext(browser, { viewport: { width: 1280, height: 800 } })
  const out = await outCtx.newPage()
  const outUrls = []
  out.on('request', r => outUrls.push(r.url()))
  await out.goto(`/platform/live-cockpit/devices/pair#${encodeURIComponent(code)}`, { waitUntil: 'networkidle' })
  await expect(out).toHaveURL(/\/platform\/login$/)
  await login(out, FIX, 'f')
  await expect(out.locator('[data-test="pair-from-link"]')).toBeVisible()
  await expect(out).toHaveURL(/\/platform\/live-cockpit\/devices\/pair$/)
  expect(outUrls.filter(u => u.includes(code))).toEqual([])
  await outCtx.close()
  await op.reload({ waitUntil: 'networkidle' }) // the clean address alone carries no code : manual entry
  await expect(op.locator('[data-test="pair-from-link"]')).toHaveCount(0)
  await op.goto('/platform/live-cockpit/devices', { waitUntil: 'networkidle' }) // another path : a real load of the QR address
  await op.goto(`/platform/live-cockpit/devices/pair#${encodeURIComponent(code)}`, { waitUntil: 'networkidle' })
  await expect(op.locator('[data-test="pair-from-link"]')).toBeVisible()

  // approve as a GENERIC screen (an installed screen from before the Live Cockpit)
  await expect(op.locator('[data-test="pair-name"]')).toBeVisible()
  await op.locator('[data-test="pair-name"] input').fill(NAME)
  await op.locator('[data-test="pair-application"] .v-field').click()
  await op.locator('.v-overlay--active .v-list-item').filter({ hasText: 'Affichage générique' }).first().click()
  await op.locator('[data-test="pair-acknowledge"] input').check()
  await op.locator('[data-test="pair-code-matches"] input').check()
  await op.locator('[data-test="pair-otp"] input').fill(await freshOtp(FIX, 'f', op))
  await op.locator('[data-test="pair-approve"]').click()
  await expect(op.getByText('Appareil approuvé')).toBeVisible()
  await expect(op).toHaveURL(/\/platform\/live-cockpit\/devices\/pair$/) // a spent code leaves the address bar
  await waitState(screen, 'connected')
  await expect(screen).toHaveURL(/\/display$/) // generic application : no view, the generic card
})

test('4. the installed screen becomes a Live Cockpit screen WITHOUT re-pairing ; the preview matches it', async () => {
  await op.goto(`/platform/live-cockpit/devices/${deviceId()}`, { waitUntil: 'networkidle' })
  expect(await navSections(op)).toEqual(['overview', 'devices', 'profiles', 'metrics']) // LC-4 added the shared profiles
  await expect(op.locator('[data-test="live-cockpit-nav-devices"]')).toHaveAttribute('aria-current', 'page')
  await op.locator('[data-test="device-capabilities"]').click()
  await expect(op).toHaveURL(new RegExp(`/platform/live-cockpit/devices/${deviceId()}/content$`)) // its own clean URL
  await op.reload({ waitUntil: 'networkidle' }) // bookmarkable
  await expect(op.locator('[data-test="live-cockpit-nav-devices"]')).toHaveAttribute('aria-current', 'page')
  await op.locator('[data-test="capabilities-application"] .v-field').click()
  await op.locator('.v-overlay--active .v-list-item').filter({ hasText: 'Live Cockpit' }).first().click()
  await expect(op.locator('[data-test="capabilities-application-change"]')).toBeVisible()
  for (const k of ['companies.total', 'billing.mrr'])
    await op.locator(`[data-test="capability-cockpit.metric.${k}"] input`).check()
  await extensionProof(FIX, 'f', op)
  await shot(op, '05-change-application')
  await op.locator('[data-test="action-confirm"]').click()
  await expect(op).toHaveURL(new RegExp(`/platform/live-cockpit/devices/${deviceId()}$`)) // back to the sheet
  await expect(op.getByText("Contenu de l'appareil modifié.")).toBeVisible()
  await expect(op.locator('[data-test="device-content"]')).toContainText('Revenu mensuel récurrent')

  // the screen switches by itself at its next heartbeat : same session, nobody touches it
  await expect(screen).toHaveURL(/\/display\/live-cockpit$/, { timeout: 90_000 })
  await expect.poll(() => tileKeys(screen), { timeout: 30_000 }).toEqual(['companies.total', 'billing.mrr'])
  await shot(screen, '06-screen-switched')

  // preview : the device's real view, with the operator's rights — said NOT to be a retransmission
  await op.reload({ waitUntil: 'networkidle' })

  const preview = op.locator('[data-test="device-preview"]')

  await expect(preview).toContainText("ce n'est pas une retransmission")
  await expect.poll(async () => (await preview.locator('[data-test="cockpit-display"]').getAttribute('data-granted'))?.split(' ').filter(Boolean), { timeout: 30_000 })
    .toEqual(['companies.total', 'billing.mrr'])
  await expect(op.locator('[data-test="device-config"]')).toHaveAttribute('data-config', 'applied', { timeout: 60_000 })
  await expect(op.getByText('Application de l\'appareil modifiée')).toBeVisible() // audited
  await shot(op, '07-sheet-preview')
  await op.setViewportSize({ width: 390, height: 844 })
  await op.reload({ waitUntil: 'networkidle' })
  await shot(op, '08-sheet-mobile')
  await op.setViewportSize({ width: 1440, height: 900 })
  await op.reload({ waitUntil: 'networkidle' })
})

test('5. changed while the screen is offline : « pending », applied after reconnection', async () => {
  await screenCtx.setOffline(true)
  await waitState(screen, 'interrupted', 120_000)
  await op.locator('[data-test="device-capabilities"]').click()
  await op.locator('[data-test="capability-cockpit.metric.billing.mrr"] input').uncheck()
  await op.locator('[data-test="capability-cockpit.metric.companies.active"] input').check()
  await extensionProof(FIX, 'f', op)
  await op.locator('[data-test="action-confirm"]').click()
  await expect(op).toHaveURL(new RegExp(`/platform/live-cockpit/devices/${deviceId()}$`))
  await expect(op.locator('[data-test="device-config"]')).toHaveAttribute('data-config', 'pending')
  await expect(op.getByText("L'appareil appliquera ce contenu à sa prochaine connexion")).toBeVisible()
  await shot(op, '09-sheet-pending')
  expect(await tileKeys(screen)).toEqual(['companies.total', 'billing.mrr']) // the screen keeps its last values

  await screenCtx.setOffline(false)
  await expect.poll(() => tileKeys(screen), { timeout: 120_000, intervals: [2000] }).toEqual(['companies.total', 'companies.active'])
  await expect.poll(async () => { await op.reload({ waitUntil: 'networkidle' }) 

    return op.locator('[data-test="device-config"]').getAttribute('data-config') }, { timeout: 90_000, intervals: [5000] }).toBe('applied')
})

test('6. modules switched off independently : no device becomes unmanageable', async () => {
  moduleOn('platform.live_cockpit', false)
  try {
    await op.goto('/platform', { waitUntil: 'networkidle' })
    await op.reload({ waitUntil: 'networkidle' })
    await expect(sidebar(op).getByRole('link', { name: 'Live Cockpit' })).toHaveCount(1)
    await op.goto(`/platform/live-cockpit/devices/${deviceId()}`, { waitUntil: 'networkidle' })
    expect(await navSections(op)).toEqual(['overview', 'devices'])
    await expect(op.locator('[data-test="device-preview-forbidden"]')).toBeVisible()
    await expect(op.locator('[data-test="device-suspend"]')).toBeVisible() // still administrable
    await shot(op, '10-cockpit-off-device-sheet')
  }
  finally {
    moduleOn('platform.live_cockpit', true)
  }

  moduleOn('platform.devices', false)
  try {
    await op.goto('/platform', { waitUntil: 'networkidle' })
    await op.reload({ waitUntil: 'networkidle' })
    await sidebar(op).getByRole('link', { name: 'Live Cockpit' }).click()
    await expect(op).toHaveURL(/\/platform\/live-cockpit\/metrics$/) // the fallback entry
    expect(await navSections(op)).toEqual(['profiles', 'metrics']) // LC-4 : the display profiles belong to Live Cockpit, not to the devices module
    await shot(op, '11-devices-off-metrics')
  }
  finally {
    moduleOn('platform.devices', true)
  }
})

test('7. clean canonical URLs : direct load, bookmarks, back and forward ; no query string to navigate', async () => {
  const id = deviceId()

  const pages = [
    ['/platform/live-cockpit/overview', 'overview'],
    ['/platform/live-cockpit/devices', 'devices'],
    [`/platform/live-cockpit/devices/${id}`, 'devices'],
    [`/platform/live-cockpit/devices/${id}/content`, 'devices'],
    ['/platform/live-cockpit/devices/pair', 'devices'],
    ['/platform/live-cockpit/metrics', 'metrics'],
  ]

  for (const [path, section] of pages) { // direct load (a bookmark) of every canonical page
    await op.goto(path, { waitUntil: 'networkidle' })
    expect(new URL(op.url()).pathname).toBe(path)
    expect(new URL(op.url()).search).toBe('')
    await expect(op.locator(`[data-test="live-cockpit-nav-${section}"]`)).toHaveAttribute('aria-current', 'page')
  }

  // the bare space address redirects WITHOUT a history entry : « back » never loops on it
  await op.goto('/platform/live-cockpit/metrics', { waitUntil: 'networkidle' })
  await op.goto('/platform/live-cockpit', { waitUntil: 'networkidle' })
  await expect(op).toHaveURL(/\/platform\/live-cockpit\/overview$/)
  await op.goBack({ waitUntil: 'networkidle' })
  await expect(op).toHaveURL(/\/platform\/live-cockpit\/metrics$/)

  // in-app navigation : sections, sheet, content — then back and forward through the same clean URLs
  await op.goto('/platform/live-cockpit/overview', { waitUntil: 'networkidle' })
  await op.locator('[data-test="live-cockpit-nav-devices"]').click()
  await expect(op).toHaveURL(/\/devices$/)
  await op.goto(`/platform/live-cockpit/devices/${id}`, { waitUntil: 'networkidle' })
  await op.locator('[data-test="device-capabilities"]').click()
  await expect(op).toHaveURL(new RegExp(`/devices/${id}/content$`))
  await op.goBack({ waitUntil: 'networkidle' })
  await expect(op).toHaveURL(new RegExp(`/devices/${id}$`))
  await expect(op.locator('[data-test="device-content"]')).toBeVisible()
  await op.goBack({ waitUntil: 'networkidle' })
  await expect(op).toHaveURL(/\/devices$/)
  await op.goForward({ waitUntil: 'networkidle' })
  await expect(op).toHaveURL(new RegExp(`/devices/${id}$`))

  // permissions per route : the content page is a « manage » right
  const r = await (await newContext(browser)).newPage()

  await login(r, FIX, 'm')
  await r.goto(`/platform/live-cockpit/devices/${id}/content`, { waitUntil: 'networkidle' })
  await expect(r).toHaveURL(/\/platform\/403/)
  await shot(op, '12-sheet-after-navigation')
})

