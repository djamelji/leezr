// Global audit — presence detection → qualification → replacement → timesheet → pre-payroll, and RBAC perimeters.
// Clone only. Detection = the ISOLATED command workforce:presence-local-check --apply (marked clone), never schedule:run.
import { login, api, shot, note, save, browser, BASE, sql, art, txt } from './lib.mjs'

const SAL = 1237, MULTI = 1218, LUCIE = 1220, BOB = 3, TODAY = '2026-11-26'
const step = async (k, f) => { try { const v = await f(); if (v !== undefined) note(k, v) } catch (e) { note(k, `ERREUR ${e.message.split('\n')[0].slice(0, 200)}`) } }
const o = await login('owner@leezr.test'), m = await login('manager@leezr.test')

// ── 1. facts of the day : Collab arrives late and leaves early (manual period by the owner, real API of the screen) ──
await step('P1 pointage manuel 10:00–14:00 (heure de Paris) pour Collab, saisi par le propriétaire', async () => { const r = await api(o, 'POST', '/api/workforce/time-entries', { employee_id: MULTI, date: TODAY, clock_in: `${TODAY}T10:00:00+01:00`, clock_out: `${TODAY}T14:00:00+01:00` }); return `${r.s} ${r.j?.message ?? r.j?.id ?? ''}` })
await step('P1b trace de la saisie manuelle (auteur, motif, journal)', async () => ({ row: sql(`SELECT CONCAT(id,' src=',source,' in=',clock_in,' out=',clock_out) FROM workforce_time_entries WHERE employee_id=${MULTI} AND date='${TODAY}'`), audit: sql(`SELECT COUNT(*) FROM company_audit_logs WHERE company_id=1 AND created_at > NOW() - INTERVAL 5 MINUTE AND action LIKE '%time%'`) }))
await step('P1c le manager peut-il saisir des heures pour lui-même ? (pas de time_manage attendu)', async () => { const r = await api(m, 'POST', '/api/workforce/time-entries', { employee_id: 1817, date: TODAY, clock_in: `${TODAY}T06:00:00+01:00`, clock_out: `${TODAY}T07:00:00+01:00` }); return `${r.s} ${r.j?.message ?? ''}` })
await step('P1d le propriétaire saisit des heures pour LUI-MÊME (employé 1)', async () => { const r = await api(o, 'POST', '/api/workforce/time-entries', { employee_id: 1, date: TODAY, clock_in: `${TODAY}T06:00:00+01:00`, clock_out: `${TODAY}T07:00:00+01:00` }); return `${r.s} ${r.j?.message ?? ''}` })

// ── 2. detection (isolated) ──
await step('P2 santé de la détection avant', async () => art('workforce:presence-health', '--company=1').trim().split('\n').slice(0, 8).join(' / ').slice(0, 500))
await step('P3 détection isolée --apply --notify (clone marqué)', async () => art('workforce:presence-local-check', '--company=1', '--apply', '--notify').trim().split('\n').slice(-6).join(' / ').slice(0, 600))
await step('P4 incidents du jour', async () => sql(`SELECT GROUP_CONCAT(CONCAT(id,':',employee_id,' ',type,' ',status,' min=',IFNULL(minutes,'∅'),' resp=',IFNULL(responsible_user_id,'∅')) ORDER BY employee_id SEPARATOR ' | ') FROM workforce_presence_incidents WHERE company_id=1 AND local_date='${TODAY}'`))
await step('P5 notifications de présence (destinataires, titres)', async () => sql(`SELECT GROUP_CONCAT(CONCAT(u.email,': ',LEFT(n.title,60),' — ',LEFT(n.body,70)) SEPARATOR ' | ') FROM notification_events n JOIN users u ON u.id=n.recipient_id WHERE n.topic_key LIKE 'workforce.presence%' AND n.created_at > NOW() - INTERVAL 10 MINUTE`).slice(0, 1500))
await step('P6 forfait jours (Lucie) : incident créé alors qu’elle est en forfait ?', async () => sql(`SELECT CONCAT(COUNT(*),' incidents') FROM workforce_presence_incidents WHERE employee_id=${LUCIE} AND local_date='${TODAY}'`))

