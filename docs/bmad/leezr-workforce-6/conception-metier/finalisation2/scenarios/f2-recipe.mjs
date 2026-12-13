// Finalisation 2 (ADR-909) — browser recipe on the MARKED clone (FICTITIOUS data, made IN THE PRODUCT by this script) :
// the Company configures its absence types (policy), the manager declares Sal's absences (salarie@, manager = manager@),
// Sal sends / replaces / extends from « Mes absences » (mobile), HR reviews, a deadline passes (isolated command, never
// the global scheduler), AT administrative file, unauthorized → regularized, 15-minute absence consequences, cancellation,
// confidentiality (a manager never reads a document), an independent's space, dark mode.
import { createRequire } from 'node:module'
import fs from 'node:fs'
import { execFileSync } from 'node:child_process'
const require = createRequire((process.env.LEEZR_ROOT || process.cwd()) + '/package.json')
const { chromium } = require('playwright')
const { BASE, OUT, DB, PDF } = process.env
const PW = fs.readFileSync(process.env.PWFILE, 'utf8').trim()
const errors = []
const note = (k, v) => console.log(`[${k}] ${typeof v === 'string' ? v : JSON.stringify(v)}`)
const sql = q => execFileSync('mysql', [`--defaults-file=${process.env.MYCNF}`, DB, '-N', '-e', q]).toString().trim()
const sweep = () => execFileSync('php', ['artisan', 'workforce:absence-justifications', '--company=1', '--apply'], { cwd: (process.env.LEEZR_ROOT || process.cwd()), env: { ...process.env, DB_DATABASE: DB, CACHE_STORE: 'array', QUEUE_CONNECTION: 'sync' } }).toString().replace(/\s+/g, ' ').slice(0, 200)
const b = await chromium.launch({ channel: 'chrome', headless: true })
async function login(email, { mobile = false, dark = false } = {}) {
  const ctx = await b.newContext({ locale: 'fr-FR', colorScheme: dark ? 'dark' : 'light', viewport: mobile ? { width: 390, height: 844 } : { width: 1440, height: 900 }, isMobile: mobile, hasTouch: mobile })
  const p = await ctx.newPage()
  p.on('pageerror', e => errors.push(`${email} js ${e.message}`))
  p.on('response', r => { if (r.url().includes('/api/') && r.status() >= 500) errors.push(`${email} ${r.status()} ${new URL(r.url()).pathname}`) })
  await p.goto(BASE + '/login', { waitUntil: 'networkidle' }); await p.fill('input[type="email"]', email); await p.fill('input[type="password"]', PW); await p.keyboard.press('Enter')
  await p.waitForURL(u => !u.pathname.endsWith('/login'), { timeout: 20000 }); await p.waitForTimeout(1000)
  if (dark) await p.evaluate(() => { document.cookie = 'Vuexy-theme=dark; path=/' }).then(() => p.reload({ waitUntil: 'networkidle' }))

  return p
}
const shot = (p, n) => p.screenshot({ path: `${OUT}/${n}.jpg`, type: 'jpeg', quality: 55 })
const api = (p, m, path, body) => p.evaluate(async ({ m, path, body }) => { const g = n => (document.cookie.match(new RegExp(n + '=([^;]+)')) || [])[1]; const r = await fetch(path, { method: m, credentials: 'include', headers: { Accept: 'application/json', 'X-Locale': 'fr', 'X-XSRF-TOKEN': decodeURIComponent(g('XSRF-TOKEN') || ''), 'X-Company-Id': decodeURIComponent(g('currentCompanyId') || ''), ...(body ? { 'Content-Type': 'application/json' } : {}) }, body: body ? JSON.stringify(body) : undefined }); return { s: r.status, j: await r.json().catch(() => null) } }, { m, path, body })
const upload = (p, leave, kind) => p.evaluate(async ({ leave, kind, bytes }) => { const g = n => (document.cookie.match(new RegExp(n + '=([^;]+)')) || [])[1]; const fd = new FormData(); fd.append('file', new Blob([new Uint8Array(bytes)], { type: 'application/pdf' }), 'arret-fictif.pdf'); fd.append('kind', kind)
  const r = await fetch(`/api/workforce/absences/${leave}/documents`, { method: 'POST', credentials: 'include', body: fd, headers: { Accept: 'application/json', 'X-Locale': 'fr', 'X-XSRF-TOKEN': decodeURIComponent(g('XSRF-TOKEN') || ''), 'X-Company-Id': decodeURIComponent(g('currentCompanyId') || '') } }); return { s: r.status, j: await r.json().catch(() => null) } }, { leave, kind, bytes: [...fs.readFileSync(PDF)] })
