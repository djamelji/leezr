// C2.3.1 (ADR-907) — browser recipe on the MARKED clone leezr_audit_c231 (migrated, FICTITIOUS data : c23-fixture.php +
// c231-fixture.php). Phases :  PWFILE=… OUT=… BASE=… node c231-recipe.mjs <with-market|without-market>
//   with-market    : B (forfait counter, no balance), C (hours beyond an inherited threshold, provenance), D (a former
//                    « journée confirmée » kept and completed by Sal, approved by his manager) — owner / manager / employee,
//                    desktop and mobile ;
//   without-market : A (`time.days_counting` removed on the clone) — Lucie's file, her timesheet, her phone, and the
//                    publication of her draft refused by the server.
import { createRequire } from 'node:module'
import fs from 'node:fs'
const require = createRequire((process.env.LEEZR_ROOT || process.cwd()) + '/package.json')
const { chromium } = require('playwright')
const { BASE, OUT } = process.env
const PW = fs.readFileSync(process.env.PWFILE, 'utf8').trim()
const LUCIE = 'lucie.290594@leezr-test.invalid'
const LOG = [], errors = []
const note = (k, v) => { LOG.push({ k, v }); console.log(`[${k}] ${typeof v === 'string' ? v : JSON.stringify(v)}`) }
const b = await chromium.launch({ channel: 'chrome', headless: true })
async function login(email, mobile = false) {
  const ctx = await b.newContext({ locale: 'fr-FR', viewport: mobile ? { width: 390, height: 844 } : { width: 1440, height: 900 }, isMobile: mobile, hasTouch: mobile })
  const p = await ctx.newPage()
  p.on('pageerror', e => errors.push(`${email} js ${e.message}`))
  p.on('response', r => { if (r.url().includes('/api/') && r.status() >= 500) errors.push(`${email} ${r.status()} ${new URL(r.url()).pathname}`) })
  await p.goto(BASE + '/login', { waitUntil: 'networkidle' })
  await p.fill('input[type="email"]', email); await p.fill('input[type="password"]', PW); await p.keyboard.press('Enter')
  await p.waitForURL(u => !u.pathname.endsWith('/login'), { timeout: 20000 }); await p.waitForTimeout(1000)

  return p
}
const api = (p, m, path, body) => p.evaluate(async ({ m, path, body }) => { const g = n => (document.cookie.match(new RegExp(n + '=([^;]+)')) || [])[1]; const r = await fetch(path, { method: m, credentials: 'include', headers: { Accept: 'application/json', 'X-Locale': 'fr', 'X-XSRF-TOKEN': decodeURIComponent(g('XSRF-TOKEN') || ''), 'X-Company-Id': decodeURIComponent(g('currentCompanyId') || ''), ...(body ? { 'Content-Type': 'application/json' } : {}) }, body: body ? JSON.stringify(body) : undefined }); return { s: r.status, j: await r.json().catch(() => null) } }, { m, path, body })
const txt = async (p, sel) => (await p.locator(sel).first().innerText().catch(() => '')).replace(/\s+/g, ' ').trim().slice(0, 400)
const shot = (p, n) => p.screenshot({ path: `${OUT}/${n}.jpg`, type: 'jpeg', quality: 55, fullPage: false })
const gen = async (p, emp) => (await api(p, 'POST', '/api/workforce/timesheets', { employee_id: emp, period_start: '2026-11-23', period_end: '2026-11-29' }))
const phase = process.argv[2]

