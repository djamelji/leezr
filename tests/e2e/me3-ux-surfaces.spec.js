import { test } from '@playwright/test'
import AxeBuilder from '@axe-core/playwright'
import fs from 'node:fs'
import { loginCompany, loginPlatform } from './helpers.js'

/*
 * M-E.3 UX/UI audit — characterisation only (recipe clone). For each key surface it records a screenshot, counts of
 * cards / buttons / tabs / fields, axe-core WCAG 2 A/AA violations, basic accessibility checks, horizontal overflow,
 * and a scan of the visible text (raw keys, English words, date / currency / duration formats). It never asserts
 * target behaviour and it writes nothing (navigation only, except opening and cancelling dialogs).
 * Select the part with ME3_PART=owner|salarie|platform|keyboard (default: all).
 */
test.skip(!process.env.E2E_BASE_URL, 'recipe clone only')
test.use({ locale: 'fr-FR', timezoneId: 'Europe/Paris' })
test.setTimeout(1_500_000)

const OUT = '/private/tmp/claude-501/s/330569825461/scratchpad/me3/ux'
const NOW = new Date('2027-01-20T06:00:00Z')
const PART = process.env.ME3_PART || 'all'
fs.mkdirSync(OUT, { recursive: true })

const DESK = { width: 1440, height: 900 }
const MOB = { width: 390, height: 844 }

function recorder(page) {
  const r = { api: [], errors: [] }
  page.on('response', x => {
    const u = new URL(x.url())
    if (x.status() >= 400 && !/\.(js|css|png|svg|woff2?)$/.test(u.pathname)) r.api.push(`${x.request().method()} ${u.pathname} ${x.status()}`)
  })
  page.on('pageerror', e => r.errors.push(String(e.message).slice(0, 160)))
  return r
}

async function settle(page, ms = 1300) {
  await page.waitForLoadState('networkidle', { timeout: 10_000 }).catch(() => {})
  await page.waitForTimeout(ms)
}

async function setDark(page, on) {
  // Same store the navbar theme switcher writes (configStore.theme, cookie-backed, no server call)
  await page.evaluate(d => {
    const pinia = document.querySelector('#app')?.__vue_app__?.config?.globalProperties?.$pinia
    const st = pinia?._s?.get('config')
    if (st) st.theme = d ? 'dark' : 'light'
  }, on)
  await page.waitForTimeout(700)
}