const SAL = 1237
const day = '2026-12-07', d2 = '2026-12-08'

// 1. owner (HR) : the type drawer shows the policy ; types created with their policy (a Company choice : 36 h is a FIXTURE delay)
const o = await login('owner@leezr.test')
await o.goto(BASE + '/company/workforce/leave/settings', { waitUntil: 'networkidle' }); await o.waitForTimeout(2500)
const add = o.locator('button:has-text("Ajouter un type"), button:has-text("Nouveau type")').first()
if (await add.count()) { await add.click(); await o.waitForTimeout(1200) }
note('1a. tiroir type — champs de politique', await o.locator('[data-test="absence-policy-fields"]').count())
await shot(o, '01-type-politique')
const mk = async (code, name, extra) => { const r = await api(o, 'POST', '/api/workforce/leaves/types', { code, name, accrual_mode: 'none', is_paid: false, ...extra }); return r.j?.leave_type?.id ?? r.j?.id ?? r.j?.data?.id ?? r }
const T = {
  aut: await mk('F2AUT', 'Absence autorisée (recette)', { category: 'authorized', justification_policy: 'none', durations: ['full', 'partial', 'multi'] }),
  opt: await mk('F2RDV', 'Rendez-vous (recette)', { category: 'medical_appointment', justification_policy: 'optional', durations: ['partial'], counting_unit: 'minutes' }),
  mal: await mk('F2MAL', 'Maladie (recette)', { category: 'sickness', justification_policy: 'required', justification_delay_hours: 36, extendable: true }),
  at: await mk('F2AT', 'Accident du travail (recette)', { category: 'work_accident', justification_policy: 'required', justification_delay_hours: 36, extendable: true }),
  na: await mk('F2NA', 'Absence non autorisée / à examiner (recette)', { category: 'unauthorized', justification_policy: 'optional' }),
}
note('1b. types créés', T)

// 2. the manager declares Sal's absences (immediately recorded ; policy applied)
const m = await login('manager@leezr.test')
const decl = async (body, p = m) => { const r = await api(p, 'POST', `/api/workforce/employees/${SAL}/workday/absence`, body); return [r.s, r.j?.leave_request_id ?? r.j?.message] }
const A = {
  aut: await decl({ date: day, from: '14:00', to: '15:00', leave_type_id: T.aut, reason: 'Démarche administrative' }),
  rdv: await decl({ date: day, from: '10:00', to: '10:15', leave_type_id: T.opt, reason: 'Rendez-vous de 15 minutes' }),
  mal: await decl({ date: d2, date_to: '2026-12-10', leave_type_id: T.mal, reason: 'Arrêt annoncé par téléphone' }),
}
note('2a. déclarations du manager (statut, id)', A)
let owned = false
for (const k of Object.keys(A)) if (A[k][0] !== 201) { owned = true; A[k] = await decl(k === 'aut' ? { date: day, from: '14:00', to: '15:00', leave_type_id: T.aut, reason: 'Démarche administrative' } : k === 'rdv' ? { date: day, from: '10:00', to: '10:15', leave_type_id: T.opt, reason: 'Rendez-vous de 15 minutes' } : { date: d2, date_to: '2026-12-10', leave_type_id: T.mal, reason: 'Arrêt annoncé par téléphone' }, o) }
if (owned) note('2b. repli : déclarées par la RH (le manager n\'a pas le droit)', A)
const file = async (id, p = o) => (await api(p, 'GET', `/api/workforce/absences/${id}`)).j?.file
note('2c. dimensions (autorisée sans justificatif / 15 min facultatif / maladie obligatoire)', [await file(A.aut[1]), await file(A.rdv[1]), await file(A.mal[1])].map(f => f && `${f.authorization}/${f.justification}${f.due ? ' due' : ''}`))