if (phase === 'with-market') {
  const o = await login('owner@leezr.test')
  // B — Lucie's file : the counter shows declared days and the contract cap, no balance, no overrun
  await o.goto(BASE + '/company/people/employee-1220/time', { waitUntil: 'networkidle' }); await o.waitForTimeout(2500)
  note('B. fiche Lucie — compteur', await txt(o, '[data-test="tracking-counter"]'))
  note('B. mot « Restant » absent', !(await txt(o, '[data-test="tracking-counter"]')).includes('Restant'))
  await o.locator('[data-test="tracking-counter"]').scrollIntoViewIfNeeded(); await shot(o, '10-b-compteur-forfait-sans-solde')
  // C — the livreur's timesheet : 10 h 30 on Monday, hours beyond the threshold with their provenance
  const lv = await gen(o, 1218); note('C. feuille livreur générée', lv.s)
  await o.goto(BASE + `/company/workforce/time/${lv.j?.id ?? lv.j?.timesheet?.id}`, { waitUntil: 'networkidle' }); await o.waitForTimeout(2000)
  note('C. totaux', await txt(o, '[data-test="timesheet-totals"]'))
  note('C. provenance', await txt(o, '[data-test="timesheet-overtime-basis"]'))
  await o.locator('[data-test="timesheet-overtime-basis"]').scrollIntoViewIfNeeded().catch(() => {}); await shot(o, '11-c-au-dela-du-seuil-provenance')
  // D — Sal's timesheet before completion : the former confirmed day is reported, never a silent zero
  const sl = await gen(o, 1237); note('D. feuille Sal générée', sl.s)
  const slId = sl.j?.id ?? sl.j?.timesheet?.id
  const det = await api(o, 'GET', `/api/workforce/timesheets/${slId}`)
  const mon = (det.j?.lines || det.j?.timesheet?.lines || []).find(l => String(l.date).startsWith('2026-11-23'))
  note('D. lundi : anomalies', (mon?.anomalies || []).map(a => a.type))
  await o.goto(BASE + `/company/workforce/time/${slId}`, { waitUntil: 'networkidle' }); await o.waitForTimeout(2000); await shot(o, '12-d-feuille-journee-sans-heures')
  // Sal, on his phone : Monday shows « heures à compléter », he completes it
  const s = await login('salarie@leezr.test', true)
  await s.goto(BASE + '/company/workforce/me', { waitUntil: 'networkidle' }).catch(() => {}); await s.waitForTimeout(2500)
  if (!(await s.locator('[data-test="my-week-hours"]').count())) { await s.goto(BASE + '/profile/space', { waitUntil: 'networkidle' }); await s.waitForTimeout(2500) }
  const legacy = s.locator('[data-test="my-week-legacy-2026-11-23"]')
  note('D. mobile Sal — lundi signalé', await legacy.count() > 0 ? await legacy.innerText() : 'absent')
  await legacy.scrollIntoViewIfNeeded().catch(() => {}); await shot(s, '13-d-mobile-heures-a-completer')
  const row = s.locator('[data-test="my-week-2026-11-23"]')
  const inputs = row.locator('input:not([type="hidden"])')
  // inputs of the row : checkbox, kind (select), start, end, break
  note('D. heures pré-remplies (doivent être vides)', [await inputs.nth(2).inputValue().catch(() => '?'), await inputs.nth(3).inputValue().catch(() => '?')])
  // complete Monday only (the other days unticked)
  for (const d of ['2026-11-24', '2026-11-25', '2026-11-26']) { const c = s.locator(`[data-test="my-week-${d}"] input[type="checkbox"]`); if (await c.count() && await c.isChecked()) await c.uncheck() }
  await inputs.nth(2).fill('09:00'); await inputs.nth(3).fill('17:30'); await inputs.nth(4).fill('60')
  const [w] = await Promise.all([s.waitForResponse(r => /day-declarations\/week/.test(r.url()), { timeout: 15000 }), s.locator('[data-test="my-week-send"]').click()])
  note('D. semaine envoyée', w.status()); await s.waitForTimeout(1500); await shot(s, '14-d-mobile-lundi-complete')
  // manager@ approves the completed day (his team) — and cannot declare for others
  const m = await login('manager@leezr.test')
  const tr = await api(m, 'GET', '/api/workforce/employees/1237/tracking')
  const decl = (tr.j?.declarations || []).find(d => d.date === '2026-11-23')
  note('D. manager — déclaration de Sal', { status: decl?.status, worked_minutes: decl?.worked_minutes, rights: tr.j?.rights })
  await m.goto(BASE + '/company/people/employee-1237/time', { waitUntil: 'networkidle' }); await m.waitForTimeout(2500)
  await m.locator('[data-test="tracking-panel"]').scrollIntoViewIfNeeded().catch(() => {}); await shot(m, '15-d-manager-fiche-sal')
  // regenerated timesheet : declared hours, no more « without hours »
  const sl2 = await gen(o, 1237); const det2 = await api(o, 'GET', `/api/workforce/timesheets/${sl2.j?.id ?? sl2.j?.timesheet?.id ?? slId}`)
  const mon2 = (det2.j?.lines || det2.j?.timesheet?.lines || []).find(l => String(l.date).startsWith('2026-11-23'))
  note('D. feuille Sal après complétion', { generated: sl2.s, worked: mon2?.worked_minutes, anomalies: (mon2?.anomalies || []).map(a => a.type) })
}

