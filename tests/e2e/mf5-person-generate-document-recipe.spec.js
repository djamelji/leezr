import { test, expect } from './support/guarded.js'
import { loginCompany, clickAndExpectApi } from './helpers.js'
import { REF } from './recipe-refs.js'

// MF-5 — « Générer un document » from the person file : choose an employee template, generate through the one
// document pipeline, land on the file's documents area where the new document is listed.
test.describe.configure({ timeout: 180000 })

const OUT = process.env.E2E_OUT || '/tmp'

test('person file → Actions → Générer un document → listed in the file documents', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 })
  await loginCompany(page)
  await page.goto(`/company/people/employee-${REF.employee['admin@leezr.test']}`, { waitUntil: 'load' }) // R0 : by email
  await page.locator('[data-test="person-actions-menu"]').click()
  await page.locator('[data-test="person-action-generate-document"]').click()
  const dialog = page.locator('[data-test="person-generate-document"]')
  await expect(dialog).toBeVisible()
  await expect(dialog.locator('[data-test="person-generate-document-submit"]')).toBeDisabled()

  await dialog.locator('[data-test="person-generate-document-template"]').click()
  const option = page.locator('.v-overlay--active .v-list-item').filter({ hasText: 'Attestation de travail' }).first()
  await option.click()
  await page.screenshot({ path: `${OUT}/mf5-generate-document-dialog.png` })

  const resp = await clickAndExpectApi(page, { urlIncludes: '/workforce/documents/generate', method: 'POST' },
    () => dialog.locator('[data-test="person-generate-document-submit"]').click())
  expect(resp.status()).toBe(201)
  await expect(dialog).toBeHidden()
  await expect(page.locator('[data-test="person-documents-generated-title"]')).toBeVisible({ timeout: 15000 })
  await expect(page.getByText('Attestation de travail').first()).toBeVisible()
  await page.screenshot({ path: `${OUT}/mf5-generate-document-listed.png`, fullPage: true })
})