// 3. 15-minute absence : consequences
const wd = (await api(o, 'GET', `/api/workforce/employees/${SAL}/workday?date=${day}`)).j
note('3a. journée du 7 (totaux, absences partielles)', { totals: wd?.totals, absences: (wd?.absences || []).map(a => `${a.partial ? 'partielle' : 'journée'} ${a.authorization}/${a.justification}`) })
note('3b. soldes CP inchangés (aucun compteur débité)', sql(`select count(*) from workforce_leave_ledger_entries where employee_id=${SAL} and reference_id in (${A.aut[1]},${A.rdv[1]})`))

// 4. Sal (mobile) : Mes absences, sends the sick note ; HR refuses ; Sal replaces ; HR accepts
const sal = await login('salarie@leezr.test', { mobile: true })
await sal.goto(BASE + '/company/workforce/me', { waitUntil: 'networkidle' }); await sal.waitForTimeout(2500)
await sal.locator('[data-test="my-absences"]').scrollIntoViewIfNeeded().catch(() => {})
note('4a. Mes absences (lignes, attendus)', [await sal.locator('[data-test^="my-absence-open-"]').count(), await sal.locator('[data-test="my-absences"] .text-warning').first().innerText().catch(() => '')])
await shot(sal, '02-mobile-mes-absences')
await sal.locator(`[data-test="my-absence-open-${A.mal[1]}"]`).click().catch(() => {}); await sal.waitForTimeout(1500); await shot(sal, '03-mobile-dossier-maladie')
const up1 = await upload(sal, A.mal[1], 'initial'); note('4b. envoi du justificatif', [up1.s, up1.j?.file?.file?.justification ?? up1.j?.message])
const doc1 = up1.j?.document?.id
note('4c. le manager ne lit pas le contenu', [(await api(m, 'GET', `/api/workforce/absences/${A.mal[1]}`)).j?.documents?.map(d => d.name), (await m.evaluate(async u => (await fetch(u, { credentials: 'include', headers: { 'X-Company-Id': decodeURIComponent((document.cookie.match(/currentCompanyId=([^;]+)/) || [])[1] || '') } })).status, `/api/workforce/absences/${A.mal[1]}/documents/${doc1}`))])
note('4d. refus RH', (await api(o, 'POST', `/api/workforce/absences/${A.mal[1]}/documents/${doc1}/review`, { accept: false, reason: 'Document illisible' })).j?.file?.justification)
const up2 = await upload(sal, A.mal[1], 'replacement'); note('4e. remplacement', [up2.s, up2.j?.file?.file?.justification])
note('4f. acceptation RH', (await api(o, 'POST', `/api/workforce/absences/${A.mal[1]}/documents/${up2.j?.document?.id}/review`, { accept: true })).j?.file?.justification)
// prolongation by Sal
const ext = await api(sal, 'POST', `/api/workforce/absences/${A.mal[1]}/extend`, { date_to: '2026-12-14', reason: 'Prolongation prescrite' })
note('4g. prolongation (statut, nouvelle absence liée)', [ext.s, ext.j?.extension?.extends, ext.j?.extension?.justification])

