import fs from 'node:fs'
import { expect, test } from './support/guarded.js'
import { loginCompany, loginPlatform } from './helpers.js'
import { geometryAudit, stretchLabels } from './support/ui-geometry.js'

// MF-DS / Design Guardian — PERMANENT UI geometry guard (R2.2 LEEZR ONE). Not a one-off recipe : it runs on every
// release reception, like the reference specs (docs/bmad/product-completion/R2.2/RECEPTION.md § Permanent guard).
//
// The transverse components are checked where people meet them — the main Company screens at 1280, 1440 and a phone
// (390), in French and in English, then again with every short label of the toggles, tabs, segmented controls and chip
// groups stretched to a long, translated-length label (long + dynamic content) ; the Platform and the employee's own
// space at 1440 and 390 :
//   • overlap       : two siblings of one group (toggle buttons, tabs, chips, actions, the columns of a row) — forbidden ;
//   • spill         : a label outside its control (button, chip, tab, list item, field, label, table head) — forbidden ;
//   • clipped       : text cut by a box that hides its overflow (a tile, a toggle, a card) — forbidden ;
//   • truncation    : allowed ONLY when intentional (ellipsis or line clamp) AND the full text is offered (title) ;
//   • placeholder   : a hint cut by its field — forbidden ;
//   • filter line   : the fields, buttons and toggles of one visual line share their top, height and type size ;
//   • icon          : off its control's centre line by more than 2.5 px — forbidden ;
//   • type          : two type sizes inside one group (toggle, tabs, chips, a filter line) — forbidden.
// A full-page screenshot of each screen and variant is kept for human inspection (E2E_OUT, default test-results).
//   npx playwright test tests/e2e/ui-geometry-guard.spec.js   [E2E_GEOMETRY_PAGES=/home,/company/settings]
test.describe.configure({ timeout: 1200000 })

const OUT = process.env.E2E_OUT ? `${process.env.E2E_OUT}/ui-geometry` : 'test-results/ui-geometry'

const COMPANY = [
  '/home',
  '/company/documents/todo',
  '/company/documents/company',
  '/company/documents/people',
  '/company/documents/people?view=generated&employee=2',
  '/company/people',
  '/company/workforce/leave',
  '/company/workforce/planning',
  '/company/settings',
]

const PLATFORM = ['/platform/dashboard/overview', '/platform/companies', '/platform/billing/overview', '/platform/settings']
const EMPLOYEE = ['/company/my-space/today', '/home']

const RUNS = [
  { space: 'company', who: 'owner@leezr.test', pages: COMPANY, width: 1440, locale: 'fr' },
  { space: 'company', who: 'owner@leezr.test', pages: COMPANY, width: 1280, locale: 'fr' },
  { space: 'company', who: 'owner@leezr.test', pages: COMPANY, width: 390, locale: 'fr' },
  { space: 'company', who: 'owner@leezr.test', pages: COMPANY, width: 1440, locale: 'en' },
  { space: 'company', who: 'owner@leezr.test', pages: COMPANY, width: 1440, locale: 'fr', long: true },
  { space: 'company', who: 'owner@leezr.test', pages: COMPANY, width: 390, locale: 'fr', long: true },
  { space: 'platform', who: 'platform', pages: PLATFORM, width: 1440, locale: 'fr' },
  { space: 'platform', who: 'platform', pages: PLATFORM, width: 390, locale: 'fr' },
  { space: 'employee', who: 'salarie@leezr.test', pages: EMPLOYEE, width: 1440, locale: 'fr' },
  { space: 'employee', who: 'salarie@leezr.test', pages: EMPLOYEE, width: 390, locale: 'fr' },
]

const ONLY = process.env.E2E_GEOMETRY_PAGES ? process.env.E2E_GEOMETRY_PAGES.split(',') : null

const RULES = ['overlaps', 'spills', 'truncated', 'clipped', 'placeholders', 'rows', 'icons', 'fonts']

for (const run of RUNS) {
  const label = `${run.space} ${run.width} ${run.locale}${run.long ? ' long labels' : ''}`

  test(`UI geometry — ${label}`, async ({ browser }) => {
    fs.mkdirSync(OUT, { recursive: true })

    const context = await browser.newContext({ locale: run.locale === 'en' ? 'en-GB' : 'fr-FR', viewport: { width: run.width, height: run.width < 600 ? 844 : 900 } })
    if (run.locale !== 'fr')
      await context.addCookies([{ name: '-language', value: run.locale, url: process.env.E2E_BASE_URL }])
    const page = await context.newPage()
    const errors = []

    page.on('pageerror', e => { if (!/^\[(?:GET|POST|PUT|PATCH|DELETE)\]/.test(e.message)) errors.push(e.message.slice(0, 200)) })
    if (run.who === 'platform')
      await loginPlatform(page)
    else
      await loginCompany(page, run.who)

    const findings = {}
    for (const path of (ONLY ? run.pages.filter(p => ONLY.includes(p)) : run.pages)) {
      await page.goto(path, { waitUntil: 'load' })
      await page.waitForLoadState('networkidle').catch(() => {})
      await page.evaluate(() => document.fonts.ready)
      await page.waitForTimeout(1200)
      if (run.long)
        await page.evaluate(stretchLabels)
      await page.waitForTimeout(200)

      const found = await page.evaluate(geometryAudit)
      const file = `${run.space}-${path.replace(/[^a-z0-9]+/gi, '_').replace(/^_|_$/g, '')}-${run.width}-${run.locale}${run.long ? '-long' : ''}`

      await page.screenshot({ path: `${OUT}/${file}.png`, fullPage: true })
      for (const rule of RULES) {
        if (found[rule].length)
          findings[`${path} · ${rule}`] = found[rule]
      }
    }

    fs.writeFileSync(`${OUT}/findings-${run.space}-${run.width}-${run.locale}${run.long ? '-long' : ''}.json`, JSON.stringify(findings, null, 1))
    expect(findings, `geometry defects at ${label} (screenshots : ${OUT})`).toEqual({})
    expect(errors).toEqual([])
    await context.close()
  })
}
