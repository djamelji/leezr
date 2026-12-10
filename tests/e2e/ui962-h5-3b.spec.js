// ADR-962.61 (H5.3b) — Paramètres & Notifications (Platform).
// « Mes notifications » : one personal page (bell › view all, Mon compte), any operator, own notifications only ;
// the former Messagerie › Notifications address redirects there. Paramètres : International on two levels (markets,
// languages, translations, FX rates), the notification settings inside the advanced group with a Platform / Companies
// scope (Platform by default), « Fonctions expérimentales ». Super admin + a limited operator, desktop + phone, no 403.
import { execFileSync } from 'node:child_process'
import { expect, test } from '@playwright/test'
import { FIXTURE_PASSWORD, loginPlatform } from './helpers.js'

const DB = process.env.E2E_DB_DATABASE
const tinker = (php, extraEnv = {}) => execFileSync('php', ['artisan', 'tinker', `--execute=${php}`], { env: { ...process.env, DB_DATABASE: DB, ...extraEnv }, encoding: 'utf8' }).trim().split('\n').pop()
const shot = (page, name) => page.screenshot({ path: `docs/bmad/ui962-h5/h53b-${name}.png`, fullPage: false })

test.describe.configure({ mode: 'serial' })
test.skip(!DB || !/^leezr_(audit|clone|recipe)/.test(DB), 'needs a marked recipe clone')

const LIMITED = 'recette-h53b-limited@leezr.test'
const MINE = 'H53B — notification de l’opérateur limité'
const OTHERS = 'H53B — notification du super admin'
let othersId = null

test.beforeAll(() => {
  tinker(`$r = \\App\\Platform\\Models\\PlatformRole::updateOrCreate(['key'=>'recette_h53b_limited'],['name'=>'Recette H5.3b']); $r->permissions()->sync(\\App\\Platform\\Models\\PlatformPermission::whereIn('key',['view_billing'])->pluck('id')); $u = \\App\\Platform\\Models\\PlatformUser::updateOrCreate(['email'=>'${LIMITED}'],['first_name'=>'Recette','last_name'=>'H53b','password'=>\\Illuminate\\Support\\Facades\\Hash::make(getenv('RECIPE_PW'))]); $u->roles()->sync([$r->id]); echo 1;`, { RECIPE_PW: FIXTURE_PASSWORD })
  const ev = (email, title) => `\\App\\Core\\Notifications\\NotificationEvent::where('title','${title}')->delete(); $u=\\App\\Platform\\Models\\PlatformUser::where('email','${email}')->first(); $e=\\App\\Core\\Notifications\\NotificationEvent::create(['event_uuid'=>(string)\\Illuminate\\Support\\Str::uuid(),'recipient_type'=>$u->getMorphClass(),'recipient_id'=>$u->id,'topic_key'=>'billing.recette_h53b','title'=>'${title}','body'=>'Recette H5.3b','icon'=>'tabler-bell','severity'=>'info','delivered_at'=>now()]);`
  tinker(`${ev(LIMITED, MINE)} echo 1;`)
  othersId = Number(tinker(`${ev('admin@leezr.com', OTHERS)} echo $e->id;`))
})

test.afterAll(() => {
  tinker(`\\App\\Core\\Notifications\\NotificationEvent::where('topic_key','billing.recette_h53b')->delete(); $u = \\App\\Platform\\Models\\PlatformUser::where('email','${LIMITED}')->first(); if ($u) { $u->roles()->detach(); $u->delete(); } $r = \\App\\Platform\\Models\\PlatformRole::where('key','recette_h53b_limited')->first(); if ($r) { $r->permissions()->detach(); $r->delete(); } echo 1;`)
})

const inbox = page => page.locator('.v-window-item--active')

const forbidden = page => {
  const hits = []
  page.on('response', r => { if (r.status() === 403 && r.url().includes('/api/platform/')) hits.push(r.url()) })

  return hits
}

