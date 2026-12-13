// ADR-914 phase A — navigation / permission matrix, played in a real browser on a MARKED clone.
// For each profile : the menu served by the API (/api/nav) and the menu rendered in the sidebar ; every menu entry is
// opened (final URL, page heading, API answers >= 400, JS errors) ; a fixed list of DIRECT addresses and API reads is
// probed (status, final URL). Output : one JSON file. Read only : it never clicks an action.
//   PWFILE=<password file> BASE=http://127.0.0.1:8886 OUT=<file.json> node pa-nav-matrix.mjs
import { createRequire } from 'node:module'
import fs from 'node:fs'

const require = createRequire((process.env.LEEZR_ROOT || process.cwd()) + '/package.json')
const { chromium } = require('playwright')
const PW = fs.readFileSync(process.env.PWFILE, 'utf8').trim()
const BASE = process.env.BASE
const ONLY = process.env.ONLY ? process.env.ONLY.split(',') : null

const COMPANY = [
  ['owner', 'owner@leezr.test'], ['admin-all', 'u-admin-all@leezr-test.invalid'], ['admin-flag-only', 'u-admin-flag@leezr-test.invalid'],
  ['planning', 'u-planning@leezr-test.invalid'], ['planning-op', 'u-planning-op@leezr-test.invalid'],
  ['rh-nopay', 'u-rh-nopay@leezr-test.invalid'], ['rh-op', 'u-rh-op@leezr-test.invalid'], ['pay-read', 'u-pay-read@leezr-test.invalid'],
  ['abs-noconf', 'u-abs-noconf@leezr-test.invalid'], ['emp-mgr', 'u-emp-mgr@leezr-test.invalid'],
  ['manager', 'manager@leezr.test'], ['employee', 'salarie@leezr.test'], ['driver', 'bob@leezr.test'],
]
const PLATFORM = [['super-admin', 'admin@leezr.com'], ['p-companies', 'p-companies@leezr-test.invalid'], ['p-modules', 'p-modules@leezr-test.invalid']]
const PAGES = ['/company/workforce/requests', '/company/workforce/cockpit', '/company/workforce/contracts', '/company/workforce/communications',
  '/company/workforce/settings/general', '/company/workforce/organization/departments', '/company/workflows', '/company/integrations',
  '/company/modules', '/company/settings', '/company/workforce/time', '/company/workforce/leave', '/company/workforce/leave/files',
  '/company/workforce/payroll', '/company/audit', '/company/billing/overview', '/company/people']
const APIS = ['/decisions', '/workforce/time-policies', '/workforce/settings', '/workforce/config/week-start', '/workforce/contracts', '/workforce/announcements',
  '/workforce/reporting', '/workforce/departments', '/workforce/job-roles', '/modules', '/workflows', '/integrations/connections', '/audit',
  '/billing/overview', '/workforce/leaves', '/workforce/absences']

async function login(page, url, email) {
  for (let i = 0; i < 4; i++) {
    await page.goto(`${BASE}${url}`, { waitUntil: 'networkidle' })
    await page.fill('input[type="email"]', email); await page.fill('input[type="password"]', PW)
    const [r] = await Promise.all([page.waitForResponse(x => /\/login$/.test(x.url()) && x.request().method() === 'POST', { timeout: 20000 }).catch(() => null), page.keyboard.press('Enter')])
    await page.waitForURL(u => !u.pathname.endsWith('/login'), { timeout: 20000 }).catch(() => {})
    if (!page.url().endsWith('/login')) { await page.waitForTimeout(2000); return true }
    if (r && r.status() === 429) { await page.waitForTimeout(65000); continue }
    return false
  }
  return false
}
const sidebar = page => page.evaluate(() => [...document.querySelectorAll('.layout-vertical-nav .nav-link a, .layout-vertical-nav .nav-group > .nav-group-label, .layout-vertical-nav .nav-section-title')]
  .filter(e => e.offsetParent !== null || e.closest('.nav-group'))
  .map(e => ({ text: e.innerText.replace(/\s+/g, ' ').trim(), href: e.getAttribute?.('href') || null })).filter(e => e.text))
const heading = page => page.evaluate(() => (document.querySelector('main h1, .v-main h1, h1')?.innerText || '').trim().slice(0, 80))

