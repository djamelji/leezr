// ADR-962.28 (H3.4 : C-057, C-061, C-026/C-029) — configuration out of the daily screens, one destination each :
// the planning library (Réglages › Organisation & RH), simpler HR settings, « Rôles & autorisations » at /company/roles.
// Read-only recipe (no data written) : desktop and phone, the owner and limited profiles, the old addresses.
import { expect, test } from '@playwright/test'
import { FIXTURE_PASSWORD, loginCompany } from './helpers.js'

test.describe.configure({ mode: 'serial' })

const asUser = async (page, who) => {
  await page.context().clearCookies()
  await loginCompany(page, `${who}@leezr.test`, FIXTURE_PASSWORD)
}

for (const device of ['desktop', 'mobile']) {
  test(`C-057 the planning applies templates, the library is configured from Réglages — ${device}`, async ({ page }) => {
    test.setTimeout(180000)
    if (device === 'mobile') await page.setViewportSize({ width: 390, height: 844 })
    await asUser(page, 'owner')
    const seen = {}
    await page.goto('/company/workforce/planning', { waitUntil: 'load' })
    await page.locator('[data-test="plan-view-planning"]').waitFor({ timeout: 30000 })
    seen.modes = await page.locator('.planning-view-switch button').count()
    seen.library_in_planning = await page.locator('[data-test="template-new"]:visible').count()
    if (device === 'mobile') await page.locator('[data-test="planning-more"]').click() // phone : actions in « ⋯ »
    else await page.locator('[data-test="planning-actions-more"]').click()
    await page.locator('[data-test="plan-open-library"]:visible').waitFor({ timeout: 10000 })
    seen.prepare = await page.locator('[data-test="prepare-week-open"]:visible').count() // applies templates
    seen.library_link = await page.locator('[data-test="plan-open-library"]:visible').count()
    await page.keyboard.press('Escape')
    await page.goto('/company/settings', { waitUntil: 'load' })
    const entry = page.locator('[data-test="settings-entry-planning-library"]')
    await entry.waitFor({ timeout: 30000 })
    await entry.click()
    await page.waitForURL(/\/company\/workforce\/planning\/library/, { timeout: 30000 })
    await page.locator('[data-test="planning-library-header"]').waitFor({ timeout: 30000 })
    seen.library_new = await page.locator('[data-test="template-new"]:visible').count()
    seen.library_modes = await page.locator('.planning-view-switch').count()
    await page.screenshot({ path: `docs/bmad/ui962-h3/h3-4-library-${device}.png` })
    // and back : the planning still opens on its week view (the cookie no longer brings it on the library)
    await page.goto('/company/workforce/planning', { waitUntil: 'load' })
    await page.locator('[data-test="plan-view-planning"]').waitFor({ timeout: 30000 })
    seen.back_week = await page.locator('[data-test="template-new"]:visible').count()
    console.log(`[h3.4 planning ${device}]`, JSON.stringify(seen))
    expect(seen.modes).toBe(4)
    expect(seen.library_in_planning).toBe(0)
    expect(seen.prepare).toBeGreaterThan(0)
    expect(seen.library_link).toBe(1)
    expect(seen.library_new).toBeGreaterThan(0)
    expect(seen.library_modes).toBe(0)
    expect(seen.back_week).toBe(0)
  })
}

test('C-057 / C-061 the planning manager sees the library, not the HR settings', async ({ page }) => {
  test.setTimeout(150000)
  await asUser(page, 'manager')
  await page.goto('/company/settings', { waitUntil: 'load' })
  await page.waitForTimeout(3000)
  const seen = {
    library: await page.locator('[data-test="settings-entry-planning-library"]').count(),
    hr: await page.locator('[data-test="settings-entry-workforce-settings"]').count(),
    roles: await page.locator('[data-test="settings-entry-settings-roles"]').count(),
  }
  console.log('[h3.4 manager]', JSON.stringify(seen))
  expect(seen.library).toBe(1)
  expect(seen.hr).toBe(0)
})

