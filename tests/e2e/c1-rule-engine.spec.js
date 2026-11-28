// @ts-check
// C1 (ADR-907) — universal rule engine on the MARKED clone (real clicks). Proves : Platform sees every Market rule with
// its legal review status (historical rules « to review », mode inherited from the code), the warning that no legal
// reviewer is designated, the Market geography, the « not configured » rules of a Market without versions, the
// convention rules not applied ; the super-admin is NOT a legal reviewer ; the Company sees « to review » in its
// working-time framework and manages its establishments (zone, subdivision) ; no JS error, no unexpected refusal.
import fs from 'node:fs'
import { expect, test } from '@playwright/test'
import { apiRequest, loginCompany, loginPlatform } from './helpers.js'

test.skip(!process.env.AUDIT_PASSWORD_FILE, 'C1 recipe only (AUDIT_PASSWORD_FILE)')
test.use({ locale: 'fr-FR' })

const PASSWORD = process.env.AUDIT_PASSWORD_FILE ? fs.readFileSync(process.env.AUDIT_PASSWORD_FILE, 'utf8').trim() : ''
function watch(page, allowed = []) {
  const bad = []
  page.on('pageerror', e => bad.push(`js ${e.message}`))
  page.on('response', r => {
    const path = r.url().includes('/api/') ? new URL(r.url()).pathname : ''
    if (path && r.status() >= 400 && !path.includes('/login') && !allowed.some(a => path.includes(a))) bad.push(`${r.status()} ${path}`)
  })

  return bad
}

test('Platform : statuses, no designated reviewer, geography, Market not configured, conventions not applied', async ({ page }) => {
  test.setTimeout(3 * 60 * 1000)
  const bad = watch(page, ['/legal-review'])
  await loginPlatform(page, 'admin@leezr.com', PASSWORD)
  await page.goto('/platform/markets/FR', { waitUntil: 'networkidle' })
  await page.getByRole('tab', { name: /Règles/ }).click()
  await expect(page.locator('[data-test="market-geography"]')).toBeVisible()
  await expect(page.locator('[data-test="market-rule-no-reviewer"]')).toBeVisible()
  const daily = page.locator('[data-test="market-rule-daily_hours_max"]')
  await expect(daily).toContainText('À revoir')
  await expect(daily).toContainText('hérité du code')
  await expect(daily).toContainText('National')

  // the super-admin bypass is not a designation : no review button, and the API refuses
  await expect(page.locator('[data-test^="market-rule-legal-review-"]')).toHaveCount(0)
  const rules = await apiRequest(page, { path: '/api/platform/markets/FR/rules' })
  const v = rules.json.rules.find(r => r.rule_key === 'daily_hours_max').versions[0]
  const refused = await apiRequest(page, { method: 'POST', path: `/api/platform/markets/FR/rules/versions/${v.id}/legal-review`, body: { decision: 'validated', note: 'tentative E2E, doit être refusée', source_checked: true } })
  expect(refused.status).toBe(403)
  expect(rules.json.can_legal_review).toBe(false)

  await page.goto('/platform/markets/GB', { waitUntil: 'networkidle' })
  await page.getByRole('tab', { name: /Règles/ }).click()
  await expect(page.locator('[data-test="market-rule-not-configured"]')).toContainText('daily_hours_max')

  // ADR-919 : one page, the collective agreements ; the country rules have one home, Markets › Règles
  // ADR-920 : conventions are read and reviewed in the trade's context (JobDomain › Conventions)
  await page.goto('/platform/jobdomains/1/conventions', { waitUntil: 'networkidle' })
  await page.locator('[data-test^="ref-cc-toggle-"]').first().click() // provisions are folded per convention
  await expect(page.locator('[data-test="ref-conventions"]')).toContainText('Non appliquée')
  await expect(page.locator('[data-test^="ref-tab-"]')).toHaveCount(0)
  await page.goto('/platform/markets/FR', { waitUntil: 'networkidle' })
  await page.getByRole('tab', { name: /Règles/ }).click()
  await expect(page.locator('[data-test="market-workforce-defaults"]')).toBeVisible()
  expect(bad).toEqual([])
})

test('Company : framework « to review », establishments with zone and warning, place attached', async ({ page }) => {
  test.setTimeout(3 * 60 * 1000)
  const bad = watch(page)
  await loginCompany(page, 'owner@leezr.test', PASSWORD)
  // ADR-919 : the applicable framework (convention + country rules check) lives in the Convention tab
  await page.goto('/company/workforce/settings/convention', { waitUntil: 'networkidle' })
  await expect(page.locator('[data-test="wt-legal-to-review"]')).toContainText('à revoir')

  await page.goto('/company/workforce/organization/establishments', { waitUntil: 'networkidle' })
  const name = `Établissement E2E ${Date.now()}`
  await page.locator('[data-test="org-est-create"]').click()
  await page.locator('[data-test="org-est-name"] input').fill(name)
  await page.locator('[data-test="org-est-submit"]').click()
  await expect(page.locator('[data-test="org-establishments"]')).toContainText(name)
  const list = await apiRequest(page, { path: '/api/workforce/establishments' })
  const mine = list.json.establishments.find(e => e.name === name)
  const outside = await apiRequest(page, { method: 'PUT', path: `/api/workforce/establishments/${mine.id}`, body: { name, timezone: 'America/New_York' } })
  expect(outside.status).toBe(200)
  expect(outside.json.warnings.length).toBe(1) // a zone outside the Market is reported

  await page.goto('/company/workforce/organization/locations', { waitUntil: 'networkidle' })
  await page.locator('[data-test="org-loc-create"]').click()
  await expect(page.locator('[data-test="org-loc-establishment"]')).toBeVisible()
  await page.keyboard.press('Escape')
  await apiRequest(page, { method: 'POST', path: `/api/workforce/establishments/${mine.id}/archive`, body: { archived: true } })
  expect(bad).toEqual([])
})
