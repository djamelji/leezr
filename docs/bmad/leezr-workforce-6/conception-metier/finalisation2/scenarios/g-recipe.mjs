// Finalisation 2 / G (ADR-909) — browser recipe on the MARKED clone (FICTITIOUS ; after l2-fixture, L5 platform, cu-fixture,
// l2-recipe). C : the OWNER creates and configures absence types IN THE DRAWER ; the MANAGER declares in the dialog (15 min
// on a days type → explained + suggestion) ; SAL sends his document and extends on mobile. D : HR distinct from the owner,
// manager notification (isolated detection command, never the global scheduler), multi-function absence, restaurant /
// hair salon / GB (incomplete Market), pre-payroll blocking anomaly + closing (validate, export, reopen refused).
import { createRequire } from 'node:module'
import fs from 'node:fs'
import { execFileSync } from 'node:child_process'
const require = createRequire((process.env.LEEZR_ROOT || process.cwd()) + '/package.json')
const { chromium } = require('playwright')
const { BASE, OUT, DB, PDF } = process.env
const PW = fs.readFileSync(process.env.PWFILE, 'utf8').trim()
const errors = [], R = {}
const note = (k, v) => { R[k] = v; console.log(`[${k}] ${typeof v === 'string' ? v : JSON.stringify(v)}`) }
const art = (...a) => execFileSync('php', ['artisan', ...a], { cwd: (process.env.LEEZR_ROOT || process.cwd()), env: { ...process.env, DB_DATABASE: DB, CACHE_STORE: 'array', QUEUE_CONNECTION: 'sync' } }).toString().replace(/\s+/g, ' ').slice(0, 220)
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
const pick = async (p, sel, ...labels) => { await p.locator(sel).first().locator('.v-field').first().click(); await p.waitForTimeout(400); for (const l of labels) { await p.locator('.v-overlay--active .v-list-item', { hasText: l }).first().click(); await p.waitForTimeout(250) }
  if (await p.locator('.v-menu > .v-overlay__content .v-list').first().isVisible().catch(() => false)) { await p.locator(sel).first().locator('.v-field').first().click({ position: { x: 5, y: 5 } }).catch(() => {}); await p.waitForTimeout(250) } }
const setDate = (p, scope, v) => p.locator(scope).first().evaluate((root, v) => { const el = [...root.querySelectorAll('input')].find(i => i._flatpickr); el._flatpickr.setDate(v, true) }, v)
const SAL = 1237, D1 = '2026-12-09', D2 = '2026-12-10'

