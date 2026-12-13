// C2.3 (ADR-907) — browser recipe on the MARKED clone leezr_audit_c23 (127.0.0.1:8842, C2.3 migration applied on the
// clone only). FICTITIOUS data (c23-fixture.php). Transport company :
//   livreur Collab Interne 1218 (punch) · RH Thomas 1219 (cadre at 35 h, punch) · exploitation Lucie 1220 (forfait jours,
//   declares her days) · Sal Arie 1237 (salarie@, declares his weekly hours) · temps partiel 16 (changes mode at a future date).
// Accounts : owner@ (owner), manager@ (team manager : approves, does not correct), salarie@ (Sal), Lucie (forfait).
//   PWFILE=… OUT=… node c23-recipe.mjs <phase>
import { createRequire } from 'node:module'
import fs from 'node:fs'
const require = createRequire((process.env.LEEZR_ROOT || process.cwd()) + '/package.json')
const { chromium } = require('playwright')
const BASE = 'http://127.0.0.1:8842'
const PW = fs.readFileSync(process.env.PWFILE, 'utf8').trim()
const { OUT } = process.env
const E = { livreur: 1218, rh: 1219, ops: 1220, sal: 1237, partiel: 16 }
const LUCIE = 'lucie.290594@leezr-test.invalid'
const LOG = []
const errors = []
const note = (k, v) => { LOG.push({ k, v }); console.log(`[${k}] ${typeof v === 'string' ? v : JSON.stringify(v)}`) }
const b = await chromium.launch({ channel: 'chrome', headless: true })
async function login(email, mobile = false) {
  const ctx = await b.newContext({ locale: 'fr-FR', timezoneId: 'Europe/Paris', viewport: mobile ? { width: 390, height: 844 } : { width: 1600, height: 1000 },
    ...(mobile ? { isMobile: true, hasTouch: true } : {}) })
  const p = await ctx.newPage()
  p.on('pageerror', e => errors.push(`js ${e.message}`))
  p.on('response', r => { const u = r.url(); if (u.includes('/api/') && r.status() >= 500) errors.push(`${r.status()} ${new URL(u).pathname}`) })
  await p.goto(BASE + '/login', { waitUntil: 'networkidle' })
  await p.fill('input[type="email"]', email); await p.fill('input[type="password"]', PW); await p.keyboard.press('Enter')
  await p.waitForURL(u => !u.pathname.endsWith('/login'), { timeout: 20000 }); await p.waitForTimeout(1200)

  return p
}
const api = (p, url, method = 'GET', body) => p.evaluate(async ([u, m, bd]) => {
  const x = document.cookie.split('; ').find(c => c.startsWith('XSRF-TOKEN='))?.split('=')[1]
  const cid = document.cookie.split('; ').find(c => c.startsWith('currentCompanyId='))?.split('=')[1]
  const r = await fetch('/api' + u, { method: m, credentials: 'include', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-Locale': 'fr', ...(cid ? { 'X-Company-Id': decodeURIComponent(cid) } : {}), ...(x ? { 'X-XSRF-TOKEN': decodeURIComponent(x) } : {}) }, body: bd ? JSON.stringify(bd) : undefined })
  return { status: r.status, body: await r.json().catch(() => null) }
}, [url, method, body])
const txt = async (p, sel) => (await p.locator(sel).first().innerText().catch(() => '')).replace(/\s+/g, ' ').trim()
const shot = (p, n) => p.screenshot({ path: `${OUT}/${n}.jpg`, type: 'jpeg', quality: 60, fullPage: false })
const file = async (p, id) => { await p.goto(`${BASE}/company/people/employee-${id}/time`, { waitUntil: 'networkidle' }); await p.waitForTimeout(2200) }
const panel = async p => { const l = p.locator('[data-test="tracking-panel"]'); await l.scrollIntoViewIfNeeded().catch(() => {}); await p.waitForTimeout(400); return txt(p, '[data-test="tracking-panel"]') }
const overflow = p => p.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1)

const phase = process.argv[2]

if (phase === 'owner') {
  const p = await login('owner@leezr.test')
  // settings : the policy per contract regime
  await p.goto(`${BASE}/company/workforce/settings/timetracking`, { waitUntil: 'networkidle' }); await p.waitForTimeout(2000)
  await p.locator('[data-test="time-regimes"]').scrollIntoViewIfNeeded(); await p.waitForTimeout(300)
  note('1. réglages — par régime de contrat', await txt(p, '[data-test="time-regimes"]'))
  await shot(p, '01-reglages-par-regime')
  // planning : the tracking of each person on her row
  await p.goto(`${BASE}/company/workforce/planning?date=2026-11-23`, { waitUntil: 'networkidle' }); await p.waitForTimeout(3000)
  note('2. planning — mode sur la ligne', { sal: await txt(p, `[data-test="plan-tracking-${E.sal}"]`), ops: await txt(p, `[data-test="plan-tracking-${E.ops}"]`), livreur: await p.locator(`[data-test="plan-tracking-${E.livreur}"]`).count() })
  await shot(p, '02-planning-modes')
  // the five personas, each on its file
  for (const [k, id] of Object.entries({ livreur: E.livreur, rh: E.rh, ops: E.ops, sal: E.sal })) {
    await file(p, id)
    note(`3. fiche ${k}`, (await panel(p)).slice(0, 700))
    if (k === 'ops' || k === 'sal') await shot(p, `03-fiche-${k}`)
  }
  // a workload review for Lucie (forfait), through the screen
  await file(p, E.ops)
  if (!(await txt(p, '[data-test="tracking-reviews"]')).includes('FICTIF')) { // once per clone
  await p.locator('[data-test="tracking-review-add"]').click(); await p.waitForTimeout(600)
  await p.locator('[data-test="tracking-review-workload"] .v-field').click(); await p.waitForTimeout(300)
  await p.locator('.v-overlay--active .v-list-item').filter({ hasText: 'charge lourde' }).click(); await p.waitForTimeout(300)
  await p.locator('.v-overlay--active textarea').first().fill('Répartir les astreintes du mois (FICTIF)')
  const [rv] = await Promise.all([p.waitForResponse(r => r.url().includes('/workload-reviews') && r.request().method() === 'POST'), p.locator('[data-test="tracking-review-save"]').click()])
  note('4. suivi de charge (forfait) — enregistrement', rv.status()); await p.waitForTimeout(1500)
  }
  note('4b. suivi affiché', await txt(p, '[data-test="tracking-reviews"]'))
  await shot(p, '04-fiche-forfait-suivi-charge')
  // owner declares for Sal (he has time_manage) — today, through the screen
  await file(p, E.sal)
  await p.locator('[data-test="tracking-declare-for"]').click(); await p.waitForTimeout(600)
  await p.locator('[data-test="tracking-declare-start"] input').fill('08:30'); await p.locator('[data-test="tracking-declare-end"] input').fill('12:30'); await p.locator('[data-test="tracking-declare-break"] input').fill('0')
  const [df] = await Promise.all([p.waitForResponse(r => r.url().includes(`/employees/${E.sal}/day-declarations`) && r.request().method() === 'POST'), p.locator('[data-test="tracking-declare-save"]').click()])
  note('5. déclaration pour Sal (par le propriétaire)', [df.status(), (await df.json().catch(() => ({})))?.declarations?.[0]?.declared_by ? 'tracée (declared_by)' : 'non tracée'])
  await p.waitForTimeout(1500)
  // the part-time employee changes mode at a FUTURE date, through the screen (exception, dated, justified)
  await file(p, E.partiel)
  await p.locator('[data-test="tracking-exception"]').click(); await p.waitForTimeout(800)
  await p.locator('[data-test="tracking-exception-policy"] .v-field').click(); await p.waitForTimeout(300)
  await p.locator('.v-overlay--active .v-list-item').filter({ hasText: 'Déclaration' }).first().click(); await p.waitForTimeout(300)
  const from = p.locator('[data-test="tracking-exception-from"] input:not([type="hidden"])').first()
  await from.click(); await from.fill('07/12/2026'); await from.press('Enter'); await p.waitForTimeout(300)
  await p.locator('[data-test="tracking-exception-reason"] input').click(); await p.waitForTimeout(300)
  await p.locator('[data-test="tracking-exception-reason"] input').fill('Passage au travail à domicile à mi-temps (FICTIF)')
  const [fut] = await Promise.all([p.waitForResponse(r => r.url().endsWith('/time-policies/assign')), p.locator('[data-test="tracking-exception-save"]').click()])
  note('6. changement de mode à date future (07/12), par l\'écran', [fut.status(), (await fut.json().catch(() => ({})))?.assignment?.from])
  await file(p, E.partiel)
  note('6b. historique', await txt(p, '[data-test="tracking-history"]'))
  await shot(p, '05-fiche-changement-futur')
  // the contract of the part-time employee is untouched by the mode change
  const amd = await api(p, `/workforce/employees/${E.partiel}/amendments`)
  note('6c. contrat inchangé', amd.body?.situation?.values ? { work_model_key: amd.body.situation.values.work_model_key, time_basis: amd.body.situation.values.time_basis } : amd.status)
  await b.close(); fs.writeFileSync(`${OUT}/c23-owner-log.json`, JSON.stringify({ LOG, errors }, null, 1)); process.exit(0)
}

if (phase === 'employee') {
  // Sal declares his week (desktop), then on a phone
  for (const mobile of [false, true]) {
    const p = await login('salarie@leezr.test', mobile)
    await p.goto(`${BASE}/company/workforce/me`, { waitUntil: 'networkidle' }); await p.waitForTimeout(2500)
    const grid = p.locator('[data-test="my-week-hours"]')
    note(`7${mobile ? 'm' : ''}. Mon espace — grille de la semaine`, await grid.count())
    if (!mobile) {
      // Monday and Wednesday worked, Tuesday = approved leave (not declared), Thursday already declared by the owner
      for (const d of ['2026-11-24', '2026-11-26']) {
        const row = p.locator(`[data-test="my-week-${d}"]`); const cb = row.locator('input[type="checkbox"]')
        if (await cb.isChecked()) await cb.uncheck()
      }
      for (const d of ['2026-11-23', '2026-11-25']) { // a day already declared is corrected by including it again
        const cb = p.locator(`[data-test="my-week-${d}"] input[type="checkbox"]`)
        if (!(await cb.isChecked())) await cb.check()
      }
      note('7a. congé du mardi reflété', await txt(p, '[data-test="my-week-leave-2026-11-24"]'))
      const mon = p.locator('[data-test="my-week-2026-11-23"] input')
      await mon.nth(2).fill('08:30'); await mon.nth(3).fill('17:00'); await mon.nth(4).fill('60')
      const wed = p.locator('[data-test="my-week-2026-11-25"] input')
      await wed.nth(2).fill('09:00'); await wed.nth(3).fill('16:30'); await wed.nth(4).fill('30')
      await p.waitForTimeout(300)
      note('7b. total affiché', await txt(p, '[data-test="my-week-total"]'))
      await grid.scrollIntoViewIfNeeded(); await shot(p, '06-mon-espace-semaine-heures')
      const [res] = await Promise.all([p.waitForResponse(r => r.url().endsWith('/me/day-declarations/week')), p.locator('[data-test="my-week-send"]').click()])
      note('7c. semaine envoyée', [res.status(), ((await res.json().catch(() => ({})))?.declarations || []).map(d => `${d.date} ${d.kind} ${d.worked_minutes ?? ''} ${d.status}`)])
      await p.waitForTimeout(1500)
      note('7d. clock-in refusé en mode déclaration', (await api(p, '/workforce/me/clock-in', 'POST', { channel: 'web' })).status)
    } else {
      await grid.scrollIntoViewIfNeeded().catch(() => {}); await shot(p, '07-mobile-semaine-heures')
      note('7m. débordement horizontal', await overflow(p))
    }
    await p.context().close()
  }
  // Lucie (forfait jours), on a phone : declares her day, sees her counter
  const l = await login(LUCIE, true)
  await l.goto(`${BASE}/company/workforce/me`, { waitUntil: 'networkidle' }); await l.waitForTimeout(2500)
  const r = await api(l, '/workforce/me/day-declarations/week', 'POST', { days: [{ date: '2026-11-23', kind: 'worked' }, { date: '2026-11-24', kind: 'worked' }, { date: '2026-11-25', kind: 'half_am' }] })
  note('8. Lucie — jours déclarés (lun., mar., demi-journée mer.)', [r.status, (r.body?.declarations || []).map(d => `${d.date} ${d.kind}`)])
  await l.locator('[data-test="my-day-worked"]').click(); await l.waitForTimeout(1500) // today, through the screen
  await l.reload({ waitUntil: 'networkidle' }); await l.waitForTimeout(2500)
  note('8b. compteur du forfait (mobile)', await txt(l, '[data-test="my-forfait-counter"]'))
  note('8c. pas d\'heures demandées', await l.locator('[data-test="my-week-hours"]').count())
  await l.locator('[data-test="my-time-mode-b"]').scrollIntoViewIfNeeded().catch(() => {}); await shot(l, '08-mobile-forfait-jours')
  note('8d. débordement horizontal', await overflow(l))
  note('8e. pointage refusé (forfait en déclaration)', (await api(l, '/workforce/me/clock-in', 'POST', { channel: 'mobile' })).status)
  await b.close(); fs.writeFileSync(`${OUT}/c23-employee-log.json`, JSON.stringify({ LOG, errors }, null, 1)); process.exit(0)
}

if (phase === 'manager') {
  const p = await login('manager@leezr.test')
  await p.goto(`${BASE}/company/workforce/requests`, { waitUntil: 'networkidle' }); await p.waitForTimeout(2500)
  const items = await api(p, '/workforce/requests')
  const decl = (items.body?.items || []).filter(i => i.type === 'day_declaration')
  note('9. demandes — déclarations à valider (périmètre équipe)', decl.map(i => `${i.employee?.name} ${i.summary?.date ?? ''}`))
  await shot(p, '09-manager-demandes')
  const first = p.locator('[data-test^="request-"]').filter({ hasText: /Sal|Lucie/ }).first()
  const approveBtn = p.locator('[data-test^="request-approve-day_declaration-"]').first()
  if (await approveBtn.count()) {
    const [res] = await Promise.all([p.waitForResponse(r => r.url().includes('/decide')), approveBtn.click()])
    note('9b. validation (écran)', res.status()); await p.waitForTimeout(1500)
  }
  await file(p, E.sal)
  note('10. droits du manager sur la fiche de Sal', await txt(p, '[data-test="tracking-rights"]'))
  note('10b. « déclarer pour » proposé ?', await p.locator('[data-test="tracking-declare-for"]').count())
  await shot(p, '10-manager-fiche-droits')
  note('10c. déclarer pour Sal par l\'API sans time_manage', (await api(p, `/workforce/employees/${E.sal}/day-declarations`, 'POST', { days: [{ date: '2026-11-23', kind: 'rest' }] })).status)
  note('10d. fiche hors périmètre (RH 1219)', (await api(p, `/workforce/employees/${E.rh}/tracking`)).status)
  await p.context().close()
  // mobile manager
  const m = await login('manager@leezr.test', true)
  await file(m, E.ops)
  note('11. manager mobile — fiche forfait', (await panel(m)).slice(0, 400))
  await shot(m, '11-manager-mobile-fiche-forfait')
  note('11b. débordement horizontal', await overflow(m))
  await b.close(); fs.writeFileSync(`${OUT}/c23-manager-log.json`, JSON.stringify({ LOG, errors }, null, 1)); process.exit(0)
}

if (phase === 'hr') {
  // timesheets and the C3 day for each mode, and the payroll preparation — the same company, no conflict
  const p = await login('owner@leezr.test')
  const out = {}
  for (const [k, id] of Object.entries({ livreur: E.livreur, rh: E.rh, ops: E.ops, sal: E.sal })) {
    const g = await api(p, '/workforce/timesheets', 'POST', { employee_id: id, period_start: '2026-11-23', period_end: '2026-11-29' })
    const t = g.body || {}
    const lines = (await api(p, `/workforce/timesheets/${t.id}`)).body?.lines || (await api(p, `/workforce/timesheets/${t.id}`)).body?.data?.lines || []
    out[k] = { status: g.status, counting: t.counting, worked_minutes: t.total_worked_minutes, worked_days: t.total_worked_days, overtime: t.total_overtime_minutes,
      anomalies: lines.flatMap(l => (l.anomalies || []).map(a => `${String(l.date).slice(0, 10)} ${a.type}`)) }
  }
  note('12. feuilles de temps (semaine du 23)', out)
  await p.goto(`${BASE}/company/workforce/time/timesheets`, { waitUntil: 'networkidle' }); await p.waitForTimeout(2500)
  await shot(p, '12-feuilles-de-temps')
  for (const [k, id] of Object.entries({ sal: E.sal, ops: E.ops, livreur: E.livreur })) {
    const d = await api(p, `/workforce/employees/${id}/workday?date=2026-11-24`)
    note(`13. journée C3 du 24 — ${k}`, { mode: d.body?.tracking?.mode, totals: d.body?.totals, kinds: [...new Set((d.body?.segments || []).map(s => s.kind))] })
  }
  // payroll preparation of the recipe week (clone only) : lock the four timesheets, prepare, read the lines
  const list = (await api(p, '/workforce/timesheets?per_page=100')).body?.data || []
  for (const id of Object.values({ livreur: E.livreur, rh: E.rh, ops: E.ops, sal: E.sal })) {
    const ts = list.find(t => t.employee_id === id && String(t.period_start).slice(0, 10) === '2026-11-23')
    if (!ts) continue
    for (const step of ['submit', 'approve', 'lock']) await api(p, `/workforce/timesheets/${ts.id}/${step}`, 'POST', step === 'approve' ? { note: 'Recette C2.3 (FICTIF)' } : {})
  }
  const existing = ((await api(p, '/workforce/payroll')).body?.data || []).find(r => String(r.period_start).slice(0, 10) === '2026-11-23')
  const run = existing ? { status: 'existing', body: existing } : await api(p, '/workforce/payroll', 'POST', { period_start: '2026-11-23', period_end: '2026-11-29' })
  const runId = run.body?.id ?? run.body?.run?.id ?? run.body?.data?.id
  const comp = await api(p, `/workforce/payroll/${runId}/${existing ? 'recompute' : 'compute'}`, 'POST', {})
  const detail = (await api(p, `/workforce/payroll/${runId}`)).body
  const lines = (await api(p, `/workforce/payroll/${runId}/lines?per_page=200`)).body?.data || []
  note('15. pré-paie de la semaine (clone)', { create: run.status, compute: comp.status,
    lines: lines.filter(l => [E.livreur, E.rh, E.ops, E.sal].includes(l.employee_id)).map(l => `${l.employee?.name ?? l.employee_id} · ${l.gross_breakdown?.counting} · ${l.gross_breakdown?.counting === 'days' ? l.gross_breakdown?.worked_days + ' j' : l.worked_minutes + ' min'} · HS ${l.total_overtime_minutes}`),
    excluded: (detail?.run?.anomalies || []).filter(a => [E.livreur, E.rh, E.ops, E.sal].includes(a.employee_id)).map(a => `${a.employee_id} ${a.type}`) })
  await p.goto(`${BASE}/company/workforce/payroll/${runId}`, { waitUntil: 'networkidle' }); await p.waitForTimeout(3000)
  await shot(p, '13-pre-paie-modes')
  const pres = await api(p, '/workforce/cockpit')
  note('14. cockpit RH (aujourd\'hui)', ((pres.body?.today) || []).filter(x => [E.sal, E.ops, E.livreur].includes(x.employee_id ?? x.employee?.id)).map(x => `${x.name ?? x.employee?.name} ${x.state}`))
  await b.close(); fs.writeFileSync(`${OUT}/c23-hr-log.json`, JSON.stringify({ LOG, errors }, null, 1)); process.exit(0)
}

if (phase === 'prep') {
  // C2.2.1 review — replacement and swap approval go through the SAME publication controls, in the browser
  const p = await login('owner@leezr.test')
  await p.goto(`${BASE}/company/workforce/planning?date=2026-11-25`, { waitUntil: 'networkidle' }); await p.waitForTimeout(3000)
  const cell = p.locator(`[data-emp="${E.livreur}"][data-date="2026-11-25"]`).first()
  await cell.locator('[data-test="shift-menu"]').first().click(); await p.waitForTimeout(700)
  await p.locator('[data-test="find-replacement"]').click(); await p.waitForTimeout(2000)
  const cand = p.locator('[data-test="replacement-candidate"]').filter({ hasText: 'Import1793246499669' }).first()
  note('16. remplacement — candidat présent', await cand.count())
  await cand.click(); await p.waitForTimeout(400)
  const [rep] = await Promise.all([p.waitForResponse(r => r.url().includes('/replace') && r.request().method() === 'POST'), p.locator('[data-test="confirm-replacement"]').click()])
  const rb = await rep.json().catch(() => ({}))
  note('16b. remplacement refusé par les contrôles du planning', [rep.status(), rb.code ?? null, rb.message, (rb.compliance?.employees?.[0]?.findings || []).map(f => f.message)])
  await p.waitForTimeout(800)
  note('16c. refus affiché dans le volet', (await txt(p, '[data-test="replacement-compliance"]')).slice(0, 400))
  note('16d. aucun remplacement créé', ((await api(p, '/workforce/planning/shifts?employee_id=14&from=2026-11-25&to=2026-11-25')).body?.data || []).length)
  await shot(p, '14-remplacement-refuse-rapport')
  await p.keyboard.press('Escape')

  // swap : Sal gives his Friday shift to Bob, Bob accepts ; the owner approves in « Demandes & validations »
  const s = await login('salarie@leezr.test')
  const mine = (await api(s, '/workforce/me/shifts?from=2026-11-27&to=2026-11-27')).body
  const fri = (mine?.data || mine?.shifts || mine || []).find?.(x => String(x.date).slice(0, 10) === '2026-11-27')
  const prop = await api(s, '/workforce/me/shift-swaps', 'POST', { shift_id: fri?.id, type: 'give', target_employee_id: 3, message: 'Recette C2.2.1 (FICTIF)' })
  note('17. échange proposé (Sal → Bob)', [prop.status, prop.body?.swap?.status ?? prop.body?.message])
  let swapId = prop.body?.swap?.id
  if (swapId) {
    const bob = await login('bob@leezr.test')
    const acc = await api(bob, `/workforce/me/shift-swaps/${swapId}/respond`, 'POST', { accept: true, expected_version: prop.body?.swap?.version ?? 0 })
    note('17b. accepté par Bob', [acc.status, acc.body?.swap?.status ?? acc.body?.message])
  } else { // replay : the swap proposed and accepted by an earlier run
    swapId = ((await api(p, '/workforce/planning/shift-swaps')).body?.swaps || []).find(x => x.status === 'accepted')?.id
    note('17b. échange déjà accepté (rejeu)', swapId)
  }
  await p.goto(`${BASE}/company/workforce/requests`, { waitUntil: 'networkidle' }); await p.waitForTimeout(2500)
  const btn = p.locator(`[data-test="request-approve-shift_swap-${swapId}"]`)
  note('17c. demande visible', await btn.count())
  const [ap] = await Promise.all([p.waitForResponse(r => r.url().includes('/shift-swaps/') && r.url().includes('/decide')), btn.click()])
  const apb = await ap.json().catch(() => ({}))
  note('17d. approbation refusée par les contrôles du planning', [ap.status(), apb.message])
  await p.waitForTimeout(800); await shot(p, '15-echange-refuse')
  note('17e. échange toujours « accepté » (rien appliqué)', (await api(p, '/workforce/planning/shift-swaps')).body?.swaps?.find?.(x => x.id === swapId)?.status)
  await b.close(); fs.writeFileSync(`${OUT}/c23-prep-log.json`, JSON.stringify({ LOG, errors }, null, 1)); process.exit(0)
}

if (phase === 'referential') {
  // the FR essential referential is made incomplete on the CLONE (c23-referential.php) : publication refused, no checkbox ;
  // the Platform sees what is missing and where to complete it
  const p = await login('owner@leezr.test')
  const d = await api(p, '/workforce/planning/shifts', 'POST', { employee_id: E.livreur, date: '2026-12-01', start_at: '2026-12-01 08:00:00', end_at: '2026-12-01 12:00:00', timezone: 'Europe/Paris' })
  await p.goto(`${BASE}/company/workforce/planning?date=2026-12-01`, { waitUntil: 'networkidle' }); await p.waitForTimeout(3000)
  await p.locator('[data-test="publish-week"]').first().click(); await p.waitForTimeout(3000)
  note('18. publication — référentiel incomplet', await txt(p, '[data-test="publish-compliance-status"]'))
  note('18b. détail', (await txt(p, '[data-test="compliance-referential"]')).slice(0, 400))
  note('18c. case de reconnaissance proposée ?', await p.locator('[data-test="publish-ack-check"]').count())
  note('18d. bouton Publier ?', await p.locator('[data-test="publish-confirm"], [data-test="publish-eligible"]').count())
  await shot(p, '16-referentiel-incomplet-bloque')
  const api1 = await api(p, '/workforce/planning/shifts/publish', 'POST', { shift_ids: [d.body?.id], acknowledge_unverifiable: true, compliance_reason: 'Je confirme (essai)' })
  note('18e. API avec reconnaissance + motif', [api1.status, api1.body?.code])
  const g = await b.newContext({ locale: 'fr-FR', viewport: { width: 1600, height: 1000 } }).then(c => c.newPage())
  await g.goto(BASE + '/platform/login', { waitUntil: 'networkidle' })
  await g.fill('input[type="email"]', 'gov-mgr@leezr.com'); await g.fill('input[type="password"]', PW); await g.keyboard.press('Enter')
  await g.waitForURL(u => !u.pathname.endsWith('/login'), { timeout: 20000 }); await g.waitForTimeout(1200)
  await g.goto(`${BASE}/platform/markets/FR`, { waitUntil: 'networkidle' }); await g.waitForTimeout(1500)
  await g.getByRole('tab', { name: /Règles/ }).click(); await g.waitForTimeout(2500)
  note('19. Platform — référentiel essentiel', await txt(g, '[data-test="market-rule-essential"]'))
  await g.locator('[data-test="market-rule-essential"]').scrollIntoViewIfNeeded(); await shot(g, '17-platform-referentiel-essentiel')
  await b.close(); fs.writeFileSync(`${OUT}/c23-referential-log.json`, JSON.stringify({ LOG, errors }, null, 1)); process.exit(0)
}

note('phase inconnue', phase)
await b.close()
