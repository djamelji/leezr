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

// Colour toolkit installed in the page (window.__r21) : parsing (rgb/rgba and the color(srgb …) form Chromium gives for
// color-mix), WCAG contrast, and the EFFECTIVE background of an element as a list of candidates : flat colours are
// composited, a gradient contributes each of its stops (the text must read on the worst one), an image is unmeasurable.
function r21Lib() {
  const parse = c => {
    if (!c)
      return null
    let m = c.match(/color\(srgb ([^)]+)\)/)
    if (m) {
      const p = m[1].split(/[ /]+/).filter(Boolean).map(Number)

      return { r: p[0] * 255, g: p[1] * 255, b: p[2] * 255, a: p.length > 3 ? p[3] : 1 }
    }
    m = c.match(/rgba?\(([^)]+)\)/)
    if (!m)
      return null
    const p = m[1].split(/[ ,/]+/).filter(Boolean).map(Number)

    return { r: p[0], g: p[1], b: p[2], a: p.length > 3 ? p[3] : 1 }
  }

  const stops = img => [...img.matchAll(/color\(srgb [^)]+\)|rgba?\([^)]+\)/g)].map(m => parse(m[0])).filter(Boolean)

  const lum = ({ r, g, b }) => [r, g, b].map(v => { v /= 255

    return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4 }).reduce((s, v, i) => s + v * [0.2126, 0.7152, 0.0722][i], 0)

  const over = (fg, bg) => ({ r: fg.r * fg.a + bg.r * (1 - fg.a), g: fg.g * fg.a + bg.g * (1 - fg.a), b: fg.b * fg.a + bg.b * (1 - fg.a), a: 1 })

  const ratio = (a, b) => { const [x, y] = [lum(a), lum(b)].sort((p, q) => q - p)

    return Math.round(((x + 0.05) / (y + 0.05)) * 100) / 100 }

  const backgrounds = (el, from = el) => {
    const layers = []
    for (let n = from; n; n = n.parentElement) {
      const s = getComputedStyle(n)
      const c = parse(s.backgroundColor)
      if (s.backgroundImage && s.backgroundImage !== 'none') {
        if (/url\(/.test(s.backgroundImage))
          return { list: null, gradient: false }

        // one entry per gradient layer (top first) : a layer of transparent stops does not hide what is below it
        const grads = s.backgroundImage.split(/,\s*(?=(?:repeating-)?(?:linear|radial|conic)-gradient\()/).map(stops)
        if (grads.some(st => !st.length))
          return { list: null, gradient: true }
        for (const st of grads) layers.push({ grad: st })
        if (c && c.a > 0)
          layers.push({ color: c })
        if (grads.some(st => st.every(x => x.a >= 1)) || (c && c.a >= 1))
          break
        continue
      }
      if (c && c.a > 0) {
        layers.push({ color: c })
        if (c.a >= 1)
          break
      }
    }
    let list = [{ r: 255, g: 255, b: 255, a: 1 }]
    let gradient = false
    for (const l of layers.reverse()) {
      if (l.color)
        list = list.map(b => over(l.color, b))
      else {
        gradient = true

        const seen = new Set()

        list = list.flatMap(b => l.grad.map(st => over(st, b))).filter(c => { const k = [c.r, c.g, c.b].map(Math.round).join(); if (seen.has(k)) return false; seen.add(k)

          return true })
      }
    }

    return { list, gradient }
  }

  const opacity = el => { let o = 1; for (let n = el; n; n = n.parentElement) o *= Number(getComputedStyle(n).opacity)

    return o }

  // worst contrast of a foreground colour (with its alpha and the element's opacity) over every candidate background
  const worst = (el, color, from) => {
    const fg = parse(color)
    const { list, gradient } = backgrounds(el, from)
    if (!fg || !list)
      return { ratio: null, gradient }
    fg.a *= opacity(el)

    return { ratio: Math.min(...list.map(bg => ratio(over(fg, bg), bg))), gradient }
  }

  const visible = el => {
    const r = el.getBoundingClientRect()
    const s = getComputedStyle(el)

    return !(r.width === 0 || r.height === 0 || s.visibility === 'hidden' || s.display === 'none' || r.bottom < 0 || r.top > innerHeight || r.right < 0 || r.left > innerWidth)
  }

  window.__r21 = { parse, ratio, backgrounds, worst, opacity, visible }
}

// Visible text audit, run in the page : every element owning a visible text node (flat AND gradient backgrounds), plus
// the placeholders of the visible fields.
function auditText() {
  const { worst, visible } = window.__r21
  const couples = {}, families = {}, fails = [], tabular = { yes: 0, no: 0 }
  let measured = 0, unknown = 0, onGradient = 0
  const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT)
  const seen = new Set()
  for (let t = walker.nextNode(); t; t = walker.nextNode()) {
    if (!t.textContent.trim())
      continue
    const el = t.parentElement
    if (!el || seen.has(el))
      continue
    seen.add(el)
    if (!visible(el) || el.closest('[aria-hidden="true"], .v-overlay--absolute, .sr-only'))
      continue
    const s = getComputedStyle(el)
    const size = Math.round(parseFloat(s.fontSize) * 100) / 100
    const key = `${size}/${s.fontWeight}`

    couples[key] = (couples[key] || 0) + 1

    const fam = s.fontFamily.split(',')[0].replace(/["']/g, '').trim()

    families[fam] = (families[fam] || 0) + 1
    if (/\d/.test(t.textContent))
      s.fontVariantNumeric.includes('tabular-nums') ? tabular.yes++ : tabular.no++
    const { ratio: c, gradient } = worst(el, s.color)
    if (c === null) {
      unknown++
      continue
    }
    measured++
    if (gradient)
      onGradient++

    const large = size >= 24 || (size >= 18.66 && Number(s.fontWeight) >= 700)
    const min = large ? 3 : 4.5
    if (c < min && !el.closest('button[disabled], .v-btn--disabled, [aria-disabled="true"], .v-field--disabled'))
      fails.push({ text: t.textContent.trim().slice(0, 40), ratio: c, min, size, color: s.color, gradient, opacity: Math.round(window.__r21.opacity(el) * 100) / 100 })
  }

  // field placeholders (text the user must read before typing)
  for (const input of document.querySelectorAll('input[placeholder]:not([type=hidden]), textarea[placeholder]')) {
    if (!input.placeholder || input.value || !visible(input))
      continue
    const ps = getComputedStyle(input, '::placeholder')
    const fg = window.__r21.parse(ps.color)
    if (!fg)
      continue
    fg.a *= Number(ps.opacity || 1)

    const { ratio: c } = worst(input, `rgba(${fg.r}, ${fg.g}, ${fg.b}, ${fg.a})`)

    measured++
    if (c !== null && c < 4.5)
      fails.push({ text: `placeholder « ${input.placeholder.slice(0, 30)} »`, ratio: c, min: 4.5, size: parseFloat(ps.fontSize), color: ps.color, placeholder: true })
  }
  const body = getComputedStyle(document.body)

  return { couples, distinctCouples: Object.keys(couples).length, families, tabular, measured, unknown, onGradient, fails, body: { color: body.color, size: body.fontSize, family: body.fontFamily.slice(0, 80), background: getComputedStyle(document.querySelector('.v-application') || document.body).backgroundColor } }
}

// The LEEZR ONE type scale as rendered : the computed size / weight of each role on the screen vs the canonical step
// (desktop / phone < 600 px).
function auditScale() {
  const phone = innerWidth < 600

  const roles = [
    ['logo', '.brand-logo .brand-text, .brand-logo', [34, 26], 700],
    ['page title', '.app-page-header__title, .lz-hero__title, .lz-phead__title', [32, 26], 600],
    ['main KPI', '.app-kpi:not(.app-kpi--micro, .app-kpi--compact) .app-kpi__value', [36, 28], 600],
    ['compact KPI (banner step)', '.app-kpi--micro .app-kpi__value, .app-kpi--compact .app-kpi__value', [28, 24], 600],
    ['banner title', '.app-stat-strip__value', [28, 24], 600],
    ['section title', '.lz-section__title, .lz27 .lz27-section-title', [20, 20], 600],
    ['body', 'body', [14, 15], 400],
    ['buttons', '.v-btn:not(.v-btn--icon, .v-btn--size-x-small) .v-btn__content', [14, 14], 500],
    ['extra-small controls (caption step)', '.v-btn--size-x-small:not(.v-btn--icon) .v-btn__content', [12, 12], 500],
    ['captions', '.text-caption', [12, 12], 400],
  ]

  const out = []
  for (const [role, sel, sizes, weight] of roles) {
    const els = [...document.querySelectorAll(sel)].filter(e => window.__r21.visible(e) || e === document.body)
    if (!els.length)
      continue
    const got = {}
    for (const e of els.slice(0, 40)) {
      const s = getComputedStyle(e)
      const k = `${Math.round(parseFloat(s.fontSize) * 100) / 100}/${s.fontWeight}`

      got[k] = (got[k] || 0) + 1
    }
    const expected = `${sizes[phone ? 1 : 0]}/${weight}`

    out.push({ role, expected, measured: got, match: Object.keys(got).every(k => k === expected) })
  }

  return out
}

// Interactive states, run from the test : hover a sample of the visible controls (text re-measured in the hovered
// state), and walk the keyboard focus (indicator present ; an outline must reach 3 : 1 on its background).
async function auditStates(page) {
  const handles = await page.$$('main a[href], main button, main [role="tab"], main .v-list-item, .layout-vertical-nav a.nav-link, .layout-vertical-nav .nav-link > a')
  const hover = []
  for (const h of handles.slice(0, 30)) {
    const ok = await h.evaluate(e => window.__r21.visible(e) && !!e.textContent.trim()).catch(() => false)
    if (!ok)
      continue
    await h.hover({ timeout: 1500 }).catch(() => {})
    await page.waitForTimeout(450) // past the .15–.2 s colour transitions

    const r = await h.evaluate(e => {
      const items = []
      for (const n of [e, ...e.querySelectorAll('*')]) {
        const own = [...n.childNodes].some(c => c.nodeType === 3 && c.textContent.trim())
        if (!own || !window.__r21.visible(n))
          continue
        const s = getComputedStyle(n)
        const w = window.__r21.worst(n, s.color)
        if (w.ratio !== null)
          items.push({ text: n.textContent.trim().slice(0, 30), el: `${n.tagName.toLowerCase()}.${[...n.classList].slice(0, 2).join('.')}`, color: s.color, ratio: w.ratio, size: parseFloat(s.fontSize) })
      }

      return items
    }).catch(() => [])

    for (const i of r) {
      const min = i.size >= 24 ? 3 : 4.5

      hover.push({ ...i, pass: i.ratio >= min })
    }
  }
  await page.mouse.move(1, 1)
  await page.keyboard.press('Escape').catch(() => {})

  const focus = []

  await page.evaluate(() => { document.activeElement?.blur?.(); window.scrollTo(0, 0) })
  for (let i = 0; i < 14; i++) {
    await page.keyboard.press('Tab')
    await page.waitForTimeout(80)
    focus.push(await page.evaluate(() => {
      const e = document.activeElement
      if (!e || e === document.body)
        return null
      const s = getComputedStyle(e)
      const name = `${e.tagName.toLowerCase()}.${[...e.classList].slice(0, 2).join('.')}`
      if (e.closest('.v-field--focused'))
        return { el: name, indicator: 'field', pass: true }
      if (e.closest('.v-selection-control--focus-visible'))
        return { el: name, indicator: 'selection-control', pass: true }
      if (s.outlineStyle !== 'none' && parseFloat(s.outlineWidth) > 0) {
        const w = window.__r21.worst(e, s.outlineColor, e.parentElement)

        return { el: name, indicator: 'outline', ratio: w.ratio, pass: w.ratio === null || w.ratio >= 3 }
      }
      if (s.boxShadow && s.boxShadow !== 'none')
        return { el: name, indicator: 'box-shadow', pass: true }
      const overlay = e.querySelector(':scope > .v-btn__overlay, :scope > .v-list-item__overlay, :scope > .v-tab__overlay')
      if (overlay && Number(getComputedStyle(overlay).opacity) > 0)
        return { el: name, indicator: 'overlay', pass: true }
      if (e.closest('.v-field--focused'))
        return { el: name, indicator: 'field', pass: true }

      return { el: name, indicator: 'none', pass: false }
    }))
  }
  await page.evaluate(() => document.activeElement?.blur?.())

  return { hover, hoverFails: hover.filter(h => !h.pass), focus: focus.filter(Boolean), focusFails: focus.filter(f => f && !f.pass) }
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
  const context = record(await browser.newContext({ locale: { en: 'en-GB', ar: 'ar' }[locale] || 'fr-FR', colorScheme: scheme, deviceScaleFactor: dpr, viewport: { width: 1440, height: 900 } }))
  if (locale !== 'fr')
    await context.addCookies([{ name: '-language', value: locale, url: process.env.E2E_BASE_URL }])

  return context
}

async function contexts(browser, scheme, dpr, locale = 'fr') {
  return { company: await newContext(browser, scheme, dpr, locale), platform: await newContext(browser, scheme, dpr, locale), employee: await newContext(browser, scheme, dpr, locale) }
}

// untranslated strings shown as their i18n key (« shipments_late », « planning.week.title ») — not e-mails / hosts
function auditRawKeys() {
  const out = new Set()
  const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT)
  for (let n = walker.nextNode(); n; n = walker.nextNode()) {
    const t = n.textContent.trim()
    const el = n.parentElement
    if (!t || !el || !el.getClientRects().length || getComputedStyle(el).visibility === 'hidden' || t.includes('@'))
      continue
    if (/^[a-z][a-z0-9]*(?:_[a-z0-9]+)+$/.test(t) || (/^[a-z][A-Za-z0-9]*(?:\.\w+)+$/.test(t) && !/\.(?:test|com|fr|io|net|org)$/.test(t)))
      out.add(t)
  }

  return [...out]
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
