// C2.2.1 (ADR-907) — browser recipe on the MARKED clone leezr_audit_c221b (127.0.0.1:8842). FICTITIOUS data (c221-fixture.php).
// Transport company : livreur 1218 (personnel roulant), RH 1219 (horaire), exploitation 1220 (forfait jours), temps partiel 16,
// dépôt 14 (établissement de La Réunion). Every publication goes through the real screen or the real API.
//   PWFILE=… OUT=… FIX="$(cat fixture.json)" node c221-recipe.mjs <phase>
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
const p = await login(phase === 'shared') // the shared-rest case is published from a phone (⋮ → Publier)
const dlgText = async () => (await txt(p, '[data-test="publish-dialog"]')).slice(0, 1400)
const shiftStatus = async (emp, from, to) => (await draftsOf(p, emp, from, to)).map(s => `${String(s.date).slice(0, 10)} ${s.status}`)

if (phase === 'twelve') {
  // 1. Cass. soc. 13 Nov 2025 n° 24-10.733 : 12 consecutive days with a rest in each civil week — created on the normal path
  const days = Array.from({ length: 12 }, (_, k) => new Date(Date.UTC(2027, 3, 6 + k)).toISOString().slice(0, 10))
  // created on the normal path (Monday 12 is refused there by the COVERAGE check, so it is an import : c221-fixture.php)
  const have = await draftsOf(p, E.livreur, days[0], days[11])
  for (const d of days) {
    if (have.some(s => String(s.date).slice(0, 10) === d)) continue
    const r = await create(p, E.livreur, d, '08:00', '14:00'); if (r.status !== 201) note(`création ${d}`, [r.status, r.body?.message])
  }
  const ids = (await draftsOf(p, E.livreur, days[0], days[11])).filter(s => s.status === 'draft').map(s => s.id)
  const pub = await api(p, '/workforce/planning/shifts/publish', 'POST', { shift_ids: ids })
  note('1a. 12 jours (mar. 6 → sam. 17 avril) publiés par l\'API', { status: pub.status, code: pub.body?.code ?? null })
  const thirteen = await create(p, E.livreur, '2027-04-18', '08:00', '14:00')
  note('1b. 13e jour (dim. 18) créé : alerte anticipée', { status: thirteen.status, compliance: thirteen.body?.compliance?.status, findings: (thirteen.body?.compliance?.findings || []).map(f => `${f.severity} · ${f.message}`) })
  const b13 = await api(p, `/workforce/planning/compliance?from=2027-04-12&to=2027-04-18&employee_ids[]=${E.livreur}`)
  note('1c. semaine du 12 avec le 13e jour', { checks: b13.body?.employees?.[0]?.checks, findings: (b13.body?.employees?.[0]?.findings || []).map(f => `${f.severity} · ${f.message}`) })
  await week(p, '2027-04-18')
  await p.locator('[data-test="plan-compliance-open"]').click(); await p.waitForTimeout(900)
  note('1d. détail de la semaine (écran)', (await txt(p, '[data-test="compliance-board-dialog"]')).slice(0, 1200))
  await shot(p, '01-treizieme-jour-repos-hebdomadaire'); await p.keyboard.press('Escape')
}

if (phase === 'shared') {
  // 1bis. one rest serving two weeks : week 1 then week 2 (Tue → Sat) published, then Sunday alone from the phone
  const w1 = await api(p, '/workforce/planning/shifts/publish', 'POST', { shift_ids: FIX.shared_w1 })
  const w2 = await api(p, '/workforce/planning/shifts/publish', 'POST', { shift_ids: FIX.shared_w2 })
  note('semaines 1 et 2 (mar.–sam.) publiées', [w1.status, w2.status])
  await week(p, '2027-05-16')
  await p.locator('[data-test="mobile-day-2027-05-16"]').click(); await p.waitForTimeout(1200)
  const menus = p.locator('[data-test="mobile-shift-menu-draft"]')
  let k = 0
  for (; k < await menus.count(); k++) {
    const card = await menus.nth(k).evaluate(el => (el.closest('.v-card, .v-list-item, [class*="shift"]')?.parentElement?.innerText || ''))
    if (card.includes('Thomas Bernard')) break
  }
  note('carte du dimanche (RH)', k < await menus.count() ? 'trouvée' : 'absente')
  await menus.nth(k).click(); await p.waitForTimeout(700)
  await p.locator('.v-overlay--active').getByText('Publier', { exact: true }).first().click(); await p.waitForTimeout(3000)
  note('2a. dialogue (dimanche seul) : statut', await txt(p, '[data-test="publish-compliance-status"]'))
  note('2b. reconnaissance demandée', await txt(p, '[data-test="publish-ack"]'))
  note('2c. bouton Publier désactivé avant reconnaissance', await p.locator('[data-test="publish-confirm"]').isDisabled())
  await shot(p, '02-mobile-repos-partage-reconnaissance')
  note('mobile débordement', await p.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1))
  await p.locator('[data-test="publish-ack-check"] input').check()
  await p.locator('[data-test="publish-compliance-reason"] textarea').first().fill('Rotation RH validée ; question du repos partagé transmise au juriste (recette FICTIVE)')
  await p.waitForTimeout(300)
  const [res] = await Promise.all([p.waitForResponse(r => r.url().endsWith('/workforce/planning/shifts/publish') && r.request().method() === 'POST', { timeout: 20000 }),
    p.locator('[data-test="publish-confirm"]').click()])
  note('2d. publication avec reconnaissance explicite', res.status())
  await shot(p, '03-mobile-publie-non-verifie')
}

