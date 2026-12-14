// Mission 2 (owner's REAL Smart TV, 2026-12-13 : the Command Center a thin band at the top, a tiny « 6 », the rest
// white). The TV's embedded browser (« Linux armv7l », no userAgentData) runs the application but knows neither
// container queries (cqi / cqb, @container), nor dvh, nor :has(). This recipe reproduces THAT browser in Chrome : the
// served style sheets lose every rule such a browser drops at parse time, and CSS.supports() answers « no » for them.
// Then, with ONE indicator (the owner's TV : companies.total) and with the owner's iPhone's four, on TV and phone sizes :
//  - the Command Center covers the whole viewport (no band), the page behind it is dark (no white) ;
//  - one indicator is a monumental hero (its figure a large share of the screen height) ;
//  - no page scroll, no figure overflowing.
// It does not replace a check on the real TV — the screen now REPORTS its real browser (Device sheet › Telemetry).
//   DB_DATABASE=leezr_recipe_dm3 E2E_BASE_URL=https://localhost:8967 E2E_DB_DATABASE=leezr_recipe_dm3 \
//   AUDIT_PASSWORD_FILE=<recipe secret file> NODE_EXTRA_CA_CERTS=<recipe cert> npx playwright test tests/e2e/m2-tv-legacy.spec.js
import fs from 'node:fs'
import { chromium, expect, test } from '@playwright/test'
import { controlsHidden, freshOtp, launch, login, newContext, waitState, onlyIndicators } from './dm3-devices.js'
import { recipePhp } from './recipe.js'

const OUT = 'docs/bmad/device-manager-live-cockpit/comparaison-tv'

