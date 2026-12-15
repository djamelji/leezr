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

  // the job role page : the access proposed (most of its people), what it asks, its contract, its people
  await page.locator(dt(`role-space-job-${JOB}`)).click()
  await expect(page).toHaveURL(new RegExp(`/company/roles/jobs/${JOB}$`))
  const sheet = page.locator('main, .layout-page-content').first()
  await expect(sheet.locator(dt('role-sheet-access-block'))).toContainText('Accès proposé', { timeout: 20000 })
  await expect(sheet.locator(dt('position-people'))).toBeVisible()
  await settle(page)
  await shot(page, 'company-role-sheet-proposal')
  const before = await sheet.locator(dt('position-people')).innerText()

  await sheet.locator(dt('role-sheet-choose')).click()
  await page.getByRole('option', { name: /^Driver/ }).first().click()
  await expect(sheet.locator(dt('role-sheet-access'))).toHaveText('Driver', { timeout: 20000 })
  await expect(sheet).toContainText('choisi par l\'entreprise')

  // the people keep their access (only the « other access » marks appear)
  const after = await sheet.locator(dt('position-people')).innerText()
  expect(after.replace(/Autre accès\s*/g, '')).toBe(before.replace(/Autre accès\s*/g, ''))
  await settle(page)
  await shot(page, 'company-role-sheet-linked')

  // the other session sees it without reloading
  await expect(row).toContainText('Driver', { timeout: 60000 })
  await shot(other, 'company-roles-live')

  // the former address of the job page leads to the same page
  await other.goto(`/company/workforce/organization/positions/${JOB}/people`, { waitUntil: 'networkidle' })
  await expect(other).toHaveURL(new RegExp(`/company/roles/jobs/${JOB}$`))
  await other.goto('/company/workforce/organization/positions', { waitUntil: 'networkidle' })
  await expect(other).toHaveURL(/\/company\/roles$/)

  // mobile
  await other.setViewportSize({ width: 390, height: 844 })
  await other.locator(dt(`role-space-job-${JOB}`)).click()
  await expect(other.locator(dt('role-sheet-access'))).toHaveText('Driver', { timeout: 20000 })
  await settle(other)
  await shot(other, 'company-role-sheet-mobile')
  await other.goto('/company/roles', { waitUntil: 'networkidle' })
  await settle(other)
  await shot(other, 'company-roles-mobile')
})

test('MF-5 : a job role is created in the Rôles space, gets its main access, then is deleted from its page', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 })
  await loginCompany(page)
  await page.goto('/company/roles', { waitUntil: 'networkidle' })
  await page.locator(dt('role-space-create')).click()
  const name = `Cariste recette ${Date.now() % 100000}`
  await page.locator(dt('role-create-title')).locator('input').fill(name)
  await page.locator(dt('role-create-access')).click()
  await page.getByRole('option', { name: /^Driver/ }).first().click()
  await settle(page)
  await shot(page, 'company-role-create')
  await page.locator(dt('role-create-confirm')).click()
  await expect(page).toHaveURL(/\/company\/roles\/jobs\/\d+$/, { timeout: 20000 })
  await expect(page.locator(dt('position-header'))).toContainText(name)
  await expect(page.locator(dt('role-sheet-access'))).toHaveText('Driver', { timeout: 20000 })

  await page.locator(dt('position-edit')).click()
  await page.locator(dt('position-delete')).click()
  await page.locator(dt('position-delete-confirm')).click()
  await expect(page).toHaveURL(/\/company\/roles$/, { timeout: 20000 })
  await expect(page.getByText(name)).toHaveCount(0)
})

test('MF-5 : the company chooses its cloned contract template for a job role', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 })
  await loginCompany(page)
  await page.goto(`/company/roles/jobs/${JOB}`, { waitUntil: 'networkidle' })
  const choose = page.locator(dt('role-contract-choose'))
  await choose.click()
  await page.getByRole('option', { name: /CDI WYSIWYG E2E/ }).first().click()
  await expect(choose).toContainText('CDI WYSIWYG E2E', { timeout: 20000 })
  await expect(page.getByText('Choisi par l\'entreprise.')).toBeVisible()
  await settle(page)
  await shot(page, 'company-role-contract-chosen')

  // back to the trade's recommendation : this job has none
  await choose.click()
  await page.getByRole('option', { name: 'Modèle recommandé par le métier' }).click()
  await expect(page.getByText('Aucun contrat type pour ce rôle')).toBeVisible({ timeout: 20000 })
})