for (const device of ['desktop', 'mobile']) {
  test(`C-061 HR settings : no context chips, signature configured elsewhere — ${device}`, async ({ page }) => {
    test.setTimeout(150000)
    if (device === 'mobile') await page.setViewportSize({ width: 390, height: 844 })
    await asUser(page, 'owner')
    await page.goto('/company/workforce/settings/general', { waitUntil: 'load' })
    await page.locator('[data-test="hr-settings-overview"]').waitFor({ timeout: 30000 })
    const tabs = await page.locator('.v-tab').allInnerTexts()
    const seen = { tabs, signature_tab: tabs.some(x => /signature/i.test(x)), chips: await page.locator('.v-window-item--active .v-chip:has(.tabler-world)').count() }
    await page.screenshot({ path: `docs/bmad/ui962-h3/h3-4-hr-settings-${device}.png` })
    // the Réglages › Dossiers entry still opens the signature settings
    await page.goto('/company/workforce/settings/signature', { waitUntil: 'load' })
    await page.waitForTimeout(2500)
    seen.signature_route = new URL(page.url()).pathname
    seen.signature_tab_when_opened = (await page.locator('.v-tab').allInnerTexts()).some(x => /signature/i.test(x))
    console.log(`[h3.4 hr ${device}]`, JSON.stringify(seen))
    expect(seen.signature_tab).toBe(false)
    expect(seen.chips).toBe(0)
    expect(seen.signature_route).toBe('/company/workforce/settings/signature')
    expect(seen.signature_tab_when_opened).toBe(true)
  })
}

for (const device of ['desktop', 'mobile']) {
  test(`C-026 roles : one destination, reached from Réglages, old addresses lead to it — ${device}`, async ({ page }) => {
    test.setTimeout(180000)
    if (device === 'mobile') await page.setViewportSize({ width: 390, height: 844 })
    await asUser(page, 'owner')
    const seen = {}
    await page.goto('/company/settings', { waitUntil: 'load' })
    const entry = page.locator('[data-test="settings-entry-settings-roles"]')
    await entry.waitFor({ timeout: 30000 })
    seen.label = (await entry.innerText()).split('\n')[0]
    await entry.click()
    await page.waitForURL(/\/company\/roles(\?|$)/, { timeout: 30000 })
    await page.locator('[data-test="roles-view"]').waitFor({ timeout: 30000 })
    await page.locator('[data-test="roles-view-roles"]').click()
    await page.waitForTimeout(2000)
    seen.roles_rows = await page.locator('tbody tr:visible, .v-list-item:visible').count()
    await page.screenshot({ path: `docs/bmad/ui962-h3/h3-4-roles-${device}.png` })
    for (const old of ['/company/people/roles?module=workforce', '/company/people?tab=roles']) {
      await page.goto(old, { waitUntil: 'load' })
      await page.waitForURL(/\/company\/roles/, { timeout: 30000 })
      seen[old] = new URL(page.url()).pathname + new URL(page.url()).search
    }
    await page.goto('/company/people', { waitUntil: 'load' })
    await page.waitForTimeout(2500)
    seen.people_roles_tab = await page.locator('[data-test="people-tabs"], [data-test="people-tabs-mobile"]').count()
    console.log(`[h3.4 roles ${device}]`, JSON.stringify(seen))
    expect(seen.label).toMatch(/Rôles & autorisations/)
    expect(seen.roles_rows).toBeGreaterThan(0)
    expect(seen['/company/people/roles?module=workforce']).toBe('/company/roles?module=workforce')
    expect(seen['/company/people?tab=roles']).toBe('/company/roles')
    expect(seen.people_roles_tab).toBe(0)
  })
}

