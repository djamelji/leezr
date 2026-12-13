// C2.3 (ADR-907) — leezr.test, READ ONLY (the C2.3 migration is NOT applied there) : the screens touched by C2.3 answer
// without error and say « upgrade pending » where the new schema is needed ; no write request is ever sent.
import { createRequire } from 'node:module'
import fs from 'node:fs'
const require = createRequire((process.env.LEEZR_ROOT || process.cwd()) + '/package.json')
const { chromium } = require('playwright')
const BASE = 'https://leezr.test', PW = fs.readFileSync(process.env.PWFILE, 'utf8').trim(), OUT = process.env.OUT
const b = await chromium.launch({ channel: 'chrome', headless: true })
const p = await (await b.newContext({ locale: 'fr-FR', ignoreHTTPSErrors: true, viewport: { width: 1600, height: 1000 } })).newPage()
const writes = [], errs = [], R = { status: {} }
p.on('pageerror', e => errs.push('js ' + e.message))
p.on('request', r => { if (r.url().includes('/api/') && !['GET', 'HEAD'].includes(r.method()) && !/login|broadcasting|heartbeat|presence|csrf|dashboard\/widgets\/data/.test(r.url())) writes.push(r.method() + ' ' + r.url().replace(BASE, '')) })
p.on('response', r => { const u = r.url(); if (u.includes('/api/') && r.status() >= 500) errs.push(r.status() + ' ' + new URL(u).pathname) })
await p.goto(BASE + '/login', { waitUntil: 'networkidle' }); await p.fill('input[type="email"]', 'owner@leezr.test'); await p.fill('input[type="password"]', PW); await p.keyboard.press('Enter'); await p.waitForURL(u => !u.pathname.endsWith('/login'))
const get = async u => (await p.evaluate(async u => { const cid = document.cookie.split('; ').find(c => c.startsWith('currentCompanyId='))?.split('=')[1]; const r = await fetch('/api' + u, { headers: { Accept: 'application/json', ...(cid ? { 'X-Company-Id': decodeURIComponent(cid) } : {}) }, credentials: 'include' }); return { s: r.status, b: await r.json().catch(() => null) } }, u))
for (const u of ['/workforce/time-policies', '/workforce/employees/1/tracking', '/workforce/me/tracking', '/workforce/me/time-policy', '/workforce/employees/1/workday', '/workforce/planning/compliance?from=2026-11-23&to=2026-11-29']) {
  const r = await get(u); R.status[u] = r.s
  if (u.endsWith('/tracking') && u.includes('employees')) R.tracking = { mode: r.b?.effective?.tracking, schema_ready: r.b?.schema_ready, reviews: r.b?.reviews }
  if (u === '/workforce/time-policies') R.regimes = r.b?.regimes
}
await p.goto(BASE + '/company/people/employee-1/time', { waitUntil: 'networkidle' }); await p.waitForTimeout(3000)
R.panel = (await p.locator('[data-test="tracking-panel"]').innerText().catch(() => '')).replace(/\s+/g, ' ').slice(0, 500)
await p.locator('[data-test="tracking-panel"]').scrollIntoViewIfNeeded().catch(() => {}); await p.screenshot({ path: `${OUT}/18-leezr-test-fiche.jpg`, type: 'jpeg', quality: 55 })
await p.goto(BASE + '/company/workforce/settings/timetracking', { waitUntil: 'networkidle' }); await p.waitForTimeout(2000)
R.regimesBlock = await p.locator('[data-test="time-regimes"]').count()
await p.goto(BASE + '/company/workforce/planning', { waitUntil: 'networkidle' }); await p.waitForTimeout(3000)
R.writes = writes; R.errs = errs
console.log(JSON.stringify(R, null, 1)); fs.writeFileSync(`${OUT}/c23-leezr-test-log.json`, JSON.stringify(R, null, 1))
await b.close()
