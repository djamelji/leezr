// ADR-962.74 (D1) — the employee file shows the person's presence incidents, read only, with the existing drawer.
import { expect, test } from '@playwright/test'
import { loginCompany } from './helpers.js'

const DB = process.env.E2E_DB_DATABASE
const EMPLOYEE = process.env.E2E_PRESENCE_EMPLOYEE

test.skip(!DB || !/^leezr_(audit|clone|recipe)/.test(DB) || !EMPLOYEE, 'needs a marked recipe clone and an employee with a presence incident')

test('employee file : presence incidents history', async ({ page }) => {
  await loginCompany(page)
  await page.goto(`/company/people/employee-${EMPLOYEE}/time`, { waitUntil: 'load' })
  await page.waitForLoadState('networkidle')
  const history = page.locator('[data-test="person-presence-history"]')
  await history.scrollIntoViewIfNeeded({ timeout: 15000 })
  await expect(history).toBeVisible()
  await page.locator('[data-test="person-presence-period"]').click()
  await page.getByRole('option', { name: /365/ }).click()
  await expect(page.getByRole('listbox')).toBeHidden()
  await expect(history.locator('[data-test^="person-presence-row-"]').first()).toBeVisible({ timeout: 15000 })
  await expect(history.locator('[data-test="person-presence-summary"]')).toBeVisible()
  await history.screenshot({ path: 'docs/bmad/ui962-h5/adr96274-presence-history.png' })
  await history.locator('[data-test^="person-presence-row-"]').first().getByRole('button').click()
  await expect(page.locator('.v-navigation-drawer--active').first()).toBeVisible()
})
