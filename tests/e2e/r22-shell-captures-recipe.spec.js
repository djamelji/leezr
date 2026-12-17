import fs from 'node:fs'
import { expect, test } from './support/guarded.js'
import { loginCompany, loginPlatform } from './helpers.js'
import { auditOverflow, auditRawKeys, auditScale, auditStates, auditText, r21Lib } from './support/leezr-one-audit.js'

// R2.2 LEEZR ONE — application shell : captures of the three spaces (Platform, Company, Employee) at identical
// dimensions for the before / after / maquette composites, the R2.1 measures re-run (contrast incl. gradients, hover,
// focus, type scale, overflow, raw keys) and the SHELL's own measures (rail, entries, top bar, phone bar, page frame,
// reading width), the menus per role, the transverse actions (search, notifications, account, context), keyboard
// navigation, Arabic RTL and the rotating suggestion of the modules search over its whole animation.
// Capture and measure : the only assertions are that each transverse action OPENS what it opened before and that no
// page throws ; nothing is written to the application (the Platform theme set is chosen by the caller).
//   E2E_OUT=<dir> E2E_THEME_TAG=before|after E2E_R22_SET=matrix|config|roles|probe [E2E_R22_CONFIG=<label>]
//   [E2E_R22_SIZES=1440,390]
test.describe.configure({ timeout: 2400000 })

const OUT = process.env.E2E_OUT || '/tmp/r22'
const TAG = process.env.E2E_THEME_TAG || 'after'
const SET = process.env.E2E_R22_SET || 'matrix'
const CONFIG = process.env.E2E_R22_CONFIG || 'default'
const HEIGHT = { 2560: 1440, 1920: 1080, 1440: 900, 1280: 800, 1024: 768, 390: 844 }
const pick = (list, env) => env ? list.filter(w => env.split(',').includes(String(w))) : list
const SIZES = pick([2560, 1920, 1440, 1024, 390], process.env.E2E_R22_SIZES)

const COMPANY = [['home', '/home'],
  ['modules', '/company/modules'],
  ['table', '/company/people'],
  ['form', '/company/settings'],
  ['planning', '/company/workforce/planning', { sizes: [1440, 1024, 390], then: page => planningWeek(page) }],
  ['cockpit', '/company/workforce/cockpit', { sizes: [1440, 1024, 390] }]]

const PLATFORM = [['platform', '/platform/dashboard/overview'], ['platform-table', '/platform/companies']]
const EMPLOYEE = [['employee', '/company/my-space/today']]

// the roles whose menus differ (RecipeReferenceSeeder) : owner, a manager, a dispatcher, HR without payroll, an employee
const ROLES = [['owner', 'owner@leezr.test'],
  ['manager', 'manager@leezr.test'],
  ['dispatcher', 'admin@leezr.test'],
  ['rh-nopay', 'rh-nopay@leezr.test'],
  ['employee', 'salarie@leezr.test']]

fs.mkdirSync(OUT, { recursive: true })

const write = (name, data) => fs.writeFileSync(`${OUT}/${TAG}-${name}.json`, JSON.stringify(data, null, 2))

async function planningWeek(page) {
  await page.locator('.planning-view-switch .v-btn').first().click({ timeout: 5000 }).catch(() => {})
  await page.waitForTimeout(1200)
}

