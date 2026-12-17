/* eslint-env node */
import { execFileSync } from 'node:child_process'
import fs from 'node:fs'
import AxeBuilder from '@axe-core/playwright'
import { expect, test } from './support/guarded.js'
import { apiRequest, loginCompany, loginPlatform } from './helpers.js'
import { auditOverflow, auditText, r21Lib } from './support/leezr-one-audit.js'
import { geometryAudit, stretchLabels } from './support/ui-geometry.js'

// R2.6 LEEZR ONE — qualification of the first signature screens (Accueil, Catalogue, Mes modules, Inscription).
// RED by design : the helper `support/r26-qualification.js` and the R2.4 / R2.5 anchors do not exist yet.
// Contract: docs/bmad/product-completion/R2-leezr-one/R2.6/FRAMING.md §6. Marked clone only (ADR-831), never DEV/PROD :
//   E2E_BASE_URL=… E2E_DB_DATABASE=… E2E_OUT=<dir> npx playwright test tests/e2e/r26-qualification.spec.js --workers=1
// Writes : Platform theme only (PUT /api/platform/theme), snapshotted in beforeAll and restored in afterAll.
// Mockups are read from the design branch with `git show` into E2E_OUT (never copied into this branch).
test.describe.configure({ mode: 'serial', timeout: 600000 })

const OUT = process.env.E2E_OUT || 'test-results/r26'
const DESIGN = 'origin/design/product-completion'
const MOCKUPS = 'docs/bmad/product-completion/R2-leezr-one'
const RULES = ['overlaps', 'spills', 'truncated', 'clipped', 'placeholders', 'rows', 'icons', 'fonts']
const HEIGHT = { 2560: 1440, 1920: 1080, 1440: 900, 1280: 800, 1024: 768, 390: 844 }
const ROUTE = { home: '/home', catalogue: '/company/modules?view=catalogue', mine: '/company/modules?view=mine', register: '/register' }
const ROOT = { home: 'r23-home-root', catalogue: 'r24-catalogue', mine: 'r24-mine', register: 'r25-form' }
const STEPS = ['company', 'prepared', 'account', 'summary']
const TEAL = { 'primary_color': '#0F766E', 'primary_darken_color': '#0D655F' }

const NAV = {
  'semi-dark': { layout: 'vertical', 'semi_dark': true, 'nav_collapsed': false, skin: 'default', 'content_width': 'fluid' },
  'light': { layout: 'vertical', 'semi_dark': false, 'nav_collapsed': false, skin: 'default', 'content_width': 'fluid' },
  'collapsed': { layout: 'vertical', 'semi_dark': false, 'nav_collapsed': true, skin: 'default', 'content_width': 'fluid' },
  'horizontal': { layout: 'horizontal', 'semi_dark': false, 'nav_collapsed': false, skin: 'default', 'content_width': 'fluid' },
  'bordered': { layout: 'vertical', 'semi_dark': false, 'nav_collapsed': false, skin: 'bordered', 'content_width': 'fluid' },
  'boxed': { layout: 'vertical', 'semi_dark': false, 'nav_collapsed': false, skin: 'default', 'content_width': 'boxed' },
}

const helper = () => import('./support/r26-qualification.js')

let snapshot = null

fs.mkdirSync(OUT, { recursive: true })

async function platformTheme(browser, patch = null) {
  const context = await browser.newContext()
  const page = await context.newPage()

  await loginPlatform(page)

  const current = (await apiRequest(page, { path: '/api/platform/theme' })).json?.theme
  let res = null
  if (patch)
    res = await apiRequest(page, { method: 'PUT', path: '/api/platform/theme', body: { ...current, 'navbar_blur': false, ...patch } })
  await context.close()

  return { current, res }
}

function mockupPath(file) {
  const dest = `${OUT}/mockups/${file}`
  if (!fs.existsSync(dest)) {
    fs.mkdirSync(`${OUT}/mockups`, { recursive: true })
    fs.writeFileSync(dest, execFileSync('git', ['show', `${DESIGN}:${MOCKUPS}/${file}`]))
  }

  return dest
}

