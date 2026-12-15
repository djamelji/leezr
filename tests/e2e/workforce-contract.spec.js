// @ts-check
// ADR-647/648 (W-CONTRACT-1/2) — module Contrats : bibliothèque, éditeur documentaire Core pleine page (MF-5), aperçu PDF
// FIDÈLE (même pipeline), génération réelle depuis la fiche + archivage + téléchargement PDF valide.
import { expect, test } from '@playwright/test'
import { loginCompany } from './helpers'
import fs from 'node:fs'

const SCRATCH = '/private/tmp/claude-501/-Users-djamel-sites-leezr/b5712db8-7698-4fe2-b06f-1c13ecc2368f/scratchpad'

test('library: duplicate → WYSIWYG edit → faithful PDF preview → publish (real writes)', async ({ page, context }) => {
  const errors = []

  page.on('pageerror', e => errors.push(e.message))

  await loginCompany(page, 'owner@leezr.test')
  await page.goto('/company/workforce/contract/templates', { waitUntil: 'networkidle' })
  await expect(page.getByText(/exemples non validés|unvalidated examples/i).first()).toBeVisible({ timeout: 10000 })

  // Dupliquer le modèle Platform → brouillon Company.
  const [dup] = await Promise.all([
    page.waitForResponse(r => /\/contract\/templates\/\d+\/duplicate/.test(r.url()) && r.request().method() === 'POST'),
    page.getByRole('button', { name: /Dupliquer|Duplicate/ }).first().click(),
  ])

  expect(dup.status(), 'duplicate created').toBeLessThan(300)

  const dupJson = await dup.json()
  const tplId = dupJson.id ?? dupJson.data?.id ?? dupJson.template?.id

  expect(tplId, 'duplicated template id').toBeTruthy()

  // MF-5 : the copy opens full page in the ONE Core document editor (no drawer)
  await expect(page).toHaveURL(new RegExp(`/company/documents/templates/contract/${tplId}$`), { timeout: 15000 })
  await page.locator('[data-test="doc-template-name"]').fill('CDI WYSIWYG E2E')

  const editor = page.locator('[data-test="doc-editor-body"] .ProseMirror')

  await expect(editor).toBeVisible({ timeout: 10000 })
  await editor.click()
  await page.keyboard.type('Clause ajoutee. ')

  // a field is inserted at the cursor, shown by its name (never a technical token)
  await page.locator('[data-test="doc-editor-fields"] .lz-doc__field-btn').first().click()
  await expect(editor.locator('.lz-doc-field').first()).toBeVisible()
  await expect(editor).not.toContainText('{{')
  await expect(page.locator('[data-test="doc-template-state"]')).toContainText(/Enregistré|Saved/, { timeout: 15000 })
  await page.screenshot({ path: `${SCRATCH}/contract-editor.png`, fullPage: false })

  // faithful PDF preview, beside the sheet
  await page.locator('[data-test="doc-template-preview"]').click()
  await expect(page.locator('[data-test="doc-template-preview-frame"]')).toBeVisible({ timeout: 20000 })

  await page.locator('[data-test="doc-template-publish"]').click()
  await expect(page.locator('[data-test="doc-template-new-version"]')).toBeVisible({ timeout: 15000 })
  await page.goto('/company/documents/templates', { waitUntil: 'networkidle' })

  // Persistance.
  await page.reload({ waitUntil: 'networkidle' })
  await expect(page.getByText('CDI WYSIWYG E2E').first()).toBeVisible({ timeout: 8000 })
  expect(errors, `JS errors: ${errors.join(' | ')}`).toHaveLength(0)
})

test('full generation from the employee file: default pre-selected → faithful PDF preview → real generate → download valid PDF', async ({ page }) => {
  const errors = []

  page.on('pageerror', e => errors.push(e.message))

  await loginCompany(page, 'owner@leezr.test')

  // ADR-826 : la fiche salarié est la fiche unifiée (ADR-768) ; la génération passe par son menu Actions.
  await page.goto('/company/workforce/employees', { waitUntil: 'networkidle' })

  // ADR-858 (L5) — a row of the people directory opens the person PREVIEW ; the full file is one click further
  await page.locator('.v-data-table tbody tr').first().click()
  await page.locator('[data-test="person-preview-open"]').click()
  await expect(page).toHaveURL(/\/company\/people\/employee-\d+/, { timeout: 15000 })

  await page.locator('[data-test="person-actions-menu"]').click()
  await page.locator('[data-test="person-action-generate-contract"]').click()

  const dialog = page.getByRole('dialog')

  await expect(dialog.getByText(/Générer un contrat|Generate a contract/)).toBeVisible({ timeout: 6000 })

  // Le modèle PAR DÉFAUT est présélectionné → pas d'interaction select ; Générer est actif.
  await page.waitForTimeout(1500)

  const genBtn = dialog.getByRole('button', { name: /^Générer$|^Generate$/ })

  await expect(genBtn).toBeEnabled({ timeout: 8000 })
  await page.screenshot({ path: `${SCRATCH}/contract-generate.png`, fullPage: false })

  // Génération réelle (PDF + archivage) → réponse serveur (toast). (L'aperçu PDF fidèle est exercé
  // dans le test « library » via l'ouverture d'un vrai PDF.)
  const [genResp] = await Promise.all([
    page.waitForResponse(r => r.url().includes('/workforce/contract/generate') && r.request().method() === 'POST', { timeout: 20000 }),
    genBtn.click(),
  ])
  const generated = await genResp.json()
  const generatedId = generated?.id ?? generated?.data?.id
  await expect(page.locator('.v-snackbar, [role="alert"]').first()).toBeVisible({ timeout: 15000 })

  // Téléchargement d'un contrat via la route sécurisée → PDF VALIDE (fichier réel).
  // ADR-826 : les documents générés vivent dans l'espace Documents › Collaborateurs › Documents générés (ADR-766/822)
  await page.goto('/company/documents/people', { waitUntil: 'networkidle' })
  await page.locator('[data-test="documents-people-generated-switch"]').click()
  await page.waitForTimeout(1500)

  // the document this test generated (never « the first row » : a recipe clone may hold older rows whose file is not
  // in its isolated storage)
  expect(generatedId, 'the generation returned the document id').toBeTruthy()
  const dlBtn = page.locator(`[data-test="generated-doc-download-${generatedId}"]`)

  await expect(dlBtn).toBeVisible({ timeout: 8000 })

  const [download] = await Promise.all([
    page.waitForEvent('download', { timeout: 12000 }),
    dlBtn.click(),
  ])

  const path = `${SCRATCH}/contract-downloaded.pdf`

  await download.saveAs(path)
  expect(fs.readFileSync(path).subarray(0, 4).toString()).toBe('%PDF')
  expect(errors, `JS errors: ${errors.join(' | ')}`).toHaveLength(0)
})

test('contract library responsive and dark-mode clean', async ({ page }) => {
  await loginCompany(page, 'owner@leezr.test')
  await page.goto('/company/workforce/contract/templates', { waitUntil: 'networkidle' })
  await expect(page.locator('tbody tr').first()).toBeVisible({ timeout: 10000 })
  await page.setViewportSize({ width: 390, height: 844 })
  await page.waitForTimeout(400)
  expect(await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 2)).toBeFalsy()
  await page.evaluate(() => document.documentElement.classList.add('v-theme--dark'))
  await page.waitForTimeout(200)
  expect(await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 2)).toBeFalsy()
})
