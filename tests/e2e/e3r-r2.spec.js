// @ts-check
// E3-R / R2 — fondations responsive. Teste de VRAIES interactions (pas que des screenshots) :
// app bar mobile (overflow outils), drawer clavier/focus, débordements corrigés, non-régression desktop.
import { expect, test } from '@playwright/test'
import { loginCompany } from './helpers'

async function overflow(page) {
  return await page.evaluate(() => Math.max(0, document.documentElement.scrollWidth - window.innerWidth))
}

test('app bar mobile : outils secondaires regroupés, notifications visibles', async ({ page }) => {
  test.setTimeout(120000)
  await loginCompany(page, 'owner@leezr.test')

  // Mobile : bouton « plus » présent, outils desktop non inline.
  await page.setViewportSize({ width: 390, height: 844 })
  await page.goto('/dashboard', { waitUntil: 'domcontentloaded' })
  await page.getByText('Bienvenue', { exact: false }).first().waitFor({ timeout: 12000 }).catch(() => {})
  const more = page.locator('[data-test="navbar-more"]')
  await expect(more).toBeVisible()
  // Notifications restent visibles (prioritaires) — icône cloche dans la navbar.
  await expect(page.locator('.layout-navbar .tabler-bell').first()).toBeVisible()
  // Ouvrir le menu « plus » → langue/thème accessibles.
  await more.click()
  await page.waitForTimeout(400)
  await expect(page.getByText('Langue', { exact: false }).first()).toBeVisible({ timeout: 6000 })

  // Desktop (R2.2 LEEZR ONE, owner's sketch : one round action for the occasional tools) : the same « plus » menu,
  // language reachable from it ; notifications stay visible
  await page.keyboard.press('Escape')
  await page.setViewportSize({ width: 1366, height: 900 })
  await page.goto('/dashboard', { waitUntil: 'domcontentloaded' })
  await page.waitForTimeout(1000)
  await expect(page.locator('.layout-navbar .tabler-bell').first()).toBeVisible()
  await page.locator('[data-test="navbar-more"]').click()
  await page.waitForTimeout(400)
  await expect(page.getByText('Langue', { exact: false }).first()).toBeVisible({ timeout: 6000 })
})

test('débordements corrigés (portail/paie/congés) + non-régression desktop', async ({ page }) => {
  test.setTimeout(180000)
  await loginCompany(page, 'owner@leezr.test')
  const pages = ['/company/workforce/me', '/company/workforce/payroll', '/company/workforce/leave']
  for (const url of pages) {
    for (const w of [320, 375, 390, 430]) {
      await page.setViewportSize({ width: w, height: 844 })
      await page.goto(url, { waitUntil: 'domcontentloaded' })
      await page.waitForTimeout(2200)
      const o = await overflow(page)
      expect(o, `${url} @${w}px overflow ${o}px`).toBeLessThanOrEqual(2)
    }
  }
  // Non-régression desktop : dashboard 1366 sans débordement.
  await page.setViewportSize({ width: 1366, height: 900 })
  await page.goto('/dashboard', { waitUntil: 'domcontentloaded' })
  await page.waitForTimeout(1500)
  expect(await overflow(page)).toBeLessThanOrEqual(2)
})

// R2.2 LEEZR ONE : the phone navigation is the bottom bar + its « Plus » sheet (the drawer is gone) — same contract :
// it opens, Escape closes it with the focus back on its trigger, navigating from it closes it
test('navigation mobile : barre + « Plus » : ouverture, Escape + focus, fermeture après navigation', async ({ page }) => {
  await loginCompany(page, 'owner@leezr.test')
  await page.setViewportSize({ width: 390, height: 844 })
  await page.goto('/dashboard', { waitUntil: 'domcontentloaded' })
  await page.waitForTimeout(1500)

  const more = page.locator('[data-test="shell-bottom-more"]')
  const sheet = page.locator('[data-test="shell-bottom-sheet"]')
  await expect(page.locator('[data-test="shell-bottom-bar"]')).toBeVisible()
  await expect(more).toBeVisible()

  // Ouvre ; Escape ferme et rend le focus au déclencheur.
  await more.click()
  await expect(sheet).toBeVisible()
  await page.keyboard.press('Escape')
  await expect(sheet).toBeHidden()
  await expect(more).toBeFocused()

  // Réouvre puis navigue depuis la feuille (les pages du groupe Équipe y sont listées) : la feuille se ferme.
  await more.click()
  await sheet.locator('a[href*="/company/people"]').first().click()
  await page.waitForTimeout(800)
  await expect(sheet).toBeHidden()
  await expect(page).toHaveURL(/people/)
})

test('non-Workforce (Membres) : pas de débordement mobile', async ({ page }) => {
  await loginCompany(page, 'owner@leezr.test')
  for (const w of [320, 390, 768]) {
    await page.setViewportSize({ width: w, height: 844 })
    await page.goto('/company/members', { waitUntil: 'domcontentloaded' })
    await page.waitForTimeout(2200)
    const o = await overflow(page)
    expect(o, `members @${w}px overflow ${o}px`).toBeLessThanOrEqual(2)
  }
})
