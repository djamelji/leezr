// Global audit — ABSENCES (priority). Clone only, fictitious people. Owner configures types IN THE DRAWER, manager
// declares in the REAL dialog, consequences read from the same APIs the screens use (day, availability, coverage,
// timesheet, payroll). Each step is isolated (a failure is recorded, the chain goes on).
import { login, api, shot, note, save, browser, BASE, pick, setDate, txt, sql } from './lib.mjs'

const SAL = 1237, LUCIE = 1220, MULTI = 1218
const step = async (k, f) => { try { const v = await f(); if (v !== undefined) note(k, v) } catch (e) { note(k, `ERREUR ${e.message.split('\n')[0].slice(0, 160)}`) } }
const day = async (p, emp, d) => { const r = await api(p, 'GET', `/api/workforce/employees/${emp}/workday?date=${d}`); const w = r.j || {}; return { s: r.s, planned: w.totals?.planned, worked: w.totals?.worked, absences: w.totals?.absences, missing: w.totals?.missing_to_qualify ?? w.totals?.missing, segs: (w.segments || []).map(s => `${s.kind}:${(s.from_at || '').slice(11, 16)}-${(s.to_at || '').slice(11, 16)}`).join(' '), abs: (w.absences || []).map(a => `${a.partial ? 'partielle' : 'journée'} ${a.from ?? ''}-${a.to ?? ''} ${a.type ?? ''} ${a.authorization}/${a.justification}`) } }

// ── A. Types : the owner, in the drawer ──
const o = await login('owner@leezr.test')
await o.goto(BASE + '/company/workforce/leave/config', { waitUntil: 'networkidle' }); await o.waitForTimeout(1500)
await shot(o, 'abs-a0-types-tab')
await step('A0 libellés écran types', async () => ({ tabs: await o.locator('.v-tab').allInnerTexts(), boutons: (await o.locator('button').allInnerTexts()).filter(t => /type|congé|absence/i.test(t)).slice(0, 6), titres: (await o.locator('h4,h5,.v-card-title').allInnerTexts()).slice(0, 6) }))
async function createType(code, name, { category, durations, unit, just, delay, extendable = false, payroll }) {
  await o.goto(BASE + '/company/workforce/leave/config', { waitUntil: 'networkidle' }); await o.waitForTimeout(1200)
  await o.locator('button', { hasText: /Nouveau type/ }).first().click(); await o.waitForTimeout(900)
  await o.locator('[data-test="leave-type-code"] input').fill(code); await o.locator('[data-test="leave-type-name"] input').fill(name)
  await pick(o, '[data-test="leave-type-accrual"]', 'Sans acquisition')
  await pick(o, '[data-test="absence-policy-category"]', category)
  if (durations) await pick(o, '[data-test="absence-policy-durations"]', ...durations)
  if (unit) await pick(o, '[data-test="absence-policy-unit"]', unit)
  await pick(o, '[data-test="absence-policy-justification"]', just)
  if (delay) await o.locator('[data-test="absence-policy-delay"] input').fill(String(delay))
  if (extendable) await o.locator('[data-test="absence-policy-fields"] .v-switch input').first().check()
  await shot(o, `abs-a1-type-${code}`)
  const [resp] = await Promise.all([o.waitForResponse(r => /\/leaves\/types$/.test(r.url()) && r.request().method() === 'POST', { timeout: 10000 }).catch(() => null),
    o.locator('[data-test="absence-policy-fields"]').locator('xpath=ancestor::form[1]').locator('button[type="submit"]').first().click().catch(() => o.locator('button:has-text("Enregistrer")').last().click())])
  const j = resp ? await resp.json().catch(() => null) : null
  await o.keyboard.press('Escape').catch(() => {})
  return `${resp?.status() ?? 'aucune requête'} ${j?.id ?? j?.message ?? ''}`
}
const T = {}
for (const [code, name, opt] of [
  ['GAAUT', 'Absence autorisée (audit)', { category: 'Absence autorisée', unit: 'Minutes', just: 'Non requis' }],
  ['GAEXA', 'Absence à examiner (audit)', { category: 'non autorisée', unit: 'Heures', just: 'Facultatif' }],
  ['GAATR', 'Accident du travail (audit)', { category: 'Accident du travail', unit: 'Jours', just: 'Obligatoire', delay: 48, extendable: true }],
  ['GATRJ', 'Accident de trajet (audit)', { category: 'Accident de trajet', unit: 'Jours', just: 'Obligatoire', delay: 48, extendable: true }],
  ['GAPER', 'Absence personnelle (audit)', { category: 'personnelle', unit: 'Heures', just: 'Non requis' }],
  ['GACUS', 'Garde enfant malade (perso audit)', { category: 'Autre', unit: 'Minutes', just: 'Facultatif', delay: 72 }],
]) await step(`A1 création ${code}`, async () => (T[code] = await createType(code, name, opt)))
const types = async p => { const r = await api(p, 'GET', '/api/workforce/leaves/types'); return r.j?.data || r.j || [] }
let all = await types(o)
const id = code => all.find(t => t.code === code)?.id
note('A2 types relus (code catégorie unité justificatif délai prolongeable)', all.map(t => `${t.code}:${t.category ?? '∅'}/${t.counting_unit ?? '∅'}/${t.justification_policy ?? '∅'}/${t.justification_delay_hours ?? '-'}/${t.extendable ? 'P' : '-'}${t.archived_at ? '/ARCHIVÉ' : ''}`))
// existing system type « Congé maladie » : what policy does it really have ? can the owner give it the sickness category ?
const sick = all.find(t => t.code === 'sick_leave')
await step('A3 politique effective « Congé maladie » système (avant)', async () => (await api(o, 'GET', `/api/workforce/leaves/types`)).j && sql(`SELECT CONCAT_WS('/',IFNULL(category,'∅'),IFNULL(justification_policy,'∅'),extendable) FROM workforce_leave_types WHERE id=${sick.id}`))
await step('A4 le propriétaire passe « Congé maladie » en Maladie / obligatoire 48 h / prolongeable (API de l’écran)', async () => { const r = await api(o, 'PUT', `/api/workforce/leaves/types/${sick.id}`, { ...sick, category: 'sickness', justification_policy: 'required', justification_delay_hours: 48, extendable: true }); return `${r.s} ${r.j?.message ?? r.j?.category ?? ''}` })
all = await types(o)

