// UX simplification audit (2026-11-26) — crawl of the REAL menu of each profile : sidebar tree as rendered, every page
// and visible tab, density metrics. MARKED clone only (leezr_audit_ux1 on :8885). Read-only navigation (GET pages).
import { login, api, metrics, shot, note, save, errors, net, browser, BASE } from '../../leezr-workforce-6/audit-global/scenarios/lib.mjs'
const PROFILES = {
  owner: ['owner@leezr.test'], rh: ['rh-nopay@leezr.test'], pay: ['pay@leezr.test'], manager: ['manager@leezr.test'],
  salarie: ['salarie@leezr.test'], indep: ['ilyes.l1@leezr-test.invalid'],
  pops: ['gov-mgr@leezr.com', true], psupport: ['support-only@leezr.com', true], superadmin: ['admin@leezr.com', true],
}
const only = process.argv.slice(2)
const density = p => p.evaluate(() => {
  const vis = e => { const r = e.getBoundingClientRect(); return r.width > 0 && r.height > 0 && getComputedStyle(e).visibility !== 'hidden' }
  const main = document.querySelector('.layout-page-content') || document.body
  const q = s => [...main.querySelectorAll(s)].filter(vis)
  return {
    buttons: q('button, a.v-btn').length, primary: q('.v-btn.bg-primary, .v-btn.text-primary.v-btn--variant-elevated, .v-btn--variant-flat.bg-primary').length,
    menus: q('[aria-haspopup="menu"], .mdi-dots-vertical, .tabler-dots-vertical, .tabler-dots').length,
    tables: q('table').length, cols: q('table thead th').length, rows: q('table tbody tr').length,
    fields: q('.v-field').length, cards: q('.v-card').length, chips: q('.v-chip').length, alerts: q('.v-alert').length,
    words: (main.innerText || '').split(/\s+/).filter(Boolean).length, scrollH: Math.round(document.documentElement.scrollHeight / window.innerHeight * 10) / 10,
  }
})
const sidebar = p => p.evaluate(() => [...document.querySelectorAll('.layout-vertical-nav .nav-items > *')].map(li => {
  if (li.classList.contains('nav-section-title')) return { section: li.innerText.trim() }
  if (li.classList.contains('nav-group')) return { group: li.querySelector('.nav-group-label, .nav-item-title')?.innerText.trim(), children: [...li.querySelectorAll('.nav-group-children a')].map(a => [a.innerText.trim(), a.getAttribute('href')]) }
  const a = li.querySelector('a'); return a ? { item: a.innerText.trim(), href: a.getAttribute('href') } : null
}).filter(Boolean))
const result = {}
for (const [who, [email, platform]] of Object.entries(PROFILES)) {
  if (only.length && !only.includes(who)) continue
  let p; try { p = await login(email, { platform }) } catch (e) { note(`${who} login`, 'FAILED ' + e.message.slice(0, 80)); continue }
  // open every nav group so that hrefs are rendered
  for (const g of await p.locator('.layout-vertical-nav .nav-group > .nav-group-label').all()) await g.click().catch(() => {})
  await p.waitForTimeout(500)
  const tree = await sidebar(p)
  const home = new URL(p.url()).pathname
  const hrefs = [...new Set(tree.flatMap(t => t.href ? [t.href] : (t.children || []).map(c => c[1])).filter(h => h && h.startsWith('/')))]
  const pages = []
  for (const u of hrefs) {
    const b = net.length, e0 = errors.length
    await p.goto(BASE + u, { waitUntil: 'networkidle', timeout: 30000 }).catch(() => {}); await p.waitForTimeout(900)
    const m = await metrics(p), d = await density(p)
    const row = { href: u, path: new URL(p.url()).pathname, h: m.h.slice(0, 3), tabs: m.tabs, actions: m.actions, alerts: m.alerts, raw: m.raw, trunc: m.trunc, unnamed: m.unnamed, overflowX: m.overflowX, ...d,
      api4xx: net.slice(b).filter(n => n.s >= 400).map(n => `${n.s} ${n.api}`), js: errors.slice(e0).map(e => e.js), tabRows: [] }
    await shot(p, `${who}${u.replace(/[^a-z0-9]+/gi, '_').slice(0, 70)}`)
    for (const tab of m.tabs.slice(0, 14)) {
      if (new URL(p.url()).pathname !== row.path) { await p.goto(BASE + u, { waitUntil: 'networkidle', timeout: 30000 }).catch(() => {}); await p.waitForTimeout(700) }
      await p.locator('.layout-page-content .v-tab', { hasText: tab }).first().click({ timeout: 3000 }).catch(() => {}); await p.waitForLoadState('networkidle').catch(() => {}); await p.waitForTimeout(600)
      const mt = await metrics(p), dt = await density(p)
      row.tabRows.push({ tab, path: new URL(p.url()).pathname, actions: mt.actions.slice(0, 15), alerts: mt.alerts.slice(0, 3), raw: mt.raw, ...dt })
    }
    pages.push(row)
  }
  result[who] = { home, tree, pages }
  note(`${who}`, { home, entries: hrefs.length, sections: tree.filter(t => t.section).map(t => t.section), pages: pages.length, tabs: pages.reduce((a, r) => a + r.tabs.length, 0) })
  await p.context().close()
}
note('result', result); save(`ux-crawl-${only.join('-') || 'all'}`); await browser.close()
