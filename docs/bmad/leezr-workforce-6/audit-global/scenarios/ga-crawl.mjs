// Global audit — crawl : every Workforce page reachable from each persona's REAL menu (GET /api/nav), every visible tab
// clicked, metrics + API statuses + JS errors. Clone only. Usage : node ga-crawl.mjs [persona…]
import { login, api, metrics, shot, note, save, errors, net, browser, BASE } from './lib.mjs'

const COMPANY = {
  owner: 'owner@leezr.test', rh: 'rh-nopay@leezr.test', pay: 'pay@leezr.test', manager: 'manager@leezr.test',
  salarie: 'salarie@leezr.test', forfait: 'lucie.290594@leezr-test.invalid', multi: 'collab99150@test.leezr',
  indep: 'ilyes.l1@leezr-test.invalid', consult: 'consultation@leezr.test', ops: 'ops@leezr.test',
  resto: 'cu-resto@leezr.invalid', coiffure: 'cu-coiffure@leezr.invalid', gb: 'cu-gb@leezr.invalid',
}
const PLATFORM = { govmgr: 'gov-mgr@leezr.com', support: 'support-only@leezr.com', superadmin: 'admin@leezr.com' }
const only = process.argv.slice(2)
const links = o => { const out = []; const walk = x => { if (Array.isArray(x)) return x.forEach(walk); if (x && typeof x === 'object') { for (const k of ['to', 'href', 'route', 'path']) if (typeof x[k] === 'string' && x[k].startsWith('/')) out.push(x[k]); else if (x[k] && typeof x[k] === 'object' && typeof x[k].path === 'string') out.push(x[k].path); Object.values(x).forEach(walk) } }; walk(o); return [...new Set(out)] }
const pages = {}

for (const [who, email] of Object.entries({ ...COMPANY, ...PLATFORM })) {
  if (only.length && !only.includes(who)) continue
  const platform = who in PLATFORM
  let p
  try { p = await login(email, { platform }) } catch (e) { note(`${who} login`, `FAILED ${e.message.slice(0, 80)}`); continue }
  const nav = await api(p, 'GET', platform ? '/api/platform/nav' : '/api/nav')
  // menu links, with the hrefs actually rendered in the sidebar (both : the API may carry route names)
  const dom = await p.evaluate(() => [...document.querySelectorAll('.layout-vertical-nav a[href]')].map(a => a.getAttribute('href')))
  let all = [...new Set([...links(nav.j), ...dom])]
  const re = platform ? /workforce|jobdomain|market|module|international|referential|companies$/ : /workforce|people|my-space|leave|planning|time|payroll|absence|documents|members|roles|modules|settings/
  all = all.filter(u => re.test(u))
  note(`${who} menu`, { navStatus: nav.s, count: all.length, links: all })
  const seen = []
  for (const u of all) {
    const t0 = Date.now(); const before = net.length, errBefore = errors.length
    await p.goto(BASE + u, { waitUntil: 'networkidle', timeout: 30000 }).catch(() => {}); await p.waitForTimeout(700)
    const m = await metrics(p)
    const row = { path: new URL(p.url()).pathname, redirected: new URL(p.url()).pathname !== u.split('?')[0], ms: Date.now() - t0, ...m, api4xx: net.slice(before).filter(n => n.s >= 400).map(n => `${n.s} ${n.m} ${n.api}`), js: errors.slice(errBefore).map(e => e.js), tabsVisited: [] }
    if (['owner', 'salarie', 'manager', 'govmgr'].includes(who)) await shot(p, `crawl-${who}-${u.replace(/[^a-z0-9]+/gi, '_').slice(0, 60)}`)
    for (const tab of m.tabs.slice(0, 12)) {
      const b2 = net.length, e2 = errors.length
      await p.locator('.v-tab', { hasText: tab }).first().click({ timeout: 4000 }).catch(() => {}); await p.waitForLoadState('networkidle').catch(() => {}); await p.waitForTimeout(600)
      const mt = await metrics(p)
      row.tabsVisited.push({ tab, path: new URL(p.url()).pathname, overflowX: mt.overflowX, unnamed: mt.unnamed, trunc: mt.trunc, alerts: mt.alerts, raw: mt.raw, empty: mt.empty, actions: mt.actions.slice(0, 12), api4xx: net.slice(b2).filter(n => n.s >= 400).map(n => `${n.s} ${n.m} ${n.api}`), js: errors.slice(e2).map(e => e.js) })
      if (['owner', 'govmgr'].includes(who)) await shot(p, `crawl-${who}-${u.replace(/[^a-z0-9]+/gi, '_').slice(0, 40)}-${tab.replace(/[^a-z0-9]+/gi, '_').slice(0, 20)}`)
    }
    seen.push(row)
  }
  pages[who] = seen
  note(`${who} summary`, { pages: seen.length, tabs: seen.reduce((a, r) => a + r.tabsVisited.length, 0), with4xx: seen.filter(r => r.api4xx.length || r.tabsVisited.some(t => t.api4xx.length)).map(r => r.path), js: seen.filter(r => r.js.length).map(r => r.path) })
  await p.context().close()
}
note('pages', pages)
save(`crawl-${only.join('-') || 'all'}`)
await browser.close()
