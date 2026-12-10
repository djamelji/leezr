// ADR-962.84 (D6) — recipe in a browser, on a recipe clone (fictitious data ; rules validated on the CLONE only,
// removed afterwards). The clone server runs a simulated clock (2027-01-20) : dates are typed.
//   HR enables the automation, adds a rule (2 safety facts within 30 days, from today) after an impact preview ;
//   two established safety incidents → a PREPARATORY case opened automatically, nothing convoked nor decided.
import { expect, test } from '@playwright/test'
import { loginCompany } from './helpers.js'

const DB = process.env.E2E_DB_DATABASE
const EMPLOYEE = process.env.E2E_INCIDENT_EMPLOYEE

test.skip(!DB || !/^leezr_(audit|clone|recipe)/.test(DB) || !EMPLOYEE, 'needs a marked recipe clone')

const SHOTS = 'docs/bmad/ui962-h5'
const TODAY = '2027-01-20'

async function pick(page, field, option) {
  await field.click()
  await page.getByRole('option', { name: option }).click()
}

async function declare(page, title) {
  const section = page.locator('[data-test="person-work-incidents"]')
  await section.scrollIntoViewIfNeeded({ timeout: 15000 })
  await section.locator('[data-test="wi-declare"]').click()
  const drawer = page.locator('[data-test="work-incident-declare-drawer"]')
  await pick(page, drawer.locator('[data-test="wi-category"]'), /Sécurité|Safety/)
  await drawer.locator('[data-test="wi-occurred-on"] input').fill(TODAY)
  await drawer.locator('[data-test="wi-known-on"] input').fill(TODAY)
  await drawer.locator('[data-test="wi-title"] input').fill(title)
  await drawer.locator('[data-test="wi-description"] textarea').first().fill('Recette fictive interne.')
  await drawer.locator('[data-test="wi-employee-summary"] textarea').first().fill('Recette : équipement de sécurité non porté.')
  await drawer.locator('[data-test="wi-send"]').click()
  await expect(drawer).not.toHaveClass(/v-navigation-drawer--active/, { timeout: 15000 })
  await section.locator('[data-test^="wi-row-"]').filter({ hasText: title }).locator('[data-test^="wi-open-"]').click()
  const detail = page.locator('[data-test="work-incident-drawer"]')
  await pick(page, detail.locator('[data-test="wi-outcome"]'), /Fait établi|Established fact/)
  await detail.locator('[data-test="wi-reason"] textarea').first().fill('Recette : fait reconnu.')
  await detail.locator('[data-test="wi-qualify"]').click()
  await expect(detail.locator('[data-test="wi-status"]')).toContainText(/établi|Established/i, { timeout: 15000 })
  await page.mouse.click(20, 400)
  await expect(detail).not.toHaveClass(/v-navigation-drawer--active/, { timeout: 15000 })
  await page.waitForTimeout(400)
}

test('repeated facts open a preparatory case, nothing more', async ({ page }) => {
  test.setTimeout(120000)
  await loginCompany(page)

  // the scale, then the automation
  await page.goto('/company/workforce/discipline/settings', { waitUntil: 'load' })
  const settings = page.locator('[data-test="discipline-settings"]')
  await settings.locator('[data-test="discipline-scale-enable-written_warning"] input').check()
  await settings.locator('[data-test="discipline-settings-save"]').click()
  await expect(settings.locator('[data-test="discipline-scale-state"]')).toContainText(/confirmée|confirmed/i, { timeout: 15000 })
  await page.reload({ waitUntil: 'load' })
  const auto = page.locator('[data-test="discipline-automation"]')
  await auto.scrollIntoViewIfNeeded({ timeout: 15000 })
  await expect(auto.locator('[data-test="da-enabled"] input')).not.toBeChecked()
  await auto.locator('[data-test="da-add"]').click()
  await pick(page, auto.locator('[data-test="da-natures"]'), /Incident : Sécurité|Incident: Safety/)
  await page.keyboard.press('Escape')
  await auto.locator('[data-test="da-threshold"] input').fill('2')
  await auto.locator('[data-test="da-window"] input').fill('30')
  await auto.locator('[data-test="da-effective"] input').fill(TODAY)
  await auto.locator('[data-test="da-preview"]').click()
  await expect(auto.locator('[data-test="da-preview-result"]')).toContainText(/0 salarié|0 employee/, { timeout: 15000 })
  await auto.locator('[data-test="da-save"]').click()
  await expect(auto.locator('[data-test^="da-rule-"]')).toHaveCount(1, { timeout: 15000 })
  await auto.locator('[data-test="da-enabled"] input').check()
  await auto.locator('[data-test="da-save-switches"]').click()
  await expect(page.getByText(/Automatisation enregistrée|Automation saved/)).toBeVisible({ timeout: 15000 })
  await auto.screenshot({ path: `${SHOTS}/adr96284-settings-desktop.png` })

  // two established safety facts
  await page.goto(`/company/people/employee-${EMPLOYEE}/profile`, { waitUntil: 'load' })
  await page.waitForLoadState('networkidle')
  await declare(page, 'Recette D6 : casque absent (1)')
  await declare(page, 'Recette D6 : casque absent (2)')

  // the preparatory case, opened automatically
  await page.goto('/company/workforce/discipline', { waitUntil: 'load' })
  const table = page.locator('[data-test="discipline-cases-table"]')
  await expect(table.locator('tbody tr').first()).toBeVisible({ timeout: 15000 })
  await table.locator('tbody tr').first().click()
  const c = page.locator('[data-test="discipline-case-drawer"]')
  await expect(c.locator('[data-test="dc-automatic"]')).toContainText(/automatiquement|automatically/i, { timeout: 15000 })
  await expect(c.locator('[data-test="dc-status"]')).toBeVisible()
  await expect(c.getByText(/Convocation/).first()).toHaveCount(0)
  await page.waitForTimeout(500)
  await c.screenshot({ path: `${SHOTS}/adr96284-case-desktop.png` })
  await page.setViewportSize({ width: 390, height: 844 })
  await page.waitForTimeout(500)
  await page.screenshot({ path: `${SHOTS}/adr96284-case-mobile.png` })
})