test('C-026 limited profiles : no roles entry, the roles address stays refused', async ({ page }) => {
  test.setTimeout(150000)
  const seen = {}
  for (const who of ['manager', 'salarie']) {
    await asUser(page, who)
    await page.goto('/company/roles', { waitUntil: 'load' })
    await page.waitForTimeout(3000)
    seen[who] = { path: new URL(page.url()).pathname, roles_view: await page.locator('[data-test="roles-view"]').count() }
  }
  console.log('[h3.4 limited]', JSON.stringify(seen))
  for (const v of Object.values(seen)) expect(v.roles_view).toBe(0)
})

for (const device of ['desktop', 'mobile']) {
  test(`ADR-962.29 the Company catalogue shows options only, no native capability as an offer — ${device}`, async ({ page }) => {
    test.setTimeout(150000)
    if (device === 'mobile') await page.setViewportSize({ width: 390, height: 844 })
    await asUser(page, 'owner')
    await page.goto('/company/modules', { waitUntil: 'load' })
    await page.locator('[data-test^="module-card-"]').first().waitFor({ timeout: 30000 })
    const cards = await page.locator('[data-test^="module-card-"]').evaluateAll(els => els.map(e => e.getAttribute('data-test').replace('module-card-', '')))
    const body = await page.locator('main, .layout-page-content').first().innerText()
    const seen = { cards, core: cards.filter(k => k.startsWith('core.')), raw_keys: /modulePreview\./.test(body), plan_wording: /inclus dans votre (plan|formule|offre)/i.test(body) }
    await page.screenshot({ path: `docs/bmad/ui962-h3/h3-4-catalogue-${device}.png` })
    console.log(`[962.29 catalogue ${device}]`, JSON.stringify(seen))
    expect(seen.cards.length).toBeGreaterThan(0)
    expect(seen.core).toEqual([])
    expect(seen.raw_keys).toBe(false)
    expect(seen.plan_wording).toBe(false)
  })
}

for (const device of ['desktop', 'mobile']) {
  test(`C-057 a planning reader (planning_view, no planning_manage) still finds the templates — ${device}`, async ({ page }) => {
    test.setTimeout(150000)
    if (device === 'mobile') await page.setViewportSize({ width: 390, height: 844 })
    await asUser(page, 'rh-nopay')
    await page.goto('/company/workforce/planning', { waitUntil: 'load' })
    await page.locator('[data-test="plan-view-planning"]').waitFor({ timeout: 30000 })
    const menu = page.locator('[data-test="planning-actions-more"]:visible, [data-test="planning-more"]:visible').first()
    if (await menu.count()) await menu.click()
    const link = page.locator('[data-test="plan-open-library"]:visible').first()
    await link.waitFor({ timeout: 15000 })
    await link.click()
    await page.waitForURL(/\/company\/workforce\/planning\/library/, { timeout: 30000 })
    await page.locator('[data-test="planning-library-header"]').waitFor({ timeout: 30000 })
    await page.waitForTimeout(1500)
    const seen = { new_btn: await page.locator('[data-test="template-new"]:visible').count(), libraries: await page.locator('[data-test="week-library-open"]:visible, [data-test="preset-library-open"]:visible').count() }
    console.log(`[h3.4 reader ${device}]`, JSON.stringify(seen))
    expect(seen.new_btn, 'reading only : no creation').toBe(0)
    expect(seen.libraries).toBeGreaterThan(0)
  })
}

test('ADR-962.29 included business features in service are not catalogue cards', async ({ page }) => {
  test.setTimeout(120000)
  await asUser(page, 'owner')
  await page.goto('/company/modules', { waitUntil: 'load' })
  await page.locator('[data-test^="module-card-"]').first().waitFor({ timeout: 30000 })
  const shipments = await page.locator('[data-test="module-card-logistics_shipments"]').count()
  const includedFilter = await page.locator('[data-test="modules-filter-included"]').count()
  console.log('[962.29 included]', JSON.stringify({ shipments, includedFilter }))
  expect(shipments, 'Expéditions is included and in service : used from its tools, not sold').toBe(0)
  expect(includedFilter).toBe(0)
})
