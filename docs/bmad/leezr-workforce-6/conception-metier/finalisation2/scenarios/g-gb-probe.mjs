// G / D4 — GB (Market without validated referentials) : what is refused EXPLICITLY (never a silent default).
import { createRequire } from 'node:module'
import fs from 'node:fs'
const require = createRequire((process.env.LEEZR_ROOT || process.cwd()) + '/package.json')
const { chromium } = require('playwright')
const { BASE, OUT } = process.env
const PW = fs.readFileSync(process.env.PWFILE, 'utf8').trim()
const b = await chromium.launch({ channel: 'chrome', headless: true })
const p = await (await b.newContext({ locale: 'fr-FR', viewport: { width: 1440, height: 900 } })).newPage()
const errors = []; p.on('pageerror', e => errors.push(e.message.slice(0, 120)))
await p.goto(BASE + '/login', { waitUntil: 'networkidle' }); await p.fill('input[type="email"]', 'cu-gb@leezr.invalid'); await p.fill('input[type="password"]', PW); await p.keyboard.press('Enter')
await p.waitForURL(u => !u.pathname.endsWith('/login'), { timeout: 20000 }); await p.waitForTimeout(800)
const api = (m, path, body) => p.evaluate(async ({ m, path, body }) => { const g = n => (document.cookie.match(new RegExp(n + '=([^;]+)')) || [])[1]; const r = await fetch(path, { method: m, credentials: 'include', headers: { Accept: 'application/json', 'X-Locale': 'fr', 'X-XSRF-TOKEN': decodeURIComponent(g('XSRF-TOKEN') || ''), 'X-Company-Id': decodeURIComponent(g('currentCompanyId') || ''), ...(body ? { 'Content-Type': 'application/json' } : {}) }, body: body ? JSON.stringify(body) : undefined }); return { s: r.status, j: await r.json().catch(() => null) } }, { m, path, body })
const out = {}
const wd = await api('GET', '/api/workforce/employees/1824/workday?date=2026-12-09')
out.workday = [wd.s, (wd.j?.absence_types || []).length]
out.closing = (await api('GET', '/api/workforce/leaves/closing-preview?year=2026')).s
out.counting = await api('POST', '/api/workforce/counting/simulate', { from: '2026-11-01', to: '2026-11-30' }).then(r => [r.s, (r.j?.message || JSON.stringify(r.j)).slice(0, 220)])
out.policy = await api('GET', '/api/workforce/employees/1824/time-policy').then(r => [r.s, r.j?.policy?.counting ?? r.j?.counting, (r.j?.conflicts || r.j?.policy?.conflicts || []).join(','), (r.j?.warnings || r.j?.policy?.warnings || []).join(',')])
out.payroll = await api('POST', '/api/workforce/payroll', { period_start: '2026-11-01', period_end: '2026-11-30' }).then(r => [r.s, (r.j?.message || '').slice(0, 200)])
await p.goto(BASE + '/company/workforce/time', { waitUntil: 'networkidle' }); await p.waitForTimeout(2000); await p.screenshot({ path: `${OUT}/d4-gb-temps.jpg`, type: 'jpeg', quality: 55 })
console.log(JSON.stringify(out), 'errors', JSON.stringify(errors))
await b.close()
