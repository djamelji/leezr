// Final Workforce recipe R07 + R10 (ADR-962.84) — in a browser, on a recipe clone only (fictitious data ; discipline
// rules validated on the CLONE only, removed afterwards). Prepared outside the browser by the recipe scene : three
// published slots for one employee on the same day (multi-slot day), each punched late, detected by the real presence
// engine. In the browser :
//   HR adds the rule « 3 unjustified late arrivals within 30 days » and enables the automation ;
//   HR qualifies the three late arrivals « unjustified » (R07) and confirms the date of knowledge of each fact ;
//   the third confirmation opens ONE preparatory case automatically (R10) : nothing convoked, decided nor notified to the
//   employee.
import { expect, test } from '@playwright/test'
import { loginCompany } from './helpers.js'

const DB = process.env.E2E_DB_DATABASE
const EMPLOYEE = process.env.E2E_INCIDENT_EMPLOYEE
const SCENE = process.env.E2E_R10_SCENE

test.skip(!DB || !/^leezr_(audit|clone|recipe)/.test(DB) || !EMPLOYEE || !SCENE, 'needs a marked recipe clone and the R10 scene')

const SHOTS = 'docs/bmad/final-recipe'
const TODAY = '2027-01-20'

async function pick(page, field, option) {
  await field.click()
  await page.getByRole('option', { name: option }).first().click()
}

