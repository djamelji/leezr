// Diagnostic C (C2.1) — planning compliance BEFORE publication, reproduced in the browser on a MARKED clone.
// One employee planned EVERY day : creation through the planning (quick pick → form), duplication of the week, a move
// (the same update endpoint the drag-and-drop calls), a direct API creation, publication — and what blocks or not.
//   PWFILE=… OUT=… EMP=1218 node diag-c-planning.mjs
import { createRequire } from 'node:module'
import fs from 'node:fs'
const require = createRequire((process.env.LEEZR_ROOT || process.cwd()) + '/package.json')
const { chromium } = require('playwright')
const BASE = 'http://127.0.0.1:8842'
const PW = fs.readFileSync(process.env.PWFILE, 'utf8').trim()
const { OUT } = process.env
const EMP = Number(process.env.EMP || 1218)
const LOG = []
const errors = []
const note = (k, v) => { LOG.push({ k, v }); console.log(`[${k}] ${typeof v === 'string' ? v : JSON.stringify(v)}`) }
const b = await chromium.launch({ channel: 'chrome', headless: true })
const ctx = await b.newContext({ locale: 'fr-FR', timezoneId: 'Europe/Paris', viewport: { width: 1600, height: 1000 } })
const p = await ctx.newPage()
p.on('pageerror', e => errors.push(`js ${e.message}`))
p.on('response', r => { const u = r.url(); if (u.includes('/api/') && r.status() >= 500) errors.push(`${r.status()} ${new URL(u).pathname}`) })
await p.goto(BASE + '/login', { waitUntil: 'networkidle' })
await p.fill('input[type="email"]', 'owner@leezr.test'); await p.fill('input[type="password"]', PW); await p.keyboard.press('Enter')
await p.waitForURL(u => !u.pathname.endsWith('/login'), { timeout: 20000 }); await p.waitForTimeout(1000)
const api = (url, method = 'GET', body) => p.evaluate(async ([u, m, bd]) => {
  const x = document.cookie.split('; ').find(c => c.startsWith('XSRF-TOKEN='))?.split('=')[1]
  const cid = document.cookie.split('; ').find(c => c.startsWith('currentCompanyId='))?.split('=')[1]
  const r = await fetch('/api' + u, { method: m, credentials: 'include', headers: { 'Content-Type': 'application/json', Accept: 'application/json', ...(cid ? { 'X-Company-Id': decodeURIComponent(cid) } : {}), ...(x ? { 'X-XSRF-TOKEN': decodeURIComponent(x) } : {}) }, body: bd ? JSON.stringify(bd) : undefined })
  return { status: r.status, body: await r.json().catch(() => null) }
}, [url, method, body])
const days = ['2026-12-07', '2026-12-08', '2026-12-09', '2026-12-10', '2026-12-11', '2026-12-12', '2026-12-13']