// Metrics read in the page (counts, text scan, basic a11y)
async function metrics(page) {
  return page.evaluate(() => {
    const main = document.querySelector('.layout-page-content') || document.querySelector('main') || document.body
    const vis = el => {
      const r = el.getBoundingClientRect(); const s = getComputedStyle(el)
      return r.width > 0 && r.height > 0 && s.visibility !== 'hidden' && s.display !== 'none'
    }
    const q = sel => [...main.querySelectorAll(sel)].filter(vis)
    const cards = q('.v-card')
    const topCards = cards.filter(c => !c.parentElement.closest('.v-card'))
    const buttons = q('button, a.v-btn, [role="button"]')
    const tabs = q('.v-tab, [role="tab"]')
    const name = el => (el.getAttribute('aria-label') || el.getAttribute('title') || el.innerText || '').trim()
    const namelessBtns = [...document.querySelectorAll('button, a.v-btn, [role="button"]')].filter(vis).filter(b => {
      if (name(b)) return false
      const lb = b.getAttribute('aria-labelledby'); if (lb && document.getElementById(lb)?.innerText.trim()) return false
      return true
    }).map(b => (b.className || '').toString().split(' ').filter(c => /v-btn|icon|close|tab/.test(c)).slice(0, 3).join('.') + ':' + (b.querySelector('i')?.className || '').toString().split(' ').find(c => c.startsWith('tabler-')) )
    const inputs = [...document.querySelectorAll('input:not([type=hidden]), select, textarea')].filter(el => vis(el) || vis(el.parentElement))
    const unlabeled = inputs.filter(i => {
      if (i.getAttribute('aria-label') || i.getAttribute('aria-labelledby') || i.getAttribute('title')) return false
      if (i.id && document.querySelector(`label[for="${CSS.escape(i.id)}"]`)?.innerText.trim()) return false
      if (i.closest('label')?.innerText.trim()) return false
      return true
    }).map(i => `${i.type || i.tagName}:${i.placeholder || ''}`.slice(0, 50))
    const h1 = [...document.querySelectorAll('h1')].filter(vis).map(h => h.innerText.trim().slice(0, 60))
    const header = !!main.querySelector('.app-page-header')
    const text = main.innerText
    const lines = text.split('\n').map(l => l.trim()).filter(Boolean)
    const uniq = a => [...new Set(a)].slice(0, 25)
    const grab = re => uniq((text.match(re) || []).map(s => s.trim()))
    const EN = /\b(Select|Save|Cancel|Search|No data|Loading|Items per page|Rows per page|Driver|Dispatcher|Operations Manager|Workforce|Phone|Hire Date|License|Licence Number|Overview|Settings|Delete|Upload|Download|Theme|Dashboard|Billing|Required|Submit|Close|Edit|Back|Next|Previous|Status|Actions|Name|Email|Pending|Active|Inactive|Draft|Unknown|Identity Card|Driving License|Member|Owner|Admin|Free|Trial|Enabled|Disabled|of)\b/g
    const enHits = uniq(lines.filter(l => { EN.lastIndex = 0; return EN.test(l) }).map(l => l.slice(0, 70)))
    return {
      url: location.pathname + location.search,
      title: document.title,
      h1, header,
      cards: cards.length, topCards: topCards.length,
      buttons: buttons.length,
      tabs: tabs.length, tabLabels: tabs.map(t => t.innerText.trim()).slice(0, 20),
      tables: q('table').length,
      rows: q('tbody tr').length,
      pagination: q('.v-pagination, .v-data-table-footer, [class*="pagination"]').length,
      fields: q('.v-input').length,
      search: q('input[type="search"], .v-text-field input[placeholder*="echerch" i], input[placeholder*="search" i]').length,
      chips: q('.v-chip').length,
      alerts: q('.v-alert').length,
      menus: q('[aria-haspopup="menu"], .v-btn:has(.tabler-dots-vertical)').length,
      words: text.split(/\s+/).filter(Boolean).length,
      overflow: document.documentElement.scrollWidth - window.innerWidth,
      overflowEls: [...main.querySelectorAll('*')].filter(e => e.getBoundingClientRect().right > window.innerWidth + 2 && vis(e) && !e.closest('.v-table__wrapper, .v-slide-group__content, [style*="overflow"], .overflow-x-auto')).slice(0, 4).map(e => `${e.tagName.toLowerCase()}.${(e.className || '').toString().split(' ').slice(0, 2).join('.')}`),
      namelessBtns: namelessBtns.length, namelessSample: [...new Set(namelessBtns)].slice(0, 5),
      unlabeled: unlabeled.length, unlabeledSample: unlabeled.slice(0, 5),
      imgNoAlt: [...document.querySelectorAll('img:not([alt])')].filter(vis).length,
      rawKeys: grab(/\b[a-z][a-z0-9]+(?:[._][a-z0-9]+){1,}\b(?!@)/g).filter(s => !/^(leezr|www|http|example|[a-z]+\.(?:test|com|fr|pdf|png|jpg|csv|xlsx))/.test(s) && !/@/.test(s)),
      english: enHits,
      isoDates: grab(/\b\d{4}-\d{2}-\d{2}(?:[ T]\d{2}:\d{2})?\b/g),
      slashDates: grab(/\b\d{1,2}\/\d{1,2}\/\d{2,4}\b/g),
      frDates: grab(/\b\d{1,2}(?:er)? (?:janv|févr|mars|avr|mai|juin|juil|août|sept|oct|nov|déc)[a-zéû]*\.? \d{4}\b/g),
      enMonths: grab(/\b(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Oct|Nov|Dec)[a-z]* \d{1,2},? \d{4}\b/g),
      money: grab(/(?:€\s?\d[\d  .,]*|\d[\d  .,]*\s?€|\d[\d  .,]*\s?EUR\b)/g),
      durations: grab(/\b\d+(?:[.,]\d+)?\s?(?:h|min)\b(?:\s?\d{1,2})?|\b\d{1,2}:\d{2}\b|\b\d+h\d{2}\b/g),
      enumLike: grab(/\b[A-Z][A-Z_]{3,}\b/g).filter(s => s.includes('_')),
    }
  })
}

async function axe(page) {
  try {
    const res = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).analyze()
    return res.violations.map(v => ({ id: v.id, impact: v.impact, n: v.nodes.length, t: v.nodes.slice(0, 3).map(n => n.target.join(' ')).join(' | ').slice(0, 220) }))
  }
  catch (e) { return [{ id: 'axe-error', t: String(e.message).slice(0, 120) }] }
}

const results = []
function save(name) { fs.writeFileSync(`${OUT}/${name}.json`, JSON.stringify(results, null, 1)) }

