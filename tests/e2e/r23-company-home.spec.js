import { expect, test } from './support/guarded.js'
import { loginCompany } from './helpers.js'
import { geometryAudit, stretchLabels } from './support/ui-geometry.js'

// R2.3 LEEZR ONE — Company home acceptance skeleton. RED by design (no implementation yet).
// Contract: docs/bmad/product-completion/R2-leezr-one/R2.3/FRAMING.md §6. Marked clone only (ADR-831) :
//   E2E_BASE_URL=… npx playwright test tests/e2e/r23-company-home.spec.js --workers=1
test.describe.configure({ timeout: 300000 })

const RULES = ['overlaps', 'spills', 'truncated', 'clipped', 'placeholders', 'rows', 'icons', 'fonts']
const WIDTHS = [1280, 1440, 390]

async function openHome(browser, { who = 'owner@leezr.test', width = 1440, locale = 'fr' } = {}) {
  const context = await browser.newContext({ locale: locale === 'en' ? 'en-GB' : 'fr-FR', viewport: { width, height: width < 600 ? 844 : 900 } })
  if (locale !== 'fr')
    await context.addCookies([{ name: '-language', value: locale, url: process.env.E2E_BASE_URL }])
  const page = await context.newPage()
  await loginCompany(page, who)
  await page.goto('/home', { waitUntil: 'load' })
  await page.waitForLoadState('networkidle').catch(() => {})
  await page.evaluate(() => document.fonts.ready)

  return { context, page }
}

test('header: sober B1 replaces AppPageHero (one heading, one sentence)', async ({ browser }) => {
  const { context, page } = await openHome(browser)
  await expect(page.locator('.lz-hero--workspace, [data-test^="workspace-hero"]')).toHaveCount(0)
  await expect(page.locator('[data-test="r23-home-header"] h1')).toHaveCount(1)
  await expect(page.locator('[data-test="r23-home-header"] p')).toHaveCount(1)
  await context.close()
})

test('blocks in sketch order for the owner : day band, priorities, activity', async ({ browser }) => {
  const { context, page } = await openHome(browser)
  for (const id of ['r23-home-day', 'r23-home-priorities', 'r23-home-activity'])
    await expect(page.locator(`[data-test="${id}"]`)).toBeVisible()
  const cells = page.locator('[data-test="r23-home-day"] [data-test="r23-home-day-cell"]')
  expect(await cells.count()).toBeGreaterThan(0)
  expect(await cells.count()).toBeLessThanOrEqual(4)
  expect(await page.locator('[data-test="r23-home-priority-row"]').count()).toBeLessThanOrEqual(4)
  await context.close()
})

test('« En direct » only when the live client is live', async ({ browser }) => {
  const { context, page } = await openHome(browser)
  const status = await page.evaluate(() => window.__leezrLive?.status ?? null)
  const live = page.locator('[data-test="r23-home-live"]')
  await expect(live).toHaveAttribute('data-status', status ?? 'missing')
  if (status !== 'live')
    await expect(live).not.toContainText(/En direct|Live/i)
  await context.close()
})

test('plain member never sees prices, plans or quota', async ({ browser }) => {
  const { context, page } = await openHome(browser, { who: 'salarie@leezr.test' })
  await expect(page.locator('[data-test="r23-home-root"]')).toBeVisible()
  await expect(page.locator('[data-test="r23-home-offer"]')).toHaveCount(0)
  await expect(page.locator('[data-test="r23-home-day"]')).toHaveCount(0)
  const text = await page.locator('main').innerText()
  expect(text).not.toMatch(/€|abonnement|subscription|collaborateurs sur \d+ inclus|Comparer les abonnements/i)
  await context.close()
})

test('manager never sees the offer panel', async ({ browser }) => {
  const { context, page } = await openHome(browser, { who: 'manager@leezr.test' })
  await expect(page.locator('[data-test="r23-home-root"]')).toBeVisible()
  await expect(page.locator('[data-test="r23-home-offer"]')).toHaveCount(0)
  await context.close()
})

test('loading : day band skeleton has --n cells and CLS < 0.05 (390 and 1440, slow network)', async ({ browser }) => {
  for (const width of [390, 1440]) {
    const context = await browser.newContext({ viewport: { width, height: width < 600 ? 844 : 900 }, deviceScaleFactor: 2 })
    const page = await context.newPage()
    await loginCompany(page)
    await page.addInitScript(() => {
      window.__cls = 0
      new PerformanceObserver(l => { for (const e of l.getEntries()) if (!e.hadRecentInput) window.__cls += e.value }).observe({ type: 'layout-shift', buffered: true })
    })
    await page.route('**/api/**', async r => { await new Promise(res => setTimeout(res, 800)); await r.continue() })
    await page.goto('/home')
    const skeleton = page.locator('[data-test="r23-home-day"][aria-busy="true"] [data-test="r23-home-day-cell"]')
    await expect(skeleton.first()).toBeVisible()
    expect(await skeleton.count()).toBeGreaterThan(1)
    await page.waitForLoadState('networkidle')
    await page.waitForTimeout(1500)
    expect(await page.evaluate(() => window.__cls)).toBeLessThan(0.05)
    await context.close()
  }
})

test('error : a failing provider keeps the block box and offers « Réessayer »', async ({ browser }) => {
  const context = await browser.newContext({ viewport: { width: 1440, height: 900 } })
  const page = await context.newPage()
  await loginCompany(page)
  await page.goto('/home')
  const box = page.locator('[data-test="r23-home-priorities"]')
  await expect(box).toBeVisible()
  const before = (await box.boundingBox()).height
  await page.route('**/dashboard/priorities**', r => r.fulfill({ status: 500, body: '{}' }))
  await page.route('**/decisions**', r => r.fulfill({ status: 500, body: '{}' }))
  await page.reload()
  await expect(box.locator('[data-test="r23-home-retry"]')).toBeVisible()
  expect(Math.abs((await box.boundingBox()).height - before)).toBeLessThan(2)
  await context.close()
})

test('two sessions : a decision in A updates B without reload', async ({ browser }) => {
  const a = await openHome(browser)
  const b = await openHome(browser, { who: 'admin@leezr.test' })
  const todo = b.page.locator('[data-test="r23-home-day-cell"][data-key="todo"] [data-test="r23-home-value"]')
  const before = Number(await todo.innerText())
  await a.page.goto('/company/workforce/leave')
  await a.page.locator('[data-test="decision-approve"]').first().click()
  await expect.poll(async () => Number(await todo.innerText()), { timeout: 30000 }).toBe(before - 1)
  await a.context.close()
  await b.context.close()
})

for (const width of WIDTHS) {
  for (const locale of ['fr', 'en']) {
    for (const long of [false, true]) {
      test(`geometry guard /home — ${width} ${locale}${long ? ' long labels' : ''}`, async ({ browser }) => {
        const { context, page } = await openHome(browser, { width, locale })
        await expect(page.locator('[data-test="r23-home-root"]')).toBeVisible()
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
