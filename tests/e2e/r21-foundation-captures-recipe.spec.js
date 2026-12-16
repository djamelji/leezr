import fs from 'node:fs'
import { test } from './support/guarded.js'
import { loginCompany, loginPlatform } from './helpers.js'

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

const SIZES = [[2560, 1440], [1920, 1080], [1440, 900], [1280, 800], [1024, 768], [390, 844]]
const COMPANY = [['home', '/home'], ['modules', '/company/modules'], ['table', '/company/people'], ['form', '/company/settings']]
const PLATFORM = [['platform', '/platform/dashboard/overview'], ['platform-table', '/platform/companies']]
const EMPLOYEE = [['employee', '/company/my-space/today']]
const EMPLOYEE_EMAIL = 'salarie@leezr.test'
const ORIGIN = new URL(process.env.E2E_BASE_URL || 'http://127.0.0.1').host

fs.mkdirSync(OUT, { recursive: true })

// Visible text audit, run in the page : every element owning a visible text node.
function auditText() {
  const parse = c => {
    const m = c.match(/rgba?\(([^)]+)\)/)
    if (!m)
      return null
    const p = m[1].split(/[ ,/]+/).filter(Boolean).map(Number)

    return { r: p[0], g: p[1], b: p[2], a: p.length > 3 ? p[3] : 1 }
  }

  const lum = ({ r, g, b }) => [r, g, b].map(v => { v /= 255 

    return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4 }).reduce((s, v, i) => s + v * [0.2126, 0.7152, 0.0722][i], 0)

  const over = (fg, bg) => ({ r: fg.r * fg.a + bg.r * (1 - fg.a), g: fg.g * fg.a + bg.g * (1 - fg.a), b: fg.b * fg.a + bg.b * (1 - fg.a), a: 1 })

  const ratio = (a, b) => { const [x, y] = [lum(a), lum(b)].sort((p, q) => q - p) 

    return Math.round(((x + 0.05) / (y + 0.05)) * 100) / 100 }

  const background = el => {
    const layers = []
    for (let n = el; n; n = n.parentElement) {
      const s = getComputedStyle(n)
      if (s.backgroundImage && s.backgroundImage !== 'none')
        return null // gradient / image : not measurable here
      const c = parse(s.backgroundColor)
      if (c && c.a > 0) {
        layers.push(c)
        if (c.a >= 1)
          break
      }
    }
    let bg = { r: 255, g: 255, b: 255, a: 1 }
    for (const l of layers.reverse()) bg = over(l, bg)

    return bg
  }

  const opacity = el => { let o = 1; for (let n = el; n; n = n.parentElement) o *= Number(getComputedStyle(n).opacity) 

    return o }

  const couples = {}, families = {}, fails = [], tabular = { yes: 0, no: 0 }
  let measured = 0, unknown = 0
  const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT)
  const seen = new Set()
  for (let t = walker.nextNode(); t; t = walker.nextNode()) {
    if (!t.textContent.trim())
      continue
    const el = t.parentElement
    if (!el || seen.has(el))
      continue
    seen.add(el)

    const r = el.getBoundingClientRect()
    const s = getComputedStyle(el)
    if (r.width === 0 || r.height === 0 || s.visibility === 'hidden' || s.display === 'none' || r.bottom < 0 || r.top > innerHeight || r.right < 0 || r.left > innerWidth)
      continue
    if (el.closest('[aria-hidden="true"], .v-overlay--absolute, .sr-only'))
      continue
    const size = Math.round(parseFloat(s.fontSize) * 100) / 100
    const key = `${size}/${s.fontWeight}`

    couples[key] = (couples[key] || 0) + 1

    const fam = s.fontFamily.split(',')[0].replace(/["']/g, '').trim()

    families[fam] = (families[fam] || 0) + 1
    if (/\d/.test(t.textContent))
      s.fontVariantNumeric.includes('tabular-nums') ? tabular.yes++ : tabular.no++
    const fg = parse(s.color)
    const bg = background(el)
    if (!fg || !bg) {
      unknown++
      continue
    }
    fg.a *= opacity(el)

    const ink = over(fg, bg)
    const c = ratio(ink, bg)

    measured++

    const large = size >= 24 || (size >= 18.66 && Number(s.fontWeight) >= 700)
    const min = large ? 3 : 4.5
    if (c < min && !el.closest('button[disabled], .v-btn--disabled, [aria-disabled="true"], .v-field--disabled'))
      fails.push({ text: t.textContent.trim().slice(0, 40), ratio: c, min, size, color: s.color, opacity: Math.round(opacity(el) * 100) / 100 })
  }
  const body = getComputedStyle(document.body)

  return { couples, distinctCouples: Object.keys(couples).length, families, tabular, measured, unknown, fails, body: { color: body.color, size: body.fontSize, family: body.fontFamily.slice(0, 80), background: getComputedStyle(document.querySelector('.v-application') || document.body).backgroundColor } }
}

// Overflow scan, run in the page : visible elements whose content is wider than their box (clipped, ellipsis, or
// spilling), and a horizontal scroll of the whole page.
function auditOverflow() {
  const out = []
  for (const el of document.querySelectorAll('body *')) {
    if (el.closest('svg, canvas, .apexcharts-canvas, [aria-hidden="true"]'))
      continue
    const r = el.getBoundingClientRect()
    if (r.width === 0 || r.height === 0 || r.bottom < 0 || r.top > innerHeight || r.right < 0 || r.left > innerWidth)
      continue
    const s = getComputedStyle(el)
    if (s.overflowX === 'auto' || s.overflowX === 'scroll' || el.scrollWidth <= el.clientWidth + 1 || el.clientWidth === 0)
      continue
    const own = [...el.childNodes].some(n => n.nodeType === 3 && n.textContent.trim())
    if (!own)
      continue
    const kind = s.textOverflow === 'ellipsis' ? 'truncated' : (s.overflowX === 'hidden' || s.overflowX === 'clip') ? 'clipped' : 'spills'

    out.push({ kind, el: `${el.tagName.toLowerCase()}.${[...el.classList].slice(0, 2).join('.')}`, text: el.textContent.trim().slice(0, 50), over: el.scrollWidth - el.clientWidth })
  }

  return { pageScrollX: Math.max(0, document.documentElement.scrollWidth - innerWidth), items: out }
}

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
  const context = record(await browser.newContext({ locale: locale === 'en' ? 'en-GB' : 'fr-FR', colorScheme: scheme, deviceScaleFactor: dpr, viewport: { width: 1440, height: 900 } }))
  if (locale === 'en')
    await context.addCookies([{ name: '-language', value: 'en', url: process.env.E2E_BASE_URL }])

  return context
}

async function contexts(browser, scheme, dpr, locale = 'fr') {
  return { company: await newContext(browser, scheme, dpr, locale), platform: await newContext(browser, scheme, dpr, locale), employee: await newContext(browser, scheme, dpr, locale) }
}

async function sweep({ cp, pp, ep }, sizes, scheme, dpr, prefix, audits) {
  for (const [w, h] of sizes) {
    for (const [page, list] of [[cp, COMPANY], [pp, PLATFORM], [ep, EMPLOYEE]]) {
      await page.setViewportSize({ width: w, height: h })
      for (const [name, path] of list) {
        await settle(page, path)
        await shoot(page, `${TAG}-${prefix}${name}-${w}-${scheme}@${dpr}x`)
        if (audits && (w === 1440 || w === 390))
          audits[`${prefix}${name}-${w}`] = { ...(await page.evaluate(auditText)), overflow: await page.evaluate(auditOverflow) }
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

        await sweep(pages, SIZES, scheme, dpr, '', audits)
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
