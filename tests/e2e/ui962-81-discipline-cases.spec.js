// ADR-962.81 (D5a) — Discipline in a browser, on a recipe clone (fictitious data, removed afterwards).
// Stage « before » : the catalogue is not validated → the settings say so, nothing confirmable.
// Stage « after » (a catalogue validated on the CLONE only, for the recipe) : confirm the scale, open a case from the
// registry of an employee file (errors only after an attempt), convoke, record the interview, close without sanction.
import { expect, test } from '@playwright/test'
import { loginCompany } from './helpers.js'

const DB = process.env.E2E_DB_DATABASE
const EMPLOYEE = process.env.E2E_INCIDENT_EMPLOYEE
const STAGE = process.env.E2E_DISCIPLINE_STAGE

test.skip(!DB || !/^leezr_(audit|clone|recipe)/.test(DB) || !EMPLOYEE || !STAGE, 'needs a marked recipe clone, an employee and a stage')

const SHOTS = 'docs/bmad/ui962-h5'

async function settled(page) {
  await page.waitForTimeout(400) // a closing scrim fades out
}

test('discipline settings without a validated catalogue', async ({ page }) => {
  test.skip(STAGE !== 'before')
  await loginCompany(page)
  await page.goto('/company/workforce/discipline/settings', { waitUntil: 'load' })
  await expect(page.locator('[data-test="discipline-no-catalog"]')).toBeVisible({ timeout: 15000 })
  await expect(page.locator('[data-test="discipline-settings-save"]')).toHaveCount(0)
  await page.locator('[data-test="discipline-settings"]').screenshot({ path: `${SHOTS}/adr96281-no-catalog.png` })
})

test('scale, case from the registry, interview path, closed without sanction', async ({ page }) => {
  test.skip(STAGE !== 'after')
  await loginCompany(page)

  // 1. the scale
  await page.goto('/company/workforce/discipline/settings', { waitUntil: 'load' })
  const settings = page.locator('[data-test="discipline-settings"]')
  await expect(settings.locator('[data-test="discipline-scale-written_warning"]')).toBeVisible({ timeout: 15000 })
  await settings.locator('[data-test="discipline-settings-save"]').click() // nothing enabled : said after the attempt
  await expect(settings.locator('[data-test="discipline-settings-error"]')).toBeVisible()
  await settings.locator('[data-test="discipline-scale-enable-written_warning"] input').check()
  await expect(settings.locator('[data-test="discipline-settings-error"]')).toHaveCount(0) // leaves once corrected
  await settings.locator('[data-test="discipline-scale-enable-blame"] input').check()
  await settings.locator('[data-test="discipline-scale-blame"] input[type="text"]').fill('Blâme écrit')
  await settings.locator('[data-test="discipline-settings-save"]').click()
  await expect(settings.locator('[data-test="discipline-scale-state"]')).toContainText(/confirmée|confirmed/i, { timeout: 15000 })
  await settings.screenshot({ path: `${SHOTS}/adr96281-scale.png` })

  // 2. an established incident in the employee file
  await page.goto(`/company/people/employee-${EMPLOYEE}/profile`, { waitUntil: 'load' })
  await page.waitForLoadState('networkidle')
  const section = page.locator('[data-test="person-work-incidents"]')
  await section.scrollIntoViewIfNeeded({ timeout: 15000 })
  await section.locator('[data-test="wi-declare"]').click()
  const drawer = page.locator('[data-test="work-incident-declare-drawer"]')
  await drawer.locator('[data-test="wi-category"]').click()
  await page.getByRole('option', { name: /Sécurité|Safety/ }).click()
  await drawer.locator('[data-test="wi-title"] input').fill('Recette D5a : casque absent')
  await drawer.locator('[data-test="wi-description"] textarea').first().fill('Recette fictive.')
  await drawer.locator('[data-test="wi-employee-summary"] textarea').first().fill('Recette : casque non porté en zone de chargement.')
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
  await settled(page)

  // 3. open a case from the registry
  await section.locator('[data-test^="wi-fact-select-"] input').first().check()
  await section.locator('[data-test="wi-open-case"]').click()
  const open = page.locator('[data-test="discipline-case-open-drawer"]')
  await expect(open).toBeVisible()
  await open.locator('[data-test="dc-open-send"]').click() // errors only after an attempt
  await expect(open.getByText(/obligatoire|required/i).first()).toBeVisible()
  await open.locator('[data-test="dc-planned"]').click()
  await page.getByRole('option', { name: 'Blâme écrit' }).click()
  await open.locator('[data-test="dc-path"]').click()
  await page.getByRole('option', { name: /Avec entretien|With a prior interview/ }).click()
  await open.locator('[data-test="dc-summary"] textarea').first().fill('Recette : manquement à la sécurité.')
  await expect(open.getByText(/Ce champ est obligatoire|This field is required/)).toHaveCount(0)
  await open.screenshot({ path: `${SHOTS}/adr96281-open.png` })
  await open.locator('[data-test="dc-open-send"]').click()

  // 4. the case : convocation, interview, closed without sanction
  const c = page.locator('[data-test="discipline-case-drawer"]')
  await expect(c.locator('[data-test="dc-status"]')).toContainText(/préparation|preparation/i, { timeout: 15000 })
  await c.locator('[data-test="dc-action-convoke"]').click()
  const today = await c.locator('[data-test="dc-sent-on"] input').inputValue()
  await c.locator('[data-test="dc-interview-on"] input').fill(today)
  await c.locator('[data-test="dc-send"]').click()
  await expect(c.locator('[data-test="dc-action-interview"]')).toBeVisible({ timeout: 15000 })
  await expect(c.locator('[data-test="dc-action-abandon"]')).toHaveCount(0) // engaged : no more abandon
  await c.locator('[data-test="dc-action-interview"]').click()
  await c.locator('[data-test="dc-report"] textarea').first().fill('Recette : le salarié reconnaît les faits et s’engage.')
  await c.locator('[data-test="dc-send"]').click()
  await expect(c.locator('[data-test="dc-interview-held"]')).toBeVisible({ timeout: 15000 })
  await c.screenshot({ path: `${SHOTS}/adr96281-case.png` })
  await c.locator('[data-test="dc-action-close"]').click()
  await c.locator('[data-test="dc-reason"] textarea').first().fill('Recette : explications admises.')
  await c.locator('[data-test="dc-send"]').click()
  await expect(c.locator('[data-test="dc-status"]')).toContainText(/sans sanction|without sanction/i, { timeout: 15000 })

  // 5. the company list
  await page.goto('/company/workforce/discipline', { waitUntil: 'load' })
  await page.getByText(/^Clos$|^Closed$/).click()
  await expect(page.locator('[data-test="discipline-cases-table"]')).toContainText(/sans sanction|without sanction/i, { timeout: 15000 })
  await page.locator('[data-test="discipline-cases-table"]').screenshot({ path: `${SHOTS}/adr96281-list.png` })
})
