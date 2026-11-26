// ADR-910 refonte — critical recipe, part 3 : the last missing person (Bob : a clock-out forgotten on 20/10, after an
// arrival at the end of the day) is settled by a REAL decision (forgotten punch with a coherent time), his sheet goes
// through the normal circuit, then the period validates and exports. Clone only.
import { login, api, shot, note, save, browser, BASE, sql } from '../../scenarios/lib.mjs'
const step = async (k, f) => { try { const v = await f(); if (v !== undefined) note(k, v) } catch (e) { note(k, `ERREUR ${e.message.split('\n')[0].slice(0, 220)}`) } }
const RUN = Number(sql("SELECT id FROM workforce_payroll_runs WHERE company_id=1 AND period_start='2026-10-01' ORDER BY id DESC LIMIT 1"))
const owner = await login('owner@leezr.test'), pay = await login('pay@leezr.test')
await step('T1 sortie oubliée de Bob qualifiée (1 h après son arrivée)', async () => {
  const [id] = sql("SELECT id FROM workforce_presence_incidents WHERE employee_id=3 AND local_date='2026-10-20' AND type='missing_clock_out'").split('\n')
  const cin = sql("SELECT DATE_FORMAT(clock_in + INTERVAL 1 HOUR, '%Y-%m-%dT%H:%i:%sZ') FROM workforce_time_entries WHERE employee_id=3 AND date='2026-10-20' AND clock_out IS NULL LIMIT 1")
  const r = await api(owner, 'POST', `/api/workforce/planning/presence-incidents/${id}/decide`, { qualification: 'forgotten_punch', reason: 'Oubli de badge confirmé par le chef', clock_out: cin })
  return `${r.s} ${r.j?.incident?.status ?? r.j?.message ?? ''}`
})
await step('T2 feuille de Bob : rejet → réouverture → régénération → soumission → approbation', async () => {
  const [id, f, t] = sql("SELECT CONCAT(id,'|',period_start,'|',period_end) FROM workforce_timesheet_periods WHERE employee_id=3 AND period_start<='2026-10-31' AND period_end>='2026-10-01' AND status<>'locked' LIMIT 1").split('|')
  const out = [`reject ${(await api(owner, 'POST', `/api/workforce/timesheets/${id}/reject`, { rejection_reason: 'Régularisation du 20/10' })).s}`, `reopen ${(await api(owner, 'POST', `/api/workforce/timesheets/${id}/reopen`, {})).s}`]
  const g = await api(owner, 'POST', '/api/workforce/timesheets', { employee_id: 3, period_start: f.slice(0, 10), period_end: t.slice(0, 10) }); out.push(`regenerate ${g.s}`)
  const nid = g.j?.id ?? id
  out.push(`submit ${(await api(owner, 'POST', `/api/workforce/timesheets/${nid}/submit`, {})).s}`)
  const a = await api(owner, 'POST', `/api/workforce/timesheets/${nid}/approve`, {}); out.push(`approve ${a.s} ${(a.j?.message ?? '').slice(0, 100)}`)
  out.push(`lock ${(await api(owner, 'POST', `/api/workforce/payroll/${RUN}/lock-timesheets`, {})).s}`)
  out.push(`recompute ${(await api(owner, 'POST', `/api/workforce/payroll/${RUN}/recompute`, {})).s}`)
  return out
})
await step('T3 population', async () => (await api(owner, 'GET', `/api/workforce/payroll/${RUN}/population`)).j.counts)
await step('T4 brut→net, validation sans note, export', async () => {
  const c = await api(pay, 'POST', `/api/workforce/payroll/${RUN}/compute-calculations`, {})
  const v = await api(pay, 'POST', `/api/workforce/payroll/${RUN}/validate`, {})
  const x = await api(pay, 'POST', `/api/workforce/payroll/${RUN}/export`, { format: 'csv' })
  return [`calc ${c.s} ${(c.j?.message ?? '').slice(0, 100)}`, `validate ${v.s} ${(v.j?.message ?? v.j?.status ?? '').slice(0, 220)}`, `export ${x.s} ${(x.j?.message ?? x.j?.status ?? '').slice(0, 120)}`]
})
await pay.goto(BASE + `/company/workforce/payroll/${RUN}`, { waitUntil: 'networkidle' }); await pay.waitForTimeout(2500); await shot(pay, 'r0-14-periode-exportee')
await step('T5 période exportée : lignes, exclusions, heures de Karim, réouverture', async () => ({
  run: sql(`SELECT CONCAT(status,' lignes=',employee_count,' exclusions=',JSON_LENGTH(JSON_EXTRACT(metadata,'$.exclusions'))) FROM workforce_payroll_runs WHERE id=${RUN}`),
  karim: sql(`SELECT CONCAT('overtime_cents=',JSON_EXTRACT(gross_breakdown,'$.overtime_cents'),' a_qualifier_h=',JSON_EXTRACT(gross_breakdown,'$.overtime_hours_to_qualify')) FROM workforce_payroll_lines WHERE payroll_run_id=${RUN} AND employee_id=1345`),
  reopen: (await api(pay, 'POST', `/api/workforce/payroll/${RUN}/reopen`, { reason: 'Essai après export' })).s,
}))
save('r910-recipe3'); await browser.close()
