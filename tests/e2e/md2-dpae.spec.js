// M-D.2 recipe — the DPAE as a manual formality of the hiring file, in a browser, on a recipe clone only (fictitious
// person, fictitious acknowledgement : nothing is transmitted anywhere). HR sees « no DPAE recorded » (the payroll is not
// blocked) ; nothing is sent without a date and a proof ; once recorded, the statement shows its date, reference and
// author ; a correction asks for its reason.
import { expect, test } from '@playwright/test'
import { loginCompany } from './helpers.js'

const DB = process.env.E2E_DB_DATABASE
const FILE = process.env.E2E_MD2_HIRING_FILE

test.skip(!DB || !/^leezr_(audit|clone|recipe)/.test(DB) || !FILE, 'needs a marked recipe clone and a hiring file (E2E_MD2_HIRING_FILE)')

const SHOTS = 'docs/bmad/final-recipe'

test('M-D.2 : the DPAE is recorded with its proof, never transmitted, corrections explained', async ({ page }) => {
  test.setTimeout(150000)
  await loginCompany(page, 'owner@leezr.test')
  await page.goto(`/company/workforce/hiring/${FILE}`, { waitUntil: 'load' })
  await page.waitForLoadState('networkidle')
  const card = page.locator('[data-test="hiring-dpae"]')
  await card.scrollIntoViewIfNeeded()
  await expect(card.locator('[data-test="hiring-dpae-to-do"]')).toContainText('ne bloque pas la paie')
  await expect(card).toContainText('Leezr ne la transmet pas')
  await page.screenshot({ path: `${SHOTS}/md2-dpae-to-do.png` })

  await card.locator('[data-test="hiring-dpae-open"]').click()
  const dialog = page.locator('.v-overlay--active').last()
  let sent = 0
  const count = r => { if (/\/dpae$/.test(r.url()) && r.method() === 'POST') sent++ }
  page.on('request', count)
  await dialog.locator('[data-test="hiring-dpae-submit"]').click()
  await expect(dialog.locator('.v-messages__message').first()).toBeVisible()
  expect(sent, 'nothing sent without date and proof').toBe(0)
  page.off('request', count)

  await dialog.locator('[data-test="hiring-dpae-date"] input').first().evaluate(el => el._flatpickr.setDate('2026-11-18', true))
  await dialog.locator('[data-test="hiring-dpae-reference"] input').fill('DPAE-FICTIVE-E2E')
  await dialog.locator('[data-test="hiring-dpae-proof"] input[type="file"]').setInputFiles({ name: 'accuse-fictif.pdf', mimeType: 'application/pdf',
    buffer: Buffer.from('%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n') })
  await page.waitForTimeout(300)
  await page.screenshot({ path: `${SHOTS}/md2-dpae-dialog.png` })
  const saved = page.waitForResponse(r => /\/dpae$/.test(r.url()) && r.request().method() === 'POST')
  await dialog.locator('[data-test="hiring-dpae-submit"]').click()
  const res = await saved
  expect(res.status(), await res.text()).toBe(200)

  await expect(card.locator('[data-test="hiring-dpae-recorded"]')).toContainText('DPAE-FICTIVE-E2E')
  await expect(card.locator('[data-test="hiring-dpae-recorded"]')).toContainText('18/11/2026')
  await card.scrollIntoViewIfNeeded()
  await page.waitForTimeout(300)
  await page.screenshot({ path: `${SHOTS}/md2-dpae-recorded.png` })

  // a correction asks for its reason (not sent here)
  await card.locator('[data-test="hiring-dpae-open"]').click()
  await expect(page.locator('.v-overlay--active').last().locator('[data-test="hiring-dpae-reason"]')).toBeVisible()
  await page.keyboard.press('Escape')
})