// 5. a deadline passes (isolated command) : late, never « unjustified » ; then sent after the deadline
const ext2 = ext.j?.extension?.id
if (ext2) sql(`update workforce_leave_requests set justification_due_at = now() - interval 1 hour where id=${ext2}`)
note('5a. relance / retard (commande isolée)', sweep())
note('5b. état après échéance', (await file(ext2))?.justification)
const up3 = await upload(sal, ext2, 'initial'); note('5c. transmis après l\'échéance', [up3.j?.file?.file?.justification, up3.j?.file?.file?.late])

// 6. AT : administrative file, formalities, no diagnosis, no transmission
const at = await decl({ date: '2026-12-15', leave_type_id: T.at, reason: 'Chute dans l\'entrepôt' }, o)
const stop = await api(o, 'PUT', `/api/workforce/absences/${at[1]}/stoppage`, { accident_date: '2026-12-15', accident_place: 'Quai 3', circumstances: 'Glissade sur sol mouillé', formalities: { accident_declaration: { status: 'done', done_on: '2026-12-15' } } })
note('6a. dossier AT (formalités, échéances)', [stop.s, stop.j?.stoppage?.formalities, Object.values(stop.j?.stoppage?.deadlines || {}).map(x => x?.due ?? x?.status ?? null)])
await o.goto(BASE + '/company/workforce/me', { waitUntil: 'networkidle' }).catch(() => {})

// 7. unauthorized → regularized (manager decision with reason) ; manager asks an extra document on an authorized one
const na = await decl({ date: '2026-12-16', leave_type_id: T.na, reason: 'Absence sans prévenir' }, o)
const p7 = m // the manager decides within his team
note('7a. non autorisée', [(await api(p7, 'POST', `/api/workforce/absences/${na[1]}/authorization`, { status: 'unauthorized', reason: 'Absence non prévenue' })).s, (await file(na[1]))?.authorization])
note('7b. régularisée', [(await api(p7, 'POST', `/api/workforce/absences/${na[1]}/authorization`, { status: 'authorized', reason: 'Justifiée après échange' })).s, (await file(na[1]))?.authorization])
note('7c. demande exceptionnelle de justificatif', [(await api(p7, 'POST', `/api/workforce/absences/${A.aut[1]}/request-document`, { reason: 'Convocation demandée' })).s, (await file(A.aut[1]))?.justification])

// 8. cancellation after validation : the 15-minute absence is cancelled, the day comes back
const c = await api(o, 'POST', `/api/workforce/leaves/${A.rdv[1]}/cancel`, { reason: 'Saisie en double' })
const wd2 = (await api(o, 'GET', `/api/workforce/employees/${SAL}/workday?date=${day}`)).j
note('8a. annulation après validation', [c.s, wd2?.totals?.absences, (wd2?.absences || []).length])

// 9. the manager panel (desktop) and dark mode ; the independent's space
await o.goto(BASE + `/company/workforce/time`, { waitUntil: 'networkidle' }); await o.waitForTimeout(2000)
const od = await login('owner@leezr.test', { dark: true })
await od.goto(BASE + '/company/workforce/leave', { waitUntil: 'networkidle' }); await od.waitForTimeout(2500); await shot(od, '04-dark-conges')
const salD = await login('salarie@leezr.test', { dark: true })
await salD.goto(BASE + '/company/workforce/me', { waitUntil: 'networkidle' }); await salD.waitForTimeout(2500)
await salD.locator(`[data-test="my-absence-open-${A.mal[1]}"]`).click().catch(() => {}); await salD.waitForTimeout(1500); await shot(salD, '05-dark-dossier-salarie')
const ind = await login('ilyes.l1@leezr-test.invalid', { mobile: true })
await ind.goto(BASE + '/company/workforce/me', { waitUntil: 'networkidle' }); await ind.waitForTimeout(2000)
note('9a. indépendant — Mes absences (aucune donnée d\'autrui)', [(await api(ind, 'GET', '/api/workforce/me/absences')).j?.absences?.length, (await api(ind, 'GET', `/api/workforce/absences/${A.mal[1]}`)).s])
await shot(ind, '06-mobile-independant')
note('ERRORS', errors)
await b.close()
