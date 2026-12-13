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
await p.goto(BASE + '/login', { waitUntil: 'networkidle' }); await p.fill('input[type="email"]', 'owner@leezr.test'); await p.fill('input[type="password"]', PW); await p.keyboard.press('Enter')
await p.waitForURL(u => !u.pathname.endsWith('/login'), { timeout: 20000 }); await p.waitForTimeout(800)
const api = (m, path, body) => p.evaluate(async ({ m, path, body }) => { const g = n => (document.cookie.match(new RegExp(n + '=([^;]+)')) || [])[1]; const r = await fetch(path, { method: m, credentials: 'include', headers: { Accept: 'application/json', 'X-Locale': 'fr', 'X-XSRF-TOKEN': decodeURIComponent(g('XSRF-TOKEN') || ''), 'X-Company-Id': decodeURIComponent(g('currentCompanyId') || ''), ...(body ? { 'Content-Type': 'application/json' } : {}) }, body: body ? JSON.stringify(body) : undefined }); return { s: r.status, j: await r.json().catch(() => null) } }, { m, path, body })
const out = {}
// D3 — Collab Interne (1218) is Livreur (main position) AND Formateur interne (function, until its programmed removal)
const D = '2026-12-02'
const roles = (await api('GET', '/api/workforce/job-roles')).j; const tr = (roles?.data || roles || []).find(r => /Formateur/.test(r.title))?.id
const ids = []
for (const [s1, e1, jr] of [['07:00', '11:00', null], ['13:00', '16:00', tr]]) { const r = await api('POST', '/api/workforce/planning/shifts', { employee_id: 1218, date: D, start_at: D + ' ' + s1 + ':00', end_at: D + ' ' + e1 + ':00', timezone: 'Europe/Paris', ...(jr ? { job_role_id: jr } : {}) }); ids.push(r.j?.id ?? r.j?.shift?.id); out['shift ' + s1] = [r.s, r.j?.message ?? null] }
out.publish = (await api('POST', '/api/workforce/planning/shifts/publish', { shift_ids: ids.filter(Boolean), compliance_reason: 'Recette multi-fonctions', acknowledge_unverifiable: true })).s
const before = (await api('GET', '/api/workforce/employees/1218/workday?date=' + D)).j
out.before = [before?.totals?.planned, (before?.segments || []).filter(x => x.kind === 'planned' || x.function).length]
const full = (before?.absence_types || []).find(t => t.durations?.includes('full') && /Absence|autoris|Congé sans/i.test(t.name)) || (before?.absence_types || []).find(t => t.durations?.includes('full'))
const a = await api('POST', '/api/workforce/employees/1218/workday/absence', { date: D, leave_type_id: full?.id, reason: 'Absent toute la journée' })
out.absence = [full?.name, a.s, a.j?.message ?? null]
const after = (await api('GET', '/api/workforce/employees/1218/workday?date=' + D)).j
out.after = { planned: after?.totals?.planned, absences: after?.totals?.absences, to_qualify: after?.totals?.missing_to_qualify }
const board = (await api('GET', '/api/workforce/planning/shifts/board?from=' + D + '&to=' + D)).j
out.board = { shifts: (board?.shifts || []).filter(x => x.employee_id === 1218).map(x => (x.job_role_title || x.job_role_id || 'principal') + ' ' + (x.start_at || '').slice(11, 16)), absences: (board?.absences || []).filter(x => x.employee_id === 1218).length }
for (const [s1, e1, jr] of [['08:00', '10:00', null], ['13:30', '15:30', tr]]) { const j = (await api('GET', '/api/workforce/planning/shifts/availability?start=' + encodeURIComponent(D + ' ' + s1 + ':00') + '&end=' + encodeURIComponent(D + ' ' + e1 + ':00') + (jr ? '&job_role_id=' + jr : ''))).j; out['dispo ' + s1] = (Array.isArray(j) ? j : []).find(c => c.employee_id === 1218)?.availability }
await p.goto(BASE + '/company/workforce/planning', { waitUntil: 'networkidle' }); await p.waitForTimeout(2000); await p.screenshot({ path: `${OUT}/d3-multifonction-planning.jpg`, type: 'jpeg', quality: 55 })
console.log(JSON.stringify(out), 'errors', JSON.stringify(errors))
await b.close()