fs.mkdirSync(OUT, { recursive: true })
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
echo json_encode(['s' => ['id' => $u->id, 'email' => $u->email, 'secret' => $q()->first()->secret]]);
`).trim().split('\n').pop())

const CONFIGS = [
  // the owner's LG webOS TV, as it reports itself : window 1536×856 at DPR 1.25 (Chrome 79 user agent)
  { name: 'tv-1-indicateur', keys: ['companies.total'], dpr: 1.25, sizes: [{ name: 'webos-1536x856', width: 1536, height: 856 }, { name: '1920x1080', width: 1920, height: 1080 }, { name: '1280x720', width: 1280, height: 720 }] },
  { name: 'iphone-exact', keys: ['devices.online', 'sessions.platform_5m', 'billing.invoiced_30d', 'subscriptions.churn_30d'], mobile: true,
    sizes: [{ name: 'portrait', width: 390, height: 844 }, { name: 'paysage', width: 844, height: 390 }] },
]

// what such a browser drops at parse time : container queries and units, dynamic viewport units, :has()
function legacyCss(css) {
  let out = css

  // blocks : @container …{…} and @supports (…cqi…) {…}
  for (const re of [/@container[^{]*\{/g, /@supports[^{]*(?:cqi|cqb|container)[^{]*\{/g]) {
    let m
    while ((m = re.exec(out))) {
      let depth = 1
      let k = m.index + m[0].length
      while (depth && k < out.length) {
        if (out[k] === '{')
          depth++
        else if (out[k] === '}')
          depth--
        k++
      }
      out = out.slice(0, m.index) + out.slice(k)
      re.lastIndex = m.index
    }
  }

  // declarations using an unknown unit / property
  out = out.replace(/[\w-]+\s*:[^;{}]*\b(?:\d+(?:\.\d+)?|\.\d+)(?:cqi|cqb|cqw|cqh|dvh|dvw|svh|lvh)\b[^;{}]*;?/g, '')
  out = out.replace(/(?:^|[;{\s])(container(?:-type|-name)?\s*:[^;{}]*;?)/g, m => m.replace(/container(?:-type|-name)?\s*:[^;{}]*;?/, ''))

  // logical shorthands (Chromium 87) : the owner's webOS TV reports Chrome 79 and lacks them
  out = out.replace(/(^|[;{\s])(?:inset|inset-inline|inset-block|inset-inline-start|inset-inline-end|inset-block-start|inset-block-end|padding-inline|padding-block|margin-inline|margin-block)\s*:[^;{}]*;?/g, '$1')

  // a rule whose selector list holds :has() is dropped entirely
  out = out.replace(/[^{}]*:has\([^{}]*\{[^{}]*\}/g, '')

  return out
}

const LEGACY_INIT = () => {
  const native = CSS.supports.bind(CSS)

  CSS.supports = (...a) => {
    const q = a.join(':')
    if (/cqi|cqb|container|dvh|dvw|:has\(|inset|padding-inline|padding-block|margin-inline|margin-block/.test(q))
      return false

    return native(...a)
  }
}

let op
const errors = []
const report = []

test.beforeAll(async () => {
  op = await (await newContext(await launch(), { viewport: { width: 1440, height: 900 } })).newPage()
  op.setDefaultTimeout(30_000)
  await login(op, FIX, 's')
})

test.afterAll(() => {
  fs.writeFileSync(`${OUT}/mesures.json`, `${JSON.stringify(report, null, 2)}\n`)
  expect(errors, 'no JavaScript error on the screen').toEqual([])
})

// the boot screen of a wall screen, as the owner's TV sees it : full screen, dark, the Leezr logo centred in the spinner
test('boot screen — full screen, dark and centred without « inset »', async () => {
  const browser = await chromium.launch({ channel: 'chrome', args: ['--ignore-certificate-errors'] })
  const ctx = await browser.newContext({ baseURL: process.env.E2E_BASE_URL, ignoreHTTPSErrors: true, viewport: { width: 1536, height: 856 }, deviceScaleFactor: 1.25 })
  const page = await ctx.newPage()

  await page.addInitScript(LEGACY_INIT)
  await page.route(/\.css(\?.*)?$/, async route => {
    const res = await route.fetch()

    await route.fulfill({ response: res, body: legacyCss(await res.text()), headers: { ...res.headers(), 'content-type': 'text/css' } })
  })

  // the application's entry script held back : the boot screen stays up long enough to be measured
  await page.route(/\/build\/assets\/main-[^/]+\.js$/, async route => {
    await new Promise(resolve => setTimeout(resolve, 4000))
    await route.continue()
  })
  await page.goto('/display', { waitUntil: 'domcontentloaded' })
  await expect(page.locator('#lzr-boot-screen')).toBeVisible()

  const m = await page.evaluate(() => {
    const box = e => { const r = e.getBoundingClientRect()

      return { x: r.x, y: r.y, w: r.width, h: r.height } }

    const screen = document.querySelector('#lzr-boot-screen')

    return { screen: box(screen), spinner: box(screen.querySelector('.loading')), text: box(screen.querySelector('.loading-brand-text')),
      bg: getComputedStyle(screen).backgroundColor, vw: innerWidth, vh: innerHeight }
  })

  await page.screenshot({ path: `${OUT}/demarrage-webos-1536x856.png` })
  expect(m.screen).toEqual({ x: 0, y: 0, w: m.vw, h: m.vh })
  expect(m.bg, 'dark from the first frame').toBe('rgb(8, 11, 19)')

  // the spinner in the middle of the screen, the logo in the middle of the spinner
  expect(Math.abs(m.spinner.x + m.spinner.w / 2 - m.vw / 2)).toBeLessThan(2)
  expect(Math.abs(m.spinner.y + m.spinner.h / 2 - m.vh / 2)).toBeLessThan(40)
  expect(Math.abs(m.text.y + m.text.h / 2 - (m.spinner.y + m.spinner.h / 2))).toBeLessThan(4)
  await browser.close()
})

for (const c of CONFIGS) {
  test(`${c.name} — a browser without container queries, dvh nor :has()`, async () => {
    const browser = await chromium.launch({ channel: 'chrome', args: ['--ignore-certificate-errors'] })
    const ctx = await browser.newContext({ baseURL: process.env.E2E_BASE_URL, ignoreHTTPSErrors: true, viewport: c.sizes[0], isMobile: !!c.mobile, hasTouch: !!c.mobile, deviceScaleFactor: c.dpr || 1 })
    const page = await ctx.newPage()

    page.on('pageerror', e => errors.push(String(e)))
    page.setDefaultTimeout(30_000)
    await page.addInitScript(LEGACY_INIT)
    await page.route(/\.css(\?.*)?$/, async route => {
      const res = await route.fetch()

      await route.fulfill({ response: res, body: legacyCss(await res.text()), headers: { ...res.headers(), 'content-type': 'text/css' } })
    })

    await page.goto('/display', { waitUntil: 'networkidle' })
    await waitState(page, 'pairing')

    const code = (await page.locator('[data-test="display-user-code"]').innerText()).trim()

    await op.goto('/platform/live-cockpit/devices/pair', { waitUntil: 'networkidle' })
    await op.locator('[data-test="pair-user-code"] input').fill(code)
    await op.locator('[data-test="pair-find"]').click()
    await op.locator('[data-test="pair-name"] input').fill(`M2 TV ${c.name}`)
    await expect(op.locator('[data-test="capability-picker"]')).toBeVisible()

    // the display profile is chosen at the pairing, Leezr's Standard one preselected (owner : « la TV n'a aucun profil »)
    await expect(op.locator('[data-test="pair-profile"]')).toContainText('Command Center — Standard')

    // each Leezr profile says what the screen will show ; « Personnalisé » : the indicators chosen freely
    await op.locator('[data-test="pair-profile"] .v-field').click()
    for (const text of ['Vue globale de la plateforme', 'Revenus, factures et paiements', 'Appareils et systèmes', 'Personnalisé', 'Choisir librement les indicateurs'])
      await expect(op.locator('.v-overlay--active').getByText(text, { exact: true })).toBeVisible()
    await op.waitForTimeout(500) // the menu's opening transition
    await op.screenshot({ path: `${OUT}/appairage-profils-${c.name}.png` })
    await op.keyboard.press('Escape')
    await expect(op.locator('[data-test="pair-profile"]')).toContainText('Command Center — Standard')

    // the profile ticked its indicators at once : nothing more to do to show something (owner)
    await expect(op.locator('[data-test="pair-recommended"]')).toBeVisible()
    await expect(op.locator('[data-test="capability-picker"] input[type="checkbox"]:checked').first()).toBeChecked()
    await onlyIndicators(op, c.keys)
    await op.locator('[data-test="pair-acknowledge"] input').check()
    await op.locator('[data-test="pair-code-matches"] input').check()
    await op.locator('[data-test="pair-otp"] input').fill(await freshOtp(FIX, 's', op))
    await op.locator('[data-test="pair-approve"]').click()
    await expect(op.getByText('Appareil approuvé')).toBeVisible()
    await expect(page).toHaveURL(/\/display\/live-cockpit$/, { timeout: 60_000 })

    const screen = page.locator('[data-test="cockpit-display"]')

    await expect(screen).toBeVisible({ timeout: 60_000 })
    await expect(page.locator('[data-test="cockpit-value"]').first()).toBeVisible({ timeout: 30_000 })

    // the simulation is really on : the browser says it has no container queries
    expect(await page.evaluate(() => CSS.supports('container-type', 'size'))).toBe(false)

    for (const s of c.sizes) {
      await page.setViewportSize({ width: s.width, height: s.height })
      await controlsHidden(page)
      await page.waitForTimeout(2600)

      const m = await page.evaluate(() => {
        const root = document.querySelector('[data-test="cockpit-display"]')
        const r = root.getBoundingClientRect()
        const values = [...root.querySelectorAll('[data-test="cockpit-value"]')]
        const bg = el => getComputedStyle(el).backgroundColor

        return {
          box: [Math.round(r.width), Math.round(r.height)],
          viewport: [innerWidth, innerHeight],
          pageBackground: [bg(document.documentElement), bg(document.body)],
          composition: root.querySelector('.tiles')?.dataset.composition || null,
          figureHeights: values.map(e => Math.round(e.getBoundingClientRect().height)),
          figurePx: values.map(e => Math.round(parseFloat(getComputedStyle(e).fontSize))),
          overflowing: values.filter(e => e.scrollWidth > e.clientWidth + 1).map(e => e.textContent.trim()),
          pageScrolls: document.scrollingElement.scrollHeight > innerHeight + 1 || document.scrollingElement.scrollWidth > innerWidth + 1,
          unit: getComputedStyle(root).getPropertyValue('--u').trim(),
        }
      })

      report.push({ config: c.name, size: s.name, ...m })
      await page.screenshot({ path: `${OUT}/apres-legacy-${c.name}-${s.name}.png` })

      expect(m.box, `${c.name} ${s.name} : the Command Center covers the whole screen`).toEqual(m.viewport)
      for (const b of m.pageBackground)
        expect(b, 'the page behind is dark, never white').toBe('rgb(8, 11, 19)')
      expect(m.unit, 'the unit is measured in px').toMatch(/px$/)
      expect(m.pageScrolls).toBe(false)
      expect(m.overflowing).toEqual([])
      if (c.keys.length === 1) {
        expect(m.composition).toBe('1')

        // monumental : the figure alone takes a large share of the screen height
        expect(m.figureHeights[0], `${s.name} : a hero, not a small figure`).toBeGreaterThan(s.height * 0.25)
      }
    }

    // administration from the device list, without detours : its profile, its configuration, direct shortcuts
    await op.goto('/platform/live-cockpit/devices', { waitUntil: 'networkidle' })

    const row = op.locator('tr', { hasText: `M2 TV ${c.name}` }).first()

    await expect(row.locator('[data-test^="device-row-profile-"]')).toHaveText('Command Center — Standard')
    await expect(row.locator('[data-test^="device-row-config-"]')).toBeVisible()
    await row.locator('[data-test^="device-row-menu-"]').click()
    for (const k of ['profile', 'content', 'config', 'preview'])
      await expect(op.locator(`.v-overlay--active [data-test="device-shortcut-${k}"]`)).toBeVisible()
    await op.screenshot({ path: `${OUT}/liste-appareils-raccourcis-${c.name}.png` })
    await op.locator('.v-overlay--active [data-test="device-shortcut-preview"]').click()
    await expect(op).toHaveURL(/\/devices\/[0-9a-z]{26}#device-preview$/)
    await expect(op.locator('#device-preview')).toBeInViewport({ timeout: 15_000 })
    // the preview is the screen at ITS resolution (reported by the device), scaled to the card — automatic (owner)
    const size = (await op.locator('[data-test="device-preview-size"]').innerText()).match(/(\d+) × (\d+)/)

    expect(size, 'the preview says the screen resolution').not.toBeNull()
    const box = await op.locator('[data-test="device-preview-stage"]').boundingBox()

    expect(Math.abs(box.width / box.height - Number(size[1]) / Number(size[2]))).toBeLessThan(0.02)
    await op.locator('[data-test="device-preview-stage"]').scrollIntoViewIfNeeded()
    await op.waitForTimeout(1500)
    await op.screenshot({ path: `${OUT}/apercu-resolution-${c.name}.png` })
    await op.goBack()
    await op.locator('tr', { hasText: `M2 TV ${c.name}` }).first().locator('[data-test^="device-row-menu-"]').click()
    await op.locator('.v-overlay--active [data-test="device-shortcut-profile"]').click()
    await expect(op).toHaveURL(/\/content#device-content$/) // the profile is chosen with its indicators, in one form
    await expect(op.locator('#device-content')).toBeInViewport({ timeout: 15_000 })

    // a Leezr profile : fixed name, never deleted, « Restaurer les paramètres d'origine » once modified
    await op.goto('/platform/live-cockpit/profiles', { waitUntil: 'networkidle' })
    await op.locator('[data-test="profile-row-Command Center — Finance"]').click()
    await expect(op.locator('[data-test="profile-restore"]')).toBeVisible()
    await expect(op.locator('[data-test="profile-delete"]')).toHaveCount(0)
    await expect(op.locator('[data-test="profile-name"] input')).toBeDisabled()

    // owner : the orientation choice is a Vuexy custom-radio group (labelled cards), not squeezed square toggles
    const orient = op.locator('[data-test="settings-orientation"]')
    await orient.scrollIntoViewIfNeeded()
    await expect(orient.locator('.custom-radio-icon')).toHaveCount(3)
    for (const label of ['Automatique', 'Portrait', 'Paysage'])
      await expect(orient.getByText(label, { exact: true })).toBeVisible()
    await orient.screenshot({ path: `${OUT}/profil-orientation-${c.name}.png` })

    // ChatGPT lot 1 : the profile's « Célébrations » section, and a REAL preview of each kind in the stage
    await expect(op.locator('[data-test="settings-celebrations"]')).toBeVisible()
    for (const k of ['company_created', 'payment_succeeded', 'subscription_activated'])
      await expect(op.locator(`[data-test="settings-celebration-${k}"] input`)).toBeChecked()
    await op.locator('[data-test="profile-preview-celebration-company_created"]').click()
    await expect(op.locator('.profile-stage [data-test="cockpit-celebration"]')).toBeVisible({ timeout: 10_000 })
    await op.waitForTimeout(2000)
    await expect(op.locator('.profile-stage [data-test="cockpit-celebration"]')).toBeVisible()
    await op.locator('.profile-stage').scrollIntoViewIfNeeded()
    await op.screenshot({ path: `${OUT}/profil-celebrations-apercu-${c.name}.png` })

    // owner on DEV — exactly his TV : connected, a profile, but NO indicator (a profile is not a right). It must say
    // « Contenu : à configurer » and one form must give it a profile AND its indicators, confirmed once, then the
    // screen shows them by itself — no re-pairing, no second path (ChatGPT GO A)
    if (c.keys.length === 1) {
      const id = recipePhp(String.raw`<?php
