// G.1 (ADR-909) — browser recipe on a FRESH marked clone (FICTITIOUS ; cu-fixture no longer forces any module row) :
// 1. GB : Workforce unavailable for a REGULATORY reason (three states told apart ; activation refused, never forced) ;
// 2. planning : a time range drawn with REAL mouse gestures in Chrome on a day already holding a shift ;
// 5. leave closing preview : explicitly HYPOTHETICAL, no balance changed ;
// 6. automatic absences : the warning when the detection does not really run (no global scheduler here).
// Desktop and mobile, light and dark.
import { createRequire } from 'node:module'
import fs from 'node:fs'
const require = createRequire((process.env.LEEZR_ROOT || process.cwd()) + '/package.json')
const { chromium } = require('playwright')
const { BASE, OUT, DB } = process.env
const PW = fs.readFileSync(process.env.PWFILE, 'utf8').trim()
const errors = [], R = {}
const note = (k, v) => { R[k] = v; console.log(`[${k}] ${typeof v === 'string' ? v : JSON.stringify(v)}`) }
const b = await chromium.launch({ channel: 'chrome', headless: true })
async function login(email, { mobile = false, dark = false } = {}) {
  const p = await (await b.newContext({ locale: 'fr-FR', colorScheme: dark ? 'dark' : 'light', viewport: mobile ? { width: 390, height: 844 } : { width: 1440, height: 900 }, isMobile: mobile, hasTouch: mobile })).newPage()
  p.on('pageerror', e => errors.push(`${email} js ${e.message.slice(0, 140)}`))
  p.on('response', r => { if (r.url().includes('/api/') && r.status() >= 500) errors.push(`${email} ${r.status()} ${new URL(r.url()).pathname}`) })
  await p.goto(BASE + '/login', { waitUntil: 'networkidle' }); await p.fill('input[type="email"]', email); await p.fill('input[type="password"]', PW); await p.keyboard.press('Enter')
  await p.waitForURL(u => !u.pathname.endsWith('/login'), { timeout: 20000 }); await p.waitForTimeout(800)
  if (dark) { await p.evaluate(() => { document.cookie = 'Vuexy-theme=dark; path=/' }); await p.reload({ waitUntil: 'networkidle' }) }
  return p
}
const shot = (p, n) => p.screenshot({ path: `${OUT}/${n}.jpg`, type: 'jpeg', quality: 55 })
const api = (p, m, path, body) => p.evaluate(async ({ m, path, body }) => { const g = n => (document.cookie.match(new RegExp(n + '=([^;]+)')) || [])[1]; const r = await fetch(path, { method: m, credentials: 'include', headers: { Accept: 'application/json', 'X-Locale': 'fr', 'X-XSRF-TOKEN': decodeURIComponent(g('XSRF-TOKEN') || ''), 'X-Company-Id': decodeURIComponent(g('currentCompanyId') || ''), ...(body ? { 'Content-Type': 'application/json' } : {}) }, body: body ? JSON.stringify(body) : undefined }); return { s: r.status, j: await r.json().catch(() => null) } }, { m, path, body })

// 1. GB
for (const [tag, opt] of [['desktop', {}], ['mobile-sombre', { mobile: true, dark: true }]]) {
  const g = await login('cu-gb@leezr.invalid', opt)
  await g.goto(BASE + '/company/modules', { waitUntil: 'networkidle' }); await g.waitForTimeout(2000)
  const card = g.locator('[data-test="module-market-not-ready-workforce"]')
  if (await card.count()) await card.scrollIntoViewIfNeeded()
  note(`1 GB ${tag} : carte Workforce`, (await card.innerText().catch(() => '')).slice(0, 160))
  await shot(g, `1-gb-modules-${tag}`)
  if (tag === 'desktop') {
    const mods = (await api(g, 'GET', '/api/modules')).j
    const list = (mods?.modules || mods?.data || mods || [])
    note('1 GB états (display / activation)', list.filter(m => /^workforce/.test(m.key)).map(m => `${m.key}:${m.display_state}/${m.activation_state}`))
    const en = await api(g, 'PUT', '/api/modules/workforce/enable')
    note('1 GB activation demandée', [en.s, en.j?.reason ?? en.j?.data?.reason ?? null, (en.j?.message ?? en.j?.data?.message ?? '').slice(0, 160)])
    note('1 GB accès au module', (await api(g, 'GET', '/api/workforce/employees')).s)
  }
}

