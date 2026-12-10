// ADR-962.79 (D4) — the employee file : declare a professional incident, examine it (established, motivated), the fact
// appears in the registry with « regulatory check unavailable » (no validated Market rule). Fictitious data on a clone.
import { expect, test } from '@playwright/test'
import { loginCompany } from './helpers.js'

const DB = process.env.E2E_DB_DATABASE
const EMPLOYEE = process.env.E2E_INCIDENT_EMPLOYEE

test.skip(!DB || !/^leezr_(audit|clone|recipe)/.test(DB) || !EMPLOYEE, 'needs a marked recipe clone and an employee who is not the logged-in owner')

test('employee file : declare, examine, registry', async ({ page }) => {
  await loginCompany(page)
  await page.goto(`/company/people/employee-${EMPLOYEE}/profile`, { waitUntil: 'load' })
  await page.waitForLoadState('networkidle')
  const section = page.locator('[data-test="person-work-incidents"]')
  await section.scrollIntoViewIfNeeded({ timeout: 15000 })
  await section.locator('[data-test="wi-declare"]').click()

  const drawer = page.locator('[data-test="work-incident-declare-drawer"]')
  await expect(drawer).toBeVisible()
  await drawer.locator('[data-test="wi-send"]').click() // errors only after a send attempt
  await expect(drawer.getByText(/obligatoire|required/i).first()).toBeVisible()
  await drawer.locator('[data-test="wi-category"]').click()
  await page.getByRole('option', { name: /Sécurité|Safety/ }).click()
  await drawer.locator('[data-test="wi-title"] input').fill('Recette : chariot sans ceinture')
  await drawer.locator('[data-test="wi-description"] textarea').first().fill('Recette fictive : vu par le chef de quai.')
  await drawer.locator('[data-test="wi-employee-summary"] textarea').first().fill('Recette fictive : conduite du chariot sans ceinture.')
  await drawer.locator('[data-test="wi-witnesses"] textarea').first().fill('Témoin fictif')
  await expect(drawer.getByText(/Ce champ est obligatoire|This field is required/)).toHaveCount(0) // errors leave once corrected
  await drawer.screenshot({ path: 'docs/bmad/ui962-h5/adr96279-declare.png' })
  await drawer.locator('[data-test="wi-send"]').click()
  await expect(drawer).not.toHaveClass(/v-navigation-drawer--active/, { timeout: 15000 })

  const row = section.locator('[data-test^="wi-row-"]').first()
  await expect(row).toBeVisible({ timeout: 15000 })
  await row.locator('[data-test^="wi-open-"]').click()
  const detail = page.locator('[data-test="work-incident-drawer"]')
  await expect(detail.locator('[data-test="wi-no-observation"]')).toBeVisible()
  await detail.locator('[data-test="wi-outcome"]').click()
  await page.getByRole('option', { name: /Fait établi|Established fact/ }).click()
  await detail.locator('[data-test="wi-reason"] textarea').first().fill('Recette fictive : fait reconnu.')
  await detail.locator('[data-test="wi-qualify"]').click()
  await expect(detail.locator('[data-test="wi-status"]')).toContainText(/établi|Established/i, { timeout: 15000 })
  await detail.screenshot({ path: 'docs/bmad/ui962-h5/adr96279-examined.png' })
  await page.mouse.click(20, 400) // outside the drawer
  await expect(detail).not.toHaveClass(/v-navigation-drawer--active/, { timeout: 15000 })

  const fact = section.locator('[data-test^="wi-fact-regulatory-"]').first()
  await expect(fact).toContainText(/non disponible|unavailable/i, { timeout: 15000 })
  await section.screenshot({ path: 'docs/bmad/ui962-h5/adr96279-registry.png' })
})
