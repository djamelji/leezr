// Finalisation Lot 3 (ADR-907) — browser recipe on the MARKED clone (FICTITIOUS, l3-fixture.php ; the detection is the
// product's isolated command `workforce:presence-local-check --apply --notify`, never the global scheduler) :
// Bob does not arrive at 08:00 → presumed / not arrived → manager alerted (notification) → the manager declares the
// partial absence 08:00 → arrival with a supporting document → Bob punches in on his phone → incidents resolved ;
// Collab Interne absent this afternoon (several days) → replaced → planning, coverage, day, timesheet ;
// Lucie (days) and Sal (declared hours) : no false incident.
import { createRequire } from 'node:module'
import fs from 'node:fs'
import { execFileSync } from 'node:child_process'
const require = createRequire((process.env.LEEZR_ROOT || process.cwd()) + '/package.json')
const { chromium } = require('playwright')
const { BASE, OUT, DB } = process.env
const PW = fs.readFileSync(process.env.PWFILE, 'utf8').trim()
const LOG = [], errors = []
const note = (k, v) => { LOG.push({ k, v }); console.log(`[${k}] ${typeof v === 'string' ? v : JSON.stringify(v)}`) }
const detect = () => execFileSync('php', ['artisan', 'workforce:presence-local-check', '--company=1', '--apply', '--notify'], { cwd: (process.env.LEEZR_ROOT || process.cwd()), env: { ...process.env, DB_DATABASE: DB, CACHE_STORE: 'array', QUEUE_CONNECTION: 'sync' } }).toString().replace(/\s+/g, ' ').slice(0, 300)
const b = await chromium.launch({ channel: 'chrome', headless: true })
async function login(email, mobile = false) {
  const p = await (await b.newContext({ locale: 'fr-FR', viewport: mobile ? { width: 390, height: 844 } : { width: 1440, height: 900 }, isMobile: mobile, hasTouch: mobile })).newPage()
  p.on('pageerror', e => errors.push(`${email} js ${e.message}`))
  p.on('response', r => { if (r.url().includes('/api/') && r.status() >= 500) errors.push(`${email} ${r.status()} ${new URL(r.url()).pathname}`) })
  await p.goto(BASE + '/login', { waitUntil: 'networkidle' }); await p.fill('input[type="email"]', email); await p.fill('input[type="password"]', PW); await p.keyboard.press('Enter')
  await p.waitForURL(u => !u.pathname.endsWith('/login'), { timeout: 20000 }); await p.waitForTimeout(1000)

  return p
}
const shot = (p, n) => p.screenshot({ path: `${OUT}/${n}.jpg`, type: 'jpeg', quality: 55 })
const txt = async (p, sel) => (await p.locator(sel).first().innerText().catch(() => '')).replace(/\s+/g, ' ').trim().slice(0, 500)
const api = (p, m, path, body) => p.evaluate(async ({ m, path, body }) => { const g = n => (document.cookie.match(new RegExp(n + '=([^;]+)')) || [])[1]; const r = await fetch(path, { method: m, credentials: 'include', headers: { Accept: 'application/json', 'X-Locale': 'fr', 'X-XSRF-TOKEN': decodeURIComponent(g('XSRF-TOKEN') || ''), 'X-Company-Id': decodeURIComponent(g('currentCompanyId') || ''), ...(body ? { 'Content-Type': 'application/json' } : {}) }, body: body ? JSON.stringify(body) : undefined }); return { s: r.status, j: await r.json().catch(() => null) } }, { m, path, body })
const today = new Date().toLocaleDateString('sv-SE', { timeZone: 'Europe/Paris' })
const nowHm = new Date().toLocaleTimeString('fr-FR', { timeZone: 'Europe/Paris', hour: '2-digit', minute: '2-digit' })