$d = \App\Core\Devices\Models\Device::where('name', 'M2 TV ${c.name}')->where('status', 'active')->latest('id')->firstOrFail();
$d->forceFill(['capabilities' => ['device.heartbeat', 'device.config.read'], 'config_version' => $d->config_version + 1])->save();
echo $d->public_id;`).trim().split('\n').pop()

      await expect(page.locator('[data-test="cockpit-value"]')).toHaveCount(0, { timeout: 90_000 })

      await op.goto('/platform/live-cockpit/devices', { waitUntil: 'networkidle' })
      await expect(op.locator(`[data-test="device-row-content-empty-${id}"]`)).toContainText('Contenu : à configurer')
      await op.screenshot({ path: `${OUT}/liste-contenu-a-configurer.png` })
      await op.locator(`[data-test="device-row-configure-${id}"]`).click()
      await expect(op).toHaveURL(/\/content#device-content$/)
      await expect(op.locator('[data-test="device-content-form"]')).toBeVisible()
      await expect(op.locator('[data-test="content-proposed"]')).toContainText('Command Center — Standard')
      await expect(op.locator('[data-test="content-profile"]')).toContainText('Command Center — Standard')

      // another profile : its own indicators are ticked in place of Standard's, the new accesses are named
      await op.locator('[data-test="content-profile"] .v-field').click()
      await op.locator('.v-overlay--active').getByText('Command Center — Finance', { exact: true }).click()
      await expect(op.locator('[data-test="content-new-access"]')).toBeVisible()
      await expect(op.locator('[data-test="capability-picker"] input[type="checkbox"]:checked').first()).toBeChecked()
      await op.screenshot({ path: `${OUT}/contenu-profil-et-indicateurs.png` })

      // ONE confirmation (the second factor, because access grows), then back to the sheet
      // the code field is always there when access grows (owner : « Live Cockpit ne demande pas de code »)
      await expect(op.locator('[data-test="action-otp"] input')).toBeVisible()
      await op.locator('[data-test="action-otp"] input').fill(await freshOtp(FIX, 's', op))
      await op.locator('[data-test="action-confirm"]').click()
      await expect(op).toHaveURL(/\/devices\/[0-9a-z]{26}$/)
      await expect(op.locator('[data-test="device-content-empty"]')).toHaveCount(0)

      // the screen shows them by itself, on its old browser
      await expect(page.locator('[data-test="cockpit-value"]').first()).toBeVisible({ timeout: 90_000 })
      const profile = recipePhp(String.raw`<?php