// Shell measures, in the page : what the user sees of the navigation, the top bar, the phone bar and the page frame.
function auditShell() {
  const vis = el => { if (!el) return false
    const r = el.getBoundingClientRect(), s = getComputedStyle(el)

    return r.width > 0 && r.height > 0 && s.visibility !== 'hidden' && s.display !== 'none' && r.right > 0 && r.left < innerWidth }

  const box = el => { if (!el) return null
    const r = el.getBoundingClientRect()

    return { x: Math.round(r.left), y: Math.round(r.top), w: Math.round(r.width), h: Math.round(r.height) } }

  const text = el => (el?.innerText || '').replace(/\s+/g, ' ').trim()

  const font = el => { const s = getComputedStyle(el)

    return `${Math.round(parseFloat(s.fontSize) * 100) / 100}/${s.fontWeight}` }

  const rail = document.querySelector('.layout-vertical-nav')
  const railShown = vis(rail) && rail.getBoundingClientRect().left >= -1
  const entries = railShown ? [...rail.querySelectorAll('.nav-link > a, .nav-group > .nav-group-label')].filter(vis).map(a => ({ text: text(a), ...box(a), font: font(a.querySelector('.nav-item-title') || a), active: a.matches('.router-link-active, .router-link-exact-active') || a.getAttribute('aria-current') === 'page' })) : []
  const hnav = document.querySelector('.layout-horizontal-nav')
  const hentries = vis(hnav) ? [...hnav.querySelectorAll('.nav-link > a, .nav-group-label')].filter(vis).map(a => ({ text: text(a), ...box(a) })) : []
  const bar = document.querySelector('.layout-navbar')
  const tab = document.querySelector('.lz-tabbar')
  const page = document.querySelector('.lz-page') || document.querySelector('.page-content-container')
  const title = document.querySelector('.app-page-header__title, .lz-hero__title, h1')
  const wrapper = document.querySelector('.layout-wrapper')

  return {
    viewport: { w: innerWidth, h: innerHeight }, dir: document.documentElement.getAttribute('dir'),
    layout: wrapper ? [...wrapper.classList].filter(c => /layout-(?:nav-type|vertical-nav-collapsed|content-width)/.test(c)) : [],
    skin: [...document.body.classList].filter(c => c.startsWith('skin--')),
    rail: railShown ? { ...box(rail), background: getComputedStyle(rail).backgroundColor, header: text(rail.querySelector('.nav-header')), context: text(rail.querySelector('.lz-ctx')), entries } : null,
    horizontal: hentries.length ? hentries : null,
    topbar: bar ? { ...box(bar), background: getComputedStyle(bar).backgroundColor, trail: text(document.querySelector('.lz-trail')), search: box([...document.querySelectorAll('[data-test="global-search-trigger"]')].find(vis)), buttons: [...bar.querySelectorAll('button, [role="button"], a[href]')].filter(vis).length, account: !!bar.querySelector('[aria-label="Menu du compte"], [aria-label="Account menu"]') } : null,
    tabbar: vis(tab) ? { ...box(tab), entries: [...tab.querySelectorAll('.lz-tabbar__item')].map(a => ({ text: text(a), ...box(a), current: a.getAttribute('aria-current') === 'page' })) } : null,
    hamburger: vis(document.querySelector('#vertical-nav-toggle-btn')),
    page: page ? { ...box(page), titleX: title ? Math.round(title.getBoundingClientRect().left) : null } : null,
    scrollX: Math.max(0, document.documentElement.scrollWidth - innerWidth),
  }
}

const shoot = (page, file) => page.screenshot({ path: `${OUT}/${file}.png` })

async function settle(page, path) {
  await page.goto(path, { waitUntil: 'load' })
  await page.waitForLoadState('networkidle').catch(() => {})
  await page.evaluate(() => document.fonts.ready)
  await page.waitForTimeout(1600)
}

const errors = []

async function newPage(browser, { scheme = 'light', dpr = 1, locale = 'fr', width = 1440 } = {}) {
  const context = await browser.newContext({ locale: { en: 'en-GB', ar: 'ar' }[locale] || 'fr-FR', colorScheme: scheme, deviceScaleFactor: dpr, viewport: { width, height: HEIGHT[width] || 900 } })
  if (locale !== 'fr')
    await context.addCookies([{ name: '-language', value: locale, url: process.env.E2E_BASE_URL }])
  const page = await context.newPage()

  page.on('pageerror', e => { if (!/^\[(?:GET|POST|PUT|PATCH|DELETE)\]/.test(e.message)) errors.push(`${page.url()} : ${e.message.slice(0, 200)}`) })

  return page
}

