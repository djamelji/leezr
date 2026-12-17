/* eslint-env node */
import { expect, test } from './support/guarded.js'
import { geometryAudit, stretchLabels } from './support/ui-geometry.js'

// R2.5 LEEZR ONE — Parcours d'inscription acceptance skeleton. RED by design (no implementation yet).
// Contract: docs/bmad/product-completion/R2-leezr-one/R2.5/FRAMING.md §6. Marked clone only (ADR-831), never DEV/PROD :
//   E2E_BASE_URL=… npx playwright test tests/e2e/r25-register.spec.js --workers=1
// The registry lookup is stubbed with page.route (fictitious company) ; no account is created except in « quote drift ».
test.describe.configure({ timeout: 300000 })

const RULES = ['overlaps', 'spills', 'truncated', 'clipped', 'placeholders', 'rows', 'icons', 'fonts']
const WIDTHS = [1280, 1440, 390]
const MOCKUP_AMOUNTS = /29\s?€|79,00\s?€|149\s?€|94,80|38 réglages|Transports Morel|Nicolas Morel/

const LOOKUP = (over = {}) => ({
  registry: 'found', identity: { siret: '00000000000000', name: 'Société Fictive R25', city: 'Ville' }, activity_code: '49.41A',
  candidates: [{ id: 1, name: 'Convention A' }, { id: 2, name: 'Convention B' }], suggested: 1, needs_choice: false, establishments: [], ...over,
})

async function openRegister(browser, { width = 1440, locale = 'fr', lookup = LOOKUP() } = {}) {
  const context = await browser.newContext({ locale: { en: 'en-GB', ar: 'ar' }[locale] ?? 'fr-FR', viewport: { width, height: width < 600 ? 844 : 900 } })
  if (locale !== 'fr')
    await context.addCookies([{ name: '-language', value: locale, url: process.env.E2E_BASE_URL }])
  const page = await context.newPage()
  await page.route('**/api/register/lookup', route => route.fulfill({ json: lookup }))
  await page.goto('/register', { waitUntil: 'load' })
  await page.waitForLoadState('networkidle').catch(() => {})
  await page.evaluate(() => document.fonts.ready)

  return { context, page }
}

async function findCompany(page) {
  await page.locator('[data-test="r25-siret"] input').fill('00000000000000')
  await page.locator('[data-test="r25-siret-search"]').click()
  await expect(page.locator('[data-test="r25-rail-siret"]')).toHaveAttribute('data-status', 'found')
}

test('rail + stepper : 4 base steps, JobDomain chosen by the user is never replaced by the lookup', async ({ browser }) => {
  const { context, page } = await openRegister(browser)
  await expect(page.locator('[data-test="r25-step"]')).toHaveCount(4)
  const chosen = await page.locator('[data-test="r25-rail-jobdomain"]').getAttribute('data-value')
  await findCompany(page)
  await expect(page.locator('[data-test="r25-rail-jobdomain"]')).toHaveAttribute('data-value', chosen)
  await expect(page.locator('[data-test="r25-rail-jobdomain"]')).toHaveAttribute('data-origin', 'user')
  await context.close()
})

test('dynamic steps : convention step inserted when a choice is needed ; nothing preselected ; « je ne sais pas » present', async ({ browser }) => {
  const { context, page } = await openRegister(browser, { lookup: LOOKUP({ needs_choice: true, suggested: null }) })
  await findCompany(page)
  await expect(page.locator('[data-test="r25-step"]')).toHaveCount(5)
  await page.locator('[data-test="r25-continue"]').click()
  await expect(page.locator('[data-test="r25-convention-option"]:checked, [data-test="r25-convention-option"][aria-checked="true"]')).toHaveCount(0)
  await expect(page.locator('[data-test="r25-convention-option"][data-value="none"]')).toBeVisible()
  await context.close()
})

test('server price : summary amounts equal the server estimate ; no mockup content', async ({ browser }) => {
  const { context, page } = await openRegister(browser)
  const est = page.waitForResponse(r => r.url().includes('/api/public/plans/estimate-registration'))
  await page.goto('/register?step=summary')
  const body = await (await est).json()
  await expect(page.locator('[data-test="r25-summary-total"]')).toHaveAttribute('data-amount-cents', String(body.total_ttc_cents ?? body.total_cents))
  await expect(page.locator('body')).not.toContainText(MOCKUP_AMOUNTS)
  await context.close()
})

test('quote drift : 409 on submit shows the new total and requires re-consent before creation', async ({ browser }) => {
  const { context, page } = await openRegister(browser)
  await page.route('**/api/register', route => route.fulfill({ status: 409, json: { code: 'quote_changed' } }))
  await page.goto('/register?step=summary')
  await page.locator('[data-test="r25-submit"]').click()
  await expect(page.locator('[data-test="r25-quote-changed"]')).toBeVisible()
  await expect(page.locator('[data-test="r25-submit"]')).toBeDisabled()
  await context.close()
})

for (const width of WIDTHS) {
  for (const locale of ['fr', 'en', 'ar']) {
    test(`geometry ${width} ${locale} : 0 finding at every step (+ long labels)`, async ({ browser }) => {
      const { context, page } = await openRegister(browser, { width, locale })
      for (const step of ['company', 'prepared', 'account', 'summary']) {
        await page.goto(`/register?step=${step}`)
        await expect(page.locator(`[data-test="r25-step-${step}"]`)).toBeVisible()
        await stretchLabels(page)
        const findings = await geometryAudit(page, { rules: RULES })
        expect(findings, `${step} ${width} ${locale}`).toEqual([])
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true)
      }
      await context.close()
    })
  }
}

test('RTL : rail on the inline-end side, SIRET and amounts read LTR', async ({ browser }) => {
  const { context, page } = await openRegister(browser, { locale: 'ar' })
  await expect(page.locator('html')).toHaveAttribute('dir', 'rtl')
  const rail = await page.locator('[data-test="r25-rail"]').boundingBox()
  const form = await page.locator('[data-test="r25-form"]').boundingBox()
  expect(rail.x).toBeGreaterThan(form.x)
  await findCompany(page)
  await expect(page.locator('[data-test="r25-rail-siret"] [dir="ltr"]')).toHaveCount(1)
  await context.close()
})

test('CLS < 0.05 at 390 and 1440 while loading', async ({ browser }) => {
  for (const width of [390, 1440]) {
    const { context, page } = await openRegister(browser, { width })
    await expect(page.locator('[data-test="r25-form"]')).toBeVisible()
    const cls = await page.evaluate(() => new Promise(res => {
      let v = 0
      new PerformanceObserver(l => { for (const e of l.getEntries()) if (!e.hadRecentInput) v += e.value }).observe({ type: 'layout-shift', buffered: true })
      setTimeout(() => res(v), 1500)
    }))
    expect(cls).toBeLessThan(0.05)
    await context.close()
  }
})
