// ADR-962.79/80 (D4) — the employee side in a browser : the owner declares and establishes an incident about the
// employee ; the employee sees only the text meant for him (never the internal description nor the witnesses),
// answers with an observation and contests the recorded fact. Fictitious data on a clone (removed afterwards).
import { expect, test } from '@playwright/test'
import { loginCompany } from './helpers.js'

const DB = process.env.E2E_DB_DATABASE
const EMPLOYEE = process.env.E2E_INCIDENT_EMPLOYEE
const EMPLOYEE_EMAIL = process.env.E2E_INCIDENT_EMPLOYEE_EMAIL

test.skip(!DB || !/^leezr_(audit|clone|recipe)/.test(DB) || !EMPLOYEE || !EMPLOYEE_EMAIL, 'needs a marked recipe clone and an employee account')

test('employee side : told, observes, contests ; never the internal content', async ({ page, browser }) => {
  // 1. the owner declares and establishes
  await loginCompany(page)
  await page.goto(`/company/people/employee-${EMPLOYEE}/profile`, { waitUntil: 'load' })
  await page.waitForLoadState('networkidle')
  const section = page.locator('[data-test="person-work-incidents"]')
  await section.scrollIntoViewIfNeeded({ timeout: 15000 })
  await section.locator('[data-test="wi-declare"]').click()
  const drawer = page.locator('[data-test="work-incident-declare-drawer"]')
  await drawer.locator('[data-test="wi-category"]').click()
  await page.getByRole('option', { name: /Sécurité|Safety/ }).click()
  await drawer.locator('[data-test="wi-title"] input').fill('Recette salarié : badge prêté')
  await drawer.locator('[data-test="wi-description"] textarea').first().fill('Recette interne CONFIDENTIELLE')
  await drawer.locator('[data-test="wi-employee-summary"] textarea').first().fill('Recette : badge prêté à un tiers le 18/01.')
  await drawer.locator('[data-test="wi-witnesses"] textarea').first().fill('Témoin SECRET')
  await drawer.locator('[data-test="wi-send"]').click()
  await expect(drawer).not.toHaveClass(/v-navigation-drawer--active/, { timeout: 15000 })
  const row = section.locator('[data-test^="wi-row-"]').first()
  await row.locator('[data-test^="wi-open-"]').click()
  const detail = page.locator('[data-test="work-incident-drawer"]')
  await detail.locator('[data-test="wi-outcome"]').click()
  await page.getByRole('option', { name: /Fait établi|Established fact/ }).click()
  await detail.locator('[data-test="wi-reason"] textarea').first().fill('Recette : fait reconnu.')
  await detail.locator('[data-test="wi-qualify"]').click()
  await expect(detail.locator('[data-test="wi-status"]')).toContainText(/établi|Established/i, { timeout: 15000 })

  // 2. the employee, in his own session
  const ctx = await browser.newContext()
  const me = await ctx.newPage()
  await loginCompany(me, EMPLOYEE_EMAIL)
  await me.goto('/company/my-space/today', { waitUntil: 'load' })
  await me.waitForLoadState('networkidle')
  const mine = me.locator('[data-test="me-work-incidents"]')
  await mine.scrollIntoViewIfNeeded({ timeout: 15000 })
  await expect(mine).toContainText('badge prêté à un tiers')
  await expect(mine).toContainText('fait reconnu')
  await expect(me.getByText(/CONFIDENTIELLE|SECRET/)).toHaveCount(0) // never the internal description nor witnesses

  await mine.locator('[data-test^="me-wi-observe-"]').first().click()
  const md = me.locator('[data-test="me-wi-drawer"]')
  await md.locator('[data-test="me-wi-send"]').click() // errors only after an attempt
  await expect(md.getByText(/obligatoire|required/i).first()).toBeVisible()
  await md.locator('[data-test="me-wi-text"] textarea').first().fill('Recette : je l\'avais prêté à un collègue pour une urgence.')
  await expect(md.getByText(/Ce champ est obligatoire|This field is required/)).toHaveCount(0)
  await md.locator('[data-test="me-wi-send"]').click()
  await expect(md).not.toHaveClass(/v-navigation-drawer--active/, { timeout: 15000 })

  const contest = mine.locator('[data-test^="me-fact-contest-"]').first()
  await contest.click()
  await md.locator('[data-test="me-wi-text"] textarea').first().fill('Recette : je conteste, c\'était une urgence.')
  await md.locator('[data-test="me-wi-send"]').click()
  await expect(md).not.toHaveClass(/v-navigation-drawer--active/, { timeout: 15000 })
  await expect(mine.locator('[data-test^="me-fact-"]').first()).toContainText(/contestation|contest/i, { timeout: 15000 })
  await expect(me.locator('.v-navigation-drawer__scrim, .v-overlay__scrim')).toHaveCount(0, { timeout: 5000 }).catch(() => {})
  await me.waitForTimeout(400) // the closing scrim fades out
  await mine.screenshot({ path: 'docs/bmad/ui962-h5/adr96279-employee.png' })
  await ctx.close()
})