// 1. creation, every day of the week, through the planning (6 h a day : 42 h, under the 48 h weekly maximum)
await p.goto(`${BASE}/company/workforce/planning?date=2026-12-07`, { waitUntil: 'networkidle' }); await p.waitForTimeout(2000)
const created = []
const existing = new Set(((await api(`/workforce/planning/shifts?employee_id=${EMP}&from=2026-12-07&to=2026-12-13`)).body?.data || []).map(s => String(s.date).slice(0, 10)))
for (const d of days) {
  if (existing.has(d)) { created.push({ day: d, status: 'already created (previous run)' }); continue }
  if (!(await p.locator(`[data-emp="${EMP}"][data-date="${d}"]`).count())) { // the company's week may start on another day
    await p.goto(`${BASE}/company/workforce/planning?date=${d}`, { waitUntil: 'networkidle' }); await p.waitForTimeout(2000)
  }
  await p.locator(`[data-emp="${EMP}"][data-date="${d}"]`).first().click(); await p.waitForTimeout(700)
  await p.locator('[data-test="quickpick-advanced"]').click(); await p.waitForTimeout(900)
  await p.locator('[data-test="shift-start"] input').fill('08:00'); await p.locator('[data-test="shift-end"] input').fill('14:00'); await p.waitForTimeout(300)
  const [res] = await Promise.all([
    p.waitForResponse(r => /\/api\/workforce\/planning\/shifts$/.test(r.url()) && r.request().method() === 'POST', { timeout: 20000 }),
    p.locator('[data-test="shift-submit"]').click(),
  ])
  let final = res
  if (res.status() === 422 && (await res.text()).includes('overstaffing_requires_confirmation')) {
    const confirm = p.getByRole('button', { name: /Confirmer malgré/ }).first()
    ;[final] = await Promise.all([p.waitForResponse(r => /\/api\/workforce\/planning\/shifts$/.test(r.url()) && r.request().method() === 'POST', { timeout: 20000 }), confirm.click()])
  }
  const body = await final.json().catch(() => ({}))
  created.push({ day: d, status: final.status(), warnings: body.warnings ?? body.rule_warnings ?? null, message: final.status() >= 400 ? body.message : undefined })
  await p.waitForTimeout(900)
}
note('1. création 7 jours sur 7 (planning)', created)
await p.screenshot({ path: `${OUT}/c-01-sept-jours.jpg`, type: 'jpeg', quality: 60 })

// 2. a direct API creation of an 8th consecutive day (Monday of the next week)
const api8 = await api('/workforce/planning/shifts', 'POST', { employee_id: EMP, date: '2026-12-14', start_at: '2026-12-14 08:00:00', end_at: '2026-12-14 14:00:00', timezone: 'Europe/Paris', overstaffing_ack: 'yes', overstaffing_reason: 'Diagnostic C (clone)' })
note('2. API : 8e jour consécutif', [api8.status, api8.body?.message ?? 'créé'])

// 3. the move the drag-and-drop performs (same endpoint) : Sunday shift moved earlier the same day
const mine = async () => (await api(`/workforce/planning/shifts?employee_id=${EMP}&from=2026-12-07&to=2026-12-14&per_page=50`)).body?.data || []
const sunday = (await mine()).find(s => String(s.date).startsWith('2026-12-13'))
if (sunday) {
  const mv = await api(`/workforce/planning/shifts/${sunday.id}`, 'PUT', { date: '2026-12-13', start_at: '2026-12-13 06:00:00', end_at: '2026-12-13 12:00:00', timezone: 'Europe/Paris', overstaffing_ack: 'yes', overstaffing_reason: 'Diagnostic C (clone)' })
  note('3. déplacement (endpoint du glisser-déposer)', [mv.status, mv.body?.message ?? 'déplacé'])
}

// 4. duplication of the week to the next one
const copy = await api('/workforce/planning/shifts/copy-week/preview', 'POST', { from_week_start: '2026-12-07', to_week_start: '2026-12-21', employee_ids: [EMP] })
note('4. duplication de la semaine (aperçu, vers la semaine du 21)', [copy.status, JSON.stringify(copy.body).slice(0, 600)])

// 5. publication of the week
await p.goto(`${BASE}/company/workforce/planning?date=2026-12-07`, { waitUntil: 'networkidle' }); await p.waitForTimeout(2000)
const draftIds = (await mine()).filter(s => s.status === 'draft').map(s => s.id)
const pub = await api('/workforce/planning/shifts/publish', 'POST', { shift_ids: draftIds })
note('5. publication', [pub.status, pub.body?.message ?? pub.body?.published ?? 'publié', draftIds.length])
await p.goto(`${BASE}/company/workforce/planning?date=2026-12-07`, { waitUntil: 'networkidle' }); await p.waitForTimeout(2000)
await p.locator(`[data-emp="${EMP}"]`).first().scrollIntoViewIfNeeded()
await p.screenshot({ path: `${OUT}/c-02-publie.jpg`, type: 'jpeg', quality: 60 })
note('erreurs (5xx / JS)', errors)
fs.writeFileSync(`${OUT}/../diag-c-log.json`, JSON.stringify(LOG, null, 2))
await b.close()