// 1. detection (isolated product command) : Bob not arrived ; Lucie and Sal : nothing
note('1a. détection', detect())
const m = await login('manager@leezr.test')
const day = async (emp, p = m) => (await api(p, 'GET', `/api/workforce/employees/${emp}/workday?date=${today}`)).j
const bobDay = await day(3)
note('1b. Bob — incidents', (bobDay?.incidents || []).map(i => `${i.type}/${i.status}`))
const o = await login('owner@leezr.test')
note('1c. Lucie (jours) et Sal (heures) — incidents', [(await day(1220, o))?.incidents?.length, (await day(1237, o))?.incidents?.length])
const notif = (await api(o, 'GET', '/api/notifications')).j
note('1d. notifications (RH / propriétaire)', (notif?.data || []).map(n => (n.title || n.data?.title || n.topic_key || n.type || '').toString().slice(0, 80)).slice(0, 3))
await m.goto(BASE + '/company/workforce/time', { waitUntil: 'networkidle' }); await m.waitForTimeout(3000); await shot(m, '01-manager-incident-detecte')

// 2. Bob arrives late and punches in on his phone ; the detection is replayed : late arrival to qualify
const bob = await login('bob@leezr.test', true)
await bob.goto(BASE + '/company/workforce/me', { waitUntil: 'networkidle' }); await bob.waitForTimeout(2500)
const clock = bob.locator('[data-test="me-clock-in"]')
note('2a. Bob pointe (mobile)', (await clock.count()) ? (await Promise.all([bob.waitForResponse(r => /clock-in/.test(r.url())), clock.click()]))[0].status() : 'pas de bouton')
await bob.waitForTimeout(2000); await shot(bob, '02-mobile-bob-pointe-en-retard')
note('2b. détection rejouée', detect())
const late = ((await day(3, o))?.incidents || []).find(i => i.open)
note('2c. incident ouvert', late ? `${late.type}/${late.status}` : null)

// 3. the HR manager qualifies the late arrival as a partial absence (exact window computed by the engine) — the same
//    decision as « Journée › Qualifier » — then attaches the supporting document IN THE « Journée » PANEL (Vue RH)
const sick = (await day(3, o))?.absence_types?.find(t => /maladie/i.test(t.name))
const dec = await api(o, 'POST', `/api/workforce/planning/presence-incidents/${late?.id}/decide`, { qualification: 'partial_absence', leave_type_id: sick?.id, reason: 'Rendez-vous médical, prévenu par téléphone', expected_version: late?.lock_version })
note('3a. qualification « absence partielle »', [dec.s, dec.j?.message ?? dec.j?.incident?.qualification])
await o.goto(BASE + '/company/workforce/cockpit', { waitUntil: 'networkidle' }); await o.waitForTimeout(3000)
await o.locator('[data-test="cockpit-row-3"]').getByRole('button', { name: /Bob/ }).last().click().catch(() => {}); await o.waitForTimeout(600) // the row menu
await o.locator('[data-test="cockpit-day-3"]').first().click().catch(() => {}); await o.waitForTimeout(2500)
fs.writeFileSync(`${OUT}/certificat-fictif.pdf`, '%PDF-1.4\n% fictitious recipe document\n')
const input = o.locator('[data-test^="workday-justify-"] input[type="file"]').first()
if (await input.count()) { await Promise.all([o.waitForResponse(r => /justification$/.test(r.url())), input.setInputFiles(`${OUT}/certificat-fictif.pdf`)]); await o.waitForTimeout(2000) }
fs.unlinkSync(`${OUT}/certificat-fictif.pdf`)
note('3b. panneau Journée — absences', await txt(o, '[data-test="workday-absences"]'))
await shot(o, '03-vue-rh-journee-absence-justifiee')
const bob3 = await day(3, o)
note('3c. Bob — journée', { incidents: (bob3?.incidents || []).map(i => `${i.type}/${i.qualification}/${i.open}`), missing: (bob3?.segments || []).filter(x => x.kind === 'missing').length, worked: bob3?.totals?.worked, absences: bob3?.totals?.absences })