async function signedIn(browser, who, opts) {
  const page = await newPage(browser, opts)
  if (who === 'platform')
    await loginPlatform(page)
  else
    await loginCompany(page, who)

  return page
}

const measure = async (page, states = false) => {
  await page.evaluate(r21Lib)

  const out = { ...(await page.evaluate(auditText)), overflow: await page.evaluate(auditOverflow), scale: await page.evaluate(auditScale), rawKeys: await page.evaluate(auditRawKeys), shell: await page.evaluate(auditShell) }
  if (states)
    out.states = await auditStates(page)

  return out
}

async function sweep(browser, scheme, dpr, sizes, prefix, audits, locale = 'fr') {
  const pages = { company: await signedIn(browser, 'owner@leezr.test', { scheme, dpr, locale }), platform: await signedIn(browser, 'platform', { scheme, dpr, locale }), employee: await signedIn(browser, 'salarie@leezr.test', { scheme, dpr, locale }) }
  for (const w of sizes) {
    for (const [space, list] of [['company', COMPANY], ['platform', PLATFORM], ['employee', EMPLOYEE]]) {
      const page = pages[space]

      await page.setViewportSize({ width: w, height: HEIGHT[w] })
      for (const [name, path, opts = {}] of list) {
        if (opts.sizes && !opts.sizes.includes(w))
          continue
        await settle(page, path)
        if (opts.then)
          await opts.then(page)
        await shoot(page, `${TAG}-${prefix}${name}-${w}-${scheme}@${dpr}x`)
        if (audits && (w === 1440 || w === 390))
          audits[`${prefix}${name}-${w}`] = await measure(page, w === 1440 && dpr === 1 && !prefix)
        else if (audits)
          audits[`${prefix}${name}-${w}`] = { shell: await page.evaluate(auditShell), overflow: await page.evaluate(auditOverflow) }
      }
    }
  }
  for (const p of Object.values(pages)) await p.context().close()
}

if (SET === 'matrix') {
  for (const scheme of ['light', 'dark']) {
    test(`R2.2 shell ${TAG} ${scheme} @1x`, async ({ browser }) => {
      const audits = {}

      await sweep(browser, scheme, 1, SIZES, '', audits)
      write(`audit-${scheme}`, audits)
      expect(errors, 'no uncaught exception on the captured pages').toEqual([])
    })
    test(`R2.2 shell ${TAG} ${scheme} @2x`, async ({ browser }) => {
      await sweep(browser, scheme, 2, pick([1440, 390], process.env.E2E_R22_SIZES), '', null)
      expect(errors).toEqual([])
    })
  }

  for (const locale of ['en', 'ar']) {
    test(`R2.2 shell ${TAG} ${locale}`, async ({ browser }) => {
      const audits = {}

      await sweep(browser, 'light', 1, pick([1440, 390], process.env.E2E_R22_SIZES), `${locale}-`, audits, locale)
      write(`audit-${locale}`, audits)
      expect(errors).toEqual([])
    })
  }

  // R2.1 reserve : the modules search's rotating suggestion, measured over its whole animation (40 frames, 6 s : two
  // rotations, mid-slide frames included) in light and dark
  test(`R2.2 rotating suggestion ${TAG}`, async ({ browser }) => {
    const out = {}
    for (const scheme of ['light', 'dark']) {
      const page = await signedIn(browser, 'owner@leezr.test', { scheme })

      await settle(page, '/company/modules')
      await page.evaluate(r21Lib)

      const frames = []
      for (let i = 0; i < 40; i++) {
        frames.push(await page.evaluate(() => {
          const { worst, visible } = window.__r21
          const items = []
          for (const el of document.querySelectorAll('.search-placeholder, .search-placeholder *')) {
            if (![...el.childNodes].some(n => n.nodeType === 3 && n.textContent.trim()) || !visible(el))
              continue
            const w = worst(el, getComputedStyle(el).color)

            items.push({ text: el.textContent.trim().slice(0, 30), ratio: w.ratio })
          }

          return items
        }))
        await page.waitForTimeout(150)
      }

      const all = frames.flat().filter(f => f.ratio !== null)

      out[scheme] = { frames: frames.length, measured: all.length, min: Math.min(...all.map(f => f.ratio)), fails: all.filter(f => f.ratio < 4.5) }
      await page.context().close()
    }
    write('rotating-suggestion', out)
  })
}

