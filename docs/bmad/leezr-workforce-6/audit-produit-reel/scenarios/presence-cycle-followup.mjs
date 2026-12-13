import { createRequire } from 'node:module'; import fs from 'node:fs'
const require = createRequire((process.env.LEEZR_ROOT || process.cwd()) + '/package.json'); const { chromium } = require('playwright')
const BASE = 'http://127.0.0.1:8842', PW = fs.readFileSync(process.env.PWFILE, 'utf8').trim(), OUT = process.env.OUT
const b = await chromium.launch({ channel: 'chrome', headless: true }); const R = {}
async function session(email, vp = { width: 1440, height: 1000 }) {
  const p = await (await b.newContext({ locale: 'fr-FR', timezoneId: 'Europe/Paris', viewport: vp, isMobile: vp.width < 500 })).newPage()
  await p.goto(BASE + '/login', { waitUntil: 'networkidle' }); await p.fill('input[type="email"]', email); await p.fill('input[type="password"]', PW); await p.keyboard.press('Enter'); await p.waitForURL(u => !u.pathname.endsWith('/login'))
  const api = (u, m = 'GET', body) => p.evaluate(async ([u, m, body]) => { const x = document.cookie.match(/XSRF-TOKEN=([^;]+)/); const r = await fetch('/api' + u, { method: m, headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-Company-Id': '1', 'X-Locale': 'fr', 'X-XSRF-TOKEN': x ? decodeURIComponent(x[1]) : '' }, body: body ? JSON.stringify(body) : undefined }); return { s: r.status, j: await r.json().catch(() => null) } }, [u, m, body])
  return { p, api }
}
const iso = d => d.toLocaleDateString('sv-SE', { timeZone: 'Europe/Paris' }); const Y = iso(new Date(Date.now() - 864e5)), T = iso(new Date())
const O = await session('owner@leezr.test')
// S7 Julie : timesheet for yesterday → lines/anomalies
const g = await O.api('/workforce/timesheets', 'POST', { employee_id: 1346, period_start: Y, period_end: T }); R.julieTimesheet = [g.s, g.j?.message]
const tsId = g.j?.id ?? g.j?.timesheet?.id ?? g.j?.data?.id
if (tsId) { const t = (await O.api(`/workforce/timesheets/${tsId}`)).j; const line = (t.lines || t.timesheet?.lines || [])[0]; R.julieLine = line && { planned: line.planned_minutes, worked: line.worked_minutes, anomalies: (line.anomalies || []).map(a => a.type), status: t.status ?? t.timesheet?.status }
  // can it be submitted / approved with an open "missing time entry" anomaly ?
  R.julieSubmit = (await O.api(`/workforce/timesheets/${tsId}/submit`, 'POST')).s
  const item = ((await O.api('/workforce/requests')).j.items || []).find(i => i.type === 'timesheet' && i.id === tsId)
  R.julieApprove = item ? (await O.api(`/workforce/timesheets/${tsId}/approve`, 'POST', { expected_version: item.version })).s : 'not in inbox'
  await O.p.goto(BASE + `/company/workforce/time/${tsId}`, { waitUntil: 'networkidle' }).catch(() => {}); await O.p.waitForTimeout(2000); await O.p.screenshot({ path: `${OUT}/t-julie-timesheet.jpg`, type: 'jpeg', quality: 55, fullPage: true })
  R.julieTimesheetText = (await O.p.locator('main').innerText().catch(() => '')).replace(/\s+/g, ' ').slice(0, 500)
}
// S9 Paul : after-the-fact sick leave for yesterday (HR creates it)
const sick = { id: 3 }
R.sickType = sick?.id
const lv = await O.api('/workforce/leaves', 'POST', { employee_id: 1349, leave_type_id: 3, date_from: Y, date_to: Y, days_count_hundredths: 100, reason: 'Audit : justificatif médical reçu après coup' }); R.paulLeave = [lv.s, lv.j?.message, lv.j?.status ?? lv.j?.leave?.status]
// S10 Emma : manager correction = manual entry for yesterday
R.emmaManualAgain = (await O.api('/workforce/time-entries', 'POST', { employee_id: 1350, date: Y, clock_in: new Date(`${Y}T09:00:00+01:00`).toISOString(), clock_out: new Date(`${Y}T17:00:00+01:00`).toISOString() })).s
const by = (await O.api(`/workforce/time-entries/cockpit/board?date=${Y}`)).j || []
R.yesterdayAfter = by.filter(r => /Julie|Paul|Emma/.test(r.employee_name)).map(r => `${r.employee_name}: ${r.status}/${r.reconciliation} leave=${r.on_leave}`)
// reporting + payroll impact for November
const rep = (await O.api('/workforce/reporting?months=3')).j; R.reporting = { late: rep.late_arrivals, absenceDays: rep.absence_days, presence: rep.presence_days }
R.paulAfterLeave = ((await O.api(`/workforce/time-entries/cockpit/board?date=${Y}`)).j || []).filter(r => /Paul/.test(r.employee_name)).map(r => `${r.status}/${r.reconciliation} leave=${r.on_leave}`)
if (lv.j?.id || lv.j?.leave?.id) { const lid = lv.j?.id || lv.j?.leave?.id; R.paulApprove = (await O.api(`/workforce/leaves/${lid}/approve`, 'POST', {})).s; R.paulAfterApprove = ((await O.api(`/workforce/time-entries/cockpit/board?date=${Y}`)).j || []).filter(r => /Paul/.test(r.employee_name)).map(r => `${r.status}/${r.reconciliation} leave=${r.on_leave}`) }
// employee Sal (S5, 4 h late) on her phone
const E = await session('salarie@leezr.test', { width: 390, height: 844 })
await E.p.goto(BASE + '/company/workforce/me', { waitUntil: 'networkidle' }); await E.p.waitForTimeout(2000); await E.p.screenshot({ path: `${OUT}/t-sal-late-mobile.jpg`, type: 'jpeg', quality: 55, fullPage: false })
R.salTop = (await E.p.locator('main').innerText()).replace(/\s+/g, ' ').slice(0, 400)
R.salNotifications = (((await E.api('/notifications?per_page=5')).j?.data) || []).map(n => n.title)
console.log(JSON.stringify(R, null, 1)); await b.close()
