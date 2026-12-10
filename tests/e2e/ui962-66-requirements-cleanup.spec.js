// ADR-962.66 — owner's report « obsolete Company screens » : the trade's requirements on members leave the company profile
// for Réglages › Informations & documents demandés (read-only, « Renseigné automatiquement ») ; the module proposals list
// only what the company has to decide (no canonical field, each information once) ; one vocabulary ; /company/catalogs.
import { expect, test } from '@playwright/test'
import { loginCompany } from './helpers.js'

const DB = process.env.E2E_DB_DATABASE
const shot = (page, name) => page.screenshot({ path: `docs/bmad/ui962-h5/adr96266-${name}.png`, fullPage: true })

test.describe.configure({ mode: 'serial' })
test.skip(!DB || !/^leezr_(audit|clone|recipe)/.test(DB), 'needs a marked recipe clone')

test('company profile : no requirements on members any more', async ({ page }) => {
  await loginCompany(page)
  await page.goto('/company/profile/overview', { waitUntil: 'load' })
  await page.waitForLoadState('networkidle')
  await expect(page.getByText('SIRET').first()).toBeVisible({ timeout: 15000 })
  await expect(page.getByText('Informations requises pour l\'équipe')).toHaveCount(0)
  await shot(page, '1-profile')
})

test('requirements : the trade\'s requirements read here, filled automatically ; proposals without canonical fields nor repeats', async ({ page }) => {
  await loginCompany(page)
  await page.goto('/company/workforce/requirements', { waitUntil: 'load' })
  await page.waitForLoadState('networkidle')
  const hire = page.locator('[data-test="requirements-jobdomain-hire_date"]')
  await expect(hire).toBeVisible({ timeout: 20000 })
  await expect(hire).toContainText('Source : fiche collaborateur')
  await expect(page.locator('[data-test="requirements-jobdomain-employee_status"]')).toContainText('Source : fiche collaborateur')

  await expect(page.locator('[data-test^="module-proposals-"]').first()).toBeVisible()
  for (const code of ['hire_date', 'contract_type', 'job_title', 'employee_status'])
    await expect(page.locator(`[data-test$="-field-${code}"][data-test^="module-proposal-"]`).filter({ hasNot: page.locator('[data-test="module-proposal-auto"]') })).toHaveCount(0)
  await expect(page.locator('[data-test^="module-proposal-"][data-test$="-field-iban"]')).toHaveCount(1)
  await expect(page.locator('[data-test="module-proposal-also"]').first()).toBeVisible()
  await shot(page, '2-requirements')

  await page.setViewportSize({ width: 390, height: 844 })
  await page.reload({ waitUntil: 'load' })
  await page.waitForLoadState('networkidle')
  await expect(hire).toBeVisible({ timeout: 20000 })
  await page.screenshot({ path: 'docs/bmad/ui962-h5/adr96266-3-requirements-phone.png', fullPage: false })
})

test('catalogue : the address without tab opens the fields ; one vocabulary, linked to the per-position screen', async ({ page }) => {
  await loginCompany(page)
  await page.goto('/company/catalogs', { waitUntil: 'load' })
  await page.waitForURL(/\/company\/catalogs\/fields/)
  const hint = page.locator('[data-test="catalogs-vocabulary"]')
  await expect(hint).toContainText('Obligatoire à la saisie')
  await expect(hint).toContainText('Demandé au dossier')
  await hint.getByRole('link').click()
  await page.waitForURL(/\/company\/workforce\/requirements/)
})