// ── 3. qualification by the manager (UI list + API of the panel) ──
await m.goto(BASE + '/company/workforce/requests', { waitUntil: 'networkidle' }); await m.waitForTimeout(2000); await shot(m, 'chain-3-manager-demandes')
await step('Q0 ce que voit le manager dans « Demandes & validations »', async () => (await m.locator('main').innerText()).replace(/\s+/g, ' ').slice(0, 600))
const inc = t => sql(`SELECT id FROM workforce_presence_incidents WHERE company_id=1 AND local_date='${TODAY}' AND employee_id=${t[0]} AND type LIKE '${t[1]}%' ORDER BY id LIMIT 1`)
const gaper = sql(`SELECT id FROM workforce_leave_types WHERE company_id=1 AND code='GAPER'`)
await step('Q1 retard de Collab qualifié en absence partielle (type heures)', async () => { const i = inc([MULTI, 'late']); if (!i) return 'pas d’incident de retard'; const r = await api(m, 'POST', `/api/workforce/planning/presence-incidents/${i}/decide`, { qualification: 'partial_absence', reason: 'Rendez-vous annoncé', leave_type_id: Number(gaper) }); return `${r.s} ${r.j?.incident?.status ?? r.j?.message ?? ''}` })
await step('Q2 départ anticipé de Collab qualifié en absence partielle', async () => { const i = inc([MULTI, 'early']); if (!i) return 'pas d’incident de départ anticipé'; const r = await api(m, 'POST', `/api/workforce/planning/presence-incidents/${i}/decide`, { qualification: 'partial_absence', reason: 'Départ autorisé', leave_type_id: Number(gaper) }); return `${r.s} ${r.j?.incident?.status ?? r.j?.message ?? ''}` })
await step('Q3 absence présumée de Sal qualifiée « injustifiée » par le manager', async () => { const i = inc([SAL, '%absen']); if (!i) return 'pas d’incident'; const r = await api(m, 'POST', `/api/workforce/planning/presence-incidents/${i}/decide`, { qualification: 'unjustified_absence', reason: 'Aucune nouvelle' }); return `${r.s} ${r.j?.incident?.status ?? r.j?.message ?? ''}` })
await step('Q4 journée Collab du jour après qualification', async () => { const r = await api(m, 'GET', `/api/workforce/employees/${MULTI}/workday?date=${TODAY}`); return { t: r.j?.totals, abs: (r.j?.absences || []).map(a => `${a.from}-${a.to} ${a.type}`) } })
await step('Q5 journée Sal du jour (injustifiée : absence ? manquant ?)', async () => { const r = await api(m, 'GET', `/api/workforce/employees/${SAL}/workday?date=${TODAY}`); return { t: r.j?.totals, abs: (r.j?.absences || []).map(a => `${a.from}-${a.to} ${a.type}`), segs: (r.j?.segments || []).map(s => s.kind).join(',') } })

// ── 4. replacement of Sal's sick day (8 Dec) ──
const shift8 = sql(`SELECT id FROM workforce_shifts WHERE employee_id=${SAL} AND date='2026-12-08' AND status='published' LIMIT 1`)
await step('R1 candidats au remplacement du créneau maladie du 8/12', async () => { const r = await api(m, 'GET', `/api/workforce/planning/shifts/${shift8}/replacement-candidates`); const c = r.j?.candidates || r.j?.data || r.j || []; return { s: r.s, n: c.length, first: (Array.isArray(c) ? c : []).slice(0, 4).map(x => `${x.employee_id ?? x.id} ${x.name ?? x.first_name ?? ''} ${x.available ?? x.status ?? ''}`) } })
await step('R2 remplacement par Bob', async () => { const r = await api(m, 'POST', `/api/workforce/planning/shifts/${shift8}/replace`, { employee_id: BOB, reason: 'Remplacement maladie' }); return `${r.s} ${r.j?.message ?? r.j?.code ?? ''}`.slice(0, 220) })
await step('R3 couverture du 8/12', async () => { const r = await api(m, 'GET', '/api/workforce/planning/coverage/summary?from=2026-12-08&to=2026-12-08'); return `${r.s} ${JSON.stringify(r.j).slice(0, 300)}` })

