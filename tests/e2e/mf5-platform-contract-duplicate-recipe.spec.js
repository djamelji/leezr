import { expect } from '@playwright/test'
import { test } from './support/guarded.js'
import { loginPlatform } from './helpers.js'

// MF-5 — the owner's Platform path, in the real browser : JobDomain Studio › role sheet › duplicate a contract template
// to adapt it → edit it in the Core document editor (no raw token, autosave) → PDF preview → associate the copy with a
// second role → publish (refused until the legal review, as ruled by ADR-934.2). Recipe clone only (writes).
test.describe.configure({ timeout: 240000 })

const OUT = process.env.E2E_OUT || '/tmp'
const shot = (page, name) => page.screenshot({ path: `${OUT}/mf5-${name}.jpg`, type: 'jpeg', quality: 60 })
const SOURCE = 3 // « Contrat CDI (exemple) », common model serving logistique:preparateur_commandes on the clone

test('Platform: duplicate a contract for a role, edit, preview, associate with another role, publish', async ({ page }) => {
  const errors = []

  page.on('pageerror', e => errors.push(e.message))
  await page.setViewportSize({ width: 1440, height: 900 })
  await loginPlatform(page)

  await page.goto('/platform/jobdomains/1/roles', { waitUntil: 'networkidle' })
  await page.locator('[data-test="jd-role-preparateur_commandes"]').click()

  const sheet = page.locator('[data-test="jd-role-sheet"]')

  await expect(sheet.locator(`[data-test="jd-role-contract-duplicate-${SOURCE}"]`)).toBeVisible({ timeout: 15000 })
  await shot(page, 'platform-dup-1-role-sheet')

  // duplicate → the full-page editor opens on the copy
  await sheet.locator(`[data-test="jd-role-contract-duplicate-${SOURCE}"]`).click()
  await page.waitForURL(/\/platform\/contract-templates\/\d+/, { timeout: 15000 })

  const copyId = Number(page.url().match(/contract-templates\/(\d+)/)[1])

  expect(copyId).not.toBe(SOURCE)
  await expect(page.locator('[data-test="doc-template-page"]')).toBeVisible({ timeout: 15000 })
  await expect(page.locator('[data-test="doc-template-name"]')).toHaveValue(/Copie de/)
  await expect(page.locator('[data-test="doc-editor-sheet"]')).not.toContainText('{{')

  // edit : a sentence and a field chip, saved automatically
  const body = page.locator('[data-test="doc-editor-body"] .ProseMirror')

  await body.click()
  await page.keyboard.press('Control+End')
  await page.keyboard.press('Meta+ArrowDown')
  await page.keyboard.press('Enter')
  await page.keyboard.type('Clause propre au métier de la logistique (recette MF-5).')
  await page.locator('[data-test="doc-editor-fields"] [data-test="doc-field-employee.full_name"]').click()
  await expect(page.locator('[data-test="doc-template-state"]')).toContainText(/Enregistré/, { timeout: 15000 })
  await shot(page, 'platform-dup-2-editor')

  // PDF preview beside the sheet
  await page.locator('[data-test="doc-template-preview"]').click()
  await expect(page.locator('[data-test="doc-template-preview-frame"]')).toBeVisible({ timeout: 20000 })
  await page.waitForTimeout(1500)
  await shot(page, 'platform-dup-3-preview')

  // back to the role sheet : the copy serves the role, the source does not any more ; associate the copy with Cariste
  await page.goto('/platform/jobdomains/1/roles', { waitUntil: 'networkidle' })
  await page.locator('[data-test="jd-role-preparateur_commandes"]').click()
  await expect(sheet.locator(`[data-test="jd-role-contract-open-${copyId}"]`)).toBeVisible({ timeout: 15000 })
  await expect(sheet.locator(`[data-test="jd-role-contract-open-${SOURCE}"]`)).toHaveCount(0)

  await page.goto('/platform/jobdomains/1/roles', { waitUntil: 'networkidle' })
  await page.locator('[data-test="jd-role-cariste"]').click()
  await sheet.locator('[data-test="jd-role-contract-reuse"]').click()
  await page.locator('.v-overlay--active .v-list-item').filter({ hasText: 'Copie de' }).first().click()
  await sheet.locator('[data-test="jd-role-contract-attach"]').click()
  await expect(sheet.locator(`[data-test="jd-role-contract-open-${copyId}"]`)).toBeVisible({ timeout: 15000 })
  await shot(page, 'platform-dup-4-two-roles')

  // publish : refused until the legal review (ADR-934.2), said in plain words
  await page.goto(`/platform/contract-templates/${copyId}`, { waitUntil: 'networkidle' })
  await page.locator('[data-test="doc-template-publish"]').click()
  await expect(page.getByText(/validé juridiquement/)).toBeVisible({ timeout: 15000 })
  await shot(page, 'platform-dup-5-publish-needs-review')

  expect(errors, `JS errors: ${errors.join(' | ')}`).toHaveLength(0)
})
