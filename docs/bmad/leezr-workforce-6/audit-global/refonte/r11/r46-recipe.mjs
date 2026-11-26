// ADR-910 R4 / R5 / R6 — browser + API recipe on the MARKED clone (fresh copy of leezr + r910 + r11 fixtures).
//  R4  GA-39 Marc's night of 21/10 (absence 23:00 → 02:00, resumption punched after midnight) : the journée of the 21st
//          shows the night's punches, the 22nd shows none ; presence of the 22nd raises no « unplanned work » ;
//      GA-15 a shift on 11 November (Market calendar) is SAID in the publication preview ; nothing is « compliant ».
//  R5  GA-17 the estimate of a Saturday → Monday absence counts the person's working days ; GA-18 a future / running
//          month is refused by `leave:accrue` ; the running month is shown « being acquired ».
//  R6  GA-19 Ilyes (freelance contract, empty status) : « Statut à confirmer » on his file, missing from the payroll
//          population with that reason, paid leave refused.
import { login, api, shot, note, save, browser, BASE, sql, art } from '../../scenarios/lib.mjs'

const step = async (k, f) => { try { const v = await f(); if (v !== undefined) note(k, v) } catch (e) { note(k, `ERREUR ${e.message.split('\n')[0].slice(0, 220)}`) } }
const owner = await login('owner@leezr.test')
const P = { marc: 1343, ilyes: Number(sql("SELECT id FROM workforce_employees WHERE company_id=1 AND first_name='Ilyes' LIMIT 1")) }

await step('R4-1 GA-39 journée du 21/10 (poste de nuit) et du 22/10', async () => {
  const d21 = (await api(owner, 'GET', `/api/workforce/employees/${P.marc}/workday?date=2026-10-21`)).j
  const d22 = (await api(owner, 'GET', `/api/workforce/employees/${P.marc}/workday?date=2026-10-22`)).j
  await owner.goto(BASE + `/company/people/employee-${P.marc}/time`, { waitUntil: 'networkidle' }).catch(() => {}); await owner.waitForTimeout(1500); await shot(owner, 'r4-1-marc-time')

  return { d21: { punches: d21?.punches?.map(p => `${p.clock_in}→${p.clock_out}`), absences: d21?.totals?.absences, planned: d21?.totals?.planned }, d22: { punches: d22?.punches?.length, planned: d22?.totals?.planned } }
})
await step('R4-2 GA-39 présence du 22/10 : aucun « travail non planifié » pour la reprise de 02:00', async () => {
  const r = (await api(owner, 'GET', '/api/workforce/presence-incidents?from=2026-10-22&to=2026-10-22&per_page=100')).j
  const rows = (r?.data || r?.incidents || r || []).filter?.(i => i.employee_id === P.marc) || []

  return { marc_incidents_22: rows.map(i => `${i.type} ${i.status}`), evaluator: art('e2e:php', 'docs/bmad/leezr-workforce-6/audit-global/refonte/r11/r46-presence.php').trim().split('\n').pop() }
})

const r11 = await login('r11-owner@leezr.invalid')
await step('R4-3 GA-15 créneau le 11 novembre : signalé « jour férié », jamais « conforme »', async () => {
  const alpha = Number(sql("SELECT id FROM workforce_employees WHERE first_name='Alpha' AND last_name='R11' LIMIT 1"))
  const s = await api(r11, 'POST', '/api/workforce/planning/shifts', { employee_id: alpha, date: '2026-11-11', start_at: '2026-11-11 09:00:00', end_at: '2026-11-11 17:00:00', timezone: 'Europe/Paris', overstaffing_ack: 'ok' })
  const id = s.j?.id ?? s.j?.shift?.id
  const p = (await api(r11, 'POST', '/api/workforce/planning/shifts/publish/preview', { shift_ids: [id] })).j
  const e = p?.employees?.[0]

  return { create: s.s, status: e?.status, holiday: e?.findings?.find(f => f.check === 'public_holiday')?.message, calendar_missing: e?.calendar_missing }
})

await step('R5-1 GA-17 estimation samedi 19/12 → lundi 21/12 (jours de travail de la personne)', async () => {
  const r = (await api(owner, 'POST', '/api/workforce/leaves/deduction-preview', { employee_id: P.marc, date_from: '2026-12-19', date_to: '2026-12-21' })).j

  return { days: (r?.days_count_hundredths ?? 0) / 100, skipped: r?.basis?.skipped, methods: r?.basis?.methods, mode: r?.basis?.counting_mode }
})
await step('R5-2 GA-18 acquisition d’un mois futur, puis du mois en cours : refusées', async () => {
  const out = []
  for (const per of ['2027-03', new Date().toISOString().slice(0, 7)]) {
    try { out.push(`${per} → ${art('leave:accrue', `--period=${per}`, '--company=1').trim().split('\n').slice(-2).join(' | ')}`) }
    catch (e) { out.push(`${per} → refusé (code ${e.status}) ${String(e.stdout || '').trim().split('\n')[0].slice(0, 200)}`) }
  }

  return out
})

await step('R6-1 GA-19 Ilyes : statut dans l’identité, population de paie, congé payé', async () => {
  await owner.goto(BASE + `/company/people/employee-${P.ilyes}`, { waitUntil: 'networkidle' }); await owner.waitForTimeout(1800); await shot(owner, 'r6-1-ilyes-file')
  const chip = await owner.locator('[data-test="person-worker-status"]').innerText().catch(() => null)
  const run = Number(sql("SELECT id FROM workforce_payroll_runs WHERE company_id=1 AND period_start='2026-10-01' ORDER BY id DESC LIMIT 1"))
  const pop = (await api(owner, 'GET', `/api/workforce/payroll/${run}/population`)).j
  const me = pop?.people?.find(x => x.employee_id === P.ilyes)
  const cp = Number(sql("SELECT id FROM workforce_leave_types WHERE company_id=1 AND accrual_mode='monthly' AND enabled=1 ORDER BY id LIMIT 1"))
  const req = await api(owner, 'POST', '/api/workforce/leaves', { employee_id: P.ilyes, leave_type_id: cp, date_from: '2026-12-21', date_to: '2026-12-21', days_count_hundredths: 100 })

  return { chip, payroll: me ? `${me.state} — ${me.reasons?.[0]?.type}` : 'absent de la population', paid_leave: `${req.s} ${(req.j?.message || '').slice(0, 140)}` }
})

save('r46-recipe')
await browser.close()