test('R07 + R10 : three unjustified late arrivals open one preparatory case', async ({ page }) => {
  test.setTimeout(180000)
  await loginCompany(page)

  // ── the rule, after an impact preview ; then the automation ──
  await page.goto('/company/workforce/discipline/settings', { waitUntil: 'load' })
  // the company's scale first : without a confirmed scale the automation does nothing (the card says so)
  const settings = page.locator('[data-test="discipline-settings"]')
  const warning = settings.locator('[data-test="discipline-scale-enable-written_warning"] input')
  await expect(warning).toBeVisible({ timeout: 15000 })
  if (!(await warning.isChecked())) await warning.check()
  await settings.locator('[data-test="discipline-settings-save"]').click()
  await expect(settings.locator('[data-test="discipline-scale-state"]')).toContainText(/confirmée|confirmed/i, { timeout: 15000 })
  await page.reload({ waitUntil: 'load' })
  const auto = page.locator('[data-test="discipline-automation"]')
  await auto.scrollIntoViewIfNeeded({ timeout: 15000 })
  if (await auto.locator('[data-test^="da-rule-"]').count() === 0) { // replayable : the rule of a previous attempt is kept
  await auto.locator('[data-test="da-add"]').click()
  await pick(page, auto.locator('[data-test="da-natures"]'), /Arrivée en retard non justifié|Late arrival.*unjustified/i)
  await page.keyboard.press('Escape')
  await auto.locator('[data-test="da-threshold"] input').fill('3')
  await auto.locator('[data-test="da-window"] input').fill('30')
  await auto.locator('[data-test="da-effective"] input').fill(TODAY)
  await auto.locator('[data-test="da-preview"]').click()
  await expect(auto.locator('[data-test="da-preview-result"]')).toContainText(/0 salarié|0 employee/, { timeout: 15000 })
  await auto.locator('[data-test="da-save"]').click()
  await expect(auto.locator('[data-test^="da-rule-"]')).toHaveCount(1, { timeout: 15000 })
  }
  await expect(auto.locator('[data-test^="da-rule-"]')).toHaveCount(1)
  if (!(await auto.locator('[data-test="da-enabled"] input').isChecked())) {
    await auto.locator('[data-test="da-enabled"] input').check()
    await auto.locator('[data-test="da-save-switches"]').click()
    await expect(page.getByText(/Automatisation enregistrée|Automation saved/)).toBeVisible({ timeout: 15000 })
  }

  // ── R07 : the three detected late arrivals, qualified unjustified by HR ──
  await page.goto(`/company/people/employee-${EMPLOYEE}/time`, { waitUntil: 'load' })
  await page.waitForLoadState('networkidle')
  const history = page.locator('[data-test="person-presence-history"]')
  await history.scrollIntoViewIfNeeded({ timeout: 15000 })
  const rows = history.locator('[data-test^="person-presence-row-"]').filter({ hasText: /retard|late/i })
  await expect(rows).toHaveCount(3, { timeout: 15000 })
  await history.screenshot({ path: `${SHOTS}/r07-detected.png` })
  for (let n = 0; n < 3; n++) {
    const open = history.locator('[data-test^="person-presence-row-"]').filter({ hasText: /retard|late/i }).filter({ hasNotText: /Non justifié|Unjustified/ })
    if (await open.count() === 0) break // replayable : already qualified by a previous attempt
    const row = open.first()
    await row.getByRole('button').last().click()
    // two instances live on the file (time section and presence history) : the open one
    const drawer = page.locator('.v-navigation-drawer--active[data-test="presence-incident-drawer"]')
    await expect(drawer.locator('[data-test="presence-incident-recorded"]')).toBeVisible({ timeout: 15000 })
    await pick(page, drawer.locator('[data-test="presence-qualification"]'), /^Non justifié$|^Unjustified$/)
    await drawer.locator('[data-test="presence-reason"] textarea').first().fill(`Recette R07 : retard ${n + 1} sans motif.`)
    await drawer.locator('[data-test="presence-decide"]').click()
    await expect(drawer.locator('[data-test="presence-incident-status"]')).toContainText(/confirm|tranch|décid|decided/i, { timeout: 15000 })
    await drawer.getByRole('button', { name: /Fermer|Close/ }).first().click()
    await expect(drawer).toHaveCount(0, { timeout: 15000 })
    await page.waitForTimeout(400)
  }
  await expect(history.locator('[data-test^="person-presence-row-"]').filter({ hasText: /Non justifié|Unjustified/ })).toHaveCount(3, { timeout: 15000 })

  // ── the facts of the registry : the date of knowledge of each one is confirmed by HR ──
  await page.goto(`/company/people/employee-${EMPLOYEE}/profile`, { waitUntil: 'load' })
  await page.waitForLoadState('networkidle')
  const section = page.locator('[data-test="person-work-incidents"]')
  await section.scrollIntoViewIfNeeded({ timeout: 15000 })
  const acts = section.locator('[data-test^="wi-fact-act-"]')
  await expect(acts).toHaveCount(3, { timeout: 15000 })
  for (let n = 0; n < 3; n++) {
    await acts.nth(n).click()
    const fd = page.locator('[data-test="wi-fact-drawer"]')
    await pick(page, fd.locator('[data-test="wi-fact-action"]'), /Confirmer la date|Confirm the date/i)
    await fd.locator('[data-test="wi-fact-send"]').click()
    await expect(fd).not.toHaveClass(/v-navigation-drawer--active/, { timeout: 15000 })
    await page.waitForTimeout(800)
  }

  // ── R10 : ONE preparatory case, opened automatically, nothing convoked nor decided ──
  await page.goto('/company/workforce/discipline', { waitUntil: 'load' })
  const table = page.locator('[data-test="discipline-cases-table"]')
  await expect(table.locator('tbody tr')).toHaveCount(1, { timeout: 15000 })
  await table.locator('tbody tr').first().click()
  const c = page.locator('[data-test="discipline-case-drawer"]')
  await expect(c.locator('[data-test="dc-automatic"]')).toContainText(/automatiquement|automatically/i, { timeout: 15000 })
  await expect(c.getByText(/Arrivée en retard/).first()).toBeVisible()
  await expect(c.getByText(/Convocation envoyée|Convocation sent/)).toHaveCount(0)
  await page.waitForTimeout(500)
  await c.screenshot({ path: `${SHOTS}/r10-case-desktop.png` })
  await page.setViewportSize({ width: 390, height: 844 })
  await page.waitForTimeout(500)
  await page.screenshot({ path: `${SHOTS}/r10-case-mobile.png` })
})
