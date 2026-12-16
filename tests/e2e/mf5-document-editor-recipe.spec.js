import { expect } from '@playwright/test'
import { test } from './support/guarded.js'
import { loginCompany, loginPlatform } from './helpers.js'
import { REF } from './recipe-refs.js'

// MF-5 — the Core document editor on a company contract template (recipe clone) : full page, fields as readable chips
// (no technical token), autosave, the PDF preview, and the published version read-only.
test.describe.configure({ mode: 'serial', timeout: 180000 })

const OUT = process.env.E2E_OUT || '/tmp'
const dt = id => `[data-test="${id}"]`
const shot = (page, name) => page.screenshot({ path: `${OUT}/mf5-${name}.jpg`, type: 'jpeg', quality: 60 })
const settle = page => page.waitForLoadState('networkidle').then(() => page.waitForTimeout(600))
// R0 : templates by their CODE on the reference environment (recipe-refs.js — latest company version first)
const DRAFT = () => REF.template.company_cdi_default // « Mon CDI (défaut) » v2, draft, Leezr Logistics
const PUBLISHED = () => REF.template.recipe_cdi_published // a copy of Platform's common CDI, published
const PLATFORM = () => REF.template.contract_logistique_cariste // Platform's draft contract template of the cariste function

test('MF-5 : a contract template is written full page, fields readable, saved by itself', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 })
  await loginCompany(page)
  await page.goto(`/company/documents/templates/contract/${DRAFT()}`, { waitUntil: 'networkidle' })

  const sheet = page.locator(dt('doc-editor-sheet'))

  await expect(sheet).toBeVisible({ timeout: 20000 })
  await expect(sheet).not.toContainText('{{')
  await settle(page)
  await expect(page.locator(dt('doc-template-state'))).toHaveText('') // opening mutates nothing
  await shot(page, 'doc-editor-before')

  const body = page.locator(`${dt('doc-editor-body')} .ProseMirror`)

  await body.click()

  const named = body.locator('.lz-doc-field', { hasText: 'Nom complet du salarié' })
  const before = await named.count()

  await page.keyboard.type('Fait pour ')
  await page.locator(dt('doc-field-employee.full_name')).click()
  await expect(named).toHaveCount(before + 1)
  await expect(page.locator(dt('doc-template-state'))).toContainText('Enregistré', { timeout: 20000 })
  await settle(page)
  await shot(page, 'doc-editor')

  // what was saved is still the template the engine reads
  await page.reload({ waitUntil: 'networkidle' })
  await expect(page.locator(`${dt('doc-editor-body')} .lz-doc-field`, { hasText: 'Nom complet du salarié' })).toHaveCount(before + 1)

  await page.locator(dt('doc-template-preview')).click()
  await expect(page.locator(dt('doc-template-preview-frame'))).toBeVisible({ timeout: 30000 })
  await page.waitForTimeout(1500)
  await shot(page, 'doc-editor-preview')

  // mobile : the sheet reads
  await page.setViewportSize({ width: 390, height: 844 })
  await page.goto(`/company/documents/templates/contract/${DRAFT()}`, { waitUntil: 'networkidle' })
  await settle(page)
  await shot(page, 'doc-editor-mobile')
})

test('MF-5 : a published template is read as it is, changed through a new version', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 })
  await loginCompany(page)
  await page.goto(`/company/documents/templates/contract/${PUBLISHED()}`, { waitUntil: 'networkidle' })
  await expect(page.locator(dt('doc-editor-sheet'))).toBeVisible({ timeout: 20000 })
  await expect(page.locator(dt('doc-editor-toolbar'))).toHaveCount(0)
  await expect(page.locator(dt('doc-template-new-version'))).toBeVisible()
  await settle(page)
  await shot(page, 'doc-editor-published')
})

test('MF-5 : Platform writes its contract template in the same editor, full page', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 })
  await loginPlatform(page)
  await page.goto(`/platform/contract-templates/${PLATFORM()}`, { waitUntil: 'networkidle' })

  const sheet = page.locator(dt('doc-editor-sheet'))

  await expect(sheet).toBeVisible({ timeout: 20000 })
  await expect(sheet).not.toContainText('{{')
  await expect(page.locator(dt('doc-editor-fields'))).toContainText('Nom complet du salarié')
  await page.locator(dt('doc-template-properties')).click()
  await settle(page)
  await expect(page.locator(dt('doc-template-state'))).toHaveText('')
  await shot(page, 'doc-editor-platform')
})
