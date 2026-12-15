import { expect } from '@playwright/test'
import { test } from './support/guarded.js'
import { loginCompany } from './helpers.js'

/*
 * MF-5 — recipe of the company's ONE « Rôles » space on the marked clone (fictitious data) : the list (job roles with
 * their main access, accesses without a job), a role sheet (access, what it asks, contract, people), choosing the
 * main access of a job — seen live in another session — and nobody's access changing.
 *   E2E_BASE_URL=http://127.0.0.1:8983 E2E_DB_DATABASE=leezr_recipe_md1 E2E_OUT=<dir> npx playwright test tests/e2e/mf5-company-roles-recipe.spec.js
 */
test.skip(!process.env.E2E_BASE_URL, 'recipe clone only')
test.use({ locale: 'fr-FR' })
test.setTimeout(5 * 60 * 1000)

const OUT = process.env.E2E_OUT || '/tmp'
const dt = id => `[data-test="${id}"]`
const shot = (page, name) => page.screenshot({ path: `${OUT}/mf5-${name}.jpg`, type: 'jpeg', quality: 60 })
const settle = page => page.waitForLoadState('networkidle').then(() => page.waitForTimeout(600))
const JOB = 3 // « Livreur » on the clone

test('MF-5 : one Rôles space — a job gets its main access, live in another session, nobody\'s access changes', async ({ page, browser }) => {
  await page.setViewportSize({ width: 1440, height: 900 })
  await loginCompany(page)
  await page.goto('/company/roles', { waitUntil: 'networkidle' })
  await expect(page.locator(dt('role-space-jobs'))).toBeVisible({ timeout: 30000 })
  await expect(page.locator(dt('role-space-accesses'))).toBeVisible()
  await settle(page)
  await shot(page, 'company-roles')

  const other = await (await browser.newContext({ locale: 'fr-FR', viewport: { width: 1280, height: 860 } })).newPage()
  await loginCompany(other)
  await other.goto('/company/roles', { waitUntil: 'networkidle' })
  const row = other.locator(dt(`role-space-job-${JOB}`))
  await expect(row).toContainText('Accès à choisir', { timeout: 30000 })

  // the sheet : the access proposed (most of its people), what it asks, its contract, its people
  await page.locator(dt(`role-space-job-${JOB}`)).click()
  const sheet = page.locator(dt('role-space-sheet'))
  await expect(sheet).toContainText('Accès proposé', { timeout: 20000 })
  await expect(sheet.locator(dt('role-sheet-people'))).toBeVisible()
  await settle(page)
  await shot(page, 'company-role-sheet-proposal')
  const before = await sheet.locator(dt('role-sheet-people')).innerText()

  await sheet.locator(dt('role-sheet-choose')).click()
  await page.getByRole('option', { name: /^Driver/ }).first().click()
  await expect(sheet.locator(dt('role-sheet-access'))).toHaveText('Driver', { timeout: 20000 })
  await expect(sheet).toContainText('choisi par l\'entreprise')

  // the people keep their access (only the « other access » marks appear)
  const after = await sheet.locator(dt('role-sheet-people')).innerText()
  expect(after.replace(/Autre accès\s*/g, '')).toBe(before.replace(/Autre accès\s*/g, ''))
  await settle(page)
  await shot(page, 'company-role-sheet-linked')

  // the other session sees it without reloading
  await expect(row).toContainText('Driver', { timeout: 60000 })
  await shot(other, 'company-roles-live')

  // mobile
  await other.setViewportSize({ width: 390, height: 844 })
  await other.locator(dt(`role-space-job-${JOB}`)).click()
  await expect(other.locator(dt('role-sheet-access'))).toHaveText('Driver', { timeout: 20000 })
  await settle(other)
  await shot(other, 'company-role-sheet-mobile')
})