async function audit(page, rec, { id, url, vp = 'desktop', dark = false, doAxe = true, loading = false }) {
  const tag = `${id}-${vp}${dark ? '-dark' : ''}`
  rec.api.length = 0; rec.errors.length = 0
  await page.goto(url, { waitUntil: 'domcontentloaded' })
  if (loading) {
    await page.waitForTimeout(250)
    await page.screenshot({ path: `${OUT}/${tag}-loading.jpg`, type: 'jpeg', quality: 60 })
  }
  await settle(page)
  if (dark) await setDark(page, true)
  const shot = `${OUT}/${tag}.jpg`
  await page.screenshot({ path: shot, type: 'jpeg', quality: 60, fullPage: true })
  const m = await metrics(page).catch(e => ({ err: String(e.message).slice(0, 120) }))
  const v = doAxe ? await axe(page) : []
  if (dark) await setDark(page, false)
  const row = { id, vp, dark, shot, ...m, axe: v, api: [...new Set(rec.api)], errors: [...new Set(rec.errors)] }
  results.push(row)
  console.log('UX', tag, m.url, `cards=${m.topCards}/${m.cards} btn=${m.buttons} tabs=${m.tabs} ov=${m.overflow} axe=${v.map(x => x.id + ':' + x.n).join(',')}`)
  return row
}

const P = 'employee-1237'
const OWNER = [
  ['EM-HOME(owner)', '/home'],
  ['CO-PEOPLE', '/company/people'],
  ['CO-PERSON-overview', `/company/people/${P}`],
  ['CO-PERSON-profile', `/company/people/${P}/profile`],
  ['CO-PERSON-documents', `/company/people/${P}/documents`],
  ['CO-PERSON-time', `/company/people/${P}/time`],
  ['CO-WF-PLANNING', '/company/workforce/planning'],
  ['CO-WF-LEAVE-requests', '/company/workforce/leave'],
  ['CO-WF-LEAVE-calendar', '/company/workforce/leave/calendar'],
  ['CO-WF-LEAVE-balances', '/company/workforce/leave/balances'],
  ['CO-WF-PAYROLL-periods', '/company/workforce/payroll'],
  ['CO-WF-PAYRUN', '/company/workforce/payroll/14'],
  ['CO-WF-TIME-cockpit', '/company/workforce/time'],
  ['CO-WF-REQUESTS', '/company/workforce/requests'],
  ['CO-WF-CONTRACTS', '/company/workforce/contracts'],
  ['CO-WF-ORG-roles', '/company/workforce/organization/roles'],
  ['CO-DOCS-todo', '/company/documents/todo'],
  ['CO-DOCS-people', '/company/documents/people'],
  ['CO-SETTINGS', '/company/settings'],
  ['CO-WF-SETTINGS-general', '/company/workforce/settings/general'],
  ['CO-WF-SETTINGS-convention', '/company/workforce/settings/convention'],
  ['CO-MODULES', '/company/modules'],
  ['CO-BILLING-plan', '/company/billing/plan'],
  ['CO-BILLING-invoices', '/company/billing/invoices'],
  ['CO-ROLES', '/company/roles'],
]
const OWNER_MOBILE = ['EM-HOME(owner)', 'CO-PEOPLE', 'CO-PERSON-overview', 'CO-WF-LEAVE-requests', 'CO-WF-PAYROLL-periods', 'CO-DOCS-todo', 'CO-SETTINGS', 'CO-BILLING-plan', 'CO-MODULES']
const OWNER_DARK = ['EM-HOME(owner)', 'CO-PEOPLE', 'CO-PERSON-overview', 'CO-WF-LEAVE-calendar', 'CO-BILLING-plan', 'CO-SETTINGS']

const EMP = [
  ['EM-HOME', '/home'],
  ['EM-MYSPACE-today', '/company/my-space/today'],
  ['EM-MYSPACE-absences', '/company/my-space/absences'],
  ['EM-MYSPACE-documents', '/company/my-space/documents'],
  ['EM-MYSPACE-payslips', '/company/my-space/payslips'],
  ['EM-MYSPACE-overview', '/company/my-space/overview'],
  ['EM-ACCOUNT-account', '/account-settings/account'],
]