// ── C1. the OWNER creates three types IN THE DRAWER ──
const o = await login('owner@leezr.test')
async function createType(code, name, { accrual = 'Sans acquisition', category, durations = [], unit, just, delay, extendable = false }) {
  await o.goto(BASE + '/company/workforce/leave/types', { waitUntil: 'networkidle' }); await o.waitForTimeout(1500)
  await o.locator('button:has-text("Nouveau type de congé")').first().click(); await o.waitForTimeout(900)
  await o.locator('[data-test="leave-type-code"] input').fill(code); await o.locator('[data-test="leave-type-name"] input').fill(name)
  await pick(o, '[data-test="leave-type-accrual"]', accrual)
  await pick(o, '[data-test="absence-policy-category"]', category)
  if (durations.length) await pick(o, '[data-test="absence-policy-durations"]', ...durations) // toggles
  if (unit) await pick(o, '[data-test="absence-policy-unit"]', unit)
  await pick(o, '[data-test="absence-policy-justification"]', just)
  if (delay) await o.locator('[data-test="absence-policy-delay"] input').fill(String(delay))
  if (extendable) await o.locator('[data-test="absence-policy-fields"] .v-switch input').first().check()
  await shot(o, `c1-type-${code}`)
  const [resp] = await Promise.all([o.waitForResponse(r => /\/leaves\/types$/.test(r.url()) && r.request().method() === 'POST', { timeout: 10000 }).catch(() => null),
    o.locator('[data-test="absence-policy-fields"]').locator('xpath=ancestor::form[1]').locator('button[type="submit"]').first().click().catch(() => o.locator('button:has-text("Enregistrer")').last().click())])
  const j = resp ? await resp.json().catch(() => null) : null
  return [resp?.status() ?? 'no request', j?.id ?? j?.leave_type?.id ?? j?.message]
}
const existing = ((await api(o, 'GET', '/api/workforce/leaves/types')).j?.data || (await api(o, 'GET', '/api/workforce/leaves/types')).j || []).filter(t => /^G(RDV|FORM|MAL)$/.test(t.code))
const T = existing.length === 3 ? { deja: existing.map(t => t.id) } : {
  rdv: await createType('GRDV', 'Rendez-vous (minutes)', { category: 'Rendez-vous médical', durations: ['Journée entière', 'Plusieurs jours'], unit: 'Minutes', just: 'Facultatif' }),
  form: await createType('GFORM', 'Formation (jours)', { category: 'Formation', durations: ['Partielle (heures)'], unit: 'Jours', just: 'Non requis' }),
  mal: await createType('GMAL', 'Arrêt maladie (recette)', { category: 'Maladie', unit: 'Jours', just: 'Obligatoire', delay: 30, extendable: true }),
}
note('C1 types créés dans le tiroir (statut, id)', T)
const types = (await api(o, 'GET', '/api/workforce/leaves/types')).j
const tl = (types?.data || types || []).filter(t => /^G(RDV|FORM|MAL)$/.test(t.code)).map(t => `${t.code}:${t.category}/${(t.durations || []).join('+')}/${t.counting_unit}/${t.justification_policy}/${t.justification_delay_hours ?? '-'}/prolongeable=${!!t.extendable}`)
note('C1 politique enregistrée (relue)', tl)

// shifts for the consequences (planning)
const shiftOf = async (emp, d, s, e, extra = {}) => { // created then PUBLISHED by the real engine (a draft is never « planned »)
  const c = await api(o, 'POST', '/api/workforce/planning/shifts', { employee_id: emp, date: d, start_at: `${d} ${s}:00`, end_at: `${d} ${e}:00`, timezone: 'Europe/Paris', ...extra })
  const id = c.j?.id ?? c.j?.shift?.id ?? c.j?.data?.id
  const pub = id ? await api(o, 'POST', '/api/workforce/planning/shifts/publish', { shift_ids: [id], compliance_reason: 'Recette : créneau de démonstration', acknowledge_unverifiable: true }) : { s: '-' }
  return `${c.s}/${pub.s}` }
note('C planning de Sal le 9/12 (08:00–16:00)', await shiftOf(SAL, D1, '08:00', '16:00'))