// one Platform theme set (written by the caller) : the home, the people table, Platform and Employee across widths
if (SET === 'config') {
  for (const scheme of ['light', 'dark']) {
    test(`R2.2 config ${CONFIG} ${TAG} ${scheme}`, async ({ browser }) => {
      const audits = {}
      const widths = pick(['default', 'boxed'].includes(CONFIG) ? [2560, 1920, 1440, 1024, 390] : CONFIG === 'horizontal' ? [1920, 1440, 1024, 390] : [1440, 1024, 390], process.env.E2E_R22_SIZES)
      const company = await signedIn(browser, 'owner@leezr.test', { scheme })
      const platform = await signedIn(browser, 'platform', { scheme })
      const employee = await signedIn(browser, 'salarie@leezr.test', { scheme })
      for (const w of widths) {
        for (const [page, name, path] of [[company, 'home', '/home'], [company, 'table', '/company/people'], [platform, 'platform', '/platform/dashboard/overview'], [employee, 'employee', '/company/my-space/today']]) {
          await page.setViewportSize({ width: w, height: HEIGHT[w] })
          await settle(page, path)
          await shoot(page, `${TAG}-cfg-${CONFIG}-${name}-${w}-${scheme}@1x`)
          if (w === 1440 || w === 390) {
            await page.evaluate(r21Lib)
            audits[`${name}-${w}`] = { ...(await page.evaluate(auditText)), overflow: await page.evaluate(auditOverflow), shell: await page.evaluate(auditShell) }
          }
          else {
            audits[`${name}-${w}`] = { shell: await page.evaluate(auditShell) }
          }
        }
      }
      for (const p of [company, platform, employee]) await p.context().close()
      write(`cfg-${CONFIG}-${scheme}`, audits)
      expect(errors).toEqual([])
    })
  }
}