const PLAT = [
  ['PL-DASH-overview', '/platform/dashboard/overview'],
  ['PL-COMPANIES', '/platform/companies'],
  ['PL-COMPANY-overview', '/platform/companies/1'],
  ['PL-COMPANY-billing', '/platform/companies/1/billing'],
  ['PL-COMPANY-modules', '/platform/companies/1/modules'],
  ['PL-COMPANY-members', '/platform/companies/1/members'],
  ['PL-CATALOG-modules', '/platform/catalog/modules'],
  ['PL-CATALOG-plans', '/platform/catalog/plans'],
  ['PL-PLAN', '/platform/plans/pro'],
  ['PL-MODULE-general', '/platform/modules/workforce_leave'],
  ['PL-CATALOG-jobdomains', '/platform/catalog/jobdomains'],
  ['PL-JOBDOMAIN-modules', '/platform/jobdomains/1/modules'],
  ['PL-JOBDOMAIN-rules', '/platform/jobdomains/1/rules'],
  ['PL-BILLING-overview', '/platform/billing/overview'],
  ['PL-ACCESS-roles', '/platform/access/roles'],
  ['PL-SETTINGS-general', '/platform/settings/general'],
]
const PLAT_MOBILE = ['PL-DASH-overview', 'PL-COMPANIES', 'PL-COMPANY-overview', 'PL-CATALOG-modules']
const PLAT_DARK = ['PL-DASH-overview', 'PL-COMPANY-overview', 'PL-BILLING-overview']

async function start(page) {
  await page.clock.install({ time: NOW })
  await page.setViewportSize(DESK)
}

if (PART === 'all' || PART === 'owner') {
  test('owner surfaces', async ({ page }) => {
    await start(page)
    const rec = recorder(page)
    await loginCompany(page, 'owner@leezr.test')
    await settle(page)
    for (const [id, url] of OWNER) await audit(page, rec, { id, url, loading: ['CO-PEOPLE', 'CO-WF-LEAVE-requests', 'CO-WF-PAYROLL-periods'].includes(id) })
    save('owner')
    await page.setViewportSize(MOB)
    for (const [id, url] of OWNER.filter(([i]) => OWNER_MOBILE.includes(i))) await audit(page, rec, { id, url, vp: 'mobile', doAxe: false })
    save('owner')
    await page.setViewportSize(DESK)
    for (const [id, url] of OWNER.filter(([i]) => OWNER_DARK.includes(i))) await audit(page, rec, { id, url, dark: true })
    save('owner')
  })
}

if (PART === 'all' || PART === 'salarie') {
  test('employee surfaces', async ({ page }) => {
    await start(page)
    const rec = recorder(page)
    await loginCompany(page, 'salarie@leezr.test')
    await settle(page)
    for (const [id, url] of EMP) await audit(page, rec, { id, url })
    await page.setViewportSize(MOB)
    for (const [id, url] of EMP) await audit(page, rec, { id, url, vp: 'mobile', doAxe: false })
    for (const [id, url] of EMP.slice(0, 3)) await audit(page, rec, { id, url, vp: 'mobile', dark: true })
    save('salarie')
  })
}

if (PART === 'all' || PART === 'manager') {
  test('manager and consultation homes', async ({ browser }) => {
    for (const email of ['manager@leezr.test', 'consultation@leezr.test']) {
      const ctx = await browser.newContext({ locale: 'fr-FR', timezoneId: 'Europe/Paris', baseURL: process.env.E2E_BASE_URL })
      const page = await ctx.newPage()
      await start(page)
      const rec = recorder(page)
      await loginCompany(page, email)
      await settle(page)
      const who = email.split('@')[0]
      await audit(page, rec, { id: `EM-HOME(${who})`, url: '/home' })
      await audit(page, rec, { id: `CO-PEOPLE(${who})`, url: '/company/people' })
      await ctx.close()
    }
    save('manager')
  })
}

if (PART === 'all' || PART === 'platform') {
  test('platform surfaces', async ({ page }) => {
    await start(page)
    const rec = recorder(page)
    await loginPlatform(page, 'admin@leezr.com')
    await settle(page)
    for (const [id, url] of PLAT) await audit(page, rec, { id, url })
    save('platform')
    await page.setViewportSize(MOB)
    for (const [id, url] of PLAT.filter(([i]) => PLAT_MOBILE.includes(i))) await audit(page, rec, { id, url, vp: 'mobile', doAxe: false })
    await page.setViewportSize(DESK)
    for (const [id, url] of PLAT.filter(([i]) => PLAT_DARK.includes(i))) await audit(page, rec, { id, url, dark: true })
    save('platform')
  })
}

if (PART === 'ownerdark') {
  test('owner dark-mode subset', async ({ page }) => {
    await start(page)
    const rec = recorder(page)
    await loginCompany(page, 'owner@leezr.test')
    await settle(page)
    for (const [id, url] of OWNER.filter(([i]) => OWNER_DARK.includes(i))) await audit(page, rec, { id, url, dark: true })
    save('owner-dark')
  })
}
