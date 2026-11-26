// ADR-910 refonte R0-R3 — critical recipe in a real browser, MARKED clone leezr_audit_r910 (after r910-fixture.php and
// the normal synchronisation `system:sync`). Company 1, October 2026, weekly timesheets, monthly pre-payroll.
// Proves in the UI AND through the API that the dangerous finalisations are refused and explained, then completed.
import { login, api, shot, note, save, browser, BASE, sql, txt, pick } from '../../scenarios/lib.mjs'

const step = async (k, f) => { try { const v = await f(); if (v !== undefined) note(k, v) } catch (e) { note(k, `ERREUR ${e.message.split('\n')[0].slice(0, 220)}`) } }
const P = { yanis: 1339, fatou: 1340, hugo: 1341, lea: 1342, marc: 1343, sophie: 1344, karim: 1345, julie: 1346, bob: 3 }
const RUN = Number(sql("SELECT id FROM workforce_payroll_runs WHERE company_id=1 AND period_start='2026-10-01' ORDER BY id DESC LIMIT 1"))

// ── R0 : the incomplete period is refused, explained ──
const pay = await login('pay@leezr.test')
await pay.goto(BASE + `/company/workforce/payroll/${RUN}`, { waitUntil: 'networkidle' }); await pay.waitForTimeout(2500)
await shot(pay, 'r0-1-population-incomplete')
await step('R0-1 effectifs affichés (UI)', async () => ({ counts: await txt(pay, '[data-test="payroll-population"] .d-flex'), verdict: await txt(pay, '[data-test="pop-verdict"]'),
  validateVisible: await pay.locator('[data-test="pr-validate-open"]').isVisible().catch(() => false), validateDisabled: await pay.locator('[data-test="pr-validate-open"]').isDisabled().catch(() => null) }))
await step('R0-2 motifs des manquants (UI, extrait)', async () => (await pay.locator('[data-test="pop-people"]').innerText().catch(() => '')).split('\n').filter(Boolean).slice(0, 14))
await step('R0-3 contournement API : calcul brut→net puis validation avec la note « ok »', async () => {
  await api(pay, 'POST', `/api/workforce/payroll/${RUN}/compute-calculations`, {})
  const r = await api(pay, 'POST', `/api/workforce/payroll/${RUN}/validate`, { validation_note: 'ok' })
  return `${r.s} ${(r.j?.message ?? '').slice(0, 400)}`
})
await step('R0-4 contournement API : export direct', async () => { const r = await api(pay, 'POST', `/api/workforce/payroll/${RUN}/export`, { format: 'csv' }); return `${r.s} ${(r.j?.message ?? '').slice(0, 160)}` })
await step('R0-5 lignes : Karim (heures non qualifiées) et Julie (dernière semaine non verrouillée)', async () => {
  const k = sql(`SELECT JSON_EXTRACT(gross_breakdown,'$.overtime_cents'), JSON_EXTRACT(gross_breakdown,'$.overtime_hours_to_qualify') FROM workforce_payroll_lines WHERE payroll_run_id=${RUN} AND employee_id=${P.karim}`)
  const j = (await api(pay, 'GET', `/api/workforce/payroll/${RUN}/population`)).j?.people?.find(p => p.employee_id === P.julie)
  return { karim_overtime_cents_and_hours: k, julie: j && `${j.state} — ${JSON.stringify(j.reasons).slice(0, 200)}` }
})

