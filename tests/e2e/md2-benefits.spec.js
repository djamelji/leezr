// M-D.2 recipe — benefits entered by contract amendment, in a browser, on a recipe clone only (fictitious data).
// The manager opens a contract, chooses the « compensation » disposition, adds a benefit : nothing is proposed, an
// incomplete line is refused before anything is sent ; once every fact is stated, before → after shows it and the
// amendment is created (then cancelled with a reason : the recipe stays replayable).
import { test, expect } from '@playwright/test'
import { loginCompany } from './helpers.js'

test.use({ ignoreHTTPSErrors: true, timezoneId: 'Europe/Paris', locale: 'fr-FR' })

const DB = process.env.E2E_DB_DATABASE

test.skip(!DB || !/^leezr_(audit|clone|recipe)/.test(DB), 'needs a marked recipe clone')

const SHOTS = 'docs/bmad/final-recipe'
const inDays = n => { const d = new Date(); d.setDate(d.getDate() + n); return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}` }

async function pick(page, field, option) {
  await page.locator(`[data-test="${field}"]`).last().click()
  await page.getByRole('option', { name: option, exact: true }).first().click()
}

test('M-D.2 : a benefit is stated by the company, every fact, before anything is sent', async ({ page }) => {
  test.setTimeout(150000)
  await loginCompany(page, 'owner@leezr.test')
  await page.setViewportSize({ width: 1440, height: 1000 })
  await page.goto('/company/workforce/contracts', { waitUntil: 'networkidle' })
  await page.locator('tbody tr').filter({ hasText: /Actif/ }).first().click()
  const sheet = page.locator('[data-test="contract-sheet"]')
  await expect(sheet).toBeVisible()
  for (let i = 0; i < 5; i++) { // close any amendment still open on this contract (replayable)
    const c = sheet.locator('[data-test^="amendment-cancel-"]').first()
    if (!(await c.count())) break
    await c.click()
    await page.locator('[data-test="amendment-cancel-reason"] textarea').fill('Recette M-D.2 : remise à zéro')
    await page.locator('[data-test="amendment-cancel-confirm"]').click()
    await page.waitForTimeout(1200)
  }

  await sheet.locator('[data-test="amendment-new"]').click()
  await page.locator('[data-test="amendment-date"] input').fill(inDays(90)) // beyond the clone's simulated clock
  await page.locator('[data-test="amendment-disposition-compensation"]').click()
  await page.locator('[data-test="amendment-disposition-working_time"]').click() // off : a compensation amendment only
  await expect(page.locator('[data-test="amendment-hours"]')).toHaveCount(0)
  await page.locator('[data-test="amendment-benefits-edit"]').click()
  const line = page.locator('[data-test="amendment-benefit-0"]')
  await expect(line.locator('[data-test="benefit-label"] input')).toHaveValue('')
  await expect(line.locator('[data-test="benefit-is-cash"] input'), 'nothing proposed').toHaveAttribute('placeholder', 'À indiquer')
  await expect(line.locator('[data-test="benefit-is-cash"] .v-select__selection'), 'no value chosen').toHaveCount(0)
  await line.locator('[data-test="benefit-label"] input').fill('Véhicule de service (fictif)')
  await line.locator('[data-test="benefit-amount"] input').fill('150')

  let sent = 0
  const count = r => { if (/\/contracts\/\d+\/amendments$/.test(r.url()) && r.method() === 'POST') sent++ }
  page.on('request', count)
  await page.locator('[data-test="amendment-create"]').click()
  await expect(page.locator('[data-test="amendment-benefits-error"]')).toContainText('trois caractéristiques')
  expect(sent, 'an incomplete benefit is never sent').toBe(0)
  page.off('request', count)

  await pick(page, 'benefit-is-cash', 'En nature')
  await pick(page, 'benefit-subject', 'Oui')
  await pick(page, 'benefit-taxable', 'Oui')
  await expect(page.locator('[data-test="amendment-diff-benefits"]')).toContainText('Véhicule de service (fictif)')
  await expect(page.locator('[data-test="amendment-diff-benefits"]')).toContainText('En nature')
  await expect(page.locator('[data-test="amendment-benefits-error"]'), 'the error goes once every fact is stated').toHaveCount(0)
  await expect(page.locator('.v-overlay--active .v-list')).toHaveCount(0)
  await page.waitForTimeout(500) // the menu's closing transition
  await page.locator('[data-test="amendment-benefits"]').scrollIntoViewIfNeeded()
  await page.screenshot({ path: `${SHOTS}/md2-benefits-amendment.png` })
  const created = page.waitForResponse(r => /\/contracts\/\d+\/amendments$/.test(r.url()) && r.request().method() === 'POST')
  await page.locator('[data-test="amendment-create"]').click()
  const res = await created
  expect(res.status(), await res.text()).toBe(201)

  const cancel = sheet.locator('[data-test^="amendment-cancel-"]').first()
  await cancel.click()
  await page.locator('[data-test="amendment-cancel-reason"] textarea').fill('Recette M-D.2 (fictive)')
  const cancelled = page.waitForResponse(r => /\/amendments\/\d+\/cancel$/.test(r.url()))
  await page.locator('[data-test="amendment-cancel-confirm"]').click()
  expect((await cancelled).status()).toBe(200)
})