// ── B. Planning : shifts of the week of 7 Dec (manager, real API of the planning screen), publication ──
const m = await login('manager@leezr.test')
const mk = (e, d, s, en, extra = {}) => api(m, 'POST', '/api/workforce/planning/shifts', { employee_id: e, date: d, start_at: `${d} ${s}:00`, end_at: `${en <= s ? new Date(Date.parse(d) + 86400000).toISOString().slice(0, 10) : d} ${en}:00`, timezone: 'Europe/Paris', ...extra })
const created = []
for (const d of ['2026-12-07', '2026-12-08', '2026-12-09', '2026-12-10', '2026-12-11']) { const r = await mk(SAL, d, '08:30', '17:00'); created.push(`${d}:${r.s}${r.s >= 400 ? ' ' + (r.j?.message || '').slice(0, 80) : ''}`); if (r.j?.id || r.j?.shift?.id) created.push(r.j.id || r.j.shift.id) }
const night = await mk(LUCIE, '2026-12-08', '22:00', '06:00'); created.push(`nuit:${night.s} ${night.j?.message ?? ''}`.slice(0, 120))
const fn = sql(`SELECT GROUP_CONCAT(job_role_id) FROM workforce_employee_functions WHERE employee_id=${MULTI}`)
note('B0 fonctions de Collab Interne (job_role_id)', fn)
const s1 = await mk(MULTI, '2026-12-09', '07:00', '11:00', { job_role_id: 3 }), s2 = await mk(MULTI, '2026-12-09', '13:00', '16:00', { job_role_id: Number(fn.split(',').find(x => x !== '3') || 3) })
created.push(`multi1:${s1.s} ${s1.j?.message ?? ''}`.slice(0, 100), `multi2:${s2.s} ${s2.j?.message ?? ''}`.slice(0, 100))
note('B1 créneaux créés', created.filter(x => typeof x === 'string'))
const ids = sql(`SELECT GROUP_CONCAT(id) FROM workforce_shifts WHERE employee_id IN (${SAL},${LUCIE},${MULTI}) AND date BETWEEN '2026-12-07' AND '2026-12-11' AND status='draft'`).split(',').filter(Boolean).map(Number)
await step('B2 aperçu de publication', async () => { const r = await api(m, 'POST', '/api/workforce/planning/shifts/publish/preview', { shift_ids: ids }); return { s: r.s, keys: Object.keys(r.j || {}), state: r.j?.state ?? r.j?.status, eligible: (r.j?.eligible_shift_ids || r.j?.plan?.eligible || []).length, blocking: (r.j?.blocking || r.j?.issues || []).slice?.(0, 3) } })
await step('B3 publication sans accusé (API)', async () => { const r = await api(m, 'POST', '/api/workforce/planning/shifts/publish', { shift_ids: ids }); return `${r.s} ${r.j?.code ?? r.j?.message ?? ''}`.slice(0, 200) })
await step('B4 publication avec accusé + motif', async () => { const r = await api(m, 'POST', '/api/workforce/planning/shifts/publish', { shift_ids: ids, acknowledge_unverifiable: true, compliance_reason: 'Audit : règles FR à revoir' }); return `${r.s} ${r.j?.code ?? r.j?.message ?? (Array.isArray(r.j) ? r.j.length + ' publiés' : '')}`.slice(0, 200) })
note('B5 statut des créneaux après publication', sql(`SELECT GROUP_CONCAT(CONCAT(employee_id,'@',date,' ',TIME(start_at),'=',status) ORDER BY id SEPARATOR ' | ') FROM workforce_shifts WHERE id IN (${ids.join(',') || 0})`))

