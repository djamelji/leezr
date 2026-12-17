import { expect, test } from './support/guarded.js'
import { loginCompany } from './helpers.js'
import { geometryAudit, stretchLabels } from './support/ui-geometry.js'

// R2.4 LEEZR ONE — Catalogue + Mes modules acceptance skeleton. RED by design (no implementation yet).
// Contract: docs/bmad/product-completion/R2-leezr-one/R2.4/FRAMING.md §6. Marked clone only (ADR-831) :
//   E2E_BASE_URL=… npx playwright test tests/e2e/r24-modules.spec.js --workers=1
// Personas `modules-only@` / `billing-only@` are created by a clone-guarded fixture script at implementation (not the seeders).
test.describe.configure({ timeout: 300000 })

const RULES = ['overlaps', 'spills', 'truncated', 'clipped', 'placeholders', 'rows', 'icons', 'fonts']
const WIDTHS = [1280, 1440, 390]
const PRICE_TEXT = /€|£|\$|HT\b|\/\s?mois|per month|abonnement|subscription/i

async function openModules(browser, { who = 'owner@leezr.test', width = 1440, locale = 'fr', view = 'catalogue' } = {}) {
  const context = await browser.newContext({ locale: { en: 'en-GB', ar: 'ar' }[locale] ?? 'fr-FR', viewport: { width, height: width < 600 ? 844 : 900 } })
  if (locale !== 'fr')
    await context.addCookies([{ name: '-language', value: locale, url: process.env.E2E_BASE_URL }])
  const page = await context.newPage()
  await loginCompany(page, who)
  await page.goto(`/company/modules?view=${view}`, { waitUntil: 'load' })
  await page.waitForLoadState('networkidle').catch(() => {})
  await page.evaluate(() => document.fonts.ready)

  return { context, page }
}

test('two views, two tabs only (D-4) ; tab count = rows of Mes modules', async ({ browser }) => {
  const { context, page } = await openModules(browser)
  await expect(page.locator('[data-test="r24-tab"]')).toHaveCount(2)
  const tabCount = Number(await page.locator('[data-test="r24-tab-mine"]').getAttribute('data-count'))
  await page.locator('[data-test="r24-tab-mine"]').click()
  await expect(page.locator('[data-test="r24-mine-row"]')).toHaveCount(tabCount)
  await context.close()
})

test('catalogue blocks : search, domains, sort, rows, « afficher plus » ; no third-party integration block (D-2)', async ({ browser }) => {
  const { context, page } = await openModules(browser)
  for (const id of ['r24-catalogue-search', 'r24-catalogue-domains', 'r24-catalogue-sort', 'r24-catalogue-list'])
    await expect(page.locator(`[data-test="${id}"]`)).toBeVisible()
  expect(await page.locator('[data-test="r24-catalogue-row"]').count()).toBeLessThanOrEqual(6)
  await expect(page.locator('[data-test="r24-integrations"]')).toHaveCount(0)
  await expect(page.getByText(/Mobilic|Geotab|Webfleet|Amazon Logistics|Mentor/)).toHaveCount(0)
  await context.close()
})

test('server price : every displayed amount equals GET /modules list_price', async ({ browser }) => {
  const { context, page } = await openModules(browser)
  const api = await page.evaluate(async () => (await fetch('/api/modules', { credentials: 'include', headers: { Accept: 'application/json' } })).json())
  const priced = (api.modules ?? api).filter(m => m.list_price)
  for (const m of priced) {
    const cell = page.locator(`[data-test="r24-catalogue-row"][data-key="${m.key}"] [data-test="r24-price"]`)
    if (await cell.count())
      await expect(cell).toHaveAttribute('data-amount-cents', String(m.list_price.amount_cents))
  }
  await context.close()
})

test('no CTA on non purchasable or upcoming modules', async ({ browser }) => {
  const { context, page } = await openModules(browser)
  await expect(page.locator('[data-test="r24-catalogue-row"][data-purchasable="false"] [data-test="r24-action-activate"]')).toHaveCount(0)
  const upcoming = page.locator('[data-test="r24-upcoming-row"]')
  await expect(upcoming.locator('button, [data-test^="r24-action"]')).toHaveCount(0)
  await expect(upcoming.locator('[data-test="r24-price"]')).toHaveCount(0)
  await context.close()
})

test('persona modules.manage only : paid CTA disabled with reason, no enable request sent', async ({ browser }) => {
  const { context, page } = await openModules(browser, { who: 'modules-only@leezr.test' })
  const enableCalls = []
  page.on('request', r => { if (/\/modules\/[^/]+\/enable/.test(r.url())) enableCalls.push(r.url()) })
  const paid = page.locator('[data-test="r24-catalogue-row"][data-paid="true"]').first()
  await expect(paid.locator('[data-test="r24-action-activate"]')).toBeDisabled()
  await expect(paid.locator('[data-test="r24-action-reason"]')).toBeVisible()
  expect(enableCalls).toEqual([])
  await context.close()
})

