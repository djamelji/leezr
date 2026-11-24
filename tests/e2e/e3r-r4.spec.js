// @ts-check
// E3-R / R4 — recette mobile COMPLÈTE. Interactions réelles + sweep anti-débordement multi-largeurs,
// dark, clavier, dialogues/formulaires, filtres, multi-contexte (Company/Platform/Employee/non-Workforce).
import { expect, test } from '@playwright/test'
import { loginCompany, loginPlatform } from './helpers'

const WIDTHS = [320, 375, 390, 430, 768, 1024, 1366]
const overflow = page => page.evaluate(() => Math.max(0, document.documentElement.scrollWidth - window.innerWidth))

test('sweep anti-débordement — Company (annuaire, fiche, portail) + non-Workforce', async ({ page }) => {
  test.setTimeout(300000)
  await loginCompany(page, 'owner@leezr.test')
  const pages = [
    { url: '/company/workforce/employees', ready: () => page.locator('.arv-mobile .arv-row, .v-data-table tbody tr').first() },
    { url: '/company/workforce/employees/1', ready: () => page.getByText('Djamel', { exact: false }).first() },
    { url: '/company/workforce/me', ready: () => page.getByText('Mon espace', { exact: false }).first() },
    { url: '/company/members', ready: null },
  ]
  for (const p of pages) {
    for (const w of WIDTHS) {
      await page.setViewportSize({ width: w, height: 900 })
      await page.goto(p.url, { waitUntil: 'domcontentloaded' })
      if (p.ready) await p.ready().waitFor({ state: 'visible', timeout: 15000 }).catch(() => {})
      else await page.waitForTimeout(2500)
      await page.waitForTimeout(500)
      const o = await overflow(page)
      expect(o, `${p.url} @${w}px overflow ${o}px`).toBeLessThanOrEqual(2)
    }
  }
})

test('dark mode — pas de débordement (annuaire + fiche @390)', async ({ page }) => {
  await loginCompany(page, 'owner@leezr.test')
  await page.emulateMedia({ colorScheme: 'dark' })
  await page.setViewportSize({ width: 390, height: 844 })
  await page.goto('/company/workforce/employees', { waitUntil: 'domcontentloaded' })
  await page.locator('.arv-mobile .arv-row').first().waitFor({ state: 'visible', timeout: 20000 }).catch(() => {})
  expect(await overflow(page)).toBeLessThanOrEqual(2)
  await page.goto('/company/workforce/employees/1', { waitUntil: 'domcontentloaded' })
  await page.getByText('Djamel', { exact: false }).first().waitFor({ state: 'visible', timeout: 15000 }).catch(() => {})
  expect(await overflow(page)).toBeLessThanOrEqual(2)
})

test('dialogue de création plein écran mobile + clavier (actions atteignables)', async ({ page }) => {
  await loginCompany(page, 'owner@leezr.test')
  await page.setViewportSize({ width: 390, height: 844 })
  await page.goto('/company/workforce/employees', { waitUntil: 'domcontentloaded' })
  // ADR-802 : la création passe par le tiroir unique d'Équipe (« Ajouter »).
  await page.locator('[data-test="people-add"]').waitFor({ state: 'visible', timeout: 15000 })
  await page.locator('[data-test="people-add"]').click(); await page.locator('[data-test="people-add-quick"]').click({ timeout: 5000 }).catch(() => {}) // ADR-894.1 : the button opens a menu (full hire · quick add)
  await expect(page.locator('[data-test="person-add-first-name"]')).toBeVisible({ timeout: 8000 })
  // Action de validation atteignable (bas de l'écran), pas masquée.
  await expect(page.locator('[data-test="person-add-submit"]')).toBeVisible()
  await page.locator('[data-test="person-add-first-name"] input').fill('Test')
  await expect(page.locator('[data-test="person-add-first-name"] input')).toHaveValue('Test')
  // Tiroir temporaire : fermeture par le voile (Escape n'est pas géré par VNavigationDrawer).
  await page.locator('.v-navigation-drawer__scrim').first().click({ force: true })
  await expect(page.locator('[data-test="person-add-drawer"].v-navigation-drawer--active')).toHaveCount(0, { timeout: 8000 })
})

// ADR-895 — the employees list moved to /company/people (ADR-802/858) : the SAME intent is protected there — a filter
// coming from the URL is applied and shown, the filters are reachable on a phone, and the value survives a width change.
test('filtres de la liste Personnes : lien filtré, mobile, valeur conservée au changement de largeur', async ({ page }) => {
  await loginCompany(page, 'owner@leezr.test')
  await page.setViewportSize({ width: 390, height: 844 })
  await page.goto('/company/people?status=active', { waitUntil: 'domcontentloaded' })
  const status = page.locator('[data-test="people-filter-employment_status"]')
  await status.waitFor({ state: 'visible', timeout: 15000 })
  // the value comes from the URL and is shown
  await expect(status).not.toContainText(/^\s*Statut\s*$/)
  await expect(page.locator('[data-test="people-filter-department"]')).toBeVisible()
  await expect(page.locator('[data-test="people-filters-clear"]')).toBeVisible()
  const mobileValue = (await status.innerText()).trim()
  // desktop : the value is preserved (no state lost)
  await page.setViewportSize({ width: 1366, height: 900 })
  await page.waitForTimeout(800)
  await expect(page.locator('[data-test="people-filter-employment_status"]')).toContainText(mobileValue.split('\n').pop())
  await expect(page).toHaveURL(/status=active/)
})

test('owner voit le salaire dans la fiche (compensation_read)', async ({ page }) => {
  await loginCompany(page, 'owner@leezr.test')
  await page.setViewportSize({ width: 1366, height: 900 })
  await page.goto('/company/workforce/employees/1', { waitUntil: 'domcontentloaded' })
  await page.getByText('Djamel', { exact: false }).first().waitFor({ timeout: 15000 })
  await expect(page.getByText(/\d[\d\s.,]*\s?€/).first()).toBeVisible({ timeout: 8000 })
})

test('Platform : pas de débordement mobile', async ({ page }) => {
  await loginPlatform(page).catch(() => {})
  if (page.url().includes('/login')) test.skip(true, 'pas de compte platform local')
  for (const w of [320, 390, 768]) {
    await page.setViewportSize({ width: w, height: 844 })
    await page.goto('/platform', { waitUntil: 'domcontentloaded' })
    await page.waitForTimeout(2500)
    const o = await overflow(page)
    expect(o, `platform @${w}px overflow ${o}px`).toBeLessThanOrEqual(2)
  }
})