// ── C. Declarations in the REAL dialog (Absences page) ──
async function declare(who, label, { emp, name, mode, date, dateTo, from, to, type, reason }) {
  await m.goto(BASE + '/company/workforce/leave', { waitUntil: 'networkidle' }); await m.waitForTimeout(1200)
  const btn = m.locator('[data-test="leave-declare-absence"]').first()
  if (!(await btn.isVisible().catch(() => false))) return 'bouton « Déclarer une absence » introuvable'
  await btn.click(); await m.waitForTimeout(900)
  await m.locator('[data-test="absence-dialog-employee"] input').fill(name); await m.waitForTimeout(700); await m.locator('.v-overlay--active .v-list-item', { hasText: name }).first().click(); await m.waitForTimeout(700)
  await m.locator('[data-test="absence-dialog-mode"] button', { hasText: mode }).click()
  await setDate(m, '[data-test="absence-dialog-date"]', date); await m.waitForTimeout(800)
  if (dateTo) await setDate(m, '[data-test="absence-dialog-date-to"]', dateTo)
  if (from) { await m.locator('[data-test="absence-dialog-from"] input').fill(from); await m.locator('[data-test="absence-dialog-to"] input').fill(to) }
  await pick(m, '[data-test="absence-dialog-type"]', type)
  const policy = await txt(m, '[data-test="absence-dialog-policy"]'), conflict = await txt(m, '[data-test="absence-dialog-hours-conflict"]')
  await m.locator('[data-test="absence-dialog-reason"] input').fill(reason)
  await shot(m, `abs-c-${label}`)
  if (await m.locator('[data-test="absence-dialog-save"]').isDisabled()) { await m.keyboard.press('Escape'); return { bloqué: true, policy, conflict } }
  const [r] = await Promise.all([m.waitForResponse(x => /workday\/absence$/.test(x.url()), { timeout: 10000 }).catch(() => null), m.locator('[data-test="absence-dialog-save"]').click()])
  const j = r ? await r.json().catch(() => ({})) : {}
  await m.waitForTimeout(800); const toast = await txt(m, '.v-snackbar')
  return { s: r?.status() ?? 'aucune requête', id: j.leave_request_id, err: j.message, policy, conflict, toast }
}
const L = {}
await step('C1 15 min (10:00–10:15) « Absence autorisée » minutes', async () => (L.q = await declare(m, 'c1-15min', { emp: SAL, name: 'Sal', mode: /heure/i, date: '2026-12-07', from: '10:00', to: '10:15', type: 'Absence autorisée (audit)', reason: 'Rendez-vous banque' })))
await step('C2 2 h (14:00–16:00) « Absence personnelle » heures', async () => (L.h2 = await declare(m, 'c2-2h', { emp: SAL, name: 'Sal', mode: /heure/i, date: '2026-12-07', from: '14:00', to: '16:00', type: 'Absence personnelle (audit)', reason: 'Démarche personnelle' })))
await step('C3 journée « Congé maladie » (système, repolitisé)', async () => (L.sick = await declare(m, 'c3-maladie', { emp: SAL, name: 'Sal', mode: /journée/i, date: '2026-12-08', type: 'Congé maladie', reason: 'Malade, prévenu par téléphone' })))
await step('C4 plusieurs jours 9→11 « Accident du travail »', async () => (L.at = await declare(m, 'c4-at', { emp: SAL, name: 'Sal', mode: /plusieurs|période/i, date: '2026-12-09', dateTo: '2026-12-11', type: 'Accident du travail (audit)', reason: 'Chute sur le quai' })))
await step('C5 nuit 23:00–02:00 sur poste 22–06 (Lucie)', async () => (L.night = await declare(m, 'c5-nuit', { emp: LUCIE, name: 'Lucie', mode: /heure/i, date: '2026-12-08', from: '23:00', to: '02:00', type: 'Absence personnelle (audit)', reason: 'Absence en cours de nuit' })))
await step('C6 deux créneaux même jour : 10–11 puis 13–14 (Collab, 2 fonctions)', async () => [await declare(m, 'c6a', { emp: MULTI, name: 'Collab', mode: /heure/i, date: '2026-12-09', from: '10:00', to: '11:00', type: 'Absence personnelle (audit)', reason: 'Matin' }), await declare(m, 'c6b', { emp: MULTI, name: 'Collab', mode: /heure/i, date: '2026-12-09', from: '13:00', to: '14:00', type: 'Absence personnelle (audit)', reason: 'Après-midi' })])
await step('C7 heures sur un type compté en jours (Accident du travail)', async () => declare(m, 'c7-heures-jours', { emp: SAL, name: 'Sal', mode: /heure/i, date: '2026-12-07', from: '16:00', to: '17:00', type: 'Accident du travail (audit)', reason: 'Test incompatibilité' }))
await step('C8 chevauchement : 10:05–10:10 dans l’absence 10:00–10:15', async () => declare(m, 'c8-chevauche', { emp: SAL, name: 'Sal', mode: /heure/i, date: '2026-12-07', from: '10:05', to: '10:10', type: 'Absence autorisée (audit)', reason: 'Doublon' }))
await step('C9 absence hors créneau planifié (18:00–19:00)', async () => declare(m, 'c9-hors-creneau', { emp: SAL, name: 'Sal', mode: /heure/i, date: '2026-12-07', from: '18:00', to: '19:00', type: 'Absence autorisée (audit)', reason: 'Hors planning' }))

