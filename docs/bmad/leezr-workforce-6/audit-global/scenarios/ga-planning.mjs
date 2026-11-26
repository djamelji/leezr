// Global audit — planning compliance, publication and API bypasses. Clone only, fictitious people, December weeks.
import { login, api, note, save, browser, BASE, sql, shot } from './lib.mjs'

const SAL = 1237, BOB = 3, NINA = 1819
const step = async (k, f) => { try { const v = await f(); if (v !== undefined) note(k, v) } catch (e) { note(k, `ERREUR ${e.message.split('\n')[0].slice(0, 220)}`) } }
const m = await login('manager@leezr.test'), o = await login('owner@leezr.test')
const next = d => new Date(Date.parse(d) + 86400000).toISOString().slice(0, 10)
const mk = (p, e, d, s, en, extra = {}) => api(p, 'POST', '/api/workforce/planning/shifts', { employee_id: e, date: d, start_at: `${d} ${s}:00`, end_at: `${en <= s ? next(d) : d} ${en}:00`, timezone: 'Europe/Paris', ...extra })
const res = r => `${r.s} ${r.j?.code ?? ''} ${(r.j?.message ?? '').slice(0, 140)}`.trim()
const idOf = r => r.j?.id ?? r.j?.shift?.id ?? r.j?.data?.id
const pub = async (ids, extra = {}) => { const r = await api(m, 'POST', '/api/workforce/planning/shifts/publish', { shift_ids: ids, ...extra }); return { r: res(r), blocking: (r.j?.report?.blocking || r.j?.blocking || []).slice(0, 3).map(b => `${b.rule ?? b.check ?? b.code}:${b.message ?? ''}`.slice(0, 120)) } }
const status = ids => sql(`SELECT GROUP_CONCAT(CONCAT(id,'=',status) ORDER BY id) FROM workforce_shifts WHERE id IN (${ids.filter(Boolean).join(',') || 0})`)

// 1. daily rest : night 14→15 22:00–06:00 then 15 08:00–16:00 (2 h rest)
const a1 = await mk(m, NINA, '2026-12-14', '22:00', '06:00'), a2 = await mk(m, NINA, '2026-12-15', '08:00', '16:00')
note('K1 création nuit + matin (repos 2 h) — refus à la création ?', [res(a1), res(a2)])
const A = [idOf(a1), idOf(a2)].filter(Boolean)
if (A.length) {
  await step('K2 aperçu de publication', async () => { const r = await api(m, 'POST', '/api/workforce/planning/shifts/publish/preview', { shift_ids: A }); return { s: r.s, status: r.j?.status, blocking: (r.j?.blocking || []).map(b => `${b.rule ?? b.check}`).slice(0, 4), unverif: (r.j?.critical_unverifiable || []).length, ack: r.j?.needs_acknowledgement } })
  await step('K3 publication sans rien (API)', async () => ({ ...(await pub(A)), statut: status(A) }))
  await step('K4 publication avec accusé + motif', async () => ({ ...(await pub(A, { acknowledge_unverifiable: true, compliance_reason: 'forcer' })), statut: status(A) }))
}
// 2. 13 h in one day
const b1 = await mk(m, NINA, '2026-12-16', '06:00', '19:00')
note('K5 créneau de 13 h (création)', res(b1))
if (idOf(b1)) await step('K6 publication du créneau de 13 h', async () => ({ ...(await pub([idOf(b1)], { acknowledge_unverifiable: true, compliance_reason: 'test' })), statut: status([idOf(b1)]) }))
// 3. eight consecutive days for Bob (weekly rest)
const days = ['2026-12-14', '2026-12-15', '2026-12-16', '2026-12-17', '2026-12-18', '2026-12-19', '2026-12-20', '2026-12-21']
const C = []; for (const d of days) { const r = await mk(m, BOB, d, '08:00', '15:00'); if (idOf(r)) C.push(idOf(r)); else C.push(null) }
note('K7 huit jours consécutifs (création)', `${C.filter(Boolean).length}/8 créés`)
await step('K8 publication des 8 jours', async () => ({ ...(await pub(C.filter(Boolean), { acknowledge_unverifiable: true, compliance_reason: 'test' })), statut: status(C) }))
// 4. bypass : a compliant published shift MODIFIED afterwards into a breach (PUT on a published shift)
const d1 = await mk(m, NINA, '2026-12-22', '08:00', '16:00'), d2 = await mk(m, NINA, '2026-12-23', '08:00', '16:00')
const D = [idOf(d1), idOf(d2)].filter(Boolean)
await step('K9 publication de deux journées conformes', async () => ({ ...(await pub(D, { acknowledge_unverifiable: true, compliance_reason: 'ok' })), statut: status(D) }))
await step('K10 contournement : modification du créneau publié du 22 en 18:00–06:00 (repos 2 h avant le 23)', async () => { const r = await api(m, 'PUT', `/api/workforce/planning/shifts/${D[0]}`, { start_at: '2026-12-22 18:00:00', end_at: '2026-12-23 06:00:00', timezone: 'Europe/Paris' }); return { r: res(r), apres: sql(`SELECT CONCAT(status,' ',start_at,'→',end_at) FROM workforce_shifts WHERE id=${D[0]}`) } })
await step('K11 contournement : dupliquer un créneau publié vers le 24 en chevauchement de repos', async () => { const r = await api(m, 'POST', `/api/workforce/planning/shifts/${D[1]}/duplicate`, { date: '2026-12-24' }); return res(r) })
await step('K12 contournement : copie de semaine (14→21 de Bob vers 21→28)', async () => { const r = await api(m, 'POST', '/api/workforce/planning/shifts/copy-week/preview', { source_week_start: '2026-12-14', target_week_start: '2026-12-21', employee_ids: [BOB] }); return `${res(r)} ${JSON.stringify(r.j ?? {}).slice(0, 220)}` })
await step('K13 le manager publie-t-il pour un salarié hors équipe (Nina, Bob) ? (déjà fait ci-dessus)', async () => sql(`SELECT GROUP_CONCAT(DISTINCT CONCAT(employee_id,':',status)) FROM workforce_shifts WHERE employee_id IN (${NINA},${BOB}) AND date BETWEEN '2026-12-14' AND '2026-12-24'`))
await m.goto(BASE + '/company/workforce/planning?date=2026-12-14', { waitUntil: 'networkidle' }); await m.waitForTimeout(3000); await shot(m, 'plan-k14-semaine-14dec')
await step('K14 barre de conformité affichée (texte)', async () => (await m.locator('[role="alert"], .v-alert').allInnerTexts()).map(t => t.replace(/\s+/g, ' ').slice(0, 220)).slice(0, 4))
save('planning')
await browser.close()
