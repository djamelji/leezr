// C2.3.1 (ADR-907) — the drag of a template, in REAL Google Chrome (headed), on a recipe clone : the POST leaves, the
// shift appears in the target cell, and persists after reload. Network and screenshots recorded.
import { createRequire } from 'node:module'
import fs from 'node:fs'
const require = createRequire((process.env.LEEZR_ROOT || process.cwd()) + '/package.json')
const { chromium } = require('playwright')
const BASE = process.env.BASE, OUT = process.env.OUT, PW = fs.readFileSync(process.env.PWFILE, 'utf8').trim()
const b = await chromium.launch({ channel: 'chrome', headless: false })
const p = await (await b.newContext({ locale: 'fr-FR', viewport: { width: 1440, height: 900 } })).newPage()
const R = { browser: b.version(), requests: [], errors: [] }
p.on('pageerror', e => R.errors.push('js ' + e.message))
p.on('response', r => { if (/\/planning\/shifts/.test(r.url()) && r.request().method() !== 'GET') R.requests.push(`${r.request().method()} ${new URL(r.url()).pathname} → ${r.status()}`); if (r.url().includes('/api/') && r.status() >= 500) R.errors.push(r.status() + ' ' + r.url()) })
const api = (m, path, body) => p.evaluate(async ({ m, path, body }) => { const g = n => (document.cookie.match(new RegExp(n + '=([^;]+)')) || [])[1]; const r = await fetch(path, { method: m, credentials: 'include', headers: { Accept: 'application/json', 'X-XSRF-TOKEN': decodeURIComponent(g('XSRF-TOKEN') || ''), 'X-Company-Id': decodeURIComponent(g('currentCompanyId') || ''), ...(body ? { 'Content-Type': 'application/json' } : {}) }, body: body ? JSON.stringify(body) : undefined }); return { s: r.status, j: await r.json().catch(() => null) } }, { m, path, body })
await p.goto(BASE + '/login'); await p.fill('input[type="email"]', 'owner@leezr.test'); await p.fill('input[type="password"]', PW); await p.keyboard.press('Enter'); await p.waitForURL(u => !u.pathname.endsWith('/login'))
const name = 'Chrome-DnD-' + Date.now().toString().slice(-5)
R.template = (await api('POST', '/api/workforce/planning/templates', { name, start_time: '06:15', end_time: '06:45', color: '#16a34a' })).s
await p.goto(BASE + '/company/workforce/time?tab=planning', { waitUntil: 'networkidle' }); await p.locator('[data-test="plan-view-planning"]').click(); await p.waitForTimeout(1200)
const tg = p.locator('[data-test="template-palette-toggle"]'); if ((await tg.getAttribute('aria-expanded')) !== 'true') await tg.click()
// a schedulable person with a free day (probe = create + delete through the API)
const cells = await p.$$eval('[data-droppable="1"]', els => els.map(e => ({ emp: Number(e.dataset.emp), date: e.dataset.date, busy: !!e.querySelector('.plan-shift, .plan-absence') })))
let row = null
for (const c of cells.filter(c => !c.busy)) { const r = await api('POST', '/api/workforce/planning/shifts', { employee_id: c.emp, date: c.date, start_at: `${c.date} 06:15:00`, end_at: `${c.date} 06:45:00`, timezone: 'Europe/Paris' }); if (r.s === 201) { await api('DELETE', `/api/workforce/planning/shifts/${r.j.id}`); row = c; break } }
R.requests.length = 0
const list = (await api('GET', '/api/workforce/employees?per_page=1000')).j; const emp = (Array.isArray(list) ? list : list?.data || []).find(x => x.id === row.emp)
await p.locator('[data-test="grid-search"] input').fill(`${emp.first_name} ${emp.last_name}`); await p.getByPlaceholder(/Rechercher un modèle/i).fill(name); await p.waitForTimeout(500)
const card = p.locator('[data-test="palette-template"]', { hasText: name }).first(), target = p.locator(`[data-droppable="1"][data-emp="${row.emp}"][data-date="${row.date}"]`).first()
await target.evaluate(el => { el.scrollIntoView({ block: 'center', inline: 'center' }); const sc = el.closest('.planning-scroll'); if (sc) { const r = sc.getBoundingClientRect(), c = el.getBoundingClientRect(); sc.scrollLeft += (c.left + c.width / 2) - (r.left + r.width / 2) } })
await p.screenshot({ path: `${OUT}/01-chrome-before-drag.jpg`, type: 'jpeg', quality: 60 })
const s = await card.boundingBox(), t = await target.boundingBox()
await p.mouse.move(s.x + s.width / 2, s.y + s.height / 2); await p.mouse.down(); await p.mouse.move(s.x + s.width / 2 + 10, s.y + s.height / 2 + 10)
await p.mouse.move(t.x + t.width / 2, t.y + t.height / 2, { steps: 12 }); await p.waitForTimeout(200)
await p.screenshot({ path: `${OUT}/02-chrome-dragging.jpg`, type: 'jpeg', quality: 60 })
const post = p.waitForResponse(r => /\/planning\/shifts$/.test(r.url()) && r.request().method() === 'POST', { timeout: 15000 })
await p.mouse.up()
const resp = await post; const created = await resp.json()
R.created = { status: resp.status(), employee_ok: created.employee_id === row.emp, date_ok: (created.date || '').slice(0, 10) === row.date, status_shift: created.status }
await target.locator('.plan-shift').first().waitFor({ timeout: 10000 }); R.visible_without_reload = true
await p.screenshot({ path: `${OUT}/03-chrome-shift-appears.jpg`, type: 'jpeg', quality: 60 })
await p.reload({ waitUntil: 'networkidle' }); await p.locator('[data-test="plan-view-planning"]').click(); await p.waitForTimeout(1200)
R.persisted = await p.locator(`[data-droppable="1"][data-emp="${row.emp}"][data-date="${row.date}"] .plan-shift`).count() > 0
await api('DELETE', `/api/workforce/planning/shifts/${created.id}`) // clean the clone
console.log(JSON.stringify(R, null, 1)); fs.writeFileSync(`${OUT}/c231-dnd-chrome-log.json`, JSON.stringify(R, null, 1))
await b.close()