// ── C2. the MANAGER declares in the dialog : 15 min on « Formation (jours) » → explained, suggestion, then saved ──
const m = await login('manager@leezr.test')
await m.goto(BASE + '/company/workforce/leave', { waitUntil: 'networkidle' }); await m.waitForTimeout(1500)
const declBtn = m.locator('[data-test="leave-declare-absence"]')
note('C2 bouton « Déclarer une absence » visible pour le manager', await declBtn.count())
let viaDialog = false
if (await declBtn.count()) {
  await declBtn.click(); await m.waitForTimeout(800)
  await m.locator('[data-test="absence-dialog-employee"] input').fill('Sal'); await m.waitForTimeout(600); await m.locator('.v-overlay--active .v-list-item', { hasText: 'Sal' }).first().click(); await m.waitForTimeout(800)
  await m.locator('[data-test="absence-dialog-mode"] button', { hasText: /heure/i }).click()
  await setDate(m, '[data-test="absence-dialog-date"]', D1); await m.waitForTimeout(800)
  await m.locator('[data-test="absence-dialog-from"] input').fill('10:00'); await m.locator('[data-test="absence-dialog-to"] input').fill('10:15')
  await pick(m, '[data-test="absence-dialog-type"]', 'Formation (jours)')
  note('C2 incompatibilité expliquée', (await m.locator('[data-test="absence-dialog-hours-conflict"]').innerText().catch(() => '')).replace(/\s+/g, ' ').slice(0, 260))
  note('C2 enregistrement bloqué', await m.locator('[data-test="absence-dialog-save"]').isDisabled())
  await shot(m, 'c2-manager-15min-incompatible')
  await m.locator('[data-test^="absence-dialog-suggest-"]', { hasText: 'Rendez-vous (minutes)' }).click(); await m.waitForTimeout(400)
  note('C2 type proposé choisi, politique affichée', (await m.locator('[data-test="absence-dialog-policy"]').innerText().catch(() => '')).replace(/\s+/g, ' '))
  await m.locator('[data-test="absence-dialog-reason"] input').fill('Rendez-vous de 15 minutes')
  const [r] = await Promise.all([m.waitForResponse(x => /workday\/absence$/.test(x.url()), { timeout: 10000 }).catch(() => null), m.locator('[data-test="absence-dialog-save"]').click()])
  note('C2 déclaration 15 min (dialogue)', r ? r.status() : 'aucune requête'); viaDialog = r?.status() === 201
  await m.waitForTimeout(800); await shot(m, 'c2-manager-declare')
}
// the sick leave, same dialog
if (await declBtn.count()) {
  await declBtn.click(); await m.waitForTimeout(800)
  await m.locator('[data-test="absence-dialog-employee"] input').fill('Sal'); await m.waitForTimeout(600); await m.locator('.v-overlay--active .v-list-item', { hasText: 'Sal' }).first().click(); await m.waitForTimeout(600)
  await m.locator('[data-test="absence-dialog-mode"] button', { hasText: /plusieurs|période/i }).click()
  await setDate(m, '[data-test="absence-dialog-date"]', D2); await setDate(m, '[data-test="absence-dialog-date-to"]', '2026-12-11'); await m.waitForTimeout(800)
  await pick(m, '[data-test="absence-dialog-type"]', 'Arrêt maladie (recette)')
  note('C2 politique « obligatoire » affichée', (await m.locator('[data-test="absence-dialog-policy"]').innerText().catch(() => '')).replace(/\s+/g, ' '))
  await m.locator('[data-test="absence-dialog-reason"] input').fill('Arrêt annoncé par téléphone')
  const [r] = await Promise.all([m.waitForResponse(x => /workday\/absence$/.test(x.url()), { timeout: 10000 }).catch(() => null), m.locator('[data-test="absence-dialog-save"]').click()])
  note('C2 déclaration maladie (dialogue)', r ? `${r.status()} ${(await r.json().catch(() => ({}))).message ?? ''}` : 'aucune requête')
}
const mine = async p => (await api(p, 'GET', '/api/workforce/me/absences')).j

// ── C3. consequences of the 15 minutes ──
const wd = (await api(o, 'GET', `/api/workforce/employees/${SAL}/workday?date=${D1}`)).j
note('C3 journée (prévu / absences min / à qualifier ; absences)', [wd?.totals?.planned, wd?.totals?.absences, wd?.totals?.missing_to_qualify, (wd?.absences || []).map(a => `${a.partial ? 'partielle' : 'journée'} ${a.from ?? ''}-${a.to ?? ''} ${a.authorization}/${a.justification}`)])
const board = (await api(o, 'GET', `/api/workforce/planning/shifts/board?from=${D1}&to=${D1}`)).j
note('C3 planning (absences de Sal ce jour)', (board?.absences || []).filter(a => a.employee_id === SAL).map(a => `${a.start_time ?? 'journée'}-${a.end_time ?? ''}`))
const av = async (s, e) => { const j = (await api(o, 'GET', `/api/workforce/planning/shifts/availability?start=${encodeURIComponent(`${D1} ${s}:00`)}&end=${encodeURIComponent(`${D1} ${e}:00`)}`)).j; return (Array.isArray(j) ? j : (j?.data || j?.candidates || [])).find(c => c.employee_id === SAL)?.availability }
note('C3 disponibilité de Sal (10:00–10:15 / 13:00–15:00)', [await av('10:00', '10:15'), await av('13:00', '15:00')])
note('C3 compteurs (écritures non nulles pour ses absences)', (await api(o, 'GET', `/api/workforce/employees/${SAL}/leave-balances`)).s)

