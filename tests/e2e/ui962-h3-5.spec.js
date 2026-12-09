// ADR-962.30 (H3.5 : C-042, C-039) — the contract register kept (status, the contract's own sheet, a direct link to the
// right person file) ; « Annonces » : two named views, plain words, empty state, same functions and rights.
// Read-only recipe : desktop and phone, the owner and limited profiles.
import { expect, test } from '@playwright/test'
import { FIXTURE_PASSWORD, loginCompany } from './helpers.js'

test.describe.configure({ mode: 'serial' })

const asUser = async (page, who) => {
  await page.context().clearCookies()
  await loginCompany(page, `${who}@leezr.test`, FIXTURE_PASSWORD)
}

for (const device of ['desktop', 'mobile']) {
  test(`C-042 contracts : status, the contract sheet, then the right person file — ${device}`, async ({ page }) => {
    test.setTimeout(180000)
    if (device === 'mobile') await page.setViewportSize({ width: 390, height: 844 })
    await asUser(page, 'owner')
    await page.goto('/company/workforce/contracts', { waitUntil: 'load' })
    await page.locator('[data-test="contracts-filter"]').waitFor({ timeout: 30000 })
    await page.waitForTimeout(1500)
    const seen = { filters: await page.locator('[data-test^="contracts-filter-"]').count() }
    const rows = device === 'mobile'
      ? page.locator('[data-test="contracts-mobile-list"] .v-list-item, [data-test="contracts-mobile-list"] .v-card')
      : page.locator('[data-test="contracts-table"] tbody tr')
    seen.rows = await rows.count()
    await rows.first().click()
    const sheet = page.locator('[data-test="contract-sheet"]')
    await sheet.waitFor({ timeout: 30000 })
    await page.waitForTimeout(2000)
    seen.sheet_text = (await sheet.innerText()).length
    await page.screenshot({ path: `docs/bmad/ui962-h3/h3-5-contract-sheet-${device}.png` })
    await page.locator('[data-test="contract-sheet-open-file"]').click()
    await page.waitForURL(/\/company\/people\/[^/]+\/contract/, { timeout: 30000 })
    await page.waitForTimeout(2500)
    seen.file_url = new URL(page.url()).pathname.replace(/people\/[^/]+/, 'people/:ref')
    seen.file_tab = (await page.locator('.v-tab--selected, [aria-selected="true"]').first().innerText().catch(() => '')).trim()
    console.log(`[h3.5 contracts ${device}]`, JSON.stringify(seen))
    expect(seen.filters).toBeGreaterThan(2)
    expect(seen.rows).toBeGreaterThan(0)
    expect(seen.sheet_text).toBeGreaterThan(50)
    expect(seen.file_url).toBe('/company/people/:ref/contract')
    expect(seen.file_tab).toMatch(/Doc|contrat/i) // phone : short label « Docs »
  })
}

for (const device of ['desktop', 'mobile']) {
  test(`C-039 Annonces : two named views, plain words, publishing kept — ${device}`, async ({ page }) => {
    test.setTimeout(150000)
    if (device === 'mobile') await page.setViewportSize({ width: 390, height: 844 })
    await asUser(page, 'owner')
    await page.goto('/company/workforce/communications', { waitUntil: 'load' })
    await page.locator('.v-tab').first().waitFor({ timeout: 30000 })
    await page.waitForTimeout(1500)
    const body = await page.locator('main, .layout-page-content').first().innerText()
    const seen = {
      title: await page.locator('h1, h2, h3, h4, h5').filter({ hasText: /^Annonces$/ }).count(),
      tabs: await page.locator('.v-tab').allInnerTexts(),
      jargon: /eIDAS|recommandé électronique|accusé technique|reporting/i.test(body),
      new_btn: await page.locator('[data-test="announcement-new"]').count(),
      list_or_empty: await page.locator('[data-test^="announcement-"], [data-test="announcements-empty"]').count(),
    }
    await page.screenshot({ path: `docs/bmad/ui962-h3/h3-5-announcements-${device}.png` })
    await page.locator('.v-tab').filter({ hasText: 'Indicateurs RH' }).click()
    await page.locator('[data-test="hr-reporting"]').waitFor({ timeout: 30000 })
    seen.reporting = 1
    console.log(`[h3.5 announcements ${device}]`, JSON.stringify(seen))
    expect(seen.title).toBeGreaterThan(0)
    expect(seen.tabs.map(x => x.trim())).toEqual(['Annonces', 'Indicateurs RH'])
    expect(seen.jargon).toBe(false)
    expect(seen.new_btn).toBe(1)
    expect(seen.list_or_empty).toBeGreaterThan(0)
  })
}

test('C-039 / C-042 limited profiles keep their rights (no widening)', async ({ page }) => {
  test.setTimeout(150000)
  const seen = {}
  for (const who of ['manager', 'salarie']) {
    await asUser(page, who)
    await page.goto('/company/workforce/contracts', { waitUntil: 'load' })
    await page.waitForTimeout(2500)
    const contracts = new URL(page.url()).pathname
    await page.goto('/company/workforce/communications', { waitUntil: 'load' })
    await page.waitForTimeout(2500)
    seen[who] = { contracts, communications: new URL(page.url()).pathname, publish: await page.locator('[data-test="announcement-new"]').count() }
  }
  console.log('[h3.5 limited]', JSON.stringify(seen))
  expect(seen.salarie.contracts).not.toBe('/company/workforce/contracts')
  expect(seen.salarie.publish).toBe(0)
})