// ── R2 : the company restricts its team manager (role editor), then the manager acts on his team only ──
const owner = await login('owner@leezr.test')
await step('R2-0 rôle « Manager equipe » passé au périmètre équipe (éditeur de rôles, propriétaire)', async () => {
  const role = sql("SELECT id FROM company_roles WHERE company_id=1 AND name='Manager equipe'")
  const keep = sql(`SELECT GROUP_CONCAT(p.id) FROM company_role_permission rp JOIN company_permissions p ON p.id=rp.company_permission_id WHERE rp.company_role_id=${role} AND p.\`key\` NOT IN ('workforce.leave_view_all','workforce.timesheet_approve','workforce.planning_publish')`).split(',').map(Number)
  const add = sql("SELECT GROUP_CONCAT(id) FROM company_permissions WHERE `key` IN ('workforce.timesheet_approve_team','workforce.planning_publish_team','workforce.presence_qualify')").split(',').map(Number)
  const r = await api(owner, 'PUT', `/api/company/roles/${role}`, { permissions: [...keep, ...add] })
  return `${r.s} ${(r.j?.message ?? '').slice(0, 160)}`
})
const m = await login('manager@leezr.test')
await step('R2-1 le manager ne voit plus les absences de Bob (hors équipe)', async () => { const r = await api(m, 'GET', `/api/workforce/leaves?employee_id=${P.bob}`); return `${r.s}` })
await step('R2-2 le manager ne peut ni déclarer ni approuver pour Bob', async () => { const r = await api(m, 'GET', `/api/workforce/employees/${P.bob}/workday?date=2026-10-16`); return `${r.s}` })
await m.goto(BASE + '/company/workforce/requests', { waitUntil: 'networkidle' }); await m.waitForTimeout(2500); await shot(m, 'r2-1-manager-demandes')
await step('R2-3 incidents de son équipe : retard de Yanis, départ anticipé de Fatou', async () => sql(`SELECT GROUP_CONCAT(CONCAT(employee_id,':',type,':',status)) FROM workforce_presence_incidents WHERE company_id=1 AND local_date IN ('2026-10-14','2026-10-15')`))
await step('R2-4 le manager qualifie le retard de Yanis (justifié) et le départ de Fatou (absence partielle)', async () => {
  const y = sql(`SELECT id FROM workforce_presence_incidents WHERE employee_id=${P.yanis} AND local_date='2026-10-14' AND type='late_arrival'`)
  const f = sql(`SELECT id FROM workforce_presence_incidents WHERE employee_id=${P.fatou} AND local_date='2026-10-15' AND type='early_departure'`)
  const aut = Number(sql("SELECT id FROM workforce_leave_types WHERE company_id=1 AND code='R910AUT'"))
  const a = await api(m, 'POST', `/api/workforce/planning/presence-incidents/${y}/decide`, { qualification: 'justified', reason: 'Train en retard, prévenu' })
  const b = await api(m, 'POST', `/api/workforce/planning/presence-incidents/${f}/decide`, { qualification: 'partial_absence', reason: 'Rendez-vous médical prévu', leave_type_id: aut })
  return [`${a.s} ${a.j?.incident?.status ?? a.j?.message ?? ''}`, `${b.s} ${b.j?.incident?.status ?? b.j?.message ?? ''}`]
})
await step('R2-5 le manager approuve les feuilles de Yanis et Fatou (semaine du 12/10)', async () => {
  const out = []
  for (const e of [P.yanis, P.fatou]) { const ts = sql(`SELECT id FROM workforce_timesheet_periods WHERE employee_id=${e} AND period_start='2026-10-12'`); const r = await api(m, 'POST', `/api/workforce/timesheets/${ts}/approve`, {}); out.push(`${e}:${r.s} ${(r.j?.message ?? r.j?.status ?? '').slice(0, 120)}`) }
  return out
})
await step('R2-6 le manager tente d’approuver la feuille de Karim (hors équipe)', async () => { const ts = sql(`SELECT id FROM workforce_timesheet_periods WHERE employee_id=${P.karim} LIMIT 1`); const r = await api(m, 'POST', `/api/workforce/timesheets/${ts}/approve`, {}); return `${r.s}` })