async function visit(page, path, bad) {
  bad.length = 0
  const res = await page.goto(`${BASE}${path}`, { waitUntil: 'networkidle', timeout: 30000 }).catch(e => ({ status: () => 0, err: e.message }))
  await page.waitForTimeout(1200)
  const u = new URL(page.url())

  return { path, final: u.pathname + (u.search || ''), heading: await heading(page), api4xx: [...new Set(bad.filter(b => !b.startsWith('js')))], js: bad.filter(b => b.startsWith('js')).slice(0, 3), status: res.status?.() }
}
async function apiProbe(page, path) {
  return page.evaluate(async p => {
    const cid = JSON.parse(decodeURIComponent((document.cookie.match(/(?:^|; )currentCompanyId=([^;]+)/) || [])[1] || 'null'))
    const r = await fetch('/api' + p, { credentials: 'include', headers: { Accept: 'application/json', ...(cid ? { 'X-Company-Id': String(cid) } : {}) } })

    return r.status
  }, path)
}
function flatNav(groups) {
  const out = []
  const walk = (items, group) => items.forEach(i => { out.push({ group, key: i.key, title: i.title, to: i.to, children: (i.children || []).length, badge: i.badge ?? i.tags ?? null }); if (i.children) walk(i.children, `${group}/${i.key}`) })
  for (const g of groups || []) walk(g.items || [], g.key)

  return out
}

const browser = await chromium.launch({ channel: 'chrome', headless: true })
const result = { base: BASE, at: new Date().toISOString(), company: {}, platform: {} }
for (const [name, email] of COMPANY) {
  if (ONLY && !ONLY.includes(name)) continue
  const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 }, locale: 'fr-FR' })
  const page = await ctx.newPage()
  const bad = []
  page.on('pageerror', e => bad.push(`js ${e.message.slice(0, 120)}`))
  page.on('response', r => { if (r.url().includes('/api/') && r.status() >= 400 && !r.url().includes('/api/login')) bad.push(`${r.status()} ${new URL(r.url()).pathname}`) })
  if (!(await login(page, '/login', email))) { result.company[name] = { login: 'failed' }; await ctx.close(); continue }
  const landing = new URL(page.url()).pathname
  const nav = await page.evaluate(async () => {
    const cid = JSON.parse(decodeURIComponent((document.cookie.match(/(?:^|; )currentCompanyId=([^;]+)/) || [])[1] || 'null'))
    const r = await fetch('/api/nav', { credentials: 'include', headers: { Accept: 'application/json', 'X-Company-Id': String(cid) } })

    return r.json()
  })
  const items = flatNav(nav.groups)
  await page.goto(`${BASE}/home`, { waitUntil: 'networkidle' }); await page.waitForTimeout(1500)
  const rendered = await sidebar(page)
  const home = await page.evaluate(() => ({ decisionsWidget: !!document.querySelector('[data-test="home-priorities"], [data-test^="home-decision"]'), customize: !!document.querySelector('[data-test="home-customize"], [data-test="customize-home"]') }))
  const entries = []
  for (const it of items.filter(i => !i.children)) {
    const href = await page.evaluate(to => { try { return document.querySelector('#app').__vue_app__.config.globalProperties.$router.resolve(to).href } catch { return null } }, it.to)
    if (href) entries.push({ key: it.key, title: it.title, group: it.group, ...(await visit(page, href, bad)) })
  }
  const pages = []
  for (const p of PAGES) pages.push(await visit(page, p, bad))
  const apis = {}
  for (const a of APIS) apis[a] = await apiProbe(page, a)
  result.company[name] = { email, landing, navItems: items, rendered, home, entries, pages, apis }
  console.log(`[${name}] ${items.filter(i => !i.children).length} entries · ${entries.filter(e => e.api4xx.length || e.js.length).length} with errors`)
  await ctx.close()
}
for (const [name, email] of PLATFORM) {
  if (ONLY && !ONLY.includes(name)) continue
  const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 }, locale: 'fr-FR' })
  const page = await ctx.newPage()
  const bad = []
  page.on('pageerror', e => bad.push(`js ${e.message.slice(0, 120)}`))
  page.on('response', r => { if (r.url().includes('/api/') && r.status() >= 400 && !r.url().includes('/login')) bad.push(`${r.status()} ${new URL(r.url()).pathname}`) })
  if (!(await login(page, '/platform/login', email))) { result.platform[name] = { login: 'failed' }; await ctx.close(); continue }
  const landing = new URL(page.url()).pathname
  const nav = await page.evaluate(async () => (await fetch('/api/platform/nav', { credentials: 'include', headers: { Accept: 'application/json' } })).json().catch(() => ({})))
  const items = flatNav(nav.groups)
  const entries = []
  for (const it of items.filter(i => !i.children)) {
    const href = await page.evaluate(to => { try { return document.querySelector('#app').__vue_app__.config.globalProperties.$router.resolve(to).href } catch { return null } }, it.to)
    if (href) entries.push({ key: it.key, title: it.title, group: it.group, ...(await visit(page, href, bad)) })
  }
  result.platform[name] = { email, landing, navItems: items, entries }
  console.log(`[${name}] ${entries.length} entries · ${entries.filter(e => e.api4xx.length || e.js.length).length} with errors`)
  await ctx.close()
}
await browser.close()
fs.writeFileSync(process.env.OUT, JSON.stringify(result, null, 1))
console.log(`written ${process.env.OUT}`)
