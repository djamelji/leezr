// ADR-962.76 (D2) — the employee justifies a presence incident with an optional supporting document (antivirus-scanned).
import { expect, test } from '@playwright/test'
import { loginCompany } from './helpers.js'

const DB = process.env.E2E_DB_DATABASE
const INCIDENT = process.env.E2E_PRESENCE_INCIDENT

test.skip(!DB || !/^leezr_(audit|clone|recipe)/.test(DB) || !INCIDENT, 'needs a marked recipe clone and an open incident of the owner')

test('my space : justify a lateness with a document', async ({ page }) => {
  await loginCompany(page)
  await page.goto('/company/my-space/today', { waitUntil: 'load' })
  await page.waitForLoadState('networkidle')
  await page.locator(`[data-test="me-incident-justify-${INCIDENT}"]`).click({ timeout: 15000 })
  const drawer = page.locator('[data-test="me-justify-drawer"]')
  await expect(drawer).toBeVisible()
  await drawer.locator('[data-test="me-justify-text"] textarea').first().fill('Train supprimé, attestation jointe')
  await drawer.locator('[data-test="me-justify-document"] input[type="file"]').setInputFiles({ name: 'attestation.pdf', mimeType: 'application/pdf', buffer: Buffer.from('%PDF-1.4\n% recette\n') })
  await expect(drawer.getByText('Pas de document médical ici', { exact: false })).toBeVisible()
  await drawer.screenshot({ path: 'docs/bmad/ui962-h5/adr96276-justification-document.png' })
  await drawer.locator('[data-test="me-justify-send"]').click()
  await expect(page.locator(`[data-test="me-incident-justify-${INCIDENT}"]`)).toHaveCount(0, { timeout: 15000 })
})