if (phase === 'days') {
  // 2. worked days per week, distinct from the weekly rest ; then the night reading
  await week(p, '2027-05-17')
  await p.locator('[data-test="plan-compliance-open"]').click(); await p.waitForTimeout(900)
  note('3a. 7 dates, repos de 44 h dans la semaine (règle FICTIVE 6 jours, à revoir)', (await txt(p, '[data-test="compliance-board-dialog"]')).slice(0, 1400))
  await shot(p, '04-sept-jours-repos-respecte'); await p.keyboard.press('Escape')
  const b = await api(p, `/workforce/planning/compliance?from=2027-05-17&to=2027-05-23&employee_ids[]=${E.partiel}`)
  const e = b.body?.employees?.[0]
  note('3b. contrôles', e?.checks)
  const n = await api(p, `/workforce/planning/compliance?from=2027-05-24&to=2027-05-30&employee_ids[]=${E.partiel}`)
  const u = (n.body?.employees?.[0]?.unverifiable || []).filter(x => x.cause === 'interpretation')
  note('3c. nuit du samedi au dimanche : lecture à confirmer', u.map(x => `${x.critical ? 'essentiel · ' : ''}${x.message}`))
  await week(p, '2027-05-30')
  await p.locator('[data-test="plan-compliance-open"]').click(); await p.waitForTimeout(900)
  await shot(p, '05-nuit-septieme-jour-calendaire'); await p.keyboard.press('Escape')
}

if (phase === 'selective') {
  // 4. selective publication : what will be published, what stays a draft and why ; the server recomputes
  const all = Object.values(FIX.selective)
  const stale = await api(p, '/workforce/planning/shifts/publish', 'POST', { shift_ids: all, expected_shift_ids: [FIX.selective.mon_ok, FIX.selective.wed_after_9h] })
  note('4a. liste périmée envoyée par l\'API', { status: stale.status, code: stale.body?.code, plan: stale.body?.plan?.publish })
  await week(p, '2027-06-07')
  await p.locator('[data-test="publish-week"]').first().click(); await p.waitForTimeout(3500)
  note('4b. statut', await txt(p, '[data-test="publish-compliance-status"]'))
  note('4c. plan', await txt(p, '[data-test="publish-plan"]'))
  note('4d. bouton', await txt(p, '[data-test="publish-eligible"]'))
  await shot(p, '06-publication-selective')
  const [res] = await Promise.all([p.waitForResponse(r => r.url().endsWith('/workforce/planning/shifts/publish') && r.request().method() === 'POST', { timeout: 20000 }),
    p.locator('[data-test="publish-eligible"]').click()])
  note('4e. publication des créneaux publiables', res.status()); await p.waitForTimeout(2000)
  note('4f. état après', await shiftStatus(E.livreur, '2027-06-07', '2027-06-11'))
  await shot(p, '07-apres-publication-selective')
}

if (phase === 'convention') {
  // 5. the 12 h provision for the personnel roulant is identified, not validated : not applied, said
  await week(p, '2027-06-14')
  await p.locator('[data-test="publish-week"]').first().click(); await p.waitForTimeout(3000)
  note('5a. statut', await txt(p, '[data-test="publish-compliance-status"]'))
  const report = await txt(p, '[data-test="publish-dialog"] [data-test="compliance-report"]')
  const panel = p.locator('[data-test="publish-dialog"] .v-expansion-panel-title').first()
  if (await panel.count()) { await panel.click(); await p.waitForTimeout(500) }
  note('5b. rapport', (await txt(p, '[data-test="publish-dialog"] [data-test="compliance-report"]')).slice(0, 1400) || report)
  await shot(p, '08-convention-non-validee-non-appliquee')
  const [res] = await Promise.all([p.waitForResponse(r => r.url().endsWith('/workforce/planning/shifts/publish') && r.request().method() === 'POST', { timeout: 20000 }),
    p.locator('[data-test="publish-confirm"]').click()])
  note('5c. publication', res.status()); await p.waitForTimeout(1500)
  const s = (await draftsOf(p, E.livreur, '2027-06-14', '2027-06-15'))
  note('5d. statut enregistré', s.map(x => `${String(x.date).slice(0, 10)} ${x.status} ${x.metadata?.compliance?.status ?? ''}`))
}

note('erreurs JS / serveur', errors)
fs.writeFileSync(`${OUT}/c221-${phase}-log.json`, JSON.stringify(LOG, null, 1))
await b.close()