// 2. planning : real gestures (Chrome) — range centred, both ends proven on the calendar, drawer prefilled
const o = await login('owner@leezr.test')
const today = new Date().toLocaleDateString('sv-SE', { timeZone: 'Europe/Paris' })
const emps = (await api(o, 'GET', '/api/workforce/employees?per_page=40')).j
let sid = null
for (const e of (emps?.data ?? emps ?? [])) { const r = await api(o, 'POST', '/api/workforce/planning/shifts', { employee_id: e.id, date: today, start_at: `${today} 09:00:00`, end_at: `${today} 12:00:00`, timezone: 'Europe/Paris' }); if (r.s === 201) { sid = r.j.id; break } }
await o.goto(BASE + '/company/workforce/planning', { waitUntil: 'networkidle' })
await o.locator('[data-test="plan-view-calendar"]').click(); await o.locator('[data-test="day-style"] button', { hasText: /Agenda/ }).click()
await o.locator('.fc-timegrid-slot-lane[data-time="09:00:00"]').first().waitFor()
await o.locator('.fc-timegrid-slot-lane[data-time="10:00:00"]').first().evaluate(el => el.scrollIntoView({ block: 'center' })); await o.waitForTimeout(400)
const col = await o.locator('.fc-timegrid-col:not(.fc-timegrid-axis)').first().boundingBox()
const a = await o.locator('.fc-timegrid-slot-lane[data-time="09:00:00"]').first().boundingBox()
const bb = await o.locator('.fc-timegrid-slot-lane[data-time="11:30:00"]').first().boundingBox()
const x = col.x + col.width - 12
await o.mouse.move(x, a.y + 4); await o.mouse.down(); await o.mouse.move(x, a.y + 40, { steps: 5 }); await o.mouse.move(x, bb.y + bb.height - 3, { steps: 8 }); await o.mouse.up(); await o.waitForTimeout(900)
note('2 plage tracée (gestes réels) → panneau prérempli', [await o.locator('[data-test="shift-start"] input').inputValue().catch(() => ''), await o.locator('[data-test="shift-end"] input').inputValue().catch(() => '')])
await shot(o, '2-planning-plage-tracee')
await o.keyboard.press('Escape'); if (sid) await api(o, 'DELETE', `/api/workforce/planning/shifts/${sid}`)

// 5. hypothetical closing preview (desktop + mobile dark) ; balances untouched
const before = (await api(o, 'GET', '/api/workforce/leaves/closing-preview?year=2026')).j
for (const [tag, opt] of [['desktop', {}], ['mobile-sombre', { mobile: true, dark: true }]]) {
  const p = tag === 'desktop' ? o : await login('owner@leezr.test', opt)
  await p.goto(BASE + '/company/workforce/leave/balances', { waitUntil: 'networkidle' }); await p.waitForTimeout(2500)
  await p.locator('[data-test="leave-closing-preview"]').scrollIntoViewIfNeeded().catch(() => {})
  note(`5 aperçu ${tag}`, [(await p.locator('[data-test="leave-closing-hypothetical"]').innerText().catch(() => '')).slice(0, 200), (await p.locator('[data-test="leave-closing-loss"]').innerText().catch(() => ''))])
  await shot(p, `5-cloture-hypothetique-${tag}`)
}
const after = (await api(o, 'GET', '/api/workforce/leaves/closing-preview?year=2026')).j
note('5 API (hypothétique, soldes modifiés, identique avant/après)', [before?.hypothetical, before?.balances_modified, JSON.stringify(before?.rows) === JSON.stringify(after?.rows)])

// 6. detection warning on the three screens (manager mobile + owner desktop)
for (const [path, n] of [['/company/workforce/cockpit', 'cockpit'], ['/company/workforce/time', 'temps'], ['/company/workforce/leave', 'absences']]) {
  await o.goto(BASE + path, { waitUntil: 'networkidle' }); await o.waitForTimeout(2000)
  note(`6 ${n} (propriétaire)`, (await o.locator('[data-test="presence-detection-health"]').innerText().catch(() => '—')).slice(0, 200))
}
const m = await login('manager@leezr.test', { mobile: true })
await m.goto(BASE + '/company/workforce/time', { waitUntil: 'networkidle' }); await m.waitForTimeout(2000)
note('6 temps (manager, mobile)', (await m.locator('[data-test="presence-detection-health"]').innerText().catch(() => '—')).slice(0, 120)); await shot(m, '6-mobile-manager-detection')
note('6 santé (API)', (await api(o, 'GET', '/api/workforce/planning/presence-detection/health')).j?.status)
const s = await login('salarie@leezr.test', { mobile: true })
await s.goto(BASE + '/company/workforce/me', { waitUntil: 'networkidle' }); await s.waitForTimeout(1500)
note('6 salarié : pas d\'avertissement de gestion', await s.locator('[data-test="presence-detection-health"]').count())
note('ERRORS', errors)
fs.writeFileSync(`${OUT}/g1-recipe-log.json`, JSON.stringify(R, null, 1))
await b.close()
