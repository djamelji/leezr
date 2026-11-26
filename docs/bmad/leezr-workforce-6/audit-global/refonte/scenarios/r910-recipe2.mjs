// ADR-910 refonte — critical recipe, part 2 : the period is COMPLETED through the normal circuit (never a note) :
// incidents qualified (the manager for his team, the owner otherwise), outdated / empty sheets rejected → reopened →
// regenerated → submitted → approved, approved sheets locked from the pre-payroll, recompute, validation, export.
import { login, api, shot, note, save, browser, BASE, sql } from '../../scenarios/lib.mjs'

const step = async (k, f) => { try { const v = await f(); if (v !== undefined) note(k, v) } catch (e) { note(k, `ERREUR ${e.message.split('\n')[0].slice(0, 220)}`) } }
const TEAM = [1339, 1340, 1341, 1342]
const RUN = Number(sql("SELECT id FROM workforce_payroll_runs WHERE company_id=1 AND period_start='2026-10-01' ORDER BY id DESC LIMIT 1"))
const owner = await login('owner@leezr.test'), m = await login('manager@leezr.test'), pay = await login('pay@leezr.test')
const who = e => (TEAM.includes(Number(e)) ? m : owner)
const missing = async () => (await api(owner, 'GET', `/api/workforce/payroll/${RUN}/population`)).j.people.filter(p => p.state === 'missing').map(p => p.employee_id)

await step('S1 personnes manquantes au départ', async () => (await api(owner, 'GET', `/api/workforce/payroll/${RUN}/population`)).j.people.filter(p => p.state === 'missing').map(p => p.name))
await step('S2 incidents ouverts qualifiés (manager pour son équipe, propriétaire sinon)', async () => {
  const out = []
  for (const e of await missing()) {
    const rows = sql(`SELECT GROUP_CONCAT(CONCAT(id,':',type,':',local_date)) FROM workforce_presence_incidents WHERE company_id=1 AND employee_id=${e} AND local_date BETWEEN '2026-10-01' AND '2026-10-31' AND status NOT IN ('regularised','confirmed','dismissed')`).split(',').filter(x => x && x !== 'NULL')
    for (const r of rows) {
      const [id, type, d] = r.split(':')
      const body = type === 'missing_clock_out' ? { qualification: 'forgotten_punch', reason: 'Oubli de badge confirmé par le chef', clock_out: `${d}T16:00:00+02:00` }
        : { qualification: 'justified', reason: type === 'unplanned_work' ? 'Renfort demandé par le chef' : 'Retard prévenu (transport)' }
      const x = await api(who(e), 'POST', `/api/workforce/planning/presence-incidents/${id}/decide`, body)
      out.push(`${e} ${type} ${d} → ${x.s}${x.s >= 400 ? ' ' + (x.j?.message ?? '').slice(0, 80) : ''}`)
    }
  }
  return out
})
await step('S3 feuilles non verrouillées : rejet → réouverture → régénération → soumission → approbation', async () => {
  const out = []
  for (const e of await missing()) {
    const rows = sql(`SELECT GROUP_CONCAT(CONCAT(id,':',status,':',period_start,':',period_end)) FROM workforce_timesheet_periods WHERE company_id=1 AND employee_id=${e} AND period_end>='2026-10-01' AND period_start<='2026-10-31' AND status<>'locked'`).split(',').filter(x => x && x !== 'NULL')
    for (const r of rows) {
      const [id, st, f, t] = r.split(':')
      if (st === 'submitted' || st === 'approved') out.push(`${e} reject ${(await api(owner, 'POST', `/api/workforce/timesheets/${id}/reject`, { rejection_reason: 'À régénérer après régularisation' })).s}`)
      if (st !== 'draft') out.push(`${e} reopen ${(await api(owner, 'POST', `/api/workforce/timesheets/${id}/reopen`, {})).s}`)
      const g = await api(owner, 'POST', '/api/workforce/timesheets', { employee_id: e, period_start: f.slice(0, 10), period_end: t.slice(0, 10) }); out.push(`${e} regenerate ${g.s}${g.s >= 400 ? ' ' + (g.j?.message ?? '').slice(0, 80) : ''}`)
      const nid = g.j?.id ?? g.j?.data?.id ?? id
      out.push(`${e} submit ${(await api(owner, 'POST', `/api/workforce/timesheets/${nid}/submit`, {})).s}`)
      const a = await api(who(e), 'POST', `/api/workforce/timesheets/${nid}/approve`, {}); out.push(`${e} approve ${a.s}${a.s >= 400 ? ' ' + (a.j?.message ?? '').slice(0, 100) : ''}`)
    }
  }
  return out
})
await owner.goto(BASE + `/company/workforce/payroll/${RUN}`, { waitUntil: 'networkidle' }); await owner.waitForTimeout(2000)
await step('S4 « Verrouiller les feuilles approuvées » (UI) puis recalcul', async () => {
  const [r] = await Promise.all([owner.waitForResponse(x => /lock-timesheets$/.test(x.url()), { timeout: 15000 }).catch(() => null), owner.locator('[data-test="pop-lock"]').click()])
  const rc = await api(owner, 'POST', `/api/workforce/payroll/${RUN}/recompute`, {})
  return `${r?.status()} ${(await r?.json().catch(() => ({})))?.message ?? ''} ; recompute ${rc.s}`
})
await step('S5 population', async () => (await api(owner, 'GET', `/api/workforce/payroll/${RUN}/population`)).j.counts)
await pay.goto(BASE + `/company/workforce/payroll/${RUN}`, { waitUntil: 'networkidle' }); await pay.waitForTimeout(2500); await shot(pay, 'r0-13-periode-complete')
await step('S6 brut→net, validation (sans note), export', async () => {
  const c = await api(pay, 'POST', `/api/workforce/payroll/${RUN}/compute-calculations`, {})
  const v = await api(pay, 'POST', `/api/workforce/payroll/${RUN}/validate`, {})
  const x = await api(pay, 'POST', `/api/workforce/payroll/${RUN}/export`, { format: 'csv' })
  return [`calc ${c.s}`, `validate ${v.s} ${(v.j?.message ?? v.j?.status ?? '').slice(0, 220)}`, `export ${x.s} ${(x.j?.message ?? x.j?.status ?? '').slice(0, 120)}`]
})
await pay.goto(BASE + `/company/workforce/payroll/${RUN}`, { waitUntil: 'networkidle' }); await pay.waitForTimeout(2500); await shot(pay, 'r0-14-periode-exportee')
await step('S7 export : lignes, exclusions nominatives, heures de Karim non valorisées', async () => ({
  run: sql(`SELECT CONCAT(status,' lignes=',employee_count,' exclusions=',JSON_LENGTH(JSON_EXTRACT(metadata,'$.exclusions'))) FROM workforce_payroll_runs WHERE id=${RUN}`),
  karim: sql(`SELECT CONCAT('overtime_cents=',JSON_EXTRACT(gross_breakdown,'$.overtime_cents'),' a_qualifier_h=',JSON_EXTRACT(gross_breakdown,'$.overtime_hours_to_qualify')) FROM workforce_payroll_lines WHERE payroll_run_id=${RUN} AND employee_id=1345`),
  reopen: (await api(pay, 'POST', `/api/workforce/payroll/${RUN}/reopen`, { reason: 'Essai après export' })).s,
}))
save('r910-recipe2')
await browser.close()
