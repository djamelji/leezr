import { expect } from '@playwright/test'
import { test } from './support/guarded.js'
import fs from 'node:fs'
import { apiRequest, loginCompany } from './helpers.js'

/*
 * MF-5 — recipe of individual access exceptions on the marked clone (fictitious data) : the owner grants Bob (driver,
 * operational role) a temporary responsibility from his person file ; Bob's menus change without reload ; « back to
 * the role » removes it, and the server refuses at once even while Bob stays on the now-forbidden page.
 *   E2E_BASE_URL=http://127.0.0.1:8983 E2E_DB_DATABASE=leezr_recipe_md1 E2E_OUT=<dir> npx playwright test tests/e2e/mf5-member-access-recipe.spec.js
 */
test.skip(!process.env.E2E_BASE_URL, 'recipe clone only')
test.use({ locale: 'fr-FR' })
test.setTimeout(6 * 60 * 1000)

const OUT = process.env.E2E_OUT || '/tmp'
const dt = id => `[data-test="${id}"]`
const shot = (page, name, fullPage = false) => page.screenshot({ path: `${OUT}/mf5-${name}.jpg`, type: 'jpeg', quality: 60, fullPage })
const settle = page => page.waitForLoadState('networkidle').then(() => page.waitForTimeout(500))
const PERM = 'shipments.view'
const BOB_FILE = '/company/people/employee-3/access'
const shipmentsLink = page => page.locator('nav a[href="/company/shipments"], aside a[href="/company/shipments"]')

test('MF-5 : a temporary individual right, live in the other session, revoked at once on the server', async ({ page, browser }) => {
  await page.setViewportSize({ width: 1440, height: 900 })
  await loginCompany(page)
  await page.goto(BOB_FILE, { waitUntil: 'networkidle' })
  await expect(page.locator(dt('person-rights'))).toBeVisible({ timeout: 30000 })
  // a leftover from a former run : back to the role first (idempotent)
  for (const reset of await page.locator('[data-test^="person-right-reset-"]').all()) await reset.click()
  await settle(page)
  await shot(page, 'person-rights')

  // Bob, in his own session : the driver's menu, no « Shipments »
  const ctx = await browser.newContext({ locale: 'fr-FR', viewport: { width: 1280, height: 860 } })
  const bob = await ctx.newPage()
  await loginCompany(bob, 'bob@leezr.test')
  await bob.goto('/company/home', { waitUntil: 'networkidle' })
  await expect(shipmentsLink(bob)).toHaveCount(0)
  expect((await apiRequest(bob, { path: '/api/shipments' })).status).toBe(403)

  // the owner grants it until next week, with a reason
  await page.locator(dt('person-rights-adjust')).click()
  await page.locator(`${dt('person-rights-choice')} input`).fill('Voir les expéditions')
  await page.getByRole('option').filter({ hasText: /^Voir les expéditions/ }).filter({ hasText: 'Autorisé' }).first().click()
  await page.locator(`${dt('person-rights-reason')} input`).fill('Remplacement du répartiteur')
  await shot(page, 'person-rights-dialog')
  await page.locator(dt('person-rights-apply')).click()
  await expect(page.locator(dt(`person-right-exception-${PERM}`))).toBeVisible({ timeout: 15000 })
  await shot(page, 'person-rights-granted')

  // Bob : the menu changes without reload, the server answers
  await expect(shipmentsLink(bob)).toHaveCount(1, { timeout: 40000 })
  expect((await apiRequest(bob, { path: '/api/shipments' })).status).toBe(200)
  await bob.goto('/company/shipments', { waitUntil: 'networkidle' })
  await shot(bob, 'bob-granted')

  // back to the role : refused at once on the server, menu gone without reload, while Bob stays on the page
  await page.locator(dt(`person-right-reset-${PERM}`)).click()
  await expect(page.locator(dt(`person-right-exception-${PERM}`))).toHaveCount(0, { timeout: 15000 })
  expect((await apiRequest(bob, { path: '/api/shipments' })).status).toBe(403)
  await expect(shipmentsLink(bob)).toHaveCount(0, { timeout: 40000 })
  // the page that became forbidden is left by itself (no data loaded before the revocation stays on screen)
  await expect(bob).not.toHaveURL(/\/company\/shipments$/, { timeout: 40000 })
  await expect(bob.getByText('SHP-DEMO-0001')).toHaveCount(0)
  await settle(bob)
  await shot(bob, 'bob-revoked')
  await ctx.close()

  // mobile
  await page.setViewportSize({ width: 390, height: 844 })
  await page.goto(BOB_FILE, { waitUntil: 'networkidle' })
  await expect(page.locator(dt('person-rights'))).toBeVisible({ timeout: 30000 })
  await page.locator(dt('person-rights-all')).click()
  await settle(page)
  await shot(page, 'person-rights-mobile', true)
})

test('MF-5 : a temporary right ends while the session is open — server first, then the screen, without anyone acting', async ({ page, browser }) => {
  await loginCompany(page)
  const ctx = await browser.newContext({ locale: 'fr-FR', viewport: { width: 1280, height: 860 } })
  const bob = await ctx.newPage()
  await loginCompany(bob, 'bob@leezr.test')
  await bob.goto('/company/home', { waitUntil: 'networkidle' })
  // the clone runs on the recipe clock (ADR-903) : the test moves it past the end date instead of waiting
  const CLOCK = process.env.E2E_CLOCK_FILE
  test.skip(!CLOCK || !fs.existsSync(CLOCK), 'recipe clock file required (E2E_CLOCK_FILE)')
  const t0 = fs.readFileSync(CLOCK, 'utf8').trim()
  const until = new Date(new Date(t0).getTime() + 90 * 1000).toISOString()
  const g = await apiRequest(page, { method: 'POST', path: '/api/company/members/4/access', body: { permission: PERM, effect: 'grant', until, reason: 'Recette expiration' } })
  expect(g.status).toBe(200)
  await expect(shipmentsLink(bob)).toHaveCount(1, { timeout: 60000 })
  await shipmentsLink(bob).first().click()
  await expect(bob).toHaveURL(/\/company\/shipments$/)
  // the end date passes (no job, no event) : the server refuses at once, whatever the screen shows
  try {
    fs.writeFileSync(CLOCK, new Date(new Date(t0).getTime() + 3 * 60 * 1000).toISOString().replace('.000Z', 'Z'))
    expect((await apiRequest(bob, { path: '/api/shipments' })).status).toBe(403)
    // then the open page closes by itself and the menu goes back to the driver's
    await expect(bob).not.toHaveURL(/\/company\/shipments$/, { timeout: 120000 })
    await expect(shipmentsLink(bob)).toHaveCount(0)
    await shot(bob, 'bob-expired')
  }
  finally { fs.writeFileSync(CLOCK, t0) }
  await ctx.close()
})