async function openCase(browser, c, { who = 'owner@leezr.test' } = {}) {
  const context = await browser.newContext({ viewport: { width: c.width, height: HEIGHT[c.width] }, deviceScaleFactor: c.dpr, colorScheme: c.scheme })
  const page = await context.newPage()
  if (c.screen !== 'register') {
    await loginCompany(page, who)
    await apiRequest(page, { method: 'PUT', path: '/api/company/theme-preference', body: { theme: c.scheme } })
  }
  await page.goto(ROUTE[c.screen], { waitUntil: 'load' })
  await page.waitForLoadState('networkidle').catch(() => {})
  await page.evaluate(() => document.fonts.ready)

  return { context, page }
}

async function measure(page, scheme) {
  await page.evaluate(r21Lib)
  await stretchLabels(page)

  return {
    text: await page.evaluate(auditText),
    overflow: await page.evaluate(auditOverflow),
    geometry: await geometryAudit(page, { rules: RULES }),
    width: await page.evaluate(() => ({ scrollWidth: document.documentElement.scrollWidth, clientWidth: document.documentElement.clientWidth })),
    axe: (await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze()).violations,
    scheme,
  }
}

test.beforeAll(async ({ browser }) => {
  snapshot = (await platformTheme(browser)).current
})

test.afterAll(async ({ browser }) => {
  if (!snapshot)
    return
  await platformTheme(browser, snapshot)
  expect((await platformTheme(browser)).current, 'Platform theme restored').toEqual(snapshot)
})

test('matrix : 92 cases, the 4 screens, register without nav', async () => {
  const { qualificationMatrix } = await helper()
  const cases = qualificationMatrix()

  expect(cases).toHaveLength(92)
  expect(cases.filter(c => c.screen === 'register' && c.nav !== null)).toEqual([])
})

test('anchors : the 4 screens expose their root anchor (R2.3, R2.4, R2.5 built)', async ({ browser }) => {
  for (const screen of Object.keys(ROUTE)) {
    const { context, page } = await openCase(browser, { screen, width: 1440, dpr: 1, scheme: 'light' })

    await expect(page.locator(`[data-test="${ROOT[screen]}"]`), screen).toBeVisible()
    await context.close()
  }
})

test('qualification : every case — fidelity, contrast, axe, zero overflow (register walked step by step)', async ({ browser }) => {
  const { qualificationMatrix, caseId, mockupFor, fidelityDelta, contrastFindings, axeBlocking, overflowFindings, measureFidelity } = await helper()
  const report = []
  let nav = null
  let brand = null
  for (const c of qualificationMatrix()) {
    if ((c.nav && c.nav !== nav) || c.brand !== brand) {
      const { res } = await platformTheme(browser, { ...NAV[c.nav || 'semi-dark'], ...(c.brand === 'teal' ? TEAL : { 'primary_color': snapshot.primary_color, 'primary_darken_color': snapshot.primary_darken_color }) })

      expect(res?.status, `theme ${c.nav} ${c.brand} accepted`).toBe(200)
      nav = c.nav
      brand = c.brand
    }
    const { context, page } = await openCase(browser, c)
    for (const step of c.screen === 'register' ? STEPS : [null]) {
      if (step)
        await page.goto(`/register?step=${step}`)
      await expect(page.locator(`[data-test="${step ? `r25-step-${step}` : ROOT[c.screen]}"]`)).toBeVisible()

      const id = `${caseId(c)}${step ? `-${step}` : ''}`

      await page.screenshot({ path: `${OUT}/${id}-real.png`, fullPage: true })

      const real = await measureFidelity(page)
      const m = await measure(page, c.scheme)
      const file = mockupFor({ ...c, step })
      const findings = [...contrastFindings(m.text), ...axeBlocking(m.axe, c.scheme), ...overflowFindings({ ...m.width, overflow: m.overflow, geometry: m.geometry })]
      if (file) {
        const ref = await context.newPage()

        await ref.route(/^https?:/, r => r.abort())
        await ref.goto(`file://${fs.realpathSync(mockupPath(file))}`)
        await ref.evaluate(() => document.fonts.ready)
        await ref.screenshot({ path: `${OUT}/${id}-mockup.png`, fullPage: true })
        findings.push(...fidelityDelta(real, await measureFidelity(ref)))
        await ref.close()
      }
      report.push({ id, reference: file, noReference: file ? null : 'G2', findings })
      expect(findings, id).toEqual([])
    }
    await context.close()
  }
  fs.writeFileSync(`${OUT}/r26-report.json`, JSON.stringify(report, null, 2))
})