// ── C4. SAL on mobile : Mes absences → file → send (real file input) → extension (real form) ──
const sal = await login('salarie@leezr.test', { mobile: true })
await sal.goto(BASE + '/company/workforce/me', { waitUntil: 'networkidle' }); await sal.waitForTimeout(2000)
const ab = await mine(sal)
const sick = ab?.absences?.find(a => /maladie/i.test(a.type)), rdv = ab?.absences?.find(a => /Rendez-vous/.test(a.type))
note('C4 Mes absences (attendus ; maladie / 15 min)', [ab?.expected, sick && `${sick.justification} due=${!!sick.due}`, rdv && `${rdv.start_time}-${rdv.end_time} ${rdv.justification}`])
await sal.locator('[data-test="my-absences"]').scrollIntoViewIfNeeded().catch(() => {}); await shot(sal, 'c4-mobile-mes-absences')
if (sick) {
  await sal.locator(`[data-test="my-absence-open-${sick.id}"]`).click(); await sal.waitForTimeout(1500)
  await sal.locator('[data-test="absence-file-input"] input[type="file"]').setInputFiles(PDF)
  const [r] = await Promise.all([sal.waitForResponse(x => /\/documents$/.test(x.url()), { timeout: 15000 }).catch(() => null), sal.locator('[data-test="absence-file-send"]').click()])
  note('C4 envoi du document (vrai champ fichier)', r ? `${r.status()} ${(await r.json().catch(() => ({})))?.file?.file?.justification ?? ''}` : 'aucune requête')
  await sal.waitForTimeout(1200); await shot(sal, 'c4-mobile-document-envoye')
  await setDate(sal, '[data-test="absence-file-extend-to"]', '2026-12-14')
  await sal.locator('[data-test="absence-file-extend-reason"] input').fill('Prolongation prescrite')
  const [x] = await Promise.all([sal.waitForResponse(y => /\/extend$/.test(y.url()), { timeout: 10000 }).catch(() => null), sal.locator('[data-test="absence-file-extend"]').click()])
  note('C4 prolongation (vrai formulaire mobile)', x ? `${x.status()} ${JSON.stringify((await x.json().catch(() => ({})))?.extension ?? {}).slice(0, 120)}` : 'aucune requête')
  await sal.waitForTimeout(1000); await shot(sal, 'c4-mobile-prolongation')
}

// ── D1. HR distinct from the owner (rh-nopay@) reviews the document ; the manager cannot ──
const rh = await login('rh-nopay@leezr.test')
const f = sick ? (await api(rh, 'GET', `/api/workforce/absences/${sick.id}`)) : null
note('D1 RH : lit le dossier, droits', f && [f.s, f.j?.rights?.review, f.j?.documents?.map(d => d.readable)])
const doc = f?.j?.documents?.[0]
if (doc) note('D1 RH accepte', (await api(rh, 'POST', `/api/workforce/absences/${sick.id}/documents/${doc.id}/review`, { accept: true })).j?.file?.justification)
if (doc) note('D1 manager : contenu du document', (await m.evaluate(async u => (await fetch(u, { credentials: 'include', headers: { 'X-Company-Id': decodeURIComponent((document.cookie.match(/currentCompanyId=([^;]+)/) || [])[1] || '') } })).status, `/api/workforce/absences/${sick.id}/documents/${doc.id}`)))
note('D1 RH sans paie : pré-paie', (await api(rh, 'GET', '/api/workforce/payroll')).s)

// ── D2. manager notification in the browser (isolated detection, never the global scheduler) ──
const today = new Date().toLocaleDateString('sv-SE', { timeZone: 'Europe/Paris' })
note('D2 créneau du jour de Collab Interne (07:00–15:00)', await shiftOf(1218, today, '07:00', '15:00'))
note('D2 détection isolée', art('workforce:presence-local-check', '--company=1', '--apply', '--notify'))
await m.goto(BASE + '/company/workforce/cockpit', { waitUntil: 'networkidle' }).catch(() => {}); await m.waitForTimeout(1500)
const bell = m.locator('header button:has(.tabler-bell), [data-test="notification-bell"]').first()
if (await bell.count()) { await bell.click(); await m.waitForTimeout(1500) }
note('D2 cloche du manager (extraits)', (await m.locator('.v-overlay--active').last().innerText().catch(() => '')).replace(/\s+/g, ' ').slice(0, 300))
await shot(m, 'd2-manager-notification')
const nm = (await api(m, 'GET', '/api/notifications')).j
note('D2 notifications du manager (sujets)', (nm?.data || []).slice(0, 4).map(n => n.topic_key || n.type || n.data?.topic || ''))