// ── 5. RBAC perimeter : the « team manager » outside his team ──
await step('S1 le manager lit les absences de Bob (hors équipe)', async () => { const r = await api(m, 'GET', `/api/workforce/leaves?employee_id=${BOB}`); const rows = r.j?.data || r.j || []; return `${r.s} ${(Array.isArray(rows) ? rows : []).filter(x => (x.employee_id ?? x.employee?.id) === BOB).length} demandes de Bob visibles` })
const bobLeave = sql(`SELECT id FROM workforce_leave_requests WHERE employee_id=${BOB} AND status='pending' ORDER BY id DESC LIMIT 1`)
await step('S2 le manager peut-il approuver la demande en attente de Bob (hors équipe) ? (lecture du droit uniquement)', async () => { const r = await api(m, 'GET', `/api/workforce/absences/${bobLeave}`); return `${r.s} rights=${JSON.stringify(r.j?.rights ?? {})}` })
await step('S3 le manager lit le dossier d’absence d’Alice (hors équipe)', async () => { const a = sql(`SELECT id FROM workforce_leave_requests WHERE employee_id=2 ORDER BY id DESC LIMIT 1`); if (!a) return 'pas d’absence'; const r = await api(m, 'GET', `/api/workforce/absences/${a}`); return `${r.s}` })
await step('S4 le manager lit les feuilles de temps de toute la société ?', async () => { const r = await api(m, 'GET', '/api/workforce/timesheets?per_page=100'); const rows = r.j?.data || []; return `${r.s} ${[...new Set(rows.map(x => x.employee_id))].length} salariés distincts` })
await step('S5 le manager peut-il déclarer une absence pour Bob (hors équipe) ?', async () => { const r = await api(m, 'GET', `/api/workforce/employees/${BOB}/workday?date=2026-12-14`); return `${r.s} can=${JSON.stringify(r.j?.can ?? {})}` })

// ── 6. timesheet of Sal (owner) and pre-payroll ──
let ts
await step('T1 feuille de temps Sal 23→29/11 (propriétaire)', async () => { const r = await api(o, 'POST', '/api/workforce/timesheets', { employee_id: SAL, period_start: '2026-11-23', period_end: '2026-11-29' }); ts = r.j?.id ?? r.j?.data?.id ?? r.j?.timesheet?.id; return `${r.s} ${r.j?.message ?? ts}` })
await step('T2 lignes de la feuille', async () => { if (!ts) return 'pas de feuille'; const r = await api(o, 'GET', `/api/workforce/timesheets/${ts}`); const t = r.j?.data ?? r.j; return { totals: JSON.stringify(t?.totals ?? {}).slice(0, 400), lines: (t?.lines || []).map(l => `${l.date}: p=${l.planned_minutes} w=${l.worked_minutes} abs=${l.absence_minutes ?? l.leave_minutes ?? '∅'} ${(l.anomalies || []).map(a => a.code ?? a).join(',')}`) } })
await step('T3 soumission / approbation de la feuille (anomalies bloquantes ?)', async () => { if (!ts) return '-'; const a = await api(o, 'POST', `/api/workforce/timesheets/${ts}/submit`, {}); const b = await api(o, 'POST', `/api/workforce/timesheets/${ts}/approve`, {}); return `submit ${a.s} ${a.j?.message ?? ''} | approve ${b.s} ${b.j?.message ?? ''}`.slice(0, 300) })
const pay = await login('pay@leezr.test')
await step('T4 pré-paie novembre : recalcul, ligne de Sal, anomalies', async () => { const rc = await api(pay, 'POST', '/api/workforce/payroll/13/recompute', {}); const l = await api(pay, 'GET', '/api/workforce/payroll/13/lines?per_page=200'); const rows = l.j?.data || l.j?.lines || l.j || []; const me = (Array.isArray(rows) ? rows : []).find(x => (x.employee_id ?? x.employee?.id) === SAL); return { recompute: rc.s, nLines: Array.isArray(rows) ? rows.length : '?', sal: me ? JSON.stringify(me).slice(0, 900) : 'Sal absent de la pré-paie' } })
await step('T5 pourquoi Sal est-il (ou non) dans la pré-paie ? (run 13 : exclusions / anomalies)', async () => { const r = await api(pay, 'GET', '/api/workforce/payroll/13'); const j = r.j?.data ?? r.j; return JSON.stringify({ status: j?.status, anomalies: j?.anomalies ?? j?.run_anomalies, excluded: j?.excluded ?? j?.exclusions }).slice(0, 900) })
save('chain')
await browser.close()