test('persona billing.manage only : page readable, no activation control', async ({ browser }) => {
  const { context, page } = await openModules(browser, { who: 'billing-only@leezr.test' })
  await expect(page.locator('[data-test="r24-catalogue-list"]')).toBeVisible()
  await expect(page.locator('[data-test="r24-action-activate"]:not([disabled])')).toHaveCount(0)
  await context.close()
})

test('plain member never sees the page nor a price', async ({ browser }) => {
  const { context, page } = await openModules(browser, { who: 'bob@leezr.test' })
  await expect(page.locator('[data-test="r24-catalogue-list"]')).toHaveCount(0)
  await expect(page.locator('nav [data-test="nav-modules"]')).toHaveCount(0)
  const api = await page.evaluate(async () => (await fetch('/api/modules', { credentials: 'include', headers: { Accept: 'application/json' } })).text())
  expect(api).not.toMatch(/"(addon_pricing|list_price|contracted_amount_cents)":\s*[{\d]/)
  expect(await page.locator('body').innerText()).not.toMatch(PRICE_TEXT)
  await context.close()
})

test('Mes modules : counters sum to row count, one primary action per row', async ({ browser }) => {
  const { context, page } = await openModules(browser, { view: 'mine' })
  const counters = page.locator('[data-test="r24-mine-counter"]')
  let sum = 0
  for (const c of await counters.all())
    sum += Number(await c.getAttribute('data-count'))
  expect(sum).toBe(await page.locator('[data-test="r24-mine-row"]').count())
  for (const r of await page.locator('[data-test="r24-mine-row"]').all())
    expect(await r.locator('[data-test="r24-primary-action"]').count()).toBeLessThanOrEqual(1)
  await expect(page.getByText(/Dernière activité|Last activity/)).toHaveCount(0)
  await context.close()
})

test('error keeps the box and offers « Réessayer »', async ({ browser }) => {
  const context = await browser.newContext({ viewport: { width: 1440, height: 900 } })
  const page = await context.newPage()
  await loginCompany(page, 'owner@leezr.test')
  await page.route('**/api/modules', r => r.fulfill({ status: 500, body: '{}' }))
  await page.goto('/company/modules?view=catalogue')
  const box = page.locator('[data-test="r24-catalogue-list"]')
  await expect(box.locator('[data-test="r24-retry"]')).toBeVisible()
  expect((await box.boundingBox()).height).toBeGreaterThan(200)
  await context.close()
})

test('CLS < 0.05 at 390 and 1440 on throttled load', async ({ browser }) => {
  for (const width of [390, 1440]) {
    const { context, page } = await openModules(browser, { width })
    const cls = await page.evaluate(() => window.__r24Cls ?? null)
    expect(cls).not.toBeNull()
    expect(cls).toBeLessThan(0.05)
    await context.close()
  }
})

test('two sessions : activation in A shows in B without reload', async ({ browser }) => {
  const a = await openModules(browser, { view: 'mine' })
  const b = await openModules(browser, { view: 'mine' })
  const row = a.page.locator('[data-test="r24-mine-row"][data-active="false"][data-paid="false"]').first()
  const key = await row.getAttribute('data-key')
  await row.locator('[data-test="r24-primary-action"]').click()
  await a.page.locator('[data-test="r24-confirm"]').click()
  await expect(b.page.locator(`[data-test="r24-mine-row"][data-key="${key}"]`)).toHaveAttribute('data-active', 'true', { timeout: 30000 })
  await a.context.close()
  await b.context.close()
})

for (const view of ['catalogue', 'mine']) {
  for (const width of WIDTHS) {
    for (const locale of ['fr', 'en', 'ar']) {
      for (const long of [false, true]) {
        test(`geometry guard /company/modules?view=${view} — ${width} ${locale}${long ? ' long labels' : ''}`, async ({ browser }) => {
          const { context, page } = await openModules(browser, { width, locale, view })
          await expect(page.locator(`[data-test="r24-${view}-root"]`)).toBeVisible()
          if (locale === 'ar')
            await expect(page.locator('html')).toHaveAttribute('dir', 'rtl')
          if (long)
            await page.evaluate(stretchLabels)
          const found = await page.evaluate(geometryAudit)
          const findings = Object.fromEntries(RULES.filter(r => found[r].length).map(r => [r, found[r]]))
          expect(findings).toEqual({})
          expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)
          await context.close()
        })
      }
    }
  }
}