// ── D. Consequences ──
for (const [k, e, d] of [['D1 journée Sal 7/12 (15 min + 2 h)', SAL, '2026-12-07'], ['D2 journée Sal 8/12 (maladie)', SAL, '2026-12-08'], ['D3 journée Sal 10/12 (AT)', SAL, '2026-12-10'], ['D4 journée Lucie nuit 8/12', LUCIE, '2026-12-08'], ['D4b journée Lucie 9/12 (fin de nuit)', LUCIE, '2026-12-09'], ['D5 journée Collab 9/12 (2 créneaux, 2 absences)', MULTI, '2026-12-09']]) await step(k, () => day(m, e, d))
await step('D6 disponibilité 7/12 (Sal)', async () => { const r = await api(m, 'GET', `/api/workforce/planning/shifts/availability?date=2026-12-07&start_time=10:00&end_time=10:15`); const x = (r.j?.data || r.j?.employees || r.j || []); const row = Array.isArray(x) ? x.find(a => (a.employee_id ?? a.id) === SAL) : null; return { s: r.s, row: row && JSON.stringify(row).slice(0, 300) } })
await step('D7 disponibilité 7/12 11:00–12:00 (Sal doit être occupé par son créneau, pas absent)', async () => { const r = await api(m, 'GET', `/api/workforce/planning/shifts/availability?date=2026-12-07&start_time=11:00&end_time=12:00`); const x = (r.j?.data || r.j?.employees || r.j || []); const row = Array.isArray(x) ? x.find(a => (a.employee_id ?? a.id) === SAL) : null; return { s: r.s, row: row && JSON.stringify(row).slice(0, 300) } })
await step('D8 compteurs (soldes) de Sal après absences sans solde', async () => { const r = await api(m, 'GET', `/api/workforce/leaves/balances?employee_id=${SAL}`); return { s: r.s, b: JSON.stringify(r.j?.data ?? r.j).slice(0, 400) } })
await step('D9 demandes enregistrées (statut, jours, heures, autorisation, justificatif)', async () => sql(`SELECT GROUP_CONCAT(CONCAT(id,':',leave_type_id,' ',date_from,'→',date_to,' ',IFNULL(start_time,''),'-',IFNULL(end_time,''),' j=',days_count_hundredths,' h=',IFNULL(hours_count_hundredths,'∅'),' ',status,'/',IFNULL(authorization_status,'∅'),'/',IFNULL(justification_status,'∅')) ORDER BY id SEPARATOR ' | ') FROM workforce_leave_requests WHERE employee_id IN (${SAL},${LUCIE},${MULTI}) AND date_from>='2026-12-01'`))
await step('D10 vue planning semaine (board) — l’absence 15 min apparaît-elle sur le créneau ?', async () => { await m.goto(BASE + '/company/workforce/planning?date=2026-12-07', { waitUntil: 'networkidle' }); await m.waitForTimeout(2500); await shot(m, 'abs-d10-planning-semaine'); return (await m.locator('main').innerText()).match(/Sal[^\n]{0,80}/g)?.slice(0, 4) })

