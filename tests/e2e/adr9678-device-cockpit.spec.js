// ADR-967.8 (LC-1.2) — real recipe : a paired screen shows the metrics chosen for it, keeps the screen on, and loses
// what it is no longer allowed to show. Marked clone only (fixtures through `e2e:php`), NON super_admin operator with
// two-factor authentication, operator workstation and screens in SEPARATE browser instances.
//   DB_DATABASE=leezr_recipe_dm3 E2E_BASE_URL=https://localhost:8967 E2E_DB_DATABASE=leezr_recipe_dm3 \
//   AUDIT_PASSWORD_FILE=<recipe secret file> npx playwright test tests/e2e/adr9678-device-cockpit.spec.js
import fs from 'node:fs'
import { expect, test } from '@playwright/test'
import { control, extensionProof, freshOtp, launch, login, newContext, php, waitState } from './dm3-devices.js'
import { recipePhp } from './recipe.js'

const OUT = 'docs/bmad/device-manager-live-cockpit/e2e-lc12'

fs.mkdirSync(OUT, { recursive: true })
test.setTimeout(900_000)
test.describe.configure({ mode: 'serial' })

// Operator « S » : fleet + the sources of the metrics it grants (companies, billing), 2FA ; earlier screens revoked
const FIX = JSON.parse(recipePhp(String.raw`<?php
use App\Platform\Models\PlatformUser; use App\Platform\Models\PlatformRole; use App\Platform\Models\PlatformPermission;
$pw = trim(file_get_contents(getenv('AUDIT_PASSWORD_FILE')));
$r = PlatformRole::firstOrCreate(['key' => 'lc12_screens'], ['name' => 'Écrans Live Cockpit (recette LC-1.2)']);
$r->permissions()->sync(PlatformPermission::whereIn('key', ['view_devices', 'manage_devices', 'view_live_cockpit', 'view_companies', 'view_billing'])->pluck('id')->all());
$u = PlatformUser::updateOrCreate(['email' => 'lc12.s@platform-recipe.invalid'], ['first_name' => 'Sacha', 'last_name' => 'Écrans', 'password' => $pw]);
$u->roles()->sync([$r->id]);
$q = fn () => \App\Core\Auth\TwoFactorCredential::where('authenticatable_type', PlatformUser::class)->where('authenticatable_id', $u->id);
if (! ($q()->first()?->enabled)) { app(\App\Core\Auth\TwoFactorService::class)->enable($u); $q()->update(['enabled' => true, 'confirmed_at' => now()]); }
foreach (['platform.devices', 'platform.live_cockpit'] as $m) \App\Core\Modules\PlatformModule::where('key', $m)->update(['is_enabled_globally' => true]);
foreach (\App\Core\Devices\Models\Device::where('name', 'like', 'LC12 %')->get() as $old) {
  if (in_array($old->status, ['active', 'suspended'], true)) app(\App\Core\Devices\DeviceLifecycle::class)->revoke($old, 'recipe replay', \App\Core\Devices\DeviceActor::system());
  $old->forceFill(['name' => 'Ancien '.$old->name])->save(); }
\App\Core\Devices\Models\DevicePairing::where('status', 'pending')->update(['status' => 'expired']);
foreach (array_keys(app(\App\Modules\Platform\LiveCockpit\Metrics\CockpitMetricRegistry::class)->all()) as $k) app(\App\Modules\Platform\LiveCockpit\Metrics\CockpitMetricCache::class)->forget($k);
echo json_encode(['s' => ['id' => $u->id, 'email' => $u->email, 'secret' => $q()->first()->secret]]);
`).trim().split('\n').pop())

const setPerm = (perm, on) => php(`$r = \\App\\Platform\\Models\\PlatformRole::where('key', 'lc12_screens')->first(); $p = \\App\\Platform\\Models\\PlatformPermission::where('key', '${perm}')->value('id');
  ${on ? '$r->permissions()->syncWithoutDetaching([$p]);' : '$r->permissions()->detach($p);'} echo 1;`)

const deviceId = name => php(`echo \\App\\Core\\Devices\\Models\\Device::where('name', '${name}')->latest('id')->value('public_id');`)
const tiles = page => page.locator('[data-test^="cockpit-tile-"]')
const PHONE = ['companies.active', 'companies.by_status'] // both guarded by view_companies only

