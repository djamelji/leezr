// ADR-962.44 (H5.3a-a) — billing screens show only the actions the server accepts (writes = manage_billing ; company
// subscription / payment methods / wallet = manage_companies). Display narrowed, no right widened, no amount touched.
// Profiles : view_billing only, view_billing + view_companies (temporary accounts on the clone, removed after), super admin.
import { execFileSync } from 'node:child_process'
import { expect, test } from '@playwright/test'
import { FIXTURE_PASSWORD, loginPlatform } from './helpers.js'

const DB = process.env.E2E_DB_DATABASE
const tinker = (php, extraEnv = {}) => execFileSync('php', ['artisan', 'tinker', `--execute=${php}`], { env: { ...process.env, DB_DATABASE: DB, ...extraEnv }, encoding: 'utf8' }).trim().split('\n').pop()

test.describe.configure({ mode: 'serial' })
test.skip(!DB, 'needs the clone database')

const PROFILES = { 'recette-h53-billing@leezr.test': ['view_billing'], 'recette-h53-billco@leezr.test': ['view_billing', 'view_companies'] }
const roleKey = email => `recette_h53_${email.split('@')[0].split('-').pop()}`

test.beforeAll(() => {
  for (const [email, perms] of Object.entries(PROFILES)) {
    tinker(`$r = \\App\\Platform\\Models\\PlatformRole::updateOrCreate(['key'=>'${roleKey(email)}'],['name'=>'Recette H5.3']); $r->permissions()->sync(\\App\\Platform\\Models\\PlatformPermission::whereIn('key',${JSON.stringify(perms).replace(/"/g, "'")})->pluck('id')); $u = \\App\\Platform\\Models\\PlatformUser::updateOrCreate(['email'=>'${email}'],['first_name'=>'Recette','last_name'=>'H53','password'=>\\Illuminate\\Support\\Facades\\Hash::make(getenv('RECIPE_PW'))]); $u->roles()->sync([$r->id]); echo 1;`, { RECIPE_PW: FIXTURE_PASSWORD })
  }
})
test.afterAll(() => {
  for (const email of Object.keys(PROFILES))
    tinker(`$u = \\App\\Platform\\Models\\PlatformUser::where('email','${email}')->first(); if ($u) { $u->roles()->detach(); $u->delete(); } $r = \\App\\Platform\\Models\\PlatformRole::where('key','${roleKey(email)}')->first(); if ($r) { $r->permissions()->detach(); $r->delete(); } echo 1;`)
  const left = tinker(`echo \\App\\Platform\\Models\\PlatformUser::where('email','like','recette-h53-%')->count() + \\App\\Platform\\Models\\PlatformRole::where('key','like','recette_h53_%')->count();`)
  expect(left).toBe('0')
})

const shot = (page, name) => page.screenshot({ path: `docs/bmad/ui962-h5/${name}.png`, fullPage: false })
// same-origin fetch from the SPA (Sanctum stateful session), exactly as the app calls the API
const status = (page, url) => page.evaluate(u => fetch(u, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'include' }).then(r => r.status), url)
const forbidden = page => {
  const hits = []
  page.on('response', r => { if (r.status() === 403 && r.url().includes('/api/platform/')) hits.push(r.url()) })

  return hits
}

test('view_billing only : reads billing, meets no refused action, never a 403', async ({ page }) => {
  test.setTimeout(150000)
  const hits = forbidden(page)
  await loginPlatform(page, 'recette-h53-billing@leezr.test', FIXTURE_PASSWORD)
  await page.goto('/platform/billing/overview', { waitUntil: 'load' })
  await expect(page.locator('[data-test="billing-header"]')).toBeVisible({ timeout: 20000 })
  await expect(page.locator('[data-test="billing-header"] a[href*="settings/billing"]')).toBeHidden()
  for (const tab of ['subscriptions', 'dunning', 'recovery', 'forensics']) {
    await page.goto(`/platform/billing/${tab}`, { waitUntil: 'load' })
    await page.waitForLoadState('networkidle')
  }
  await expect(page.locator('[data-test="forensics-needs-companies"]')).toBeVisible()
  await shot(page, 'h53a-1-forensics-billing-only')
  await page.goto('/platform/billing/recovery', { waitUntil: 'load' })
  await page.waitForLoadState('networkidle')
  await expect(page.getByRole('button', { name: /rejouer|récupérer|replay|recover/i })).toHaveCount(0)
  expect(hits, hits.join('\n')).toEqual([])
})

test('view_billing + view_companies : company billing tab without write actions', async ({ page }) => {
  test.setTimeout(150000)
  const hits = forbidden(page)
  await loginPlatform(page, 'recette-h53-billco@leezr.test', FIXTURE_PASSWORD)
  await page.goto('/platform/companies/1/billing', { waitUntil: 'load' })
  await page.waitForLoadState('networkidle')
  await expect(page.getByText(/Moyens de paiement|Payment methods/).first()).toBeVisible({ timeout: 20000 })
  await expect(page.locator('[aria-label="Actions sur la facture"]:visible, [aria-label="Invoice actions"]:visible')).toHaveCount(0)
  await expect(page.getByRole('button', { name: /Ajouter une carte|Add card|Résilier|Cancel subscription|Ajuster|Adjust/ })).toHaveCount(0)
  await page.goto('/platform/billing/forensics', { waitUntil: 'load' })
  await page.waitForLoadState('networkidle')
  await expect(page.locator('[data-test="forensics-needs-companies"]')).toHaveCount(0) // the right is held : search offered
  await shot(page, 'h53a-2-company-billing-readonly')
  expect(hits, hits.join('\n')).toEqual([])
})

test('super admin : the actions are still there', async ({ page }) => {
  test.setTimeout(150000)
  await loginPlatform(page)
  await page.goto('/platform/billing/overview', { waitUntil: 'load' })
  await expect(page.locator('[data-test="billing-header"] a[href*="settings/billing"]')).toBeVisible({ timeout: 20000 })
  await page.goto('/platform/billing/recovery', { waitUntil: 'load' })
  await page.waitForLoadState('networkidle')
  await expect(page.getByRole('button', { name: /rejouer|replay/i }).first()).toBeVisible()
  await page.goto('/platform/companies/1/billing', { waitUntil: 'load' })
  await page.waitForLoadState('networkidle')
  await expect(page.getByRole('button', { name: /Ajouter|Add/ }).first()).toBeVisible({ timeout: 20000 })
})

test('view_billing only : direct API reads of manage_billing data refused, deep links show no forbidden screen', async ({ page }) => {
  test.setTimeout(150000)
  await loginPlatform(page, 'recette-h53-billing@leezr.test', FIXTURE_PASSWORD)
  await page.goto('/platform/billing/overview', { waitUntil: 'load' })
  for (const url of ['/api/platform/billing/dead-letters', '/api/platform/billing/coupons', '/api/platform/billing/billing-policy', '/api/platform/billing/payment-modules', '/api/platform/billing/audit-export?start_date=2026-01-01&end_date=2026-12-31'])
    expect(await status(page, url), url).toBe(403)
  expect(await status(page, '/api/platform/billing/invoices')).toBe(200)
  for (const path of ['/platform/billing/coupons', '/platform/billing/tariff-review', '/platform/settings/billing']) {
    await page.goto(path, { waitUntil: 'load' })
    await page.waitForLoadState('networkidle')
    await expect(page.getByRole('button', { name: /nouveau coupon|créer|enregistrer|confirmer le prix|new coupon|save/i })).toHaveCount(0)
  }
  await shot(page, 'h53a-3-deep-link-settings-billing-only')
})