// the menus per role (dynamic, permission-filtered), the phone bar + « Plus » sheet, the keyboard path, and the
// transverse actions : each must still open what it opened before (search dialog, notifications, account menu)
if (SET === 'roles') {
  test(`R2.2 roles and transverse actions ${TAG}`, async ({ browser }) => {
    const out = {}
    for (const [role, email] of [...ROLES, ['platform', 'platform']]) {
      const r = {}
      const page = await signedIn(browser, email, { width: 1440 })
      const home = role === 'platform' ? '/platform/dashboard/overview' : role === 'employee' ? '/company/my-space/today' : '/home'

      await settle(page, home)
      r.desktop = await page.evaluate(auditShell)
      await shoot(page, `${TAG}-role-${role}-1440-light@1x`)

      // keyboard : from the top of the page, the first 16 Tab stops (skip link, rail, top bar, content)
      await page.evaluate(() => { document.activeElement?.blur?.(); window.scrollTo(0, 0) })
      r.tabs = []
      for (let i = 0; i < 16; i++) {
        await page.keyboard.press('Tab')
        r.tabs.push(await page.evaluate(() => {
          const e = document.activeElement
          const where = e.closest('.layout-vertical-nav') ? 'rail' : e.closest('.layout-navbar') ? 'topbar' : e.closest('main, .layout-page-content') ? 'page' : 'other'

          return `${where}:${(e.getAttribute('aria-label') || e.innerText || e.tagName).replace(/\s+/g, ' ').trim().slice(0, 40)}`
        }))
      }

      // transverse actions (1440)
      r.actions = {}
      await page.keyboard.press('Escape')

      // before R2.2 the Platform trigger had no data-test (an icon button labelled « Rechercher »)
      await page.locator('[data-test="global-search-trigger"]:visible, .layout-navbar button[aria-label="Rechercher"]:visible').first().click({ timeout: 8000 }).catch(() => {})
      r.actions.search = await page.locator('.app-bar-search-dialog, [role="dialog"]').first().waitFor({ state: 'visible', timeout: 4000 }).then(() => true, () => false)
      await shoot(page, `${TAG}-action-${role}-search-1440-light@1x`)
      await page.keyboard.press('Escape')
      await page.waitForTimeout(400)
      await page.keyboard.press(process.platform === 'darwin' ? 'Meta+k' : 'Control+k')
      r.actions.searchShortcut = await page.locator('.app-bar-search-dialog, [role="dialog"]').first().waitFor({ state: 'visible', timeout: 4000 }).then(() => true, () => false)
      await page.keyboard.press('Escape')
      await page.waitForTimeout(400)
      await page.locator('#notification-btn').first().click({ timeout: 8000 }).catch(() => {})
      r.actions.notifications = await page.locator('.v-overlay--active .v-card').first().waitFor({ state: 'visible', timeout: 4000 }).then(() => true, () => false)
      await shoot(page, `${TAG}-action-${role}-notifications-1440-light@1x`)
      await page.keyboard.press('Escape')
      await page.waitForTimeout(400)

      // before R2.2 the Platform avatar had no label : its avatar is the bar's last one
      await page.locator('.layout-navbar [aria-label="Menu du compte"]').or(page.locator('.layout-navbar .v-avatar')).last().click({ timeout: 8000 }).catch(() => {})
      r.actions.account = await page.locator('.v-overlay--active .v-list').first().waitFor({ state: 'visible', timeout: 4000 }).then(() => true, () => false)
      r.actions.accountEntries = (await page.locator('.v-overlay--active .v-list').first().innerText().catch(() => '')).replace(/\s+/g, ' ').trim()
      await shoot(page, `${TAG}-action-${role}-account-1440-light@1x`)
      await page.keyboard.press('Escape')
      await page.waitForTimeout(400)

      const switcher = page.locator('[data-test="shell-context-switch"]')

      r.actions.contextSwitch = await switcher.count() ? await switcher.first().isVisible() : false
      if (r.actions.contextSwitch) {
        await switcher.first().click({ timeout: 8000 }).catch(() => {})
        r.actions.contextList = (await page.locator('.v-overlay--active .v-list').first().innerText().catch(() => '')).replace(/\s+/g, ' ').trim()
        await shoot(page, `${TAG}-action-${role}-context-1440-light@1x`)
        await page.keyboard.press('Escape')
      }

      // phone : the bar, the « Plus » sheet (focus inside, Escape closes, focus back on « Plus »)
      await page.setViewportSize({ width: 390, height: 844 })
      await settle(page, home)
      r.phone = await page.evaluate(auditShell)
      await shoot(page, `${TAG}-role-${role}-390-light@1x`)

      const more = page.locator('[data-test="shell-bottom-more"]')
      if (await more.count()) {
        await more.click({ timeout: 8000 }).catch(() => {})
        await page.waitForTimeout(600)
        r.sheet = (await page.locator('[data-test="shell-bottom-sheet"]').innerText().catch(() => '')).replace(/\s+/g, ' ').trim()
        r.sheetFocusInside = await page.evaluate(() => !!document.activeElement?.closest('.v-overlay'))
        await shoot(page, `${TAG}-role-${role}-390-sheet-light@1x`)
        await page.keyboard.press('Escape')
        await page.waitForTimeout(500)
        r.sheetClosedByEscape = !(await page.locator('[data-test="shell-bottom-sheet"]').isVisible().catch(() => false))
        r.focusBackOnMore = await page.evaluate(() => document.activeElement?.getAttribute('data-test') === 'shell-bottom-more')
      }
      else {
        // before R2.2 : the drawer behind the hamburger
        const burger = page.locator('#vertical-nav-toggle-btn')
        if (await burger.isVisible().catch(() => false)) {
          await burger.click({ timeout: 8000 }).catch(() => {})
          await page.waitForTimeout(600)
          await shoot(page, `${TAG}-role-${role}-390-sheet-light@1x`)
          r.sheet = (await page.locator('.layout-vertical-nav').innerText().catch(() => '')).replace(/\s+/g, ' ').trim()
        }
      }
      await page.context().close()
      out[role] = r
    }
    write('roles', out)
    expect(errors, 'no uncaught exception').toEqual([])
    for (const [role, r] of Object.entries(out)) {
      expect.soft(r.actions.search, `${role} : the search trigger opens the search`).toBe(true)
      expect.soft(r.actions.searchShortcut, `${role} : ⌘K / Ctrl K opens the search`).toBe(true)
      expect.soft(r.actions.notifications, `${role} : the bell opens the notifications`).toBe(true)
      expect.soft(r.actions.account, `${role} : the avatar opens the account menu`).toBe(true)
    }
  })
}

