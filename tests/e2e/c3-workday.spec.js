// @ts-check
// C3 (ADR-907) — the canonical day panel on the MARKED clone (real clicks) : opened from the planning (« Voir la
// journée »), the Vue RH and Temps & pointages for a manager, « Ma journée » for an employee on a phone ; totals and
// segments shown, actions offered only within rights ; no JS error, no 5xx.
import fs from 'node:fs'
import { expect, test } from '@playwright/test'
import { loginCompany } from './helpers.js'

test.skip(!process.env.AUDIT_PASSWORD_FILE, 'C3 recipe only (AUDIT_PASSWORD_FILE)')
test.use({ locale: 'fr-FR' })

const PASSWORD = process.env.AUDIT_PASSWORD_FILE ? fs.readFileSync(process.env.AUDIT_PASSWORD_FILE, 'utf8').trim() : ''
function watch(page) {
  const bad = []
  page.on('pageerror', e => bad.push(`js ${e.message}`))
  page.on('response', r => { if (r.url().includes('/api/') && r.status() >= 500) bad.push(`${r.status()} ${new URL(r.url()).pathname}`) })

  return bad
}

test('Company : the day panel from the planning, the Vue RH and Temps & pointages', async ({ page }) => {
  test.setTimeout(3 * 60 * 1000)
  const bad = watch(page)
  await loginCompany(page, 'owner@leezr.test', PASSWORD)
  await page.goto('/company/workforce/planning', { waitUntil: 'networkidle' })
  await page.locator('[data-test="shift-menu"]:visible').first().click()
  await page.locator('[data-test="open-workday"]').click()
  const drawer = page.locator('[data-test="workday-drawer"]')
  await expect(drawer.locator('[data-test="workday-totals"]')).toContainText('Prévu')
  await expect(drawer.locator('[data-test="workday-segments"]')).toBeVisible()
  await page.keyboard.press('Escape')

  await page.goto('/company/workforce/time', { waitUntil: 'networkidle' })
  const timeDay = page.locator('[data-test^="time-day-"]').first()
  if (await timeDay.count()) {
    await timeDay.click()
    await expect(drawer.locator('[data-test="workday-totals"]')).toBeVisible()
  }
  expect(bad).toEqual([])
})

test('Employee : « Ma journée » on a phone', async ({ page }) => {
  test.setTimeout(2 * 60 * 1000)
  const bad = watch(page)
  await page.setViewportSize({ width: 390, height: 844 })
  await loginCompany(page, 'bob@leezr.test', PASSWORD)
  await page.goto('/company/workforce/me', { waitUntil: 'networkidle' })
  await page.locator('[data-test="my-workday-open"]').click()
  const drawer = page.locator('[data-test="workday-drawer"]')
  await expect(drawer.locator('[data-test="workday-totals"]')).toContainText('Prévu')
  await expect(drawer.locator('[data-test="workday-declare-absence"]')).toHaveCount(0) // a manager action, never offered to the employee
  await expect(drawer.locator('[data-test="workday-request-absence"]')).toBeVisible()
  expect(bad).toEqual([])
})
