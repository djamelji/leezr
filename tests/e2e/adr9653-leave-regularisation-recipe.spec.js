import { execFileSync } from 'node:child_process'
import fs from 'node:fs'
import { expect, test } from '@playwright/test'
import { loginCompany } from './helpers.js'

// ADR-965.3 closure recipe — on the MARKED clone, the REAL monthly accrual left August and September « to regularise »
// (the leave module was off) : the Company's HR reviews each month in Congés › Soldes, previews the real computation
// (nothing written), excludes one person already regularised outside Leezr, credits August for the other one
// (double-click = credited once) and acknowledges September without credit.
const STATE = process.env.E2E_REG_STATE
const OWNER = 'recette-stockage-5bis@recipe.test'
const OUT = process.env.E2E_OUT || '/tmp'
const secret = f => fs.readFileSync(f, 'utf8').trim()
const state = () => JSON.parse(execFileSync('php', [STATE], { env: { ...process.env, DB_DATABASE: process.env.E2E_DB_DATABASE }, encoding: 'utf8' }).trim().split('\n').pop())

test.use({ locale: 'fr-FR' })

test('RH : régularisation des mois d’acquisition manqués — aperçu, crédit unique, constat sans crédit', async ({ page }) => {
  test.setTimeout(3 * 60 * 1000)
  const before = state()

  expect(before.regs.map(r => [r.period_key, r.status])).toEqual([['2026-08', 'pending'], ['2026-09', 'pending']])
  expect(before.ledger['2026-08']).toBeUndefined()

  await loginCompany(page, OWNER, secret(process.env.E2E_OWNER_PW_FILE))
  await page.goto('/company/workforce/leave/balances')

  const card = page.locator('[data-test="leave-accrual-regularisations"]')

  await expect(card).toBeVisible()
  await expect(card.locator('[data-test="leave-regularisation-2026-08"]')).toContainText('À régulariser')
  await page.screenshot({ path: `${OUT}/reg-1-list.png`, fullPage: true })

  // August : preview (nothing written), reason mandatory, double-click on « Créditer »
  await card.locator('[data-test="leave-regularisation-examine-2026-08"]').click()
  const dialog = page.locator('[data-test="leave-regularisation-dialog"]')
  const preview = dialog.locator('[data-test="leave-regularisation-preview"] tbody tr')

  await expect(preview.first()).toBeVisible()
  const lines = await preview.count()

  expect(state().ledger['2026-08']).toBeUndefined()
  await expect(dialog.locator('[data-test="leave-regularisation-credit"]')).toBeDisabled()
  // one person was already regularised in the external payroll : excluded, never credited
  const excludedRow = preview.filter({ hasText: 'Régul' })

  await excludedRow.getByRole('checkbox').check()
  await expect(dialog.locator('[data-test="leave-regularisation-credit"]')).toContainText(`Créditer ${lines - 1} personne`)
  await dialog.getByRole('textbox', { name: 'Motif' }).fill('Module congés interrompu en août, droits vérifiés avec les contrats')
  await page.screenshot({ path: `${OUT}/reg-2-preview.png`, fullPage: true })
  await dialog.locator('[data-test="leave-regularisation-credit"]').dblclick()
  await expect(dialog).toBeHidden()
  await expect(card.locator('[data-test="leave-regularisation-2026-08"]')).toContainText('Crédité')

  // September : acknowledged without credit (handled outside Leezr)
  await card.locator('[data-test="leave-regularisation-examine-2026-09"]').click()
  await dialog.getByRole('textbox', { name: 'Motif' }).fill('Acquis enregistré dans la paie externe')
  await dialog.locator('[data-test="leave-regularisation-acknowledge"]').click()
  await expect(card.locator('[data-test="leave-regularisation-2026-09"]')).toContainText('Constaté sans crédit')
  await page.screenshot({ path: `${OUT}/reg-3-decided.png`, fullPage: true })

  const after = state()

  expect(after.ledger['2026-08']).toBe(lines - 1) // the previewed lines minus the excluded person, once despite the double-click
  expect(after.ledger['2026-09']).toBeUndefined()
  expect(after.regs.map(r => [r.period_key, r.status])).toEqual([['2026-08', 'credited'], ['2026-09', 'acknowledged']])

  // mobile reading of the decided months
  await page.setViewportSize({ width: 390, height: 844 })
  await page.reload()
  await expect(card.locator('[data-test="leave-regularisation-2026-09"]')).toBeVisible()
  await page.screenshot({ path: `${OUT}/reg-4-mobile.png`, fullPage: true })
})
