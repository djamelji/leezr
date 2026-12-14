// M-D.2 recipe — proofs uploaded by the team (DPAE, DSN resolution) go through the antivirus pipeline, in a browser, on a
// recipe clone only (fictitious data, nothing transmitted). Two server configurations :
//  - E2E_SCANNER=none (the fail-closed default) : the upload is said unavailable and cannot be started ; a proof recorded
//    before the analysis is shown « not analysed », never downloadable, and a DSN decision resting on it is not retained ;
//  - E2E_SCANNER=simulated (DEV adapter) : a file the antivirus refuses is not kept, nothing is recorded ; a clean one is.
import { expect, test } from '@playwright/test'
import { loginCompany } from './helpers.js'

const DB = process.env.E2E_DB_DATABASE
const FILE = process.env.E2E_MD2_HIRING_FILE
const DSN = process.env.E2E_MD2_DSN_ID
const SCANNER = process.env.E2E_SCANNER

test.skip(!DB || !/^leezr_(audit|clone|recipe)/.test(DB) || !FILE || !DSN, 'needs a marked recipe clone, a hiring file and a DSN declaration')

const SHOTS = 'docs/bmad/final-recipe'
const EICAR = 'X5O!P%@AP[4\\PZX54(P^)7CC)7}$EICAR-STANDARD-ANTIVIRUS-TEST-FILE!$H+H*'

test('M-D.2 : without antivirus, no proof is accepted and an unanalysed one is never retained', async ({ page }) => {
  test.skip(SCANNER !== 'none', 'server without scanner')
  test.setTimeout(150000)
  await loginCompany(page, 'owner@leezr.test')

  await page.goto(`/company/workforce/hiring/${FILE}`, { waitUntil: 'load' })
  await page.waitForLoadState('networkidle')
  const card = page.locator('[data-test="hiring-dpae"]')
  await card.scrollIntoViewIfNeeded()
  await expect(card.locator('[data-test="hiring-dpae-upload-unavailable"]')).toContainText('Aucun fichier n\'est accepté sans analyse')
  await expect(card.locator('[data-test="hiring-dpae-open"]')).toBeDisabled()
  await expect(card.locator('[data-test^="hiring-dpae-not-scanned-"]').first()).toContainText('Preuve non analysée')
  await page.waitForTimeout(300)
  await page.screenshot({ path: `${SHOTS}/md2-av-dpae-unavailable.png` })

  await page.goto(`/company/workforce/dsn/${DSN}`, { waitUntil: 'load' })
  await page.waitForLoadState('networkidle')
  const returns = page.locator('[data-test="dsn-returns-card"]')
  await returns.scrollIntoViewIfNeeded()
  await expect(returns.locator('[data-test="dsn-outcome-to-establish"]')).toBeVisible() // the former decision is not retained
  await expect(returns.locator('[data-test^="dsn-proof-not-scanned-"]').first()).toContainText('Preuve non analysée')
  await expect(returns.locator('[data-test="dsn-proof-upload-unavailable"]')).toBeVisible()
  await expect(returns.locator('[data-test="dsn-resolve-open"]')).toBeDisabled()
  await page.waitForTimeout(300)
  await page.screenshot({ path: `${SHOTS}/md2-av-dsn-not-retained.png` })
})

test('M-D.2 : with the antivirus, a refused file is not kept and a clean one is recorded', async ({ page }) => {
  test.skip(SCANNER !== 'simulated', 'server with the simulated scanner')
  test.setTimeout(150000)
  await loginCompany(page, 'owner@leezr.test')
  await page.goto(`/company/workforce/hiring/${FILE}`, { waitUntil: 'load' })
  await page.waitForLoadState('networkidle')
  const card = page.locator('[data-test="hiring-dpae"]')
  await card.scrollIntoViewIfNeeded()
  const before = await card.locator('[data-test^="hiring-dpae-row-"]').count()

  const fill = async (content, reason) => {
    await card.locator('[data-test="hiring-dpae-open"]').click()
    const dialog = page.locator('.v-overlay--active').last()
    await dialog.locator('[data-test="hiring-dpae-date"] input').first().evaluate(el => el._flatpickr.setDate('2026-11-18', true))
    await dialog.locator('[data-test="hiring-dpae-proof"] input[type="file"]').setInputFiles({ name: 'accuse.pdf', mimeType: 'application/pdf', buffer: Buffer.from(content) })
    await dialog.locator('[data-test="hiring-dpae-reason"] textarea').fill(reason)
    const res = page.waitForResponse(r => /\/dpae$/.test(r.url()) && r.request().method() === 'POST')
    await dialog.locator('[data-test="hiring-dpae-submit"]').click()

    return (await res).status()
  }

  // a PDF carrying the standard EICAR test string : it passes the type check, the antivirus refuses it
  expect(await fill(`%PDF-1.4\n${EICAR}\n%%EOF\n`, 'Accusé redéposé pour analyse antivirus')).toBe(422)
  await expect(page.getByText('refusé par l\'analyse antivirus')).toBeVisible()
  await page.waitForTimeout(300)
  await page.screenshot({ path: `${SHOTS}/md2-av-refused.png` })
  await page.keyboard.press('Escape')
  expect(await card.locator('[data-test^="hiring-dpae-row-"]').count(), 'nothing recorded').toBe(before)

  expect(await fill('%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n', 'Accusé redéposé pour analyse antivirus')).toBe(200)
  await expect(card.locator('[data-test^="hiring-dpae-row-"]')).toHaveCount(before + 1)
  await card.scrollIntoViewIfNeeded()
  await page.waitForTimeout(300)
  await page.screenshot({ path: `${SHOTS}/md2-av-recorded.png` })
})
