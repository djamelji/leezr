import { createRequire } from 'node:module'; import fs from 'node:fs'
const require = createRequire((process.env.LEEZR_ROOT || process.cwd()) + '/package.json'); const { chromium } = require('playwright')
const BASE = 'http://127.0.0.1:8842', PW = fs.readFileSync(process.env.PWFILE, 'utf8').trim(), OUT = process.env.OUT, TAG = process.env.TAG || 't0'
const b = await chromium.launch({ channel: 'chrome', headless: true }); const R = {}
const p = await (await b.newContext({ locale: 'fr-FR', timezoneId: 'Europe/Paris', viewport: { width: 1440, height: 1000 } })).newPage()
const errs = []; p.on('pageerror', e => errs.push(e.message.slice(0, 100)))
await p.goto(BASE + '/login', { waitUntil: 'networkidle' }); await p.fill('input[type="email"]', 'owner@leezr.test'); await p.fill('input[type="password"]', PW); await p.keyboard.press('Enter'); await p.waitForURL(u => !u.pathname.endsWith('/login'))
const api = u => p.evaluate(async u => { const r = await fetch('/api' + u, { headers: { Accept: 'application/json', 'X-Company-Id': '1' } }); return { s: r.status, j: await r.json().catch(() => null) } }, u)
const names = { 1338: 'S1 Camille', 1341: 'S2 Hugo', 1342: 'S3 Léa', 1343: 'S4 Marc', 1237: 'S5 Sal', 1345: 'S6 Karim', 1346: 'S7 Julie', 1348: 'S8 Nadia', 1349: 'S9 Paul', 1350: 'S10 Emma', 1226: 'S11 Thomas1226', 1227: 'S12 Thomas1227', 1228: 'S13 Thomas1228', 1229: 'S14 Thomas1229' }
const ids = Object.keys(names).map(Number)
// 1. HR cockpit (Vue RH) API + screen
const ck = (await api('/workforce/cockpit')).j
const day = ck?.today || ck?.day || ck
R.cockpitKeys = Object.keys(ck || {}).slice(0, 30)
const find = (arr) => (arr || []).filter(x => ids.includes(x.employee_id ?? x.id ?? x.employee?.id)).map(x => names[x.employee_id ?? x.id ?? x.employee?.id] + (x.state ? ':' + x.state : '') + (x.minutes !== undefined ? ` (${x.minutes} min)` : ''))
for (const k of ['present', 'absent', 'late', 'schedule', 'shifts', 'board', 'timeline']) if (ck?.[k] ?? ck?.today?.[k]) R['cockpit.' + k] = find(ck[k] ?? ck.today[k])
await p.goto(BASE + '/company/workforce/cockpit', { waitUntil: 'networkidle' }); await p.waitForTimeout(2500); await p.screenshot({ path: `${OUT}/${TAG}-cockpit.jpg`, type: 'jpeg', quality: 55, fullPage: true })
R.cockpitText = (await p.locator('main').innerText()).replace(/\s+/g, ' ').slice(0, 900)
// 2. Time cockpit (Temps & pointages)
const sum = (await api('/workforce/time-entries/cockpit/summary')).j; R.timeSummary = JSON.stringify(sum).slice(0, 500)
const board = (await api('/workforce/time-entries/cockpit/board')).j
const rows = board?.rows || board?.employees || board?.data || []
R.timeBoard = rows.filter(x => ids.includes(x.employee_id ?? x.id ?? x.employee?.id)).map(x => `${names[x.employee_id ?? x.id ?? x.employee?.id]}:${x.status ?? x.state ?? ''}/${x.reconciliation ?? ''}`)
await p.goto(BASE + '/company/workforce/time', { waitUntil: 'networkidle' }); await p.waitForTimeout(2500); await p.screenshot({ path: `${OUT}/${TAG}-time.jpg`, type: 'jpeg', quality: 55, fullPage: true })
R.timeText = (await p.locator('main').innerText()).replace(/\s+/g, ' ').slice(0, 900)
// 3. anomalies (yesterday → today)
const t = new Date(); const iso = d => d.toLocaleDateString('sv-SE', { timeZone: 'Europe/Paris' }); const y = new Date(Date.now() - 864e5)
const an = (await api(`/workforce/time-entries/anomalies?from=${iso(y)}&to=${iso(t)}`)).j; R.anomalies = JSON.stringify(an).slice(0, 600)
// 4. requests inbox
const inbox = (await api('/workforce/requests')).j; R.inboxTypes = [...new Set((inbox?.items || []).map(i => i.type))]; R.inboxForScenario = (inbox?.items || []).filter(i => ids.includes(i.employee?.id)).map(i => i.type + ':' + names[i.employee.id])
// 5. planning day
await p.goto(BASE + '/company/workforce/planning', { waitUntil: 'networkidle' }); await p.waitForTimeout(2500)
await p.getByRole('button', { name: /^Jour$/ }).first().click().catch(() => {}); await p.waitForTimeout(2000); await p.screenshot({ path: `${OUT}/${TAG}-planning-day.jpg`, type: 'jpeg', quality: 55, fullPage: true })
R.planningDayText = (await p.locator('main').innerText()).replace(/\s+/g, ' ').slice(0, 700)
// 6. notifications of the owner
const nt = (await api('/notifications?per_page=10')).j; R.ownerNotifications = (nt?.data || nt?.notifications || []).slice(0, 6).map(n => n.title)
R.errs = errs
console.log(JSON.stringify(R, null, 1)); await b.close()
