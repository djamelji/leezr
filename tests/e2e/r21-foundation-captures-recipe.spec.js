import fs from 'node:fs'
import { test } from './support/guarded.js'
import { loginCompany, loginPlatform } from './helpers.js'
import { auditOverflow, auditRawKeys, auditScale, auditStates, auditText, r21Lib } from './support/leezr-one-audit.js'

// R2.1 LEEZR ONE — graphic foundation : before/after captures of the reference screens at identical dimensions, plus
// a measure of the visible text (size/weight couples, families, contrast of every visible text node against its
// effective background), an overflow / truncation scan, the layout shift of a cold load and the external requests.
// The three spaces : Platform (dashboard, a table), Company (home, modules, a table, a form), Employee (self-service).
// Capture only : no assertion on the look, nothing written to the application.
//   E2E_OUT=<dir> E2E_THEME_TAG=before|after [E2E_R21_SET=matrix|nav] [E2E_R21_NAV=<label of the Platform theme set>]
// The navigation modes are Platform settings : the caller sets platform_settings.theme on the clone between runs
// (E2E_R21_SET=nav), the spec never writes a setting.
test.describe.configure({ timeout: 1800000 })

const OUT = process.env.E2E_OUT || '/tmp/r21'
const TAG = process.env.E2E_THEME_TAG || 'after'
const SET = process.env.E2E_R21_SET || 'matrix'
const NAV = process.env.E2E_R21_NAV || 'default'

const ALL_SIZES = [[2560, 1440], [1920, 1080], [1440, 900], [1280, 800], [1024, 768], [390, 844]]

// E2E_R21_SIZES=1440,390 : a quick partial run (the reception uses the full set)
const SIZES = process.env.E2E_R21_SIZES ? ALL_SIZES.filter(([w]) => process.env.E2E_R21_SIZES.split(',').includes(String(w))) : ALL_SIZES

const COMPANY = [['home', '/home'],
  ['modules', '/company/modules'],
  ['table', '/company/people'],
  ['form', '/company/settings'],

  // dense planning screens (timeline ticks, day board axis) : laptop, desktop and phone only
  ['planning', '/company/workforce/planning', { sizes: [1440, 1280, 390], then: page => planningMode(page, 0) }], // the mode is remembered : week explicitly
  ['planning-day', '/company/workforce/planning', { sizes: [1440, 1280, 390], then: page => planningMode(page, 1) }],
  ['planning-month', '/company/workforce/planning', { sizes: [1440, 1280, 390], then: page => planningMode(page, 3) }],
  ['cockpit', '/company/workforce/cockpit', { sizes: [1440, 1280, 390] }]]

// the planning's mode switch (Semaine / Jour / Postes / Mois : `.planning-view-switch` buttons, the test ids are not rendered) — by position, so
// the English and Arabic passes switch too ; fails loudly if the switch is not there
async function planningMode(page, index) {
  await page.locator('.planning-view-switch .v-btn').nth(index).click({ timeout: 5000 })
  await page.waitForTimeout(1500)
}

const PLATFORM = [['platform', '/platform/dashboard/overview'], ['platform-table', '/platform/companies']]
const EMPLOYEE = [['employee', '/company/my-space/today']]
const EMPLOYEE_EMAIL = 'salarie@leezr.test'
const ORIGIN = new URL(process.env.E2E_BASE_URL || 'http://127.0.0.1').host

fs.mkdirSync(OUT, { recursive: true })

const shoot = async (page, file) => {
  await page.screenshot({ path: `${OUT}/${file}.png` })
}

async function settle(page, path) {
  await page.goto(path, { waitUntil: 'load' })
  await page.waitForLoadState('networkidle').catch(() => {})
  await page.evaluate(() => document.fonts.ready)
  await page.waitForTimeout(1800)
}

const network = { external: new Set(), fonts: new Set() }

function record(context) {
  context.on('request', r => {
    const u = new URL(r.url())
    if (u.host !== ORIGIN && !u.protocol.startsWith('data') && !u.protocol.startsWith('blob'))
      network.external.add(u.host)
    if (r.resourceType() === 'font' || /\.(?:woff2?|ttf|otf)$/.test(u.pathname) || /fonts\.(?:googleapis|gstatic)/.test(u.host))
      network.fonts.add(`${u.host === ORIGIN ? '' : u.host}${u.pathname.replace(/-[\w-]{8}\./, '.')}`)
  })

  return context
}

const saveNetwork = name => fs.writeFileSync(`${OUT}/${TAG}-network-${name}.json`, JSON.stringify({ external: [...network.external], fonts: [...network.fonts] }, null, 2))

async function newContext(browser, scheme, dpr, locale = 'fr') {
  const context = record(await browser.newContext({ locale: { en: 'en-GB', ar: 'ar' }[locale] || 'fr-FR', colorScheme: scheme, deviceScaleFactor: dpr, viewport: { width: 1440, height: 900 } }))
  if (locale !== 'fr')
    await context.addCookies([{ name: '-language', value: locale, url: process.env.E2E_BASE_URL }])

  return context
}

async function contexts(browser, scheme, dpr, locale = 'fr') {
  return { company: await newContext(browser, scheme, dpr, locale), platform: await newContext(browser, scheme, dpr, locale), employee: await newContext(browser, scheme, dpr, locale) }
}

