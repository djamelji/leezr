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
  expect(await page.locator('[data-test="r23-home-priority-row"]:visible').count()).toBeLessThanOrEqual(4)
  await context.close()
})

test('« En direct » only when the live client is live', async ({ browser }) => {
  const { context, page } = await openHome(browser)
  const live = page.locator('[data-test="r23-home-live"]')
  await expect(live).toHaveAttribute('data-status', /^(live|syncing|degraded|offline)$/)
  const status = await live.getAttribute('data-status')
  if (status === 'live')
    await expect(live).toContainText('En direct')
  else
    await expect(live).not.toContainText(/En direct|Live/i)
  await context.close()
})

test('plain member never sees prices, plans or quota', async ({ browser }) => {
  // the employee of the fixture : no billing right → no offer, no plan, no price ; no team figure either
  const { context, page } = await openHome(browser, { who: 'salarie@leezr.test' })
  await expect(page.locator('main')).toBeVisible()
  await page.waitForTimeout(1500)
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

test('error : a failing provider keeps the block box (the reserved loading box) and offers « Réessayer »', async ({ browser }) => {
  const context = await browser.newContext({ viewport: { width: 1440, height: 900 } })
  const page = await context.newPage()
  await loginCompany(page)
  let release
  const held = new Promise(res => { release = res })
  await page.route('**/api/dashboard/priorities**', async r => { await held; await r.fulfill({ status: 500, contentType: 'application/json', body: '{}' }) })
  await page.goto('/home')
  const box = page.locator('[data-test="r23-home-priorities"] .lz-prio__box')
  await expect(box).toHaveAttribute('aria-busy', 'true')
  const reserved = (await box.boundingBox()).height
  release()
  await expect(page.locator('[data-test="r23-home-retry"]')).toBeVisible()
  expect(Math.abs((await box.boundingBox()).height - reserved)).toBeLessThan(2)
  await context.close()
})

test('two sessions : a shipment created in A reaches the day band of B without reload', async ({ browser }) => {
  const b = await openHome(browser)
  const cell = b.page.locator('[data-test="r23-home-day-cell"][data-key="shipments"] [data-test="r23-home-value"]')
  test.skip(!(await cell.count()), 'no shipments module for this company')
  await expect(cell).toBeVisible()
  const before = Number(await cell.innerText())
  const reloads = []
  b.page.on('framenavigated', f => { if (f === b.page.mainFrame()) reloads.push(f.url()) })
  // session A : the same company, another browser — a shipment scheduled today (the request the shipments form sends)
  const a = await browser.newContext()
  const pa = await a.newPage()
  await loginCompany(pa)
  const status = await pa.evaluate(async () => {
    const cid = decodeURIComponent((document.cookie.match(/(?:^|; )currentCompanyId=([^;]+)/) || [])[1] || '')
    const xsrf = decodeURIComponent((document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/) || [])[1] || '')
    const h = { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-Company-Id': cid, 'X-XSRF-TOKEN': xsrf }
    // the server's day (the recipe clock), in the company's wall clock : late in that day
    const day = ((await (await fetch('/api/workforce/cockpit?view=summary', { credentials: 'include', headers: h })).json()).now_wall || '').slice(0, 10)
    const r = await fetch('/api/shipments', { method: 'POST', credentials: 'include', headers: h,
      body: JSON.stringify({ origin_address: 'R2.3 two sessions', destination_address: 'Rungis', scheduled_at: `${day} 23:00` }) })

    return r.status
  })
  expect(status, 'the shipment is created').toBeLessThan(300)
  await expect.poll(async () => Number(await cell.innerText()), { timeout: 45000 }).toBe(before + 1)
  expect(reloads, 'no reload of B').toEqual([])
  await a.close()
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