// ── R3 : HR examines the expected documents from the queue ──
const rh = await login('rh-nopay@leezr.test')
await rh.goto(BASE + '/company/workforce/leave/files', { waitUntil: 'networkidle' }); await rh.waitForTimeout(2500); await shot(rh, 'r3-1-rh-file-justificatifs')
await step('R3-1 la RH voit la file (compteurs, ligne de Hugo, alertes)', async () => ({ chips: (await rh.locator('[data-test^="absence-queue-filter-"]').allInnerTexts()).map(x => x.replace(/\s+/g, ' ')), rows: (await rh.locator('[data-test="absence-queue"] tbody tr').allInnerTexts()).slice(0, 4).map(x => x.replace(/\s+/g, ' ').slice(0, 140)), alerts: (await rh.locator('[data-test="absence-queue"] .v-alert').allInnerTexts()).map(x => x.slice(0, 160)) }))
await step('R3-2 la RH ouvre le dossier depuis la file (sans passer par la Journée)', async () => {
  const id = sql(`SELECT id FROM workforce_leave_requests WHERE employee_id=${P.hugo} AND date_from='2026-10-16'`)
  await rh.locator(`[data-test="absence-queue-open-${id}"]`).click(); await rh.waitForTimeout(1800); await shot(rh, 'r3-2-dossier-hugo')
  return (await rh.locator('.v-navigation-drawer--active, .v-overlay--active').last().innerText().catch(() => '')).replace(/\s+/g, ' ').slice(0, 300)
})
await step('R3-3 la RH dépose le certificat reçu par courrier puis l’accepte', async () => {
  const id = sql(`SELECT id FROM workforce_leave_requests WHERE employee_id=${P.hugo} AND date_from='2026-10-16'`)
  const up = await rh.evaluate(async ({ id }) => { const g = n => decodeURIComponent((document.cookie.match(new RegExp(n + '=([^;]+)')) || [])[1] || ''); const fd = new FormData(); fd.append('file', new Blob(['%PDF-1.4 recette'], { type: 'application/pdf' }), 'certificat.pdf'); fd.append('kind', 'initial'); const r = await fetch(`/api/workforce/absences/${id}/documents`, { method: 'POST', body: fd, credentials: 'include', headers: { 'X-XSRF-TOKEN': g('XSRF-TOKEN'), 'X-Company-Id': g('currentCompanyId').replace(/"/g, ''), 'X-Locale': 'fr', Accept: 'application/json' } }); return r.status }, { id })
  const doc = sql(`SELECT MAX(id) FROM workforce_absence_documents WHERE leave_request_id=${id}`)
  const r = await api(rh, 'POST', `/api/workforce/absences/${id}/documents/${doc}/review`, { accept: true })
  return `upload ${up} ; review ${r.s} ${r.j?.file?.justification ?? r.j?.message ?? ''}`
})

// ── R3 : night absence, availability, coverage of the replacement ──
await step('R3-4 nuit de Marc le 21/10 : 3 h sur le poste, rien le 22/10', async () => {
  const a = (await api(owner, 'GET', `/api/workforce/employees/${P.marc}/workday?date=2026-10-21`)).j?.totals
  const b = (await api(owner, 'GET', `/api/workforce/employees/${P.marc}/workday?date=2026-10-22`)).j
  const ts = sql(`SELECT GROUP_CONCAT(CONCAT(DATE(date),'=',leave_minutes)) FROM workforce_timesheet_lines WHERE employee_id=${P.marc} AND date IN ('2026-10-21','2026-10-22')`)
  return { d21: a && `prévu ${a.planned} / absences ${a.absences}`, d22_absences: b?.absences?.length, feuille: ts }
})
await step('R3-5 disponibilité de Hugo le 16/10 (format du planning : heure murale « +00:00 »)', async () => { const r = await api(owner, 'GET', '/api/workforce/planning/shifts/availability?start=2026-10-16T08:00:00%2B00:00&end=2026-10-16T16:00:00%2B00:00'); return (r.j || []).find(x => x.employee_id === P.hugo)?.availability })
await step('R3-6 journée de Léa le 20/10 : 15 min', async () => (await api(owner, 'GET', `/api/workforce/employees/${P.lea}/workday?date=2026-10-20`)).j?.totals)

// ── R0 : completing the period (lock, exclusions by name), then validation and export ──
await owner.goto(BASE + `/company/workforce/payroll/${RUN}`, { waitUntil: 'networkidle' }); await owner.waitForTimeout(2000)
await step('R0-5b propriétaire : « Générer les feuilles manquantes » (UI)', async () => { const [r] = await Promise.all([owner.waitForResponse(x => /prepare-timesheets$/.test(x.url()), { timeout: 20000 }).catch(() => null), owner.locator('[data-test="pop-generate"]').click()]); return r ? `${r.status()} ${(await r.json().catch(() => ({}))).message ?? ''}` : 'aucune requête' })
await step('R0-5c feuilles en attente traitées par le circuit normal (manager pour son équipe, propriétaire sinon)', async () => {
  const team = [P.yanis, P.fatou, P.hugo, P.lea]
  const rows = sql(`SELECT GROUP_CONCAT(CONCAT(id,':',employee_id,':',status) SEPARATOR ',') FROM workforce_timesheet_periods WHERE company_id=1 AND employee_id IN (${Object.values(P).join(',')}) AND period_end>='2026-10-01' AND period_start<='2026-10-31' AND status<>'locked'`).split(',').filter(Boolean)
  const out = []
  for (const r of rows) {
    const [id, emp, st] = r.split(':'); const who = team.includes(Number(emp)) ? m : owner
    if (st === 'rejected') out.push(`${emp} reopen ${(await api(owner, 'POST', `/api/workforce/timesheets/${id}/reopen`, {})).s}`)
    if (['draft', 'rejected'].includes(st)) out.push(`${emp} submit ${(await api(owner, 'POST', `/api/workforce/timesheets/${id}/submit`, {})).s}`)
    if (st !== 'approved') { const a = await api(who, 'POST', `/api/workforce/timesheets/${id}/approve`, {}); out.push(`${emp} approve ${a.s}${a.s >= 400 ? ' ' + (a.j?.message ?? '').slice(0, 90) : ''}`) }
  }
  return out
})
await step('R0-6 propriétaire : « Verrouiller les feuilles approuvées » (UI)', async () => { const [r] = await Promise.all([owner.waitForResponse(x => /lock-timesheets$/.test(x.url()), { timeout: 15000 }).catch(() => null), owner.locator('[data-test="pop-lock"]').click()]); return r ? `${r.status()} ${(await r.json().catch(() => ({}))).message ?? ''}` : 'aucune requête' })
await step('R0-7 propriétaire : recalcul de la période', async () => { const r = await api(owner, 'POST', `/api/workforce/payroll/${RUN}/recompute`, {}); return `${r.s}` })
await owner.goto(BASE + `/company/workforce/payroll/${RUN}`, { waitUntil: 'networkidle' }); await owner.waitForTimeout(2000)
await step('R0-8 exclusion nominative dans l’interface (une personne sans activité)', async () => {
  const pop = (await api(owner, 'GET', `/api/workforce/payroll/${RUN}/population`)).j
  const one = pop.people.find(p => p.state === 'missing' && /E2E|Testor/.test(p.name))
  await owner.locator(`[data-test="pop-exclude-${one.employee_id}"]`).click(); await owner.waitForTimeout(600)
  await pick(owner, '[data-test="pop-exclude-reason"]', 'Aucune activité')
  await owner.locator('[data-test="pop-exclude-note"] input').fill('Compte de test, aucune activité en octobre')
  await shot(owner, 'r0-8-exclusion-dialog')
  const [r] = await Promise.all([owner.waitForResponse(x => /exclusions$/.test(x.url()), { timeout: 10000 }).catch(() => null), owner.locator('[data-test="pop-exclude-confirm"]').click()])
  return `${one.name} → ${r?.status()}`
})
await step('R0-9 les autres comptes de test sont exclus nominativement (même API que l’écran)', async () => {
  const pop = (await api(owner, 'GET', `/api/workforce/payroll/${RUN}/population`)).j
  let n = 0
  for (const p of pop.people.filter(p => p.state === 'missing' && !Object.values(P).includes(p.employee_id))) {
    const r = await api(owner, 'POST', `/api/workforce/payroll/${RUN}/exclusions`, { employee_id: p.employee_id, reason: 'no_activity', note: 'Recette : aucune activité rémunérée en octobre' }); if (r.s === 200) n++
  }
  return `${n} exclusions`
})
await step('R0-10 population après exclusions', async () => (await api(owner, 'GET', `/api/workforce/payroll/${RUN}/population`)).j?.counts)
await step('R0-11 la période complète se valide (note facultative), puis s’exporte', async () => {
  await api(pay, 'POST', `/api/workforce/payroll/${RUN}/compute-calculations`, {})
  const v = await api(pay, 'POST', `/api/workforce/payroll/${RUN}/validate`, {})
  const x = await api(pay, 'POST', `/api/workforce/payroll/${RUN}/export`, { format: 'csv' })
  return [`validate ${v.s} ${(v.j?.message ?? v.j?.status ?? '').slice(0, 200)}`, `export ${x.s} ${(x.j?.message ?? x.j?.status ?? '').slice(0, 120)}`]
})
await pay.goto(BASE + `/company/workforce/payroll/${RUN}`, { waitUntil: 'networkidle' }); await pay.waitForTimeout(2000); await shot(pay, 'r0-11-periode-exportee')
await step('R0-12 contenu exporté : effectifs, exclusions nominatives, heures non valorisées', async () => sql(`SELECT CONCAT('lignes=',JSON_LENGTH(JSON_EXTRACT(exported_snapshot,'$.lines')),' exclusions=',JSON_LENGTH(JSON_EXTRACT(metadata,'$.exclusions'))) FROM workforce_payroll_runs WHERE id=${RUN}`))
save('r910-recipe')
await browser.close()
