// M-D.2 recipe — an uncertain DSN transmission, in a browser, on a recipe clone only (fictitious data).
// Precondition (outside the browser) : a FICTITIOUS declaration of company 1, « filed » with Net-Entreprises (sandbox
// provenance, fictitious reference), with no answer in the follow-up delay (poll_timeout). Nothing is sent anywhere.
// In the browser : the page says the outcome is not established ; recording it without proof is impossible ; with a
// decision, an explanation and a proof, it is recorded, final, and the history shows it.
import { expect, test } from '@playwright/test'
import { loginCompany } from './helpers.js'

const DB = process.env.E2E_DB_DATABASE
const ID = process.env.E2E_MD2_DSN_ID

test.skip(!DB || !/^leezr_(audit|clone|recipe)/.test(DB) || !ID, 'needs a marked recipe clone and the M-D.2 precondition')

const SHOTS = 'docs/bmad/final-recipe'

test('M-D.2 : an uncertain DSN outcome is established only with a decision, an explanation and a proof', async ({ page }) => {
  test.setTimeout(120000)
  await loginCompany(page, 'owner@leezr.test')
  await page.goto(`/company/workforce/dsn/${ID}`, { waitUntil: 'load' })
  await page.waitForLoadState('networkidle')

  const card = page.locator('[data-test="dsn-returns-card"]')
  await expect(card.locator('[data-test="dsn-outcome-to-establish"]')).toBeVisible({ timeout: 15000 })
  await expect(card.locator('[data-test="dsn-return-poll_timeout"]')).toBeVisible()
  await expect(page.getByText('Sans réponse (issue non établie)').first(), 'no answer is not shown as a refusal').toBeVisible()
  await expect(page.locator('[data-test="dsn-no-answer"]')).toContainText('Ce n\'est pas un refus')
  await expect(page.locator('[data-testid="dsn-chain-card"]'), 'the chain does not call it a refusal either').not.toContainText('Motif du rejet')
  await card.scrollIntoViewIfNeeded()
  await page.screenshot({ path: `${SHOTS}/md2-dsn-outcome-to-establish.png` })

  await card.locator('[data-test="dsn-resolve-open"]').click()
  const dialog = page.locator('[data-test="dsn-resolve-dialog"]')
  await expect(dialog).toBeVisible()
  let sent = 0
  const count = r => { if (/\/workforce\/dsn\/\d+\/resolve$/.test(r.url())) sent++ }
  page.on('request', count)
  await dialog.locator('[data-test="dsn-resolve-submit"]').click()
  await expect(dialog).toContainText('Joignez la preuve.')
  await expect(dialog).toContainText('Choisissez ce que montre l\'organisme.')
  expect(sent, 'nothing sent without decision, explanation and proof').toBe(0)
  page.off('request', count)

  await dialog.getByLabel('Non reçue par l\'organisme').check({ force: true })
  await dialog.locator('[data-test="dsn-resolve-note"] textarea').fill('Recette fictive : aucun dépôt visible sur le portail pour cette période.')
  await dialog.locator('[data-test="dsn-resolve-proof"] input[type="file"]').setInputFiles({ name: 'capture-portail-fictive.png', mimeType: 'image/png',
    buffer: Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', 'base64') })
  await expect(dialog.locator('[data-test="dsn-resolve-proof"]')).toContainText('capture')
  await page.waitForTimeout(400) // the field's label transition
  await page.screenshot({ path: `${SHOTS}/md2-dsn-resolve-dialog.png` })
  const saved = page.waitForResponse(r => /\/workforce\/dsn\/\d+\/resolve$/.test(r.url()))
  await dialog.locator('[data-test="dsn-resolve-submit"]').click()
  expect((await saved).status()).toBe(200)

  await expect(dialog).toBeHidden()
  await expect(card.locator('[data-test="dsn-outcome-established"]')).toContainText('Un nouveau dépôt est possible')
  await expect(card.locator('[data-test="dsn-return-resolution"]')).toContainText('Preuve conservée')
  await expect(card.locator('[data-test="dsn-resolve-open"]'), 'a decision is final').toHaveCount(0)
  await card.scrollIntoViewIfNeeded()
  await page.screenshot({ path: `${SHOTS}/md2-dsn-outcome-established.png` })
})
