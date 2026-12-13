// C2.2 (ADR-907) — browser recipe on the MARKED clone leezr_audit_c21 (127.0.0.1:8842). FICTITIOUS data (c22-fixture.php).
// Transport company : livreur 1218 (personnel roulant), RH 1219 (horaire), exploitation 1220 (forfait jours), temps partiel 16,
// dépôt 14 (établissement de La Réunion). Every publication goes through the real screen or the real API.
//   PWFILE=… OUT=… FIX='{"rest_rh":[…],"zones_depot":[…],"dst_livreur":[…]}' node c22-recipe.mjs <phase>
import { createRequire } from 'node:module'
import fs from 'node:fs'
const require = createRequire((process.env.LEEZR_ROOT || process.cwd()) + '/package.json')
const { chromium } = require('playwright')
const BASE = 'http://127.0.0.1:8842'
const PW = fs.readFileSync(process.env.PWFILE, 'utf8').trim()
const { OUT } = process.env
const FIX = JSON.parse(process.env.FIX || '{}')
const E = { livreur: 1218, rh: 1219, exploitation: 1220, partiel: 16, depot: 14 }
const LOG = []
const errors = []
const note = (k, v) => { LOG.push({ k, v }); console.log(`[${k}] ${typeof v === 'string' ? v : JSON.stringify(v)}`) }
const b = await chromium.launch({ channel: 'chrome', headless: true })
async function login(mobile = false) {
  const ctx = await b.newContext({ locale: 'fr-FR', timezoneId: 'Europe/Paris', viewport: mobile ? { width: 390, height: 844 } : { width: 1600, height: 1000 },
    ...(mobile ? { isMobile: true, hasTouch: true } : {}) })
  const p = await ctx.newPage()
  p.on('pageerror', e => errors.push(`js ${e.message}`))
  p.on('response', r => { const u = r.url(); if (u.includes('/api/') && r.status() >= 500) errors.push(`${r.status()} ${new URL(u).pathname}`) })
  await p.goto(BASE + '/login', { waitUntil: 'networkidle' })
  await p.fill('input[type="email"]', 'owner@leezr.test'); await p.fill('input[type="password"]', PW); await p.keyboard.press('Enter')
  await p.waitForURL(u => !u.pathname.endsWith('/login'), { timeout: 20000 }); await p.waitForTimeout(1000)

  return p
}
const api = (p, url, method = 'GET', body) => p.evaluate(async ([u, m, bd]) => {
  const x = document.cookie.split('; ').find(c => c.startsWith('XSRF-TOKEN='))?.split('=')[1]
  const cid = document.cookie.split('; ').find(c => c.startsWith('currentCompanyId='))?.split('=')[1]
  const r = await fetch('/api' + u, { method: m, credentials: 'include', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-Locale': 'fr', ...(cid ? { 'X-Company-Id': decodeURIComponent(cid) } : {}), ...(x ? { 'X-XSRF-TOKEN': decodeURIComponent(x) } : {}) }, body: bd ? JSON.stringify(bd) : undefined })
  return { status: r.status, body: await r.json().catch(() => null) }
}, [url, method, body])
const txt = async (p, sel) => (await p.locator(sel).first().innerText().catch(() => '')).replace(/\s+/g, ' ').trim()
const shot = (p, n) => p.screenshot({ path: `${OUT}/${n}.jpg`, type: 'jpeg', quality: 60 })
const week = async (p, d) => { await p.goto(`${BASE}/company/workforce/planning?date=${d}`, { waitUntil: 'networkidle' }); await p.waitForTimeout(2200) }
const draftsOf = async (p, emp, from, to) => ((await api(p, `/workforce/planning/shifts?employee_id=${emp}&from=${from}&to=${to}&per_page=100`)).body?.data || [])
const create = (p, emp, date, from, to, tz = 'Europe/Paris', endDate = null) => api(p, '/workforce/planning/shifts', 'POST',
  { employee_id: emp, date, start_at: `${date} ${from}:00`, end_at: `${endDate ?? date} ${to}:00`, timezone: tz })
const brief = r => (r.body?.compliance?.employees || r.body?.employees || []).map(e => ({ name: e.name, status: e.status,
  findings: e.findings.filter(f => f.in_batch).map(f => `${f.severity} · ${f.message} · ${f.rule.origin}${f.rule.reference ? ' · ' + f.rule.reference : ''} · ${f.rule.review_status ?? ''}`),
  unverifiable: e.unverifiable.map(u => u.message) }))
/** Publish the visible week through the real dialog ; returns the dialog's text and whether « Publier » is offered. */
async function publishDialog(p, tag, { confirm = false, reason = null } = {}) {
  await p.locator('[data-test="publish-week"]').first().click(); await p.waitForTimeout(2500)
  const dlg = '[data-test="publish-dialog"]'
  const status = await txt(p, '[data-test="publish-compliance-status"]')
  const report = await txt(p, `${dlg} [data-test="compliance-report"]`)
  const canPublish = await p.locator('[data-test="publish-confirm"]').count() > 0
  await shot(p, tag)
  note(`${tag} — dialogue`, { status, canPublish, report: report.slice(0, 900) })
  if (reason) await p.locator('[data-test="publish-compliance-reason"] textarea').first().fill(reason)
  if (confirm && canPublish) {
    const [res] = await Promise.all([p.waitForResponse(r => r.url().endsWith('/workforce/planning/shifts/publish') && r.request().method() === 'POST', { timeout: 20000 }),
      p.locator('[data-test="publish-confirm"]').click()])
    note(`${tag} — publication`, res.status()); await p.waitForTimeout(1500)
  } else {
    await p.keyboard.press('Escape'); await p.waitForTimeout(500)
  }
}

const phase = process.argv[2]
const p = await login(phase === 'mobile')

if (phase === 'week7') {
  // 1. seven days in ONE reference week, created through the planning screen (cell → form)
  const days = ['2027-01-04', '2027-01-05', '2027-01-06', '2027-01-07', '2027-01-08', '2027-01-09', '2027-01-10']
  await week(p, days[0])
  const have = new Set((await draftsOf(p, E.livreur, days[0], days[6])).map(s => String(s.date).slice(0, 10)))
  const created = []
  for (const d of days) {
    if (have.has(d)) { created.push({ d, status: 'existing' }); continue }
    if (!(await p.locator(`[data-emp="${E.livreur}"][data-date="${d}"]`).count())) await week(p, d)
    await p.locator(`[data-emp="${E.livreur}"][data-date="${d}"]`).first().click(); await p.waitForTimeout(700)
    await p.locator('[data-test="quickpick-advanced"]').click(); await p.waitForTimeout(900)
    await p.locator('[data-test="shift-start"] input').fill('08:00'); await p.locator('[data-test="shift-end"] input').fill('14:00'); await p.waitForTimeout(300)
    const [res] = await Promise.all([p.waitForResponse(r => /\/api\/workforce\/planning\/shifts$/.test(r.url()) && r.request().method() === 'POST', { timeout: 20000 }),
      p.locator('[data-test="shift-submit"]').click()])
    const body = await res.json().catch(() => ({}))
    created.push({ d, status: res.status(), alert: body.compliance ? `${body.compliance.status} ${(body.compliance.findings || []).map(f => f.check).join(',')}` : null })
    await p.waitForTimeout(900)
  }
  note('1. création 7 jours (écran) — réponse : alertes anticipées', created)
  await week(p, days[0])
  note('barre de conformité de la semaine', await txt(p, '[data-test="plan-compliance-bar"]'))
  await p.locator('[data-test="plan-compliance-bar"]').scrollIntoViewIfNeeded(); await shot(p, '01-barre-conformite')
  await p.locator('[data-test="plan-compliance-open"]').click(); await p.waitForTimeout(800)
  note('détail de la semaine (brouillons)', (await txt(p, '[data-test="compliance-board-dialog"]')).slice(0, 900))
  await shot(p, '02-detail-semaine'); await p.keyboard.press('Escape'); await p.waitForTimeout(400)
  await publishDialog(p, '03-publication-7-jours-bloquee')
  // 8. publication attempted directly through the API, then with a « confirmation »
  const ids = (await draftsOf(p, E.livreur, days[0], days[6])).filter(s => s.status === 'draft').map(s => s.id)
  const direct = await api(p, '/workforce/planning/shifts/publish', 'POST', { shift_ids: ids })
  note('8. API : publication directe', [direct.status, direct.body?.code, brief(direct)])
  const forced = await api(p, '/workforce/planning/shifts/publish', 'POST', { shift_ids: ids, compliance_reason: 'Je confirme, urgence client' })
  note('8. API : publication avec « confirmation »', [forced.status, forced.body?.code])
  const preview = await api(p, '/workforce/planning/shifts/publish/preview', 'POST', { shift_ids: ids })
  note('8. aperçu = décision serveur', JSON.stringify(brief(preview)) === JSON.stringify(brief(direct)))
  note('publiés après tentatives', (await draftsOf(p, E.livreur, days[0], days[6])).filter(s => s.status === 'published').length)
}

if (phase === 'series8') {
  // 2. eight consecutive days across two reference weeks (Wed 13 → Wed 20 January)
  const days = ['2027-01-13', '2027-01-14', '2027-01-15', '2027-01-16', '2027-01-17', '2027-01-18', '2027-01-19', '2027-01-20']
  const have = new Set((await draftsOf(p, E.rh, days[0], days[7])).map(s => String(s.date).slice(0, 10)))
  for (const d of days) if (!have.has(d)) await create(p, E.rh, d, '08:00', '14:00')
  // the company's displayed week does not start on Monday : the 8 days are published as ONE batch through the API (same server path)
  const ids = (await draftsOf(p, E.rh, days[0], days[7])).filter(s => s.status === 'draft').map(s => s.id)
  if (ids.length) {
    note('2. aperçu de la série', brief(await api(p, '/workforce/planning/shifts/publish/preview', 'POST', { shift_ids: ids })))
    note('2. publication de la série (API)', (await api(p, '/workforce/planning/shifts/publish', 'POST', { shift_ids: ids })).status)
  }
  const board = await api(p, '/workforce/planning/compliance?from=2027-01-11&to=2027-01-24&employee_ids[]=' + E.rh)
  note('2. évaluation de la série (8 jours)', { status: board.body?.employees?.[0]?.status, checks: board.body?.employees?.[0]?.checks, unverifiable: board.body?.employees?.[0]?.unverifiable?.map(u => u.message) })
  note('2. publiés', (await draftsOf(p, E.rh, days[0], days[7])).filter(s => s.status === 'published').length)
}

if (phase === 'rest') {
  // 3. two shifts with insufficient rest : refused at creation (screen), and stopped at publication when imported
  const d1 = '2027-02-02'; const d2 = '2027-02-03'
  if (!(await draftsOf(p, E.exploitation, d1, d1)).length) await create(p, E.exploitation, d1, '14:00', '22:00')
  await week(p, d2)
  await p.locator(`[data-emp="${E.exploitation}"][data-date="${d2}"]`).first().click(); await p.waitForTimeout(700)
  await p.locator('[data-test="quickpick-advanced"]').click(); await p.waitForTimeout(900)
  await p.locator('[data-test="shift-start"] input').fill('07:00'); await p.locator('[data-test="shift-end"] input').fill('12:00'); await p.waitForTimeout(300)
  const [res] = await Promise.all([p.waitForResponse(r => /\/api\/workforce\/planning\/shifts$/.test(r.url()) && r.request().method() === 'POST', { timeout: 20000 }),
    p.locator('[data-test="shift-submit"]').click()])
  await p.waitForTimeout(600)
  note('3. création écran : repos insuffisant', [res.status(), (await res.json().catch(() => ({}))).message, await txt(p, '.v-snackbar__content')])
  await shot(p, '06-creation-repos-refusee')
  await p.keyboard.press('Escape')
  // the imported pair of the HR manager (fixture) : the publication dialog says who, what, when, which rule, what to do
  await week(p, '2027-01-26'); await publishDialog(p, '07-publication-repos-insuffisant')
  // 7. forfait jours : hourly maximums not qualified, said — never « compliant »
  const fj = await api(p, `/workforce/planning/compliance?from=${d1}&to=${d1}&employee_ids[]=${E.exploitation}`)
  note('7. forfait jours (non vérifiable)', fj.body?.employees?.[0]?.unverifiable?.map(u => u.message))
}

if (phase === 'weekrest') {
  // 4. weekly rest insufficient with only six worked days : Sat 23:00 → Mon 05:00 = 30 h of rest
  const plan = [['2027-02-08', '05:00', '09:00'], ['2027-02-09', '09:00', '13:00'], ['2027-02-10', '09:00', '13:00'], ['2027-02-11', '09:00', '13:00'], ['2027-02-12', '09:00', '13:00'], ['2027-02-13', '19:00', '23:00'], ['2027-02-15', '05:00', '09:00']]
  const have = new Set((await draftsOf(p, E.partiel, '2027-02-08', '2027-02-15')).map(s => String(s.date).slice(0, 10)))
  for (const [d, a, z] of plan) if (!have.has(d)) note(`création ${d}`, (await create(p, E.partiel, d, a, z)).status)
  await week(p, '2027-02-08'); await publishDialog(p, '08-repos-hebdomadaire-insuffisant')
  // 6. the FICTITIOUS « personnel roulant » provision : shown for the driver only, never applied (to review)
  const drv = await api(p, '/workforce/planning/compliance?from=2027-01-04&to=2027-01-10&employee_ids[]=' + E.livreur)
  const part = await api(p, '/workforce/planning/compliance?from=2027-02-08&to=2027-02-14&employee_ids[]=' + E.partiel)
  const conv = r => (r.body?.employees?.[0]?.unverifiable || []).filter(u => u.key.startsWith('convention:')).map(u => u.message)
  note('6. disposition « personnel roulant » — livreur', conv(drv))
  note('6. disposition « personnel roulant » — temps partiel', conv(part))
}

if (phase === 'max') {
  // 5. maximum duration exceeded : refused at creation through the screen
  const d = '2027-02-23'
  await week(p, d)
  await p.locator(`[data-emp="${E.livreur}"][data-date="${d}"]`).first().click(); await p.waitForTimeout(700)
  await p.locator('[data-test="quickpick-advanced"]').click(); await p.waitForTimeout(900)
  await p.locator('[data-test="shift-start"] input').fill('07:00'); await p.locator('[data-test="shift-end"] input').fill('18:30'); await p.waitForTimeout(300)
  const [res] = await Promise.all([p.waitForResponse(r => /\/api\/workforce\/planning\/shifts$/.test(r.url()) && r.request().method() === 'POST', { timeout: 20000 }),
    p.locator('[data-test="shift-submit"]').click()])
  await p.waitForTimeout(600)
  note('5. création 11 h 30 (écran)', [res.status(), (await res.json().catch(() => ({}))).message, await txt(p, '.v-snackbar__content')])
  await shot(p, '09-duree-maximale-refusee')
}

if (phase === 'zones') {
  // 9. two zones (La Réunion then Paris) and the spring daylight-saving change, both imported, both measured in real time
  await week(p, '2027-02-16'); await publishDialog(p, '10-deux-fuseaux')
  await week(p, '2027-03-27'); await publishDialog(p, '11-changement-heure')
  const r = await api(p, '/workforce/planning/shifts/publish', 'POST', { shift_ids: FIX.dst_livreur })
  note('9. API changement d\'heure', [r.status, brief(r)])
}

if (phase === 'after') {
  // 10. after publication : a published shift is immutable ; changing who works goes through a replacement, checked again
  const d = '2027-03-03'
  let mine = (await draftsOf(p, E.livreur, d, d))[0]
  if (!mine) mine = (await create(p, E.livreur, d, '07:00', '12:00')).body
  if (mine.status === 'draft') note('publication du créneau du livreur', (await api(p, '/workforce/planning/shifts/publish', 'POST', { shift_ids: [mine.id] })).status)
  let rh = (await draftsOf(p, E.rh, '2027-03-02', '2027-03-02'))[0]
  if (!rh) rh = (await create(p, E.rh, '2027-03-02', '14:00', '22:00')).body
  if (rh.status === 'draft') await api(p, '/workforce/planning/shifts/publish', 'POST', { shift_ids: [rh.id] })
  const put = await api(p, `/workforce/planning/shifts/${mine.id}`, 'PUT', { start_at: `${d} 06:00:00` })
  note('10. modification directe d\'un créneau publié', [put.status, put.body?.message])
  const rep = await api(p, `/workforce/planning/shifts/${mine.id}/replace`, 'POST', { employee_id: E.rh, start_at: `${d} 07:00:00`, end_at: `${d} 12:00:00` })
  note('10. remplacement par la RH (9 h de repos)', [rep.status, rep.body?.code ?? null, rep.body?.message])
  note('10. créneau d\'origine', (await draftsOf(p, E.livreur, d, d)).map(s => `${s.status} ${s.employee_id}`))
}

if (phase === 'mobile') {
  // on a phone the day view publishes shift by shift (⋮ → Publier) : the SAME dialog and server decision
  await week(p, '2027-01-04')
  await p.locator('[data-test="mobile-shift-menu-draft"]').first().click(); await p.waitForTimeout(700)
  await p.locator('.v-overlay--active').getByText('Publier', { exact: true }).first().click(); await p.waitForTimeout(2500)
  await shot(p, '12-mobile-publication')
  note('mobile : statut', await txt(p, '[data-test="publish-compliance-status"]'))
  note('mobile débordement', await p.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1))
}

note('erreurs (5xx / JS)', errors)
fs.writeFileSync(`${OUT}/../c22-${phase}-log.json`, JSON.stringify(LOG, null, 2))
await b.close()