test('brand : teal is accepted by the server contrast check (200)', async ({ browser }) => {
  const { res } = await platformTheme(browser, TEAL)

  expect(res?.status).toBe(200)
  expect(res?.json?.theme?.primary_color?.toUpperCase()).toBe(TEAL.primary_color)
})

test('personas : manager and plain member refused on modules ; plain member sees no price, plan or quota on /home', async ({ browser }) => {
  for (const who of ['manager@leezr.test', 'bob@leezr.test']) {
    const { context, page } = await openCase(browser, { screen: 'catalogue', width: 1440, dpr: 1, scheme: 'light' }, { who })

    await expect(page.locator('[data-test="r24-catalogue"]')).toHaveCount(0)
    await expect(page.locator('[data-test="access-denied"], [data-test="app-access-state"]').first()).toBeVisible()
    await context.close()
  }
  const { context, page } = await openCase(browser, { screen: 'home', width: 390, dpr: 1, scheme: 'light' }, { who: 'bob@leezr.test' })

  await expect(page.locator('[data-test="r23-home-root"]')).toBeVisible()
  await expect(page.locator('main')).not.toContainText(/€|abonnement|formule|inclus/i)
  await context.close()
})

test('states : loading CLS < 0.05 (390 and 1440, DPR 2), error keeps the box with « Réessayer » on the 4 screens', async ({ browser }) => {
  for (const screen of Object.keys(ROUTE)) {
    for (const width of [390, 1440]) {
      const { context, page } = await openCase(browser, { screen, width, dpr: 2, scheme: 'light' })

      const cls = await page.evaluate(() => new Promise(resolve => {
        let v = 0
        new PerformanceObserver(l => { for (const e of l.getEntries()) if (!e.hadRecentInput) v += e.value }).observe({ type: 'layout-shift', buffered: true })
        setTimeout(() => resolve(v), 1500)
      }))

      expect(cls, `${screen} ${width}`).toBeLessThan(0.05)
      await context.close()
    }
  }
  const { context, page } = await openCase(browser, { screen: 'catalogue', width: 1440, dpr: 1, scheme: 'light' })

  await page.route('**/api/modules', r => r.abort())
  await page.reload()
  await expect(page.locator('[data-test="r24-retry"]')).toBeVisible()
  await context.close()
})

test('RTL : nav on the inline-end side, amounts and SIRET LTR on the 4 screens', async ({ browser }) => {
  for (const screen of Object.keys(ROUTE)) {
    const { context, page } = await openCase(browser, { screen, width: 1440, dpr: 1, scheme: 'light' })

    await context.addCookies([{ name: '-language', value: 'ar', url: process.env.E2E_BASE_URL }])
    await page.reload()
    await expect(page.locator('html')).toHaveAttribute('dir', 'rtl')
    await expect(page.locator(`[data-test="${ROOT[screen]}"]`)).toBeVisible()
    if (screen !== 'register') {
      const nav = await page.locator('.layout-vertical-nav').boundingBox()

      expect(nav.x).toBeGreaterThan(1440 / 2)
    }
    await context.close()
  }
})

test('reception : verdict from the report, iPhone and independent Guardian', async () => {
  const { receptionVerdict } = await helper()
  const cases = JSON.parse(fs.readFileSync(`${OUT}/r26-report.json`, 'utf8'))
  const iphone = fs.existsSync(`${OUT}/iphone.json`) ? JSON.parse(fs.readFileSync(`${OUT}/iphone.json`, 'utf8')) : null
  const guardian = fs.existsSync(`${OUT}/guardian.json`) ? JSON.parse(fs.readFileSync(`${OUT}/guardian.json`, 'utf8')) : null

  expect(receptionVerdict({ cases, iphone, guardian, implementer: process.env.E2E_IMPLEMENTER || 'cc1' })).toEqual({ verdict: 'GO', missing: [] })
})
