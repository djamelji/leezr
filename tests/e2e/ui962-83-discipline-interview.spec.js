// ADR-962.83 — D5 recipe, interview path, in a browser, on a recipe clone (fictitious data ; rules validated on the CLONE
// only, removed afterwards). Dates are typed : the clone server runs a simulated clock (2027-01-20).
//   blame decided after a convocation PREPARED from the model (same interview date), the interview held, the decision,
//   the sanction letter prepared then used, pronounced, notified by registered letter, the receipt recorded ;
//   the employee reads his convocation and the sanction letter — desktop and mobile.
import { expect, test } from '@playwright/test'
import { loginCompany } from './helpers.js'

const DB = process.env.E2E_DB_DATABASE
const EMPLOYEE = process.env.E2E_INCIDENT_EMPLOYEE
const EMPLOYEE_EMAIL = process.env.E2E_INCIDENT_EMPLOYEE_EMAIL

test.skip(!DB || !/^leezr_(audit|clone|recipe)/.test(DB) || !EMPLOYEE || !EMPLOYEE_EMAIL, 'needs a marked recipe clone and an employee account')

const SHOTS = 'docs/bmad/ui962-h5'

async function pick(page, field, option) {
  await field.click()
  await page.getByRole('option', { name: option }).click()
}

test('blame on the interview path : prepared convocation, interview, prepared letter, pronounced, notified, received', async ({ page, browser }) => {
  test.setTimeout(120000)
  await loginCompany(page)

  // the scale : blame enabled
  await page.goto('/company/workforce/discipline/settings', { waitUntil: 'load' })
  const settings = page.locator('[data-test="discipline-settings"]')
  await settings.locator('[data-test="discipline-scale-enable-blame"] input').check()
  await settings.locator('[data-test="discipline-settings-save"]').click()
  await expect(settings.locator('[data-test="discipline-scale-state"]')).toContainText(/confirmée|confirmed/i, { timeout: 15000 })

  // an established incident, a case on the interview path
  await page.goto(`/company/people/employee-${EMPLOYEE}/profile`, { waitUntil: 'load' })
  await page.waitForLoadState('networkidle')
  const section = page.locator('[data-test="person-work-incidents"]')
  await section.scrollIntoViewIfNeeded({ timeout: 15000 })
  await section.locator('[data-test="wi-declare"]').click()
  const drawer = page.locator('[data-test="work-incident-declare-drawer"]')
  await pick(page, drawer.locator('[data-test="wi-category"]'), /Sécurité|Safety/)
  await drawer.locator('[data-test="wi-title"] input').fill('Recette D5 entretien : zone interdite')
  await drawer.locator('[data-test="wi-description"] textarea').first().fill('Recette fictive interne.')
  await drawer.locator('[data-test="wi-employee-summary"] textarea').first().fill('Recette : accès à une zone interdite sans habilitation.')
  await drawer.locator('[data-test="wi-send"]').click()
  await expect(drawer).not.toHaveClass(/v-navigation-drawer--active/, { timeout: 15000 })
  await section.locator('[data-test^="wi-row-"]').first().locator('[data-test^="wi-open-"]').click()
  const detail = page.locator('[data-test="work-incident-drawer"]')
  await pick(page, detail.locator('[data-test="wi-outcome"]'), /Fait établi|Established fact/)
  await detail.locator('[data-test="wi-reason"] textarea').first().fill('Recette : fait reconnu.')
  await detail.locator('[data-test="wi-qualify"]').click()
  await expect(detail.locator('[data-test="wi-status"]')).toContainText(/établi|Established/i, { timeout: 15000 })
  await page.mouse.click(20, 400)
  await expect(detail).not.toHaveClass(/v-navigation-drawer--active/, { timeout: 15000 })
  await page.waitForTimeout(400)
  await section.locator('[data-test^="wi-fact-select-"] input').first().check()
  await section.locator('[data-test="wi-open-case"]').click()
  const open = page.locator('[data-test="discipline-case-open-drawer"]')
  await pick(page, open.locator('[data-test="dc-planned"]'), /Blâme|Blame/)
  await pick(page, open.locator('[data-test="dc-path"]'), /Avec entretien|With interview/)
  await open.locator('[data-test="dc-summary"] textarea').first().fill('Recette : manquement à la sécurité.')
  await open.locator('[data-test="dc-open-send"]').click()

  const c = page.locator('[data-test="discipline-case-drawer"]')
  const send = () => c.locator('[data-test="dc-send"]').click()
  await expect(c.locator('[data-test="dc-status"]')).toBeVisible({ timeout: 15000 })

  // the convocation, prepared from the model
  await c.locator('[data-test="dc-action-prepareLetter"]').click()
  await c.locator('[data-test="dc-letter-interview-on"] input').fill('2027-01-15')
  await c.locator('[data-test="dc-letter-interview-time"] input').fill('10:00')
  await c.locator('[data-test="dc-letter-interview-place"] input').fill('Salle de réunion du dépôt')
  await c.locator('[data-test="dc-letter-place"] input').fill('Lyon')
  await c.locator('[data-test="dc-letter-signatory-name"] input').fill('Recette RH')
  await c.locator('[data-test="dc-letter-signatory-title"] input').fill('Responsable RH')
  await send()
  await expect(c.locator('[data-test="dc-doc-prepared_letter"]')).toBeVisible({ timeout: 20000 })
  await c.locator('[data-test="dc-action-convoke"]').click()
  await c.locator('[data-test="dc-sent-on"] input').fill('2027-01-12')
  await pick(page, c.locator('[data-test="dc-mode"]'), /recommandée|Registered/)
  await c.locator('[data-test="dc-interview-on"] input').fill('2027-01-15')
  await expect(c.locator('[data-test="dc-use-prepared"] input')).toBeChecked()
  await send()
  await expect(c.locator('[data-test="dc-doc-convocation_letter"]')).toBeVisible({ timeout: 15000 })

  // the interview, then the decision
  await c.locator('[data-test="dc-action-interview"]').click()
  await c.locator('[data-test="dc-held-on"] input').fill('2027-01-15')
  await c.locator('[data-test="dc-report"] textarea').first().fill('Recette : le salarié reconnaît les faits.')
  await send()
  await expect(c.locator('[data-test="dc-action-decide"]')).toBeEnabled({ timeout: 15000 })
  await c.locator('[data-test="dc-action-decide"]').click()
  await c.locator('[data-test="dc-decision-text"] textarea').first().fill('Recette INTERNE : blâme, second manquement de sécurité.')
  await send()
  await expect(c.locator('[data-test="dc-readiness"]')).toBeVisible({ timeout: 15000 })
  await expect(c.locator('[data-test="dc-action-prepareLetter"]')).toBeEnabled({ timeout: 15000 })

  // the sanction letter, prepared then used ; pronounced (the notification apart on this path)
  await c.locator('[data-test="dc-action-prepareLetter"]').click()
  await pick(page, c.locator('[data-test="dc-letter-purpose"]'), /Notification de la sanction|Notification of the sanction/)
  await c.locator('[data-test="dc-letter-motivation"] textarea').first().fill('Recette : l\'accès aux zones interdites met en danger le salarié et ses collègues.')
  await send()
  await expect(c.locator('[data-test="dc-doc-prepared_letter"]')).toHaveCount(2, { timeout: 20000 })
  await c.locator('[data-test="dc-action-pronounce"]').click()
  await c.locator('[data-test="dc-pronounced-on"] input').fill('2027-01-20')
  await send()
  await expect(c.locator('[data-test="dc-sanction"]')).toContainText(/Prononcée|Pronounced/, { timeout: 15000 })
  await c.locator('[data-test="dc-action-notify"]').click()
  await pick(page, c.locator('[data-test="dc-notify-mode"]'), /recommandée|Registered/)
  await c.locator('[data-test="dc-notify-sent-on"] input').fill('2027-01-20')
  await expect(c.locator('[data-test="dc-use-prepared"] input')).toBeChecked()
  await send()
  await expect(c.locator('[data-test="dc-sanction"]')).toContainText(/Notifiée|Notified/, { timeout: 15000 })
  await c.locator('[data-test="dc-action-receipt"]').click()
  await c.locator('[data-test="dc-received-on"] input').fill('2027-01-20')
  await send()
  await expect(c.locator('[data-test="dc-sanction"]')).toContainText(/Reçue|Received/, { timeout: 15000 })
  await page.waitForTimeout(500)
  await c.screenshot({ path: `${SHOTS}/adr96283-interview-desktop.png` })

  // the employee : desktop then mobile
  const ctx = await browser.newContext()
  const me = await ctx.newPage()
  await loginCompany(me, EMPLOYEE_EMAIL)
  await me.goto('/company/my-space/today', { waitUntil: 'load' })
  await me.waitForLoadState('networkidle')
  const mine = me.locator('[data-test="me-discipline"]')
  await mine.scrollIntoViewIfNeeded({ timeout: 15000 })
  await expect(mine.locator('[data-test^="me-convocation-letter-"]')).toBeVisible()
  await expect(mine.locator('[data-test^="me-sanction-letter-"]')).toBeVisible()
  await expect(me.getByText(/INTERNE/)).toHaveCount(0)
  await mine.screenshot({ path: `${SHOTS}/adr96283-employee-desktop.png` })
  await me.setViewportSize({ width: 390, height: 844 })
  await me.reload({ waitUntil: 'load' })
  await me.waitForLoadState('networkidle')
  await me.locator('[data-test="me-discipline"]').scrollIntoViewIfNeeded({ timeout: 15000 })
  await me.locator('[data-test="me-discipline"]').screenshot({ path: `${SHOTS}/adr96283-employee-mobile.png` })
  await ctx.close()

  // HR on mobile : the case drawer
  await page.setViewportSize({ width: 390, height: 844 })
  await page.waitForTimeout(500)
  await page.screenshot({ path: `${SHOTS}/adr96283-case-mobile.png` })
})
