// Finalisation (ADR-908) — leezr.test with the finalisation code and its migrations 000009–000011 PENDING, READ ONLY : every screen touched by C2.3 / C2.3.1 answers without
// a 500, an SQL or a JavaScript error, the schema is ready, and NO write request is ever sent (only GET / HEAD ; login
// and the transport channels excepted). Desktop (owner) and mobile (owner).
import { createRequire } from 'node:module'
import fs from 'node:fs'
const require = createRequire((process.env.LEEZR_ROOT || process.cwd()) + '/package.json')
const { chromium } = require('playwright')
const BASE = 'https://leezr.test', PW = fs.readFileSync(process.env.PWFILE, 'utf8').trim(), OUT = process.env.OUT
const b = await chromium.launch({ channel: 'chrome', headless: true })
const R = { status: {}, pages: {}, writes: [], errs: [] }
const PAGES = [
  ['fiche-temps', '/company/people/employee-1/time', '[data-test="tracking-panel"]'],
  ['fiche-emploi', '/company/people/employee-1/employment'],
  ['contrats', '/company/workforce/contracts'],
  ['planning', '/company/workforce/planning'],
  ['cockpit-rh', '/company/workforce/cockpit'],
  ['temps-pointages', '/company/workforce/time'],
  ['feuille', '/company/workforce/time/143'],
  ['mon-activite', '/company/workforce/me'],
  ['paie', '/company/workforce/payroll'],
  ['paie-run', '/company/workforce/payroll/13'],
  ['reglages-temps', '/company/workforce/settings/timetracking', '[data-test="time-regimes"]'],
  ['absences', '/company/workforce/leave'],
  ['fiche-temps-bob', '/company/people/employee-3/time'],
  ['fiche-emploi-bob', '/company/people/employee-3/employment'],
]
for (const mobile of [false, true]) {
  const ctx = await b.newContext({ locale: 'fr-FR', ignoreHTTPSErrors: true, viewport: mobile ? { width: 390, height: 844 } : { width: 1440, height: 900 }, isMobile: mobile, hasTouch: mobile })
  const p = await ctx.newPage()
  p.on('pageerror', e => R.errs.push(`${mobile ? 'm' : 'd'} js ${e.message}`))
  p.on('console', m => { if (m.type() === 'error' && /SQL|SQLSTATE|500/.test(m.text())) R.errs.push(`${mobile ? 'm' : 'd'} console ${m.text().slice(0, 200)}`) })
  p.on('request', r => { if (r.url().includes('/api/') && !['GET', 'HEAD'].includes(r.method()) && !/login|broadcasting|heartbeat|presence|csrf|dashboard\/widgets\/data/.test(r.url())) R.writes.push(r.method() + ' ' + r.url().replace(BASE, '')) })
  p.on('response', async r => { const u = r.url(); if (u.includes('/api/') && r.status() >= 500) R.errs.push(`${mobile ? 'm' : 'd'} ${r.status()} ${new URL(u).pathname}`) })
  await p.goto(BASE + '/login', { waitUntil: 'networkidle' }); await p.fill('input[type="email"]', 'owner@leezr.test'); await p.fill('input[type="password"]', PW); await p.keyboard.press('Enter'); await p.waitForURL(u => !u.pathname.endsWith('/login'))
  for (const [k, path, sel] of PAGES) {
    const r = await p.goto(BASE + path, { waitUntil: 'networkidle' }).catch(() => null); await p.waitForTimeout(1500)
    const body = (await p.locator('body').innerText().catch(() => '')).slice(0, 20000)
    R.pages[`${mobile ? 'm' : 'd'}:${k}`] = { http: r?.status(), sel: sel ? await p.locator(sel).count() : null, sqlText: /SQLSTATE|Server Error|Erreur serveur/.test(body), schemaPending: /Mise à niveau en attente/.test(body) }
    if (!mobile && ['fiche-temps', 'feuille', 'planning'].includes(k)) await p.screenshot({ path: `${OUT}/leezr-test-${k}.jpg`, type: 'jpeg', quality: 50 })
  }
  if (!mobile) {
    const get = async u => p.evaluate(async u => { const cid = document.cookie.split('; ').find(c => c.startsWith('currentCompanyId='))?.split('=')[1]; const r = await fetch('/api' + u, { headers: { Accept: 'application/json', ...(cid ? { 'X-Company-Id': decodeURIComponent(cid) } : {}) }, credentials: 'include' }); return { s: r.status, b: await r.json().catch(() => null) } }, u)
    for (const u of ['/workforce/time-policies', '/workforce/employees/1/tracking', '/workforce/me/tracking', '/workforce/me/time-policy', '/workforce/planning/compliance?from=2026-11-23&to=2026-11-29', '/workforce/timesheets/143',
      '/workforce/acts/catalogue', '/workforce/employees/3/acts', '/workforce/me/acts', '/workforce/employees/3/functions', '/workforce/planning/employees/3/functions-held?date=2026-11-26', '/workforce/counting/state', '/workforce/employees/3/counting?from=2026-11-16&to=2026-11-22', '/workforce/employees/3/workday?date=2026-11-24']) {
      const r = await get(u); R.status[u] = r.s
      if (u === '/workforce/employees/1/tracking') R.tracking = { mode: r.b?.effective?.tracking, counting: r.b?.effective?.counting, eligibility: r.b?.effective?.days_eligibility?.status, schema_ready: r.b?.schema_ready }
    }
  }
  await ctx.close()
}
console.log(JSON.stringify(R, null, 1)); fs.writeFileSync(`${OUT}/final-leezr-test-log.json`, JSON.stringify(R, null, 1))
await b.close()
