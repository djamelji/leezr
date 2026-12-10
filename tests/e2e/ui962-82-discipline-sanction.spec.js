// ADR-962.82 (D5b1) — a written warning on the simplified path, in a browser, on a recipe clone (rules validated on the
// CLONE only for the recipe, removed afterwards ; fictitious data) : the scale, a case from the registry, the decision,
// pronounced AND notified together with the letter (errors only after an attempt), the facts sanctioned ; then the
// employee sees the notified sanction and opens the letter — never the internal decision text.
import { expect, test } from '@playwright/test'
import { loginCompany } from './helpers.js'

const DB = process.env.E2E_DB_DATABASE
const EMPLOYEE = process.env.E2E_INCIDENT_EMPLOYEE
const EMPLOYEE_EMAIL = process.env.E2E_INCIDENT_EMPLOYEE_EMAIL

test.skip(!DB || !/^leezr_(audit|clone|recipe)/.test(DB) || !EMPLOYEE || !EMPLOYEE_EMAIL, 'needs a marked recipe clone and an employee account')

const SHOTS = 'docs/bmad/ui962-h5'
const PDF = { name: 'avertissement.pdf', mimeType: 'application/pdf', buffer: Buffer.from('%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n') }

test('written warning : decided, pronounced and notified together, cancelled, read by the employee', async ({ page, browser }) => {
  await loginCompany(page)

  // the scale
  await page.goto('/company/workforce/discipline/settings', { waitUntil: 'load' })
  const settings = page.locator('[data-test="discipline-settings"]')
  await settings.locator('[data-test="discipline-scale-enable-written_warning"] input').check()
  await settings.locator('[data-test="discipline-settings-save"]').click()
  await expect(settings.locator('[data-test="discipline-scale-state"]')).toContainText(/confirmée|confirmed/i, { timeout: 15000 })

  // an established incident, then a case on the simplified path
  await page.goto(`/company/people/employee-${EMPLOYEE}/profile`, { waitUntil: 'load' })
  await page.waitForLoadState('networkidle')
  const section = page.locator('[data-test="person-work-incidents"]')
  await section.scrollIntoViewIfNeeded({ timeout: 15000 })
  await section.locator('[data-test="wi-declare"]').click()
  const drawer = page.locator('[data-test="work-incident-declare-drawer"]')
  await drawer.locator('[data-test="wi-category"]').click()
  await page.getByRole('option', { name: /Sécurité|Safety/ }).click()
  await drawer.locator('[data-test="wi-title"] input').fill('Recette D5b : gilet absent')
  await drawer.locator('[data-test="wi-description"] textarea').first().fill('Recette fictive.')
  await drawer.locator('[data-test="wi-employee-summary"] textarea').first().fill('Recette : gilet haute visibilité non porté.')
  await drawer.locator('[data-test="wi-send"]').click()
  await expect(drawer).not.toHaveClass(/v-navigation-drawer--active/, { timeout: 15000 })
  await section.locator('[data-test^="wi-row-"]').first().locator('[data-test^="wi-open-"]').click()
  const detail = page.locator('[data-test="work-incident-drawer"]')
  await detail.locator('[data-test="wi-outcome"]').click()
  await page.getByRole('option', { name: /Fait établi|Established fact/ }).click()
  await detail.locator('[data-test="wi-reason"] textarea').first().fill('Recette : fait reconnu.')
  await detail.locator('[data-test="wi-qualify"]').click()
  await expect(detail.locator('[data-test="wi-status"]')).toContainText(/établi|Established/i, { timeout: 15000 })
  await page.mouse.click(20, 400)
  await expect(detail).not.toHaveClass(/v-navigation-drawer--active/, { timeout: 15000 })
  await page.waitForTimeout(400)
  await section.locator('[data-test^="wi-fact-select-"] input').first().check()
  await section.locator('[data-test="wi-open-case"]').click()
  const open = page.locator('[data-test="discipline-case-open-drawer"]')
  await open.locator('[data-test="dc-planned"]').click()
  await page.getByRole('option', { name: /Avertissement|Warning/ }).click()
  await open.locator('[data-test="dc-path"]').click()
  await page.getByRole('option', { name: /Simplifié|Simplified/ }).click()
  await open.locator('[data-test="dc-summary"] textarea').first().fill('Recette : manquement isolé.')
  await open.locator('[data-test="dc-open-send"]').click()

  // the decision, then pronounced and notified together
  const c = page.locator('[data-test="discipline-case-drawer"]')
  await expect(c.locator('[data-test="dc-status"]')).toBeVisible({ timeout: 15000 })
  await c.locator('[data-test="dc-action-decide"]').click()
  await c.locator('[data-test="dc-decision-text"] textarea').first().fill('Recette INTERNE : avertissement pour défaut de port du gilet.')
  await c.locator('[data-test="dc-send"]').click()
  await expect(c.locator('[data-test="dc-readiness"]')).toBeVisible({ timeout: 15000 })
  await c.locator('[data-test="dc-action-pronounce"]').click()
  await c.locator('[data-test="dc-send"]').click() // the letter is missing : said after the attempt
  await expect(c.getByText(/obligatoire|required/i).first()).toBeVisible()
  await c.locator('[data-test="dc-letter"] input[type="file"]').setInputFiles(PDF)
  await expect(c.getByText(/Ce champ est obligatoire|This field is required/)).toHaveCount(0)
  await c.screenshot({ path: `${SHOTS}/adr96282-pronounce.png` })

  // ADR-962.83 — rather than an uploaded file : the letter prepared from the model (preview, then generated)
  await c.getByRole('button', { name: 'Annuler', exact: true }).click()
  await c.locator('[data-test="dc-action-prepareLetter"]').click()
  await c.locator('[data-test="dc-letter-motivation"] textarea').first().fill('Recette : le port du gilet est obligatoire sur le quai.')
  await c.locator('[data-test="dc-letter-place"] input').fill('Lyon')
  await c.locator('[data-test="dc-letter-signatory-name"] input').fill('Recette RH')
  await c.locator('[data-test="dc-letter-signatory-title"] input').fill('Responsable RH')
  await c.locator('[data-test="dc-letter-preview"]').click()
  const frame = page.locator('[data-test="dc-letter-frame"]')
  await expect(frame).toBeVisible({ timeout: 15000 })
  await expect(page.frameLocator('[data-test="dc-letter-frame"]').locator('body')).toContainText('gilet haute visibilité')
  await expect(page.frameLocator('[data-test="dc-letter-frame"]').locator('body')).not.toContainText('INTERNE')
  await page.waitForTimeout(400)
  await page.screenshot({ path: `${SHOTS}/adr96283-letter-preview.png` })
  await page.keyboard.press('Escape')
  await expect(frame).toHaveCount(0)
  await c.locator('[data-test="dc-send"]').click()
  await expect(c.locator('[data-test="dc-doc-prepared_letter"]')).toBeVisible({ timeout: 20000 })
  await c.locator('[data-test="dc-action-pronounce"]').click()
  await expect(c.locator('[data-test="dc-use-prepared"] input')).toBeChecked()
  await expect(c.locator('[data-test="dc-letter"]')).toHaveCount(0)
  await c.locator('[data-test="dc-send"]').click()
  await expect(c.locator('[data-test="dc-sanction"]')).toContainText(/Notifiée|Notified/, { timeout: 15000 })
  await expect(c.locator('[data-test="dc-doc-letter"]')).toBeVisible()
  await c.screenshot({ path: `${SHOTS}/adr96282-sanction.png` })

  // ADR-962.83 — cancelled for a procedural defect : the reason is said after an attempt, then the facts are dismissed
  await c.locator('[data-test="dc-action-cancelSanction"]').click()
  await c.locator('[data-test="dc-send"]').click()
  await expect(c.getByText(/obligatoire|required/i).first()).toBeVisible()
  await c.locator('[data-test="dc-cancel-category"]').click()
  await page.getByRole('option', { name: /Vice de procédure|Procedural defect/ }).click()
  await c.locator('[data-test="dc-cancel-explanation"] textarea').first().fill('Recette INTERNE : annulation pour vice de procédure.')
  await c.screenshot({ path: `${SHOTS}/adr96283-cancel.png` })
  await c.locator('[data-test="dc-send"]').click()
  await expect(c.locator('[data-test="dc-cancelled"]')).toBeVisible({ timeout: 15000 })
  await expect(c.locator('[data-test="dc-sanction"]')).toContainText(/Annulée|Cancelled/)

  // the employee
  const ctx = await browser.newContext()
  const me = await ctx.newPage()
  await loginCompany(me, EMPLOYEE_EMAIL)
  await me.goto('/company/my-space/today', { waitUntil: 'load' })
  await me.waitForLoadState('networkidle')
  const mine = me.locator('[data-test="me-discipline"]')
  await mine.scrollIntoViewIfNeeded({ timeout: 15000 })
  await expect(mine).toContainText(/Avertissement|Warning/)
  await expect(me.getByText(/INTERNE/)).toHaveCount(0) // never the internal decision text
  await expect(mine.locator('[data-test^="me-sanction-letter-"]')).toBeVisible()
  await expect(mine.locator('[data-test^="me-sanction-cancelled-"]')).toBeVisible()
  await mine.screenshot({ path: `${SHOTS}/adr96282-employee.png` })
  await ctx.close()
})
