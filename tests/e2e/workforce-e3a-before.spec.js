// @ts-check
// E3-A — captures « AVANT » (annuaire + fiche) sur l'ANCIENNE UI (build stashé). Attend un contenu
// réel à l'écran (pas seulement le réseau) pour éviter de capturer le splash de boot du SPA.
import { mkdirSync } from 'fs'
import { expect, test } from '@playwright/test'
import { loginCompany } from './helpers'

// Captures go under test-results (the session scratchpad of the original lot no longer exists).
const OUT = process.env.E3_CAPTURE_DIR || 'test-results/e3a-before'
mkdirSync(OUT, { recursive: true })
const EMP = process.env.E3_EMP_ID || '1'

async function shootAnnuaire(page, name, dark = false) {
  await page.goto('/company/people', { waitUntil: 'domcontentloaded' })
  if (dark) {
    await page.emulateMedia({ colorScheme: 'dark' })
    await page.reload({ waitUntil: 'domcontentloaded' })
  }
  // Attendre une ligne de données réelle (fin du splash + fin du chargement table).
  // (the fixture name of the original lot is gone from the data : wait for any real row, and fail if none comes)
  await expect(page.locator('[data-test^="people-row-"], .v-data-table tbody tr').first(), 'people directory shows rows').toBeVisible({ timeout: 20000 })
  await page.waitForTimeout(800)
  await page.screenshot({ path: `${OUT}/${name}.png`, fullPage: false })
  if (dark) await page.emulateMedia({ colorScheme: 'light' })
}

async function shootFiche(page, name, dark = false) {
  await page.goto(`/company/people/employee-${EMP}`, { waitUntil: 'domcontentloaded' })
  if (dark) {
    await page.emulateMedia({ colorScheme: 'dark' })
    await page.reload({ waitUntil: 'domcontentloaded' })
  }
  // Attendre l'onglet « Vue d'ensemble » / le nom (fin du splash + fin du spinner fiche).
  await expect(page.getByText(/Vue d'ensemble|Overview/).first(), 'person file shows its tabs').toBeVisible({ timeout: 20000 })
  await page.waitForTimeout(1000)
  await page.screenshot({ path: `${OUT}/${name}.png`, fullPage: false })
  if (dark) await page.emulateMedia({ colorScheme: 'light' })
}

test('AVANT — annuaire', async ({ page }) => {
  await loginCompany(page, 'owner@leezr.test')
  for (const w of [1920, 1366, 768]) {
    await page.setViewportSize({ width: w, height: 1000 })
    await shootAnnuaire(page, `annuaire-${w}`)
  }
  await page.setViewportSize({ width: 1366, height: 1000 })
  await shootAnnuaire(page, 'annuaire-dark', true)
  await page.setViewportSize({ width: 390, height: 844 })
  await shootAnnuaire(page, 'annuaire-390')
})

test('AVANT — fiche collaborateur', async ({ page }) => {
  await loginCompany(page, 'owner@leezr.test')
  for (const w of [1920, 1366, 768]) {
    await page.setViewportSize({ width: w, height: 1000 })
    await shootFiche(page, `fiche-${w}`)
  }
  await page.setViewportSize({ width: 1366, height: 1000 })
  await shootFiche(page, 'fiche-dark', true)
  await page.setViewportSize({ width: 390, height: 844 })
  await shootFiche(page, 'fiche-390')
})
