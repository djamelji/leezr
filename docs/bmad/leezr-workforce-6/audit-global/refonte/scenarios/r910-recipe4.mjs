// ADR-910 refonte — other trades and edge populations on the marked clone : Restauration (106), Coiffure (107), the
// multi-function and the independent of company 1, the GB company (Market without its working-time referential).
import { login, api, shot, note, save, browser, BASE, sql } from '../../scenarios/lib.mjs'
const step = async (k, f) => { try { const v = await f(); if (v !== undefined) note(k, v) } catch (e) { note(k, `ERREUR ${e.message.split('\n')[0].slice(0, 220)}`) } }
for (const [tag, email, co] of [['Restauration', 'cu-resto@leezr.invalid', 106], ['Coiffure', 'cu-coiffure@leezr.invalid', 107]]) {
  const o = await login(email)
  await o.goto(BASE + '/company/workforce/leave/config', { waitUntil: 'networkidle' }); await o.waitForTimeout(2000); await shot(o, `r4-${tag}-types`)
  await step(`${tag} — types : état de politique`, async () => (await api(o, 'GET', '/api/workforce/leaves/types?all=1')).j.map(t => `${t.code}:${t.policy_review?.state}`))
  await step(`${tag} — bandeau de revue des politiques`, async () => (await o.locator('[data-test="policy-review-banner"]').innerText().catch(() => 'absent')).slice(0, 120))
  await step(`${tag} — 15 min déclarées (type minutes)`, async () => {
    const e = Number(sql(`SELECT id FROM workforce_employees WHERE company_id=${co} ORDER BY id LIMIT 1`))
    const t = (await api(o, 'GET', `/api/workforce/employees/${e}/workday?date=2026-12-08`)).j?.absence_types?.find(x => ['minutes', 'hours'].includes(x.counting_unit))
    if (!t) return 'aucun type en minutes proposé'
    const r = await api(o, 'POST', `/api/workforce/employees/${e}/workday/absence`, { date: '2026-12-08', from: '10:00', to: '10:15', leave_type_id: t.id, reason: 'Rendez-vous' })
    return `${r.s} ${r.j?.message ?? ''} outside_planning=${r.j?.outside_planning}`
  })
  await step(`${tag} — file des justificatifs`, async () => { const r = await api(o, 'GET', '/api/workforce/absences'); return `${r.s} ${JSON.stringify(r.j?.counts ?? r.j?.message)}` })
  await step(`${tag} — pré-paie d'octobre : population`, async () => {
    const c = await api(o, 'POST', '/api/workforce/payroll', { period_start: '2026-10-01', period_end: '2026-10-31' })
    const id = c.j?.id ?? c.j?.data?.id ?? c.j?.run?.id
    if (!id) return `${c.s} ${c.j?.message ?? ''}`
    await api(o, 'POST', `/api/workforce/payroll/${id}/compute`, {})
    return (await api(o, 'GET', `/api/workforce/payroll/${id}/population`)).j?.counts
  })
  await o.context().close()
}
const owner = await login('owner@leezr.test')
const RUN = Number(sql("SELECT id FROM workforce_payroll_runs WHERE company_id=1 AND period_start='2026-10-01' ORDER BY id DESC LIMIT 1"))
await step('Multi-fonctions (Collab) et indépendant (Ilyes) dans la population d’octobre', async () => (await api(owner, 'GET', `/api/workforce/payroll/${RUN}/population`)).j.people.filter(p => [1218, 1818].includes(p.employee_id)).map(p => `${p.name}: ${p.state} ${JSON.stringify(p.exclusion?.reason ?? p.reasons?.[0]?.type ?? '')}`))
await step('Ilyes (contrat freelance, statut vide) : traité comme salarié (GA-19, R6 hors phase)', async () => (await api(owner, 'GET', '/api/workforce/employees/1818/time-policy')).j?.policy?.worker_status)
const gb = await login('cu-gb@leezr.invalid')
await step('GB (Market sans référentiel) : Workforce indisponible, file et pré-paie refusées', async () => ({ absences: (await api(gb, 'GET', '/api/workforce/absences')).s, payroll: (await api(gb, 'GET', '/api/workforce/payroll')).s }))
save('r910-recipe4'); await browser.close()
