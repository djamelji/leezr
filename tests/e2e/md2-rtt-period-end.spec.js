// M-D.2 recipe — the end of the RTT period, in a browser, on a recipe clone only (fictitious data, nothing applied).
// Precondition : the RTT type is configured (F02) and has balances in the year previewed. HR opens the type : no end of
// period is stated (nothing carried nor lost at closing) ; stating it without a figure is refused before anything is
// sent ; once stated (fictitious : 2 days carried until March), the closing PREVIEW shows the RTT rows « per your
// agreement ». The closing itself is never applied from the browser.
import { expect, test } from '@playwright/test'
import { loginCompany } from './helpers.js'

const DB = process.env.E2E_DB_DATABASE

test.skip(!DB || !/^leezr_(audit|clone|recipe)/.test(DB) || !process.env.E2E_MD2_RTT, 'needs a marked recipe clone and the M-D.2 RTT precondition')

const SHOTS = 'docs/bmad/final-recipe'

test('M-D.2 : the RTT end of period is the company\'s statement, previewed per its agreement', async ({ page }) => {
  test.setTimeout(150000)
  await loginCompany(page, 'owner@leezr.test')
  await page.goto('/company/workforce/leave/config', { waitUntil: 'load' })
  await page.waitForLoadState('networkidle')
  const row = page.locator('tr', { hasText: /RTT/ }).first()
  await row.getByRole('button', { name: /Modifier|Edit/ }).first().click()
  const drawer = page.locator('.v-navigation-drawer--active').last()
  const block = drawer.locator('[data-test="period-end"]')
  await block.scrollIntoViewIfNeeded()
  await expect(block.locator('[data-test="period-end-to_decide"]')).toContainText('rien n\'est reporté ni perdu')

  await block.locator('[data-test="period-end-stated"] input').check()
  let sent = 0
  const count = r => { if (/\/workforce\/leaves\/types\/\d+$/.test(r.url()) && r.method() === 'PUT') sent++ }
  page.on('request', count)
  await drawer.locator('button[type="submit"]').click()
  await expect(block.locator('[data-test="period-end-carry"]')).toContainText('Indiquez le nombre de jours reportés')
  expect(sent, 'nothing sent without the figure').toBe(0)
  page.off('request', count)

  await block.locator('[data-test="period-end-carry"] input').fill('2')
  await block.locator('[data-test="period-end-deadline"]').click()
  await page.getByRole('option', { name: /mars/i }).first().click()
  await page.waitForTimeout(400)
  await block.scrollIntoViewIfNeeded()
  await page.screenshot({ path: `${SHOTS}/md2-rtt-period-end.png` })
  const saved = page.waitForResponse(r => /\/workforce\/leaves\/types\/\d+$/.test(r.url()) && r.request().method() === 'PUT')
  await drawer.locator('button[type="submit"]').click()
  const res = await saved
  expect(res.status(), await res.text()).toBe(200)

  // reopened : the statement is recorded
  await page.waitForLoadState('networkidle')
  await row.getByRole('button', { name: /Modifier|Edit/ }).first().click()
  await expect(page.locator('.v-navigation-drawer--active').last().locator('[data-test="period-end-decided"]')).toBeVisible()
  await page.keyboard.press('Escape')

  // the closing PREVIEW : RTT rows follow the company's agreement (nothing is applied)
  await page.goto('/company/workforce/leave/balances', { waitUntil: 'load' })
  await page.waitForLoadState('networkidle')
  const preview = page.locator('[data-test="leave-closing-preview"]')
  await preview.scrollIntoViewIfNeeded()
  await expect(preview.locator('[data-test="closing-basis-rtt"]').first()).toContainText('selon votre accord')
  await page.screenshot({ path: `${SHOTS}/md2-rtt-closing-preview.png` })
})
