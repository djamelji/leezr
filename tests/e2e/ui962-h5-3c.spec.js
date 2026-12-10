// ADR-962.62 / 962.63 (H5.3c) — Paramètres › International › Marchés (owner's decision : no Governance entry) → market file ;
// readers (view_markets) list and read, administer nothing, see no catalogue data ; the market file shows the
// organisation presets that concern it to jobdomain readers ; old addresses redirected ; phone.
import { execFileSync } from 'node:child_process'
import { expect, test } from '@playwright/test'
import { FIXTURE_PASSWORD, loginPlatform } from './helpers.js'

const DB = process.env.E2E_DB_DATABASE
const tinker = (php, extraEnv = {}) => execFileSync('php', ['artisan', 'tinker', `--execute=${php}`], { env: { ...process.env, DB_DATABASE: DB, ...extraEnv }, encoding: 'utf8' }).trim().split('\n').pop()
const shot = (page, name) => page.screenshot({ path: `docs/bmad/ui962-h5/h53c-${name}.png`, fullPage: false })

test.describe.configure({ mode: 'serial' })
test.skip(!DB || !/^leezr_(audit|clone|recipe)/.test(DB), 'needs a marked recipe clone')

const READER = 'recette-h53c-reader@leezr.test'

test.beforeAll(() => {
  tinker(`$r = \\App\\Platform\\Models\\PlatformRole::updateOrCreate(['key'=>'recette_h53c_reader'],['name'=>'Recette H5.3c']); $r->permissions()->sync(\\App\\Platform\\Models\\PlatformPermission::whereIn('key',['view_markets'])->pluck('id')); $u = \\App\\Platform\\Models\\PlatformUser::updateOrCreate(['email'=>'${READER}'],['first_name'=>'Recette','last_name'=>'H53c','password'=>\\Illuminate\\Support\\Facades\\Hash::make(getenv('RECIPE_PW'))]); $u->roles()->sync([$r->id]); echo 1;`, { RECIPE_PW: FIXTURE_PASSWORD })
})

test.afterAll(() => {
  tinker(`$u = \\App\\Platform\\Models\\PlatformUser::where('email','${READER}')->first(); if ($u) { $u->roles()->detach(); $u->delete(); } $r = \\App\\Platform\\Models\\PlatformRole::where('key','recette_h53c_reader')->first(); if ($r) { $r->permissions()->detach(); $r->delete(); } echo 1;`)
})

const forbidden = page => {
  const hits = []
  page.on('response', r => { if (r.status() === 403 && r.url().includes('/api/platform/')) hits.push(r.url()) })

  return hits
}

test('market reader : Paramètres › International › Marchés, list without administration, market file, back to the list, no catalogue', async ({ page }) => {
  const hits = forbidden(page)
  await loginPlatform(page, READER, FIXTURE_PASSWORD)
  await expect(page.getByRole('link', { name: /^\s*Marchés\s*$/ })).toHaveCount(0) // no menu entry of its own
  await page.getByRole('link', { name: /^\s*Paramètres\s*$/ }).first().click()
  await page.waitForURL(/\/platform\/settings\/markets/)
  await page.waitForLoadState('networkidle')
  await expect(page.getByRole('row', { name: /France/ })).toBeVisible({ timeout: 20000 })
  await expect(page.locator('[data-test="markets-write-actions"]')).toHaveCount(0)
  await shot(page, '1-reader-list')
  await page.getByRole('row', { name: /France/ }).first().click()
  await page.waitForURL(/\/platform\/markets\/FR/)
  await page.waitForLoadState('networkidle')
  await expect(page.locator('[data-test="market-presets"]')).toHaveCount(0) // view_markets grants nothing on the catalogue
  await shot(page, '2-reader-file')
  await page.reload({ waitUntil: 'load' })
  await page.waitForLoadState('networkidle')
  await expect(page).toHaveURL(/\/platform\/markets\/FR/)
  await page.getByRole('button', { name: /^(Retour|Back)$/ }).first().click()
  await page.waitForURL(/\/platform\/settings\/markets/)
  expect(hits, hits.join('\n')).toEqual([])
})

test('super admin : old addresses redirected, administration kept, presets of the market in its file, phone', async ({ page }) => {
  test.setTimeout(150000)
  const hits = forbidden(page)
  await loginPlatform(page)
  await page.goto('/platform/markets', { waitUntil: 'load' })
  await page.waitForURL(/\/platform\/settings\/markets/)
  await page.waitForLoadState('networkidle')
  await expect(page.locator('[data-test="markets-write-actions"]')).toBeVisible({ timeout: 20000 })
  await shot(page, '3-admin-list')
  await page.goto('/platform/settings/international', { waitUntil: 'load' })
  await page.waitForURL(/\/platform\/settings\/markets/)
  await page.goto('/platform/markets/FR?rule', { waitUntil: 'load' })
  await page.waitForLoadState('networkidle')
  await expect(page.locator('[data-test="market-presets"]')).toBeVisible({ timeout: 20000 })
  await expect(page.locator('[data-test="market-preset"]').first()).toBeVisible()
  await page.locator('[data-test="market-presets"]').scrollIntoViewIfNeeded()
  await shot(page, '4-admin-presets')
  await page.setViewportSize({ width: 390, height: 844 })
  await page.goto('/platform/settings/markets', { waitUntil: 'load' })
  await page.waitForLoadState('networkidle')
  await expect(page.getByText('France').first()).toBeVisible({ timeout: 20000 })
  await shot(page, '5-phone-list')
  expect(hits, hits.join('\n')).toEqual([])
})
