// ADR-939 (ADR-937 P1-A) — four views of the people list, dated situations, search — MARKED clone only.
//   E2E_BASE_URL=http://127.0.0.1:8935 E2E_DB_DATABASE=leezr_recipe935 AUDIT_PASSWORD_FILE=<secret> npx playwright test tests/e2e/adr939-people-views.spec.js
// Clone fixtures : Hugo Petit left on 2026-11-20, Fatou Ndiaye leaves on 2026-12-31, Yanis Moreau on leave.
import fs from 'node:fs'
import { expect, test } from '@playwright/test'
import { FIXTURE_PASSWORD, loginCompany } from './helpers.js'

const OUT = 'docs/bmad/employee-situation-939'
fs.mkdirSync(OUT, { recursive: true })
test.setTimeout(120_000)

const view = async (page, key) => {
  await page.locator(`[data-test="people-view-${key}"]`).click()
  await page.waitForResponse(r => r.url().includes('/api/company/people?') && r.url().includes(`view=${key}`))
  await page.waitForTimeout(400)
}

test('people : in post by default, arrivals, departures, former ; search keeps former staff, marked', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 1000 })
  await loginCompany(page, 'owner@leezr.test', FIXTURE_PASSWORD)
  await page.goto('/company/people', { waitUntil: 'networkidle' })
  await expect(page.locator('[data-test="people-views"]')).toBeVisible()
  await expect(page.locator('[data-test="people-view-in_post"]')).toHaveClass(/text-primary/)
  const find = async name => {
    const resp = page.waitForResponse(r => r.url().includes('/api/company/people?') && r.url().includes('search='))
    await page.locator('[data-test="people-search"] input').fill(name)
    await resp
    await page.waitForTimeout(300)
    return page.locator('body').innerText()
  }
  expect(await find('Petit')).not.toContain('Hugo Petit') // left : not in post
  expect(await find('Moreau')).toContain('Yanis Moreau') // on leave : still in post
  await page.locator('[data-test="people-search"] input').fill('')
  await page.waitForTimeout(600)
  await page.screenshot({ path: `${OUT}/desktop-in-post.png`, fullPage: true })

  await view(page, 'departures')
  await expect(page.getByText('Fatou Ndiaye').first()).toBeVisible()
  await expect(page.locator('[data-test="people-situation-departing"]').first()).toBeVisible()
  await page.screenshot({ path: `${OUT}/desktop-departures.png`, fullPage: true })

  await view(page, 'former')
  await expect(page.getByText('Hugo Petit').first()).toBeVisible()
  await expect(page.locator('[data-test="people-situation-former"]').first()).toBeVisible()
  await page.screenshot({ path: `${OUT}/desktop-former.png`, fullPage: true })
  // the file of a former employee stays readable (history)
  await page.getByText('Hugo Petit').first().click()
  await page.waitForLoadState('networkidle')
  await page.waitForTimeout(500)
  expect(await page.getByText('Hugo Petit').count()).toBeGreaterThan(1) // the preview of the former employee opens
  await page.screenshot({ path: `${OUT}/desktop-former-preview.png` })
  await page.keyboard.press('Escape')

  // global search : findable, marked « former », after the others
  await page.keyboard.press(process.platform === 'darwin' ? 'Meta+k' : 'Control+k')
  const resp = page.waitForResponse(r => r.url().includes('/api/company/search?'))
  await page.locator('.app-bar-search-input input').fill('Hugo Petit')
  const r = await (await resp).json()
  const row = r.groups.find(g => g.key === 'people')?.rows.find(x => x.title === 'Hugo Petit')
  expect(row?.subtitle || '').toMatch(/Ancien collaborateur|Former employee/)
  await page.screenshot({ path: `${OUT}/desktop-search-former.png` })
})

test('people : mobile views', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 })
  await loginCompany(page, 'owner@leezr.test', FIXTURE_PASSWORD)
  await page.goto('/company/people?view=former', { waitUntil: 'networkidle' })
  await expect(page.locator('[data-test="people-view-former"]')).toHaveClass(/text-primary/)
  await expect(page.getByText('Hugo Petit').first()).toBeVisible()
  await page.screenshot({ path: `${OUT}/mobile-former.png`, fullPage: true })
})