// LC-3 (ADR-967.10) : the Command Center shows one VIEW at a time ; the metrics granted to the screen (every view) are
// listed in registry order on the display itself
const tileKeys = async page => (await page.locator('[data-test="cockpit-display"]').getAttribute('data-granted', { timeout: 5000 }).catch(() => null))?.split(' ').filter(Boolean) ?? []

let browser, opCtx, op, screenA, screenB, ctxA, ctxB
const shot = (page, name) => page.screenshot({ path: `${OUT}/${name}.png`, fullPage: true })

/** Pair the screen shown on $page with the metrics $keys (the picker of the approval page). */
async function pair(page, name, keys) {
  await page.goto('/display', { waitUntil: 'networkidle' })
  await waitState(page, 'pairing')

  const code = (await page.locator('[data-test="display-user-code"]').innerText()).trim()

  await op.goto('/platform/devices/pair', { waitUntil: 'networkidle' })
  await op.locator('[data-test="pair-user-code"] input').fill(code)
  await op.locator('[data-test="pair-find"]').click()
  await expect(op.locator('[data-test="pair-name"]')).toBeVisible()
  await op.locator('[data-test="pair-name"] input').fill(name)
  await expect(op.locator('[data-test="capability-picker"]')).toBeVisible() // the Live Cockpit is preselected
  // an approval is impossible until everything is given : the screen says what is missing
  await expect(op.locator('[data-test="pair-approve"]')).toBeDisabled()
  await expect(op.locator('[data-test="pair-missing"]')).toContainText('confirmer que le code correspond')

  // the chosen profile (Standard) ticked its indicators : untick them, the recipe grants exact ones
  const ticked = op.locator('[data-test="capability-picker"] input[type="checkbox"]:checked')

  while (await ticked.count())
    await ticked.first().uncheck()
  for (const k of keys) {
    await op.locator('[data-test="capability-search"] input').fill('')
    await op.locator(`[data-test="capability-cockpit.metric.${k}"] input`).check()
  }
  await expect(op.locator('[data-test="capability-count"]')).toContainText(String(keys.length))
  await op.locator('[data-test="pair-acknowledge"] input').check()
  await op.locator('[data-test="pair-code-matches"] input').check()
  await op.locator('[data-test="pair-otp"] input').fill(await freshOtp(FIX, 's', op))
  await expect(op.locator('[data-test="pair-missing"]')).toHaveCount(0)
  await op.locator('[data-test="pair-approve"]').click()
  await expect(op.getByText('Appareil approuvé')).toBeVisible()
}

test.beforeAll(async () => {
  browser = await launch()
  opCtx = await newContext(browser)
  op = await opCtx.newPage()
  await login(op, FIX, 's')
  ctxA = await newContext(await launch(), { viewport: { width: 1180, height: 820 } })
  ctxB = await newContext(await launch(), { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true }) // iPhone-sized
  screenA = await ctxA.newPage()
  screenB = await ctxB.newPage()
})

test.afterAll(async () => { await browser?.close() })