if (phase === 'without-market') {
  const o = await login('owner@leezr.test')
  await o.goto(BASE + '/company/people/employee-1220/time', { waitUntil: 'networkidle' }); await o.waitForTimeout(2500)
  note('A. fiche Lucie — décompte', await txt(o, '[data-test="tracking-counting"]'))
  note('A. avertissement', await txt(o, '[data-test="tracking-warning-days_eligibility_unverifiable"]'))
  note('A. compteur', await txt(o, '[data-test="tracking-counter"]'))
  await shot(o, '20-a-fiche-forfait-non-verifiable')
  const lu = await gen(o, 1220); note('A. feuille Lucie générée', lu.s)
  await o.goto(BASE + `/company/workforce/time/${lu.j?.id ?? lu.j?.timesheet?.id}`, { waitUntil: 'networkidle' }); await o.waitForTimeout(2000)
  note('A. feuille — alerte', await txt(o, '[data-test="timesheet-counting-unknown"]'))
  note('A. feuille — totaux', await txt(o, '[data-test="timesheet-totals"]'))
  await shot(o, '21-a-feuille-decompte-non-verifiable')
  // publication of a draft for Lucie : refused by the server, no checkbox lifts it
  const d = await api(o, 'POST', '/api/workforce/planning/shifts', { employee_id: 1220, date: '2026-11-28', start_at: '2026-11-28 09:00:00', end_at: '2026-11-28 12:00:00', timezone: 'Europe/Paris' })
  const pub = await api(o, 'POST', '/api/workforce/planning/shifts/publish', { shift_ids: [d.j?.id], acknowledge_unverifiable: true, compliance_reason: 'Je publie quand même' })
  note('A. publication refusée', { draft: d.s, status: pub.s, code: pub.j?.code, message: pub.j?.message })
  await o.goto(BASE + '/company/workforce/planning', { waitUntil: 'networkidle' }); await o.waitForTimeout(2500)
  await o.locator('[data-test="grid-search"] input').fill('Lucie').catch(() => {}); await o.waitForTimeout(800); await shot(o, '22-a-planning-brouillon-lucie')
  await api(o, 'DELETE', `/api/workforce/planning/shifts/${d.j?.id}`)
  // Lucie, on her phone
  const l = await login(LUCIE, true)
  await l.goto(BASE + '/company/workforce/me', { waitUntil: 'networkidle' }).catch(() => {}); await l.waitForTimeout(2500)
  if (!(await l.locator('[data-test="my-time-mode-b"]').count())) { await l.goto(BASE + '/profile/space', { waitUntil: 'networkidle' }); await l.waitForTimeout(2500) }
  note('A. mobile Lucie', await txt(l, '[data-test="my-time-mode-b"]'))
  await l.locator('[data-test="my-time-mode-b"]').scrollIntoViewIfNeeded().catch(() => {}); await shot(l, '23-a-mobile-lucie-non-verifiable')
}
note('errors', errors)
fs.writeFileSync(`${OUT}/c231-recipe-${phase}.json`, JSON.stringify(LOG, null, 1))
await b.close()