// ── E. Cancel and rectify ──
await step('E1 annulation de l’absence 2 h', async () => { if (!L.h2?.id) return 'pas d’absence 2 h'; const r = await api(m, 'POST', `/api/workforce/leaves/${L.h2.id}/cancel`, { reason: 'Erreur de saisie' }); return `${r.s} ${r.j?.status ?? r.j?.message ?? ''}` })
await step('E2 rectification 14:30–16:00', async () => declare(m, 'e2-rectif', { emp: SAL, name: 'Sal', mode: /heure/i, date: '2026-12-07', from: '14:30', to: '16:00', type: 'Absence personnelle (audit)', reason: 'Rectification' }))
await step('E3 journée après rectification', () => day(m, SAL, '2026-12-07'))
await step('E4 le salarié peut-il annuler une absence déclarée par son manager ?', async () => { const s = await login('salarie@leezr.test'); const r = await api(s, 'POST', `/api/workforce/leaves/${L.q?.id}/cancel`, {}); const r2 = await api(s, 'GET', '/api/workforce/me/leaves'); await s.context().close(); return `${r.s} ${r.j?.message ?? ''} ; me/leaves ${r2.s}` })

// ── F. Past days with real timesheet and payroll consequences (week of 23 Nov, already published) ──
await step('F1 2 h le 24/11 (14–16) « Absence personnelle »', async () => (L.p2 = await declare(m, 'f1-passe-2h', { emp: SAL, name: 'Sal', mode: /heure/i, date: '2026-11-24', from: '14:00', to: '16:00', type: 'Absence personnelle (audit)', reason: 'Passé, 2 h' })))
await step('F2 journée le 25/11 « Congé maladie »', async () => (L.p8 = await declare(m, 'f2-passe-maladie', { emp: SAL, name: 'Sal', mode: /journée/i, date: '2026-11-25', type: 'Congé maladie', reason: 'Passé, journée' })))
await step('F3 journée Sal 24/11', () => day(m, SAL, '2026-11-24'))
const rh = await login('rh-nopay@leezr.test')
await step('F4 feuille de temps Sal 23→29/11 créée par la RH', async () => { const r = await api(rh, 'POST', '/api/workforce/timesheets', { employee_id: SAL, period_start: '2026-11-23', period_end: '2026-11-29' }); L.ts = r.j?.id ?? r.j?.data?.id; return `${r.s} ${r.j?.message ?? L.ts}` })
await step('F5 lignes de feuille (jour : prévu / travaillé / absence / anomalies)', async () => { if (!L.ts) return 'pas de feuille'; const r = await api(rh, 'GET', `/api/workforce/timesheets/${L.ts}`); const lines = r.j?.lines || r.j?.data?.lines || []; return { s: r.s, totals: JSON.stringify(r.j?.totals ?? r.j?.data?.totals ?? {}).slice(0, 300), lines: lines.map(l => `${l.date}: p=${l.planned_minutes} w=${l.worked_minutes} abs=${l.absence_minutes ?? l.leave_minutes} ${JSON.stringify(l.anomalies ?? l.metadata?.anomalies ?? '').slice(0, 80)}`) } })
const pay = await login('pay@leezr.test')
await step('F6 pré-paie novembre (run 13) : recalcul puis ligne de Sal', async () => { const rc = await api(pay, 'POST', '/api/workforce/payroll/13/recompute', {}); const l = await api(pay, 'GET', '/api/workforce/payroll/13/lines'); const rows = l.j?.data || l.j?.lines || l.j || []; const me = Array.isArray(rows) ? rows.find(x => (x.employee_id ?? x.employee?.id) === SAL) : null; return { recompute: `${rc.s} ${rc.j?.message ?? rc.j?.status ?? ''}`.slice(0, 120), line: me && JSON.stringify(me).slice(0, 700) } })
save('absences')
for (const p of [o, m, rh, pay]) await p.context().close()
await browser.close()