async function sweep({ cp, pp, ep }, sizes, scheme, dpr, prefix, audits, states = false) {
  for (const [w, h] of sizes) {
    for (const [page, list] of [[cp, COMPANY], [pp, PLATFORM], [ep, EMPLOYEE]]) {
      await page.setViewportSize({ width: w, height: h })
      for (const [name, path, opts = {}] of list) {
        if (opts.sizes && !opts.sizes.includes(w))
          continue
        await settle(page, path)
        if (opts.then)
          await opts.then(page)
        await shoot(page, `${TAG}-${prefix}${name}-${w}-${scheme}@${dpr}x`)
        if (audits && (w === 1440 || w === 390)) {
          await page.evaluate(r21Lib)
          audits[`${prefix}${name}-${w}`] = { ...(await page.evaluate(auditText)), overflow: await page.evaluate(auditOverflow), scale: await page.evaluate(auditScale), rawKeys: await page.evaluate(auditRawKeys) }
          if (states && w === 1440)
            audits[`${prefix}${name}-${w}`].states = await auditStates(page)
        }
      }
    }
  }
}

async function signIn(browser, scheme, dpr, locale) {
  const { company, platform, employee } = await contexts(browser, scheme, dpr, locale)
  const cp = await company.newPage()

  await loginCompany(cp)

  const pp = await platform.newPage()

  await loginPlatform(pp)

  const ep = await employee.newPage()

  await loginCompany(ep, EMPLOYEE_EMAIL)

  return { pages: { cp, pp, ep }, close: async () => { await company.close(); await platform.close(); await employee.close() } }
}

if (SET === 'matrix') {
  for (const scheme of ['light', 'dark']) {
    for (const dpr of [1, 2]) {
      test(`R2.1 captures ${TAG} ${scheme} @${dpr}x`, async ({ browser }) => {
        const { pages, close } = await signIn(browser, scheme, dpr, 'fr')
        const audits = dpr === 1 ? {} : null

        await sweep(pages, SIZES, scheme, dpr, '', audits, dpr === 1)
        if (audits)
          fs.writeFileSync(`${OUT}/${TAG}-audit-${scheme}.json`, JSON.stringify(audits, null, 2))
        await close()
        saveNetwork(`${scheme}-${dpr}`)
      })
    }
  }

  // translations : the same screens in English (long labels), desktop and phone
  test(`R2.1 captures ${TAG} English`, async ({ browser }) => {
    const { pages, close } = await signIn(browser, 'light', 1, 'en')
    const audits = {}

    await sweep(pages, [[1440, 900], [390, 844]], 'light', 1, 'en-', audits)
    fs.writeFileSync(`${OUT}/${TAG}-audit-en.json`, JSON.stringify(audits, null, 2))
    await close()
    saveNetwork('en')
  })

  // right-to-left : the legacy Arabic preference (not offered any more, ~4 % translated — the rest falls back to
  // French) : the fallback font stack for Arabic glyphs, mirrored layout, no clipping
  test(`R2.1 captures ${TAG} Arabic RTL`, async ({ browser }) => {
    const { pages, close } = await signIn(browser, 'light', 1, 'ar')
    const audits = {}

    await sweep(pages, [[1440, 900], [390, 844]], 'light', 1, 'ar-', audits)
    for (const k of Object.keys(audits))
      audits[k].dir = await pages.cp.evaluate(() => document.documentElement.getAttribute('dir'))
    fs.writeFileSync(`${OUT}/${TAG}-audit-ar.json`, JSON.stringify(audits, null, 2))
    await close()
  })

  // layout shift of a COLD load (fresh context : empty HTTP cache, no stored typography) : the public login page, and
  // /home right after signing in ; three runs each
  test(`R2.1 layout shift ${TAG}`, async ({ browser }) => {
    const cls = { login: [], home: [] }

    const observe = () => {
      window.__cls = 0
      new PerformanceObserver(list => { for (const e of list.getEntries()) if (!e.hadRecentInput) window.__cls += e.value }).observe({ type: 'layout-shift', buffered: true })
    }

    for (let i = 0; i < 3; i++) {
      const context = record(await browser.newContext({ locale: 'fr-FR', viewport: { width: 1440, height: 900 } }))

      await context.addInitScript(observe)

      const page = await context.newPage()

      await page.goto('/login', { waitUntil: 'networkidle' })
      await page.evaluate(() => document.fonts.ready)
      await page.waitForTimeout(1500)
      cls.login.push(await page.evaluate(() => Math.round(window.__cls * 10000) / 10000))
      await loginCompany(page)
      await settle(page, '/home')
      await page.waitForTimeout(2500)
      cls.home.push(await page.evaluate(() => Math.round(window.__cls * 10000) / 10000))
      await context.close()
    }
    fs.writeFileSync(`${OUT}/${TAG}-cls.json`, JSON.stringify(cls, null, 2))
    saveNetwork('cls')
  })
}

if (SET === 'nav') {
  for (const scheme of ['light', 'dark']) {
    test(`R2.1 navigation ${NAV} ${TAG} ${scheme}`, async ({ browser }) => {
      const { company, platform } = await contexts(browser, scheme, 1)

      await platform.close()

      const cp = await company.newPage()

      await loginCompany(cp)
      for (const [w, h] of [[1920, 1080], [1440, 900], [390, 844]]) {
        await cp.setViewportSize({ width: w, height: h })
        await settle(cp, '/home')
        await shoot(cp, `${TAG}-nav-${NAV}-home-${w}-${scheme}@1x`)
      }
      await company.close()
    })
  }
}
