// @ts-check
// E3-A — captures « APRÈS » (annuaire + fiche refondus) sur l'application réelle, pour comparaison.
import { mkdirSync } from 'fs'
import { expect, test } from '@playwright/test'
import { loginCompany } from './helpers'

// Captures go under test-results (the session scratchpad of the original lot no longer exists).
const OUT = process.env.E3_CAPTURE_DIR || 'test-results/e3a-after'
mkdirSync(OUT, { recursive: true })
const EMP = process.env.E3_EMP_ID || '1'

// Wait for REAL content on screen (not a network URL of a former API) — and fail if it never comes.
async function waitList(page) {
  await expect(page.locator('[data-test^="people-row-"], .v-data-table tbody tr').first(), 'people directory shows rows').toBeVisible({ timeout: 20000 })
  await page.waitForTimeout(500)
}
async function waitFile(page) {
  await expect(page.locator('h1, h2, h3, h4').filter({ hasText: /\S/ }).first(), 'person file shows its heading').toBeVisible({ timeout: 20000 })
  await expect(page.getByText(/Vue d'ensemble|Overview/).first(), 'person file shows its tabs').toBeVisible({ timeout: 20000 })
  await page.waitForTimeout(500)
}
async function dark(page) {
  await page.emulateMedia({ colorScheme: 'dark' })
  await page.reload({ waitUntil: 'domcontentloaded' })
}

test('APRÈS — annuaire', async ({ page }) => {
  await loginCompany(page, 'owner@leezr.test')
  for (const w of [1920, 1366, 768]) {
    await page.setViewportSize({ width: w, height: 1000 })
    await page.goto('/company/people', { waitUntil: 'domcontentloaded' })
    await waitList(page)
    await page.screenshot({ path: `${OUT}/annuaire-${w}.png`, fullPage: false })
  }
  await page.setViewportSize({ width: 1366, height: 1000 })
  await page.goto('/company/people', { waitUntil: 'domcontentloaded' })
  await dark(page); await waitList(page)
  await page.screenshot({ path: `${OUT}/annuaire-dark.png`, fullPage: false })
  await page.emulateMedia({ colorScheme: 'light' })
  await page.setViewportSize({ width: 390, height: 844 })
  await page.goto('/company/people', { waitUntil: 'domcontentloaded' })
  await waitList(page)
  await page.screenshot({ path: `${OUT}/annuaire-390.png`, fullPage: false })
})

test('APRÈS — fiche collaborateur', async ({ page }) => {
  await loginCompany(page, 'owner@leezr.test')
  for (const w of [1920, 1366, 768]) {
    await page.setViewportSize({ width: w, height: 1000 })
    await page.goto(`/company/people/employee-${EMP}`, { waitUntil: 'domcontentloaded' })
    await waitFile(page)
    await page.screenshot({ path: `${OUT}/fiche-${w}.png`, fullPage: false })
  }
  await page.setViewportSize({ width: 1366, height: 1000 })
  await page.goto(`/company/people/employee-${EMP}`, { waitUntil: 'domcontentloaded' })
  await dark(page); await waitFile(page)
  await page.screenshot({ path: `${OUT}/fiche-dark.png`, fullPage: false })
  await page.emulateMedia({ colorScheme: 'light' })
  await page.setViewportSize({ width: 390, height: 844 })
  await page.goto(`/company/people/employee-${EMP}`, { waitUntil: 'domcontentloaded' })
  await waitFile(page)
  await page.screenshot({ path: `${OUT}/fiche-390.png`, fullPage: false })
})