// the shell's open states, one full-resolution (deviceScaleFactor 2) PNG each
if (SET === 'states') {
  test(`R2.2 open states ${TAG}`, async ({ browser }) => {
    const open = async (page, locator, file) => {
      await locator.first().click({ timeout: 8000 })
      await page.waitForTimeout(700)
      await shoot(page, file)
      await page.keyboard.press('Escape')
      await page.waitForTimeout(500)
    }

    const spaces = [['owner@leezr.test', '/home', 'company'], ['salarie@leezr.test', '/company/my-space/today', 'employee'], ['platform', '/platform/dashboard/overview', 'platform']]
    for (const [who, home, name] of spaces) {
      for (const scheme of ['light', 'dark']) {
        const desk = await signedIn(browser, who, { scheme, dpr: 2, width: 1440 })

        await settle(desk, home)
        await open(desk, desk.locator('[data-test="navbar-more"]'), `${TAG}-state-${name}-tools-1440-${scheme}@2x`)
        await open(desk, desk.locator('#notification-btn'), `${TAG}-state-${name}-notifications-1440-${scheme}@2x`)
        await open(desk, desk.locator('.layout-navbar [aria-label="Menu du compte"]'), `${TAG}-state-${name}-account-1440-${scheme}@2x`)
        await desk.setViewportSize({ width: 1024, height: 768 })
        await settle(desk, home)
        await open(desk, desk.locator('#vertical-nav-toggle-btn'), `${TAG}-state-${name}-drawer-1024-${scheme}@2x`)
        await desk.context().close()

        const phone = await signedIn(browser, who, { scheme, dpr: 2, width: 390 })

        await settle(phone, home)
        if (await phone.locator('[data-test="shell-bottom-more"]').count())
          await open(phone, phone.locator('[data-test="shell-bottom-more"]'), `${TAG}-state-${name}-sheet-390-${scheme}@2x`)
        await phone.context().close()
      }
    }
    expect(errors).toEqual([])
  })
}

// quick look while iterating : a few screens, light, 1440 + 1024 + 390
if (SET === 'probe') {
  test(`R2.2 probe ${TAG}`, async ({ browser }) => {
    const audits = {}
    const company = await signedIn(browser, 'owner@leezr.test', {})
    const platform = await signedIn(browser, 'platform', {})
    const employee = await signedIn(browser, 'salarie@leezr.test', {})
    for (const w of pick([1440, 1024, 390], process.env.E2E_R22_SIZES)) {
      for (const [page, name, path] of [[company, 'home', '/home'], [company, 'table', '/company/people'], [platform, 'platform', '/platform/dashboard/overview'], [employee, 'employee', '/company/my-space/today']]) {
        await page.setViewportSize({ width: w, height: HEIGHT[w] })
        await settle(page, path)
        await shoot(page, `${TAG}-probe-${name}-${w}`)
        audits[`${name}-${w}`] = await page.evaluate(auditShell)
      }
    }
    write('probe', audits)
  })
}