// ── D3. multi-function : Collab Interne, Livreur + Formateur interne, absent a whole day ──
const roles = (await api(o, 'GET', '/api/workforce/job-roles')).j
const trainer = (roles?.data || roles || []).find(r => /Formateur/.test(r.title))?.id
const fns = (await api(o, 'GET', '/api/workforce/employees/1218/functions')).j
note('D3 fonctions de Collab Interne', (fns?.functions || fns?.data || fns || []).map?.(x => x.title || x.job_role?.title || x.job_role_id))
note('D3 créneaux livraison + formation le 9/12', [await shiftOf(1218, D1, '07:00', '11:00'), await shiftOf(1218, D1, '13:00', '16:00', { job_role_id: trainer })])
const aut = (await api(o, 'GET', `/api/workforce/employees/1218/workday?date=${D1}`)).j?.absence_types?.find(t => /Rendez-vous|autoris/i.test(t.name))
const full = (await api(o, 'GET', `/api/workforce/employees/1218/workday?date=${D1}`)).j?.absence_types?.find(t => t.durations?.includes('full'))
note('D3 absence journée (type)', [full?.name, (await api(o, 'POST', '/api/workforce/employees/1218/workday/absence', { date: D1, leave_type_id: full?.id, reason: 'Absence journée entière' })).s])
const wd3 = (await api(o, 'GET', `/api/workforce/employees/1218/workday?date=${D1}`)).j
note('D3 journée : prévu / absences (les deux fonctions)', [wd3?.totals?.planned, wd3?.totals?.absences, wd3?.totals?.missing_to_qualify])
const cov = (await api(o, 'GET', `/api/workforce/planning/coverage?from=${D1}&to=${D1}`)).j
note('D3 couverture (statut HTTP, entrées)', [cov ? 'ok' : 'none', JSON.stringify(cov ?? {}).length])

// ── D4. restaurant / hair salon (FR) and GB (incomplete Market) ──
for (const [tag, emp] of [['resto', 1820], ['coiffure', 1822], ['gb', 1824]]) {
  const p = await login(`cu-${tag}@leezr.invalid`)
  await p.goto(BASE + '/company/workforce/leave', { waitUntil: 'networkidle' }); await p.waitForTimeout(1500); await shot(p, `d4-${tag}-absences`)
  const ty = (await api(p, 'GET', `/api/workforce/employees/${emp}/workday?date=${D1}`)).j?.absence_types || []
  const t15 = ty.find(t => !t.durations || (t.durations.includes('partial') && !['days', 'half_days'].includes(t.counting_unit)))
  const d15 = t15 ? await api(p, 'POST', `/api/workforce/employees/${emp}/workday/absence`, { date: D1, from: '11:00', to: '11:15', leave_type_id: t15.id, reason: 'Quinze minutes' }) : { s: 'aucun type' }
  const cl = (await api(p, 'GET', '/api/workforce/leaves/closing-preview?year=2026')).j
  note(`D4 ${tag} : types / 15 min / clôture congés`, [ty.length, d15.s, d15.j?.message ?? null, cl?.gate?.status, cl?.gate?.reasons])
  if (tag === 'gb') {
    const sk = ty.find(t => /sick|maladie/i.test(t.name) || t.category === 'sickness')
    note('D4 gb : Market sans règles (formalités, décompte C4)', [sk ? 'type maladie présent' : 'pas de type maladie', (await api(p, 'GET', '/api/workforce/counting/status')).s, (await api(p, 'POST', '/api/workforce/counting/simulate', { from: '2026-11-01', to: '2026-11-30' })).j?.message ?? null])
  }
}

