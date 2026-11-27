// @ts-check
// ADR-782 (UX6), revised by ADR-914 A (DP-2) — « Fonctionnalités » (the module catalogue) is a section of the single
// Réglages space, no longer a main menu entry ; visible only with `modules.manage` ; the page opens without error or overflow.
import fs from 'node:fs'
import { expect, test } from '@playwright/test'
import { apiRequest, loginCompany } from './helpers.js'

const OUT = process.env.E2E_OUT ? `${process.env.E2E_OUT}/ux6-782` : 'docs/bmad/ux6-782' // ADR-894.1 : recipes write under E2E_OUT, the tracked reference captures stay
const watch = page => { const bad = []; page.on('pageerror', e => bad.push(String(e.message).slice(0, 160))); page.on('response', r => { if (r.url().includes('/api/') && r.status() >= 500) bad.push(`${r.status()} ${r.url()}`) }); return bad }

test('Fonctionnalités : section des Réglages pour le propriétaire, pas une entrée principale (desktop, mobile)', async ({ page }) => {
  const bad = watch(page)
  await loginCompany(page, 'owner@leezr.test')
  const nav = (await apiRequest(page, { path: '/api/nav' })).json
  const keys = (nav.groups || []).filter(g => g.placement === 'nav').map(g => g.key)
  expect(keys, 'no main « Modules » space').not.toContain('modules')
  const hub = (nav.groups.find(g => g.key === 'settings')?.items?.[0]?.children || [])
  expect(hub.find(c => c.key === 'modules')?.settings?.section, 'Fonctionnalités in the Réglages hub').toBe('features')

  await page.goto('/dashboard', { waitUntil: 'networkidle' })
  await expect(page.locator('.layout-vertical-nav a[href="/company/modules"]'), 'not a main entry').toHaveCount(0)
  await page.goto('/company/settings', { waitUntil: 'networkidle' })
  await page.locator('[data-test="settings-entry-modules"]').first().click()
  await page.waitForURL(/\/company\/modules(\?from=settings)?$/)
  await expect(page.locator('[data-test="modules-summary"]')).toBeVisible()
  await page.screenshot({ path: `${OUT}/after-modules-desktop-light.jpg`, type: 'jpeg', quality: 60 })

  await page.setViewportSize({ width: 390, height: 844 })
  await page.goto('/company/modules', { waitUntil: 'networkidle' })
  await page.waitForTimeout(1200)
  expect(await page.evaluate(() => document.documentElement.scrollWidth), 'mobile sans débordement').toBeLessThanOrEqual(390)
  await page.screenshot({ path: `${OUT}/after-modules-mobile-light.jpg`, type: 'jpeg', quality: 60, fullPage: true })
  // Mobile : reached from Réglages as on desktop.
  await page.goto('/company/settings', { waitUntil: 'networkidle' })
  await expect(page.locator('[data-test="settings-entry-modules"]').first()).toBeVisible()
  await page.screenshot({ path: `${OUT}/after-modules-mobile-menu.jpg`, type: 'jpeg', quality: 60 })
  expect(bad).toEqual([])
})

test('Modules : invisible et refusé sans modules.manage', async ({ page }) => {
  const result = {}
  for (const who of ['admin', 'rh-nopay', 'manager', 'salarie']) {
    await page.context().clearCookies()
    await loginCompany(page, `${who}@leezr.test`)
    const nav = (await apiRequest(page, { path: '/api/nav' })).json
    const keys = JSON.stringify(nav.groups || []) // the entry may only live in the Réglages hub (ADR-914 A) : search every level
    const has = /"key":"modules"/.test(keys)
    await page.goto('/company/modules', { waitUntil: 'networkidle' })
    await page.waitForTimeout(600)
    result[who] = { navEntry: has, landed: new URL(page.url()).pathname }
  }
  fs.writeFileSync(`${OUT}/result-modules-access.json`, JSON.stringify(result, null, 1))
  for (const [who, r] of Object.entries(result)) {
    expect(r.navEntry, `${who} : pas d'entrée Modules`).toBe(false)
    expect(r.landed, `${who} : page refusée`).not.toBe('/company/modules')
  }
})