test('limited operator : bell › view all opens my notifications, only mine, kept on refresh ; old address redirected', async ({ page }) => {
  const hits = forbidden(page)
  await loginPlatform(page, LIMITED, FIXTURE_PASSWORD)
  await page.getByRole('button', { name: 'Notifications' }).first().click()
  await page.getByRole('button', { name: /Voir toutes les notifications|View all notifications/ }).click()
  await page.waitForURL(/\/platform\/account\/inbox/)
  await page.keyboard.press('Escape')
  await page.waitForLoadState('networkidle')
  await expect(inbox(page).getByText(MINE)).toBeVisible({ timeout: 20000 })
  await expect(page.getByText(OTHERS)).toHaveCount(0)
  await shot(page, '1-inbox-limited')
  await page.reload({ waitUntil: 'load' })
  await page.waitForLoadState('networkidle')
  await expect(inbox(page).getByText(MINE)).toBeVisible({ timeout: 20000 })
  await page.goto('/platform/messaging/notifications', { waitUntil: 'load' })
  await page.waitForURL(/\/platform\/account\/inbox/)
  // someone else's notification cannot be read or dismissed
  const status = await page.evaluate(async id => {
    const xsrf = decodeURIComponent((document.cookie.match(/XSRF-TOKEN=([^;]+)/) || [])[1] || '')
    const r = await fetch(`/api/platform/me/notifications/${id}/read`, { method: 'POST', credentials: 'include', headers: { 'Accept': 'application/json', 'X-XSRF-TOKEN': xsrf } })

    return r.status
  }, othersId)
  expect(status).toBe(404)
  expect(hits, hits.join('\n')).toEqual([])
})

test('limited operator on a phone : my notifications', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 })
  await loginPlatform(page, LIMITED, FIXTURE_PASSWORD)
  await page.goto('/platform/account/inbox', { waitUntil: 'load' })
  await page.waitForLoadState('networkidle')
  await expect(inbox(page).getByText(MINE)).toBeVisible({ timeout: 20000 })
  await shot(page, '2-inbox-phone')
})

test('super admin : International on two levels, notification settings scoped Platform by default, experimental features', async ({ page }) => {
  test.setTimeout(150000)
  const hits = forbidden(page)
  await loginPlatform(page)
  await page.goto('/platform/settings/international', { waitUntil: 'load' })
  await page.waitForURL(/\/platform\/settings\/markets/)
  await expect(page.locator('[data-test="settings-group-international"]')).toHaveAttribute('aria-selected', 'true', { timeout: 20000 })
  for (const tab of ['markets', 'languages', 'translations', 'fx-rates'])
    await expect(page.locator(`[data-test="settings-page-${tab}"]`)).toBeVisible()
  await shot(page, '3-international')

  await page.goto('/platform/settings/notifications', { waitUntil: 'load' })
  await page.waitForLoadState('networkidle')
  await expect(page.locator('[data-test="settings-group-advanced"]')).toHaveAttribute('aria-selected', 'true', { timeout: 20000 })
  await expect(page.locator('[data-test="notif-scope-filter"] .scope-active')).toHaveText(/Équipe Leezr|Leezr team/)
  await expect(page.locator('[data-test="settings-page-feature-flags"]')).toHaveText(/Fonctions expérimentales|Experimental features/)
  // ADR-962.61 — subject names in French from their key ; the English seed labels no longer show
  await expect(page.locator('[data-test="notif-topic-label"]', { hasText: 'Nouvel abonnement' })).toBeVisible()
  await expect(page.locator('[data-test="notif-topic-label"]', { hasText: /^(New Subscription|Security Alert|Plan Changed)/ })).toHaveCount(0)
  await shot(page, '4-notification-settings')
  await page.setViewportSize({ width: 390, height: 844 })
  await expect(page.locator('[data-test="notif-topic-label"]', { hasText: 'Nouvel abonnement' })).toBeVisible()
  await page.locator('[data-test="notif-topic-label"]').first().scrollIntoViewIfNeeded()
  await shot(page, '5-notification-settings-phone')
  await page.setViewportSize({ width: 1440, height: 900 })
  await expect(page.locator('main')).not.toContainText(/billing\.recette_h53b|\bnotifications\.[a-z]/)

  await page.goto('/platform/account/inbox', { waitUntil: 'load' })
  await page.waitForLoadState('networkidle')
  await expect(inbox(page).getByText(OTHERS)).toBeVisible({ timeout: 20000 })
  await expect(page.getByText(MINE)).toHaveCount(0)
  expect(hits, hits.join('\n')).toEqual([])
})