// ── D5. pre-payroll on the clone : blocking anomaly → decided → validated → exported → reopen refused ──
const pay = await login('pay@leezr.test')
const tNA = types && (types.data || types).find(t => t.category === 'unauthorized')
const ab5 = await api(o, 'POST', '/api/workforce/employees/3/workday/absence', { date: '2026-03-10', leave_type_id: tNA?.id ?? (await api(o, 'GET', '/api/workforce/employees/3/workday?date=2026-03-10')).j?.absence_types?.[0]?.id, reason: 'Absence non prévenue' })
const leaveId = ab5.j?.leave_request_id
note('D5 absence de Bob en mars (statut, id)', [ab5.s, leaveId])
if (leaveId) note('D5 autorisation « à examiner »', (await api(o, 'POST', `/api/workforce/absences/${leaveId}/authorization`, { status: 'to_review', reason: 'À examiner avec Bob' })).j?.file?.authorization)
const run = await api(pay, 'POST', '/api/workforce/payroll', { period_start: '2026-03-01', period_end: '2026-03-31' })
const runId = run.j?.id ?? run.j?.data?.id ?? run.j?.run?.id
note('D5 pré-paie mars créée', [run.s, runId, run.j?.message ?? null])
if (runId) {
  note('D5 calcul', [(await api(pay, 'POST', `/api/workforce/payroll/${runId}/compute`)).s, (await api(pay, 'POST', `/api/workforce/payroll/${runId}/compute-calculations`)).s])
  await pay.goto(BASE + `/company/workforce/payroll/${runId}`, { waitUntil: 'networkidle' }); await pay.waitForTimeout(2000); await shot(pay, 'd5-prepaie-anomalie')
  const v1 = await api(pay, 'POST', `/api/workforce/payroll/${runId}/validate`, { validation_note: 'Tentative' })
  note('D5 validation refusée', [v1.s, v1.j?.message])
  if (leaveId) note('D5 décision dans le dossier d\'absence', (await api(o, 'POST', `/api/workforce/absences/${leaveId}/authorization`, { status: 'authorized', reason: 'Justifiée après échange' })).j?.file?.authorization)
  note('D5 recalcul', [(await api(pay, 'POST', `/api/workforce/payroll/${runId}/recompute`)).s, (await api(pay, 'POST', `/api/workforce/payroll/${runId}/compute-calculations`)).s])
  const v2 = await api(pay, 'POST', `/api/workforce/payroll/${runId}/validate`, { validation_note: 'Validée après décision' })
  note('D5 validation', [v2.s, v2.j?.status ?? v2.j?.message])
  if (v2.s === 200) {
    note('D5 export (clôture)', (await api(pay, 'POST', `/api/workforce/payroll/${runId}/export`, { format: 'csv' })).s)
    const ro = await api(o, 'POST', `/api/workforce/payroll/${runId}/reopen`, { reason: 'Correction demandée' })
    note('D5 réouverture après export', [ro.s, ro.j?.message])
  }
  await pay.goto(BASE + `/company/workforce/payroll/${runId}`, { waitUntil: 'networkidle' }); await pay.waitForTimeout(2000)
  await pay.locator('[data-test="payroll-decisions"]').scrollIntoViewIfNeeded().catch(() => {}); await shot(pay, 'd5-prepaie-decisions')
  note('D5 historique', (await api(pay, 'GET', `/api/workforce/payroll/${runId}/history`)).j?.history?.map(h => h.action))
}
// closing preview (owner) : consequences shown, operation blocked
await o.goto(BASE + '/company/workforce/leave/balances', { waitUntil: 'networkidle' }); await o.waitForTimeout(2500)
await o.locator('[data-test="leave-closing-preview"]').scrollIntoViewIfNeeded().catch(() => {})
note('B aperçu de clôture (bloqué, perte affichée)', [(await o.locator('[data-test="leave-closing-gate"]').innerText().catch(() => '')).replace(/\s+/g, ' ').slice(0, 200), (await o.locator('[data-test="leave-closing-loss"]').innerText().catch(() => '')).trim()])
await shot(o, 'b-apercu-cloture')
note('ERRORS', errors)
fs.writeFileSync(`${OUT}/g-recipe-log.json`, JSON.stringify(R, null, 1))
await b.close()