// 4. Collab Interne absent from today for 2 days (owner, Absences page) → replaced by Thomas on the afternoon shift
await o.goto(BASE + '/company/workforce/leave', { waitUntil: 'networkidle' }); await o.waitForTimeout(2500)
await o.locator('[data-test="leave-declare-absence"]').click(); await o.waitForTimeout(800)
await o.locator('[data-test="absence-dialog-employee"] input').fill('Collab'); await o.waitForTimeout(600); await o.getByRole('option', { name: /Collab Interne/ }).first().click()
await o.locator('[data-test="absence-dialog-mode"]').getByRole('button', { name: 'Plusieurs jours' }).click()
const tomorrow = new Date(Date.now() + 864e5).toLocaleDateString('sv-SE', { timeZone: 'Europe/Paris' })
await o.locator('[data-test="absence-dialog-date-to"]').evaluate((root, v) => { const el = [...root.querySelectorAll('input')].find(i => i._flatpickr); el._flatpickr.setDate(v, true) }, tomorrow)
await o.locator('[data-test="absence-dialog-type"]').click(); await o.getByRole('option', { name: 'Congé maladie' }).click()
await o.locator('[data-test="absence-dialog-reason"] input').fill('Arrêt annoncé ce matin')
const [r4] = await Promise.all([o.waitForResponse(r => /workday\/absence$/.test(r.url())), o.locator('[data-test="absence-dialog-save"]').click()])
note('4a. absence de 2 jours', [r4.status(), (await r4.json().catch(() => ({}))).message ?? 'ok'])
await o.waitForTimeout(1500); await shot(o, '04-absences-declarer-pour-un-collegue')
const shift = (await api(o, 'GET', '/api/workforce/planning/shifts?employee_id=1218&per_page=100')).j
const collabShift = (shift?.data || []).find(s => String(s.date).startsWith(today))
const repl = await api(o, 'POST', `/api/workforce/planning/shifts/${collabShift?.id}/replace`, { employee_id: 1819, start_at: collabShift?.start_at, end_at: collabShift?.end_at, acknowledge_unverifiable: true, compliance_reason: 'Remplacement de Collab absent' })
note('4b. remplacement', [repl.s, repl.j?.message ?? repl.j?.code ?? null])
await o.goto(BASE + '/company/workforce/planning', { waitUntil: 'networkidle' }); await o.waitForTimeout(3000)
await o.locator('[data-test="grid-search"] input').fill('Collab').catch(() => {}); await o.waitForTimeout(800); await shot(o, '05-planning-absence-remplacement')
// 5. consequences : the timesheet of Bob (generated), the day of Collab
const monday = (() => { const d = new Date(`${today}T12:00:00Z`); d.setUTCDate(d.getUTCDate() - ((d.getUTCDay() + 6) % 7)); return d.toISOString().slice(0, 10) })()
const sunday = new Date(new Date(`${monday}T12:00:00Z`).getTime() + 6 * 864e5).toISOString().slice(0, 10)
const ts = await api(o, 'POST', '/api/workforce/timesheets', { employee_id: 3, period_start: monday, period_end: sunday })
const tsd = ts.j?.id ? (await api(o, 'GET', `/api/workforce/timesheets/${ts.j.id}`)).j : null
const line = (tsd?.lines || tsd?.timesheet?.lines || []).find(l => String(l.date).startsWith(today))
note('5a. feuille de Bob', { status: ts.s, leave_minutes: line?.leave_minutes, worked: line?.worked_minutes, anomalies: (line?.anomalies || []).map(a => a.type) })
note('5b. journée de Collab', (await day(1218, o))?.absences?.map(a => `${a.type_name} ${a.state}`))
note('errors', errors)
fs.writeFileSync(`${OUT}/l3-recipe-log.json`, JSON.stringify(LOG, null, 1))
await b.close()