echo \App\Modules\Platform\LiveCockpit\Profiles\CockpitProfile::query()->whereKey(\App\Core\Devices\Models\Device::where('public_id', '${id}')->value('profile_id'))->value('native_key');`).trim().split('\n').pop()

      expect(profile).toBe('finance')
      await page.screenshot({ path: `${OUT}/tv-apres-configuration.png` })
    }
    await browser.close()
  })
}

// owner on DEV : a company created — the TV celebrated it, but « Entreprises actives » stayed at 6 instead of 7 (and the
// others alike). His TV runs in POLLING (no WebSocket) : the same here, the socket refused.
test('a new company : celebrated, and its tiles move at once (polling TV)', async () => {
  const browser = await chromium.launch({ channel: 'chrome', args: ['--ignore-certificate-errors'] })
  const ctx = await browser.newContext({ baseURL: process.env.E2E_BASE_URL, ignoreHTTPSErrors: true, viewport: { width: 1536, height: 856 }, deviceScaleFactor: 1.25 })
  const page = await ctx.newPage()

  page.on('pageerror', e => errors.push(String(e)))
  page.setDefaultTimeout(30_000)
  await page.routeWebSocket(/.*/, ws => ws.close())
  await page.goto('/display', { waitUntil: 'networkidle' })
  await waitState(page, 'pairing')

  const code = (await page.locator('[data-test="display-user-code"]').innerText()).trim()

  await op.goto('/platform/live-cockpit/devices/pair', { waitUntil: 'networkidle' })
  await op.locator('[data-test="pair-user-code"] input').fill(code)
  await op.locator('[data-test="pair-find"]').click()
  await op.locator('[data-test="pair-name"] input').fill('M2 TV polling')
  await expect(op.locator('[data-test="capability-picker"]')).toBeVisible()
  await onlyIndicators(op, ['companies.active', 'companies.new_7d', 'companies.total'])
  // a detail stays disabled until a celebration carries it (owner : never enable what depends on something else)
  await expect(op.locator('[data-test="capability-cockpit.celebration.company_name"] input')).toBeDisabled()
  await op.locator('[data-test="capability-cockpit.celebration.company_created"] input').check()
  await expect(op.locator('[data-test="capability-cockpit.celebration.company_name"] input')).toBeEnabled()
  await op.locator('[data-test="pair-acknowledge"] input').check()
  await op.locator('[data-test="pair-code-matches"] input').check()
  await op.locator('[data-test="pair-otp"] input').fill(await freshOtp(FIX, 's', op))
  await op.locator('[data-test="pair-approve"]').click()
  await expect(page).toHaveURL(/\/display\/live-cockpit$/, { timeout: 60_000 })
  await expect(page.locator('[data-test="cockpit-live"]')).toHaveClass(/live--polling/, { timeout: 60_000 })

  const tile = k => page.locator(`[data-test="cockpit-tile-${k}"] [data-test="cockpit-value"]`).first()
  const num = async k => Number((await tile(k).innerText()).replace(/\D/g, ''))

  await expect(tile('companies.active')).toBeVisible({ timeout: 60_000 })
  await page.waitForTimeout(3000)
  const before = { active: await num('companies.active'), total: await num('companies.total'), new7: await num('companies.new_7d') }

  recipePhp(String.raw`<?php $c = \App\Core\Models\Company::query()->where('status', 'active')->firstOrFail()->replicate(); $c->name = 'M2 Nouvelle entreprise TV'; $c->slug = 'm2-tv-'.\Illuminate\Support\Str::lower(\Illuminate\Support\Str::random(6)); $c->status = 'active'; $c->save(); echo 'ok';`)

  // celebrated on the polling TV (read up to one interval late, its clock never trusted)
  await expect(page.locator('[data-test="cockpit-celebration"]')).toBeVisible({ timeout: 45_000 })
  await page.screenshot({ path: `${OUT}/tv-polling-celebration.png` })
  const t0 = Date.now()

  await expect.poll(() => num('companies.active'), { timeout: 45_000, message: 'Entreprises actives +1' }).toBe(before.active + 1)
  await expect.poll(() => num('companies.total'), { timeout: 10_000 }).toBe(before.total + 1)
  await expect.poll(() => num('companies.new_7d'), { timeout: 10_000 }).toBe(before.new7 + 1)
  // the real count, and under it what happened today (owner : « 6, et +1 aujourd'hui »)
  await expect(page.locator('[data-test="cockpit-tile-companies.active"] [data-test="cockpit-tile-today"]')).toContainText(/\+\d+ activées? aujourd'hui/)
  report.liveValues = { before, seconds: Math.round((Date.now() - t0) / 1000) }
  await page.screenshot({ path: `${OUT}/tv-polling-apres-nouvelle-entreprise.png` })
  await browser.close()
})
