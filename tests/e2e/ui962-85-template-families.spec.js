// ADR-962.85 (D7) — recipe in a browser, on a recipe clone : the company customises its warning letter from the
// Discipline settings (draft, edited text, variable inserted, sandboxed preview with sample data, published, back to the
// reference) and sees its exit documents in Paramètres RH (a table layout : preview only). The clone's company
// versions are removed afterwards.
import { expect, test } from '@playwright/test'
import { loginCompany } from './helpers.js'

const DB = process.env.E2E_DB_DATABASE

test.skip(!DB || !/^leezr_(audit|clone|recipe)/.test(DB), 'needs a marked recipe clone')

const SHOTS = 'docs/bmad/ui962-h5'
const WARNING = 'discipline_written_warning_fr'

test('the company customises its letters from the module settings', async ({ page }) => {
  test.setTimeout(120000)
  await loginCompany(page)
  await page.goto('/company/workforce/discipline/settings', { waitUntil: 'load' })
  const settings = page.locator('[data-test="discipline-settings"]')
  const enable = settings.locator('[data-test="discipline-scale-enable-written_warning"] input')
  await expect(settings).toBeVisible({ timeout: 15000 })
  await page.waitForTimeout(1500)
  if (!(await enable.count()) || await enable.isDisabled()) {
    // the sanction scale is gated by the legal validation of the catalogue (a human decision, never made by a test) :
    // the gate is said on screen, and the letters can still be customised
    await expect(settings.getByText(/Catalogue non validé|Catalogue not validated/)).toBeVisible()
  }
  else {
    await enable.check()
    await settings.locator('[data-test="discipline-settings-save"]').click()
    await expect(settings.locator('[data-test="discipline-scale-state"]')).toContainText(/confirmée|confirmed/i, { timeout: 15000 })
  }

  const card = page.locator('[data-test="template-family-discipline"]')
  await card.scrollIntoViewIfNeeded({ timeout: 15000 })
  const row = card.locator(`[data-test="tf-row-${WARNING}"]`)
  await expect(row).toContainText(/Référence Leezr|Leezr reference/)
  await row.locator(`[data-test="tf-customize-${WARNING}"]`).click()
  const editor = card.locator('[data-test="tf-editor"]')
  await expect(editor).toBeVisible({ timeout: 15000 })
  await expect(editor.locator('[data-test="tf-style-loss"]')).toBeVisible() // the formatting the editor drops : said, never lost silently
  await editor.locator('.ProseMirror p').filter({ hasText: /Madame, Monsieur/ }).first().click()
  await page.keyboard.press('End')
  await page.keyboard.type(' Courrier maison de la recette.')
  // MF-5 : the Core document editor — a field is inserted by its name
  await editor.locator('[data-test="doc-editor-fields"] .lz-doc__field-btn').filter({ hasText: /motivation/i }).first().click()
  await expect(editor.locator('.ProseMirror .lz-doc-field').filter({ hasText: /motivation/i }).first()).toBeVisible()
  await editor.locator('[data-test="tf-save"]').click()
  await expect(page.getByText(/Brouillon enregistré|Draft saved/)).toBeVisible({ timeout: 15000 })
  await editor.locator('[data-test="tf-editor-preview"]').click()
  const frame = page.frameLocator('[data-test="tf-preview-frame"]')
  await expect(frame.getByText(/Courrier maison de la recette/)).toBeVisible({ timeout: 15000 })
  await page.waitForTimeout(400)
  await page.screenshot({ path: `${SHOTS}/adr96285-preview-desktop.png` })
  await page.keyboard.press('Escape')
  await editor.screenshot({ path: `${SHOTS}/adr96285-editor-desktop.png` })
  await editor.locator('[data-test="tf-publish"]').click()
  await expect(row).toContainText(/Version de votre entreprise v\d+ en usage|company's version v\d+ in use/, { timeout: 15000 })
  await card.screenshot({ path: `${SHOTS}/adr96285-discipline-desktop.png` })
  await row.locator(`[data-test="tf-restore-${WARNING}"]`).click()
  await expect(row).toContainText(/Référence Leezr|Leezr reference/, { timeout: 15000 })

  // exit documents, in Paramètres RH
  await page.goto('/company/workforce/settings/contract', { waitUntil: 'load' })
  const exit = page.locator('[data-test="template-family-exit"]')
  await exit.scrollIntoViewIfNeeded({ timeout: 15000 })
  await expect(exit.locator('[data-test^="tf-not-editable-"]').first()).toBeVisible()
  await expect(exit.locator('[data-test^="tf-customize-"]').first()).toBeVisible()
  await exit.screenshot({ path: `${SHOTS}/adr96285-exit-desktop.png` })
  await page.setViewportSize({ width: 390, height: 844 })
  await page.waitForTimeout(500)
  await exit.screenshot({ path: `${SHOTS}/adr96285-exit-mobile.png` })
})
