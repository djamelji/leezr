// Global audit — pre-payroll C6 with a MONTHLY timesheet (Collab, November : punches, late / early departure incidents not
// qualified). Generate → lock → recompute → line → validate → export → reopen. Clone only.
import { login, api, note, save, browser, BASE, sql, shot } from './lib.mjs'
const step = async (k, f) => { try { const v = await f(); if (v !== undefined) note(k, v) } catch (e) { note(k, `ERREUR ${e.message.split('\n')[0].slice(0, 220)}`) } }
const o = await login('owner@leezr.test'), pay = await login('pay@leezr.test'), MULTI = 1218
let ts
await step('M1 feuille mensuelle novembre de Collab (propriétaire)', async () => { const r = await api(o, 'POST', '/api/workforce/timesheets', { employee_id: MULTI, period_start: '2026-11-01', period_end: '2026-11-30' }); ts = r.j?.id ?? r.j?.data?.id; return `${r.s} ${r.j?.message ?? ts}` })
await step('M2 anomalies de la feuille', async () => sql(`SELECT GROUP_CONCAT(CONCAT(date,':',JSON_UNQUOTE(JSON_EXTRACT(anomalies,'$[*].type'))) SEPARATOR ' | ') FROM workforce_timesheet_lines WHERE timesheet_period_id=${ts} AND anomalies IS NOT NULL`).slice(0, 700))
await step('M3 soumission + approbation + verrouillage (journée du 26 non qualifiée)', async () => { const out = []; for (const a of ['submit', 'approve', 'lock']) { const r = await api(o, 'POST', `/api/workforce/timesheets/${ts}/${a}`, {}); out.push(`${a} ${r.s} ${(r.j?.message ?? r.j?.status ?? r.j?.data?.status ?? '').slice(0, 120)}`) } return out })
await step('M4 recalcul pré-paie novembre : ligne de Collab', async () => { await api(pay, 'POST', '/api/workforce/payroll/13/recompute', {}); const id = sql(`SELECT id FROM workforce_payroll_lines WHERE payroll_run_id=13 AND employee_id=${MULTI}`); if (!id) return `pas de ligne ; anomalie du run : ${sql(`SELECT JSON_UNQUOTE(JSON_EXTRACT(anomalies, REPLACE(JSON_UNQUOTE(JSON_SEARCH(anomalies,'one','%Collab%')),'.message',''))) FROM workforce_payroll_runs WHERE id=13`).slice(0, 300)}`; const r = await api(pay, 'GET', `/api/workforce/payroll/13/lines/${id}`); return JSON.stringify(r.j).slice(0, 2200) })
await step('M5 validation par la paie', async () => { const r = await api(pay, 'POST', '/api/workforce/payroll/13/validate', { note: 'audit' }); return `${r.s} ${(r.j?.message ?? r.j?.status ?? '').slice(0, 300)} ${JSON.stringify(r.j?.blocking ?? r.j?.errors ?? '').slice(0, 300)}` })
await step('M6 export', async () => { const r = await api(pay, 'POST', '/api/workforce/payroll/13/export', { format: 'csv' }); return `${r.s} ${(r.j?.message ?? r.j?.status ?? '').slice(0, 200)}` })
await pay.goto(BASE + '/company/workforce/payroll/13', { waitUntil: 'networkidle' }); await pay.waitForTimeout(2500); await shot(pay, 'pay-m7-run13')
await step('M7 écran de la période (texte utile)', async () => (await pay.locator('main').innerText()).replace(/\s+/g, ' ').slice(0, 1200))
save('payroll'); await browser.close()