test('1. approval chooses the metrics ; the screen goes BY ITSELF to its page, equal to Platform › Indicators, and stays on', async () => {
  await pair(screenA, 'LC12 Écran direction', ['companies.total', 'billing.mrr', 'billing.collected_month'])

  // no « continue » button, no intermediate screen : the device routes itself to its application's page
  await expect(screenA).toHaveURL(/\/display\/live-cockpit$/, { timeout: 60_000 })
  await expect(screenA.locator('[data-test="display-app"]')).toBeVisible()
  await expect(screenA.locator('[data-test="display-repair"]')).toHaveCount(0)
  await expect.poll(() => tileKeys(screenA), { timeout: 30_000 }).toEqual(['companies.total', 'billing.mrr', 'billing.collected_month'])

  // without Reverb : polling, said so — never presented as LIVE (LC-2)
  await expect(screenA.locator('[data-test="cockpit-live"]')).toHaveAttribute('data-transport', 'polling')
  await expect(screenA.locator('[data-test="cockpit-live"]')).not.toContainText('LIVE')
  await expect(screenA.locator('[data-test="cockpit-transport"]')).toContainText('toutes les 15 secondes')

  const platform = await op.evaluate(async () => (await (await fetch('/api/platform/cockpit/metrics?keys[]=companies.total&keys[]=billing.mrr', { headers: { Accept: 'application/json' }, credentials: 'include' })).json()))
  const total = platform.metrics.find(m => m.key === 'companies.total').value

  await control(screenA, 'cockpit-view-overview') // the overview holds the headline figures (rotation restarts there)
  await expect(screenA.locator('[data-test="cockpit-tile-companies.total"]')).toContainText(new Intl.NumberFormat('fr-FR').format(total))

  const mrr = platform.metrics.find(m => m.key === 'billing.mrr').by_currency.EUR

  // the same value as Platform › Indicators ; written as in the owner's mock-up (Mission 2) : whole euros without « ,00 »,
  // cents only when there are some
  const cents = mrr % 100 !== 0

  await expect(screenA.locator('[data-test="cockpit-tile-billing.mrr"]')).toContainText(new Intl.NumberFormat('fr-FR', { style: 'currency', currency: 'EUR', minimumFractionDigits: cents ? 2 : 0, maximumFractionDigits: cents ? 2 : 0 }).format(mrr / 100))

  const wake = await screenA.locator('[data-test="display-wake-lock"]').getAttribute('data-wake')

  console.log(`[LC12] wake lock on the screen (headless Chrome) : ${wake}`)
  expect(['active', 'denied']).toContain(wake) // headless Chrome may refuse ; the real state is shown, never faked

  const stored = await screenA.evaluate(() => JSON.stringify({ ls: Object.keys(localStorage), ss: Object.keys(sessionStorage) }))

  expect(stored).not.toMatch(/metric|cockpit|mrr/i) // no business value persisted in the browser
  await shot(screenA, '01-screen-direction')

  // the browser is closed and opened again on the entry point : straight back to its page, nothing to touch
  await screenA.close()
  screenA = await ctxA.newPage()
  await screenA.goto('/display', { waitUntil: 'networkidle' })
  await expect(screenA).toHaveURL(/\/display\/live-cockpit$/, { timeout: 60_000 })
  await expect.poll(() => tileKeys(screenA), { timeout: 30_000 }).toEqual(['companies.total', 'billing.mrr', 'billing.collected_month'])
})

test('2. a second screen (phone size) shows different metrics', async () => {
  // two view_companies metrics : a withdrawal of view_billing (scenario 6) must never reach this screen
  // (trials.in_progress, formerly granted here, is guarded by view_billing : the phone WAS concerned — P0 root cause)
  await pair(screenB, 'LC12 Téléphone commercial', PHONE)
  await expect.poll(async () => (await tileKeys(screenB)).sort(), { timeout: 60_000 }).toEqual([...PHONE].sort())
  expect(await tileKeys(screenA)).toEqual(['companies.total', 'billing.mrr', 'billing.collected_month'])
  await shot(screenB, '02-screen-phone')
})

test('3. the content is changed from the device sheet without re-pairing (fresh 2FA, audited)', async () => {
  const id = deviceId('LC12 Écran direction')

  await op.goto(`/platform/devices/${id}`, { waitUntil: 'networkidle' })
  await expect(op.locator('[data-test="device-content"]')).toContainText('Revenu mensuel récurrent')
  await op.locator('[data-test="device-capabilities"]').click()
  await op.locator('[data-test="capability-cockpit.metric.billing.collected_month"] input').uncheck()
  await op.locator('[data-test="capability-cockpit.metric.billing.unpaid"] input').check()
  await extensionProof(FIX, 's', op)
  await shot(op, '03-sheet-change-content')
  await op.locator('[data-test="action-confirm"]').click()
  await expect(op.locator('[data-test="device-content"]')).toContainText('Impayés')

  // the screen learns it at its next heartbeat (config version) : no re-pairing, the same session
  await expect.poll(() => tileKeys(screenA), { timeout: 90_000, intervals: [2000] }).toEqual(['companies.total', 'billing.mrr', 'billing.unpaid'])
  await shot(screenA, '04-screen-after-change')
})

test('4. a lost connection keeps the last values, marked as not refreshed ; reconnection refreshes them', async () => {
  await ctxA.setOffline(true)
  await waitState(screenA, 'interrupted', 120_000)
  await expect(screenA.locator('[data-test="display-stale"]')).toBeVisible()
  expect((await tileKeys(screenA)).length).toBe(3)
  await shot(screenA, '05-screen-offline')
  await ctxA.setOffline(false)
  await waitState(screenA, 'connected', 120_000)
  await expect(screenA.locator('[data-test="display-stale"]')).toHaveCount(0)
})

test('5. module off : the screen shows nothing ; back on : the metrics come back', async () => {
  php(`\\App\\Core\\Modules\\PlatformModule::where('key', 'platform.live_cockpit')->update(['is_enabled_globally' => false]); echo 1;`)
  await screenA.reload({ waitUntil: 'networkidle' })
  await expect(screenA.locator('[data-test="display-content-unavailable"]')).toBeVisible({ timeout: 60_000 })
  await expect(tiles(screenA)).toHaveCount(0)
  await shot(screenA, '06-screen-module-off')
  php(`\\App\\Core\\Modules\\PlatformModule::where('key', 'platform.live_cockpit')->update(['is_enabled_globally' => true]); echo 1;`)
  await screenA.reload({ waitUntil: 'networkidle' }) // a reload of the application page resumes it
  await expect.poll(() => tileKeys(screenA), { timeout: 60_000 }).toEqual(['companies.total', 'billing.mrr', 'billing.unpaid'])
  await expect(screenA).toHaveURL(/\/display\/live-cockpit$/)
})

test('6. a right withdrawn from the responsible operator removes only the indicators it covered ; the screen goes on', async () => {
  setPerm('view_billing', false)
  try {
    await screenA.reload({ waitUntil: 'networkidle' })

    // ADR-967.15 : the billing indicators are withdrawn (audited, the configuration version moves) ; the screen stays
    // paired, authenticated, on its page, with the indicator its responsible still covers — never a re-pairing
    await expect.poll(() => tileKeys(screenA), { timeout: 90_000, intervals: [2000] }).toEqual(['companies.total'])
    await expect(screenA).toHaveURL(/\/display\/live-cockpit$/)
    await expect(screenA.locator('[data-test="display-state"]')).toHaveAttribute('data-state', 'connected')
    expect(php(`echo \\App\\Core\\Devices\\Models\\Device::where('public_id', '${deviceId('LC12 Écran direction').trim()}')->value('status');`).trim()).toBe('active')
    await shot(screenA, '07-screen-right-withdrawn')

    // the phone holds only view_companies metrics : unaffected. Proven on a FULL round trip made after the withdrawal
    // (reload : token refresh, identity, configuration, metrics) — never on the values it still showed from before
    await screenB.reload({ waitUntil: 'networkidle' })
    await expect(screenB).toHaveURL(/\/display\/live-cockpit$/, { timeout: 60_000 })
    await expect.poll(async () => (await tileKeys(screenB)).sort(), { timeout: 60_000 }).toEqual([...PHONE].sort())
    await screenB.waitForTimeout(20_000) // past a polling period : still authenticated, still the same metrics
    await expect(screenB).toHaveURL(/\/display\/live-cockpit$/)
    expect((await tileKeys(screenB)).sort()).toEqual([...PHONE].sort())
  }
  finally {
    setPerm('view_billing', true)
  }

  // the right given back never restores a withdrawn indicator : an operator must grant it again (fresh second factor)
  await screenA.reload({ waitUntil: 'networkidle' })
  await expect(screenA).toHaveURL(/\/display\/live-cockpit$/, { timeout: 60_000 })
  await screenA.waitForTimeout(3000)
  expect(await tileKeys(screenA)).toEqual(['companies.total'])
})

test('7. revocation : the screen is emptied ; a browser without the Wake Lock API says so', async () => {
  const id = deviceId('LC12 Téléphone commercial')

  await op.goto(`/platform/devices/${id}`, { waitUntil: 'networkidle' })
  await op.locator('[data-test="device-revoke"]').click()
  await op.locator('[data-test="action-reason"] textarea').fill('Recette LC-1.2')
  await extensionProof(FIX, 's', op)
  await op.locator('[data-test="action-confirm"]').click()
  await expect(op.getByText('révoqué', { exact: false }).first()).toBeVisible()
  await screenB.reload({ waitUntil: 'networkidle' })
  await expect.poll(async () => ['repair', 'pairing'].includes(await screenB.locator('[data-test="display-state"]').getAttribute('data-state')), { timeout: 90_000 }).toBe(true)
  await expect(tiles(screenB)).toHaveCount(0)
  await expect(screenB).toHaveURL(/\/display$/)

  // incompatible browser : no navigator.wakeLock → « can not keep the screen on », the content still shows
  const ctxC = await newContext(await launch())

  await ctxC.addInitScript(() => { delete Navigator.prototype.wakeLock })

  const screenC = await ctxC.newPage()

  await pair(screenC, 'LC12 Navigateur ancien', ['companies.total'])
  await expect.poll(() => tileKeys(screenC), { timeout: 60_000 }).toEqual(['companies.total'])
  await expect(screenC.locator('[data-test="display-wake-lock"]')).toHaveAttribute('data-wake', 'unsupported')
  await shot(screenC, '08-screen-no-wake-lock')
})
