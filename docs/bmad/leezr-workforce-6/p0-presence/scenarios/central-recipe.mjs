// P0 présence — chronological browser recipe of the central scenario, on the MARKED clone served on 127.0.0.1:8842
// with RECIPE_CLOCK_FILE (server clock) ; the browser clock is set to the same instant (Playwright clock).
// Usage : PWFILE=<audit password file> CLOCK=<clock file> OUT=<captures dir> DB=leezr_audit_p0 node central-recipe.mjs
// Bob (bob@leezr.test, employee 3) is planned 09:00–17:00 Paris on 2026-11-25 and does not come ; his manager Alice
// (owner@leezr.test) ; Thomas (employee 1225) is planned too and never comes (unjustified). Writes : clone only.
import { createRequire } from 'node:module'
import fs from 'node:fs'
import { execSync } from 'node:child_process'

const require = createRequire((process.env.LEEZR_ROOT || process.cwd()) + '/package.json')
const { chromium } = require('playwright')
const BASE = 'http://127.0.0.1:8842'
const PW = fs.readFileSync(process.env.PWFILE, 'utf8').trim()
const { CLOCK, OUT, DB } = process.env
const ROOT = (process.env.LEEZR_ROOT || process.cwd())
const env = { ...process.env, APP_ENV: 'local', DB_DATABASE: DB, RECIPE_CLOCK_FILE: CLOCK }
const LOG = []
const note = (stage, what, value) => { LOG.push({ stage, what, value }); console.log(`[${stage}] ${what}: ${typeof value === 'string' ? value : JSON.stringify(value)}`) }
const sql = q => execSync(`mysql --defaults-extra-file=${process.env.CNF} -N ${DB} -e "${q.replace(/"/g, '\\"')}"`).toString().trim()
const setClock = utc => { fs.writeFileSync(CLOCK, utc); execSync('php artisan workforce:detect-presence-incidents --company=1', { cwd: ROOT, env, stdio: 'pipe' }) }
const incidents = () => sql("select employee_id, type, status, coalesce(qualification,'-'), fact_active from workforce_presence_incidents where company_id=1 and local_date='2026-11-25' order by employee_id")
const notif = () => sql("select u.email, n.topic_key, count(*) from notification_events n join users u on u.id=n.recipient_id where n.topic_key like 'workforce.presence%' or (n.topic_key='workforce.request_decided' and n.created_at > '2026-11-24') group by u.email, n.topic_key order by 1,2")

const b = await chromium.launch({ channel: 'chrome', headless: true })
async function session(email, { mobile = false, dark = false, at } = {}) {
  const ctx = await b.newContext({ locale: 'fr-FR', timezoneId: 'Europe/Paris', viewport: mobile ? { width: 390, height: 844 } : { width: 1440, height: 1000 } })
  if (dark) await ctx.addCookies([{ name: '-theme', value: 'dark', url: BASE }])
  const p = await ctx.newPage()
  if (at) await p.clock.install({ time: new Date(at.replace(' ', 'T') + 'Z') })
  await p.goto(BASE + '/login', { waitUntil: 'networkidle' })
  await p.fill('input[type="email"]', email); await p.fill('input[type="password"]', PW); await p.keyboard.press('Enter')
  await p.waitForURL(u => !u.pathname.endsWith('/login'), { timeout: 20000 })

  return { p, ctx }
}
const text = async (p, sel) => (await p.locator(sel).first().innerText().catch(() => '')).replace(/\s+/g, ' ')
const around = (t, name, n = 160) => { const i = t.indexOf(name); return i < 0 ? null : t.slice(i, i + n) }
async function managerViews(stage, at, who = 'owner@leezr.test') {
  const { p, ctx } = await session(who, { at })
  await p.goto(BASE + '/company/workforce/cockpit', { waitUntil: 'networkidle' }); await p.waitForTimeout(2500)
  const rh = await text(p, '[data-test="cockpit-today"]')
  note(stage, 'Vue RH · Bob', around(rh, 'Bob Dupont')); note(stage, 'Vue RH · Thomas', around(rh, 'Thomas Bernard841646'))
  await p.screenshot({ path: `${OUT}/recipe-${stage}-vue-rh.jpg`, type: 'jpeg', quality: 55 })
  await p.goto(BASE + '/company/workforce/time?date=2026-11-25', { waitUntil: 'networkidle' }); await p.waitForTimeout(2500)
  const tm = (await p.locator('main').innerText()).replace(/\s+/g, ' ')
  note(stage, 'Temps · Bob', around(tm, 'Bob Dupont', 140))
  await p.screenshot({ path: `${OUT}/recipe-${stage}-temps.jpg`, type: 'jpeg', quality: 55 })
  await ctx.close()
}
async function employeeView(stage, at, dark = false) {
  const { p, ctx } = await session('bob@leezr.test', { mobile: true, at, dark })
  await p.goto(BASE + '/company/workforce/me', { waitUntil: 'networkidle' }); await p.waitForTimeout(2500)
  note(stage, 'Bob mobile', (await text(p, '[data-test="me-presence-incidents"]')).slice(0, 220) || '(aucune section À régulariser)')
  await p.screenshot({ path: `${OUT}/recipe-${stage}-bob-mobile${dark ? '-dark' : ''}.jpg`, type: 'jpeg', quality: 55 })
  return { p, ctx }
}

// 1. before the shift (08:30 Paris)
setClock('2026-11-25 07:30:00'); note('1-avant', 'incidents', incidents() || '(aucun)'); await managerViews('1-avant', '2026-11-25 07:30:00')
// 2. start, within tolerance (09:05)
setClock('2026-11-25 08:05:00'); note('2-debut', 'incidents', incidents() || '(aucun)'); await managerViews('2-debut', '2026-11-25 08:05:00')
// 3. tolerance passed (09:20) : not arrived, reminder to Bob
setClock('2026-11-25 08:20:00'); note('3-tolerance', 'incidents', incidents()); note('3-tolerance', 'notifications', notif())
await managerViews('3-tolerance', '2026-11-25 08:20:00'); { const { ctx } = await employeeView('3-tolerance', '2026-11-25 08:20:00'); await ctx.close() }
// 4. prolonged lateness (09:35) : manager alerted ; the manager opens the incident from the Vue RH row
setClock('2026-11-25 08:35:00'); note('4-alerte', 'notifications', notif())
{
  const { p, ctx } = await session('owner@leezr.test', { at: '2026-11-25 08:35:00' })
  await p.goto(BASE + '/company/workforce/cockpit', { waitUntil: 'networkidle' }); await p.waitForTimeout(2500)
  const btn = p.locator('[data-test="cockpit-handle-3"]')
  note('4-alerte', 'bouton Traiter sur la ligne de Bob', await btn.count())
  if (await btn.count()) {
    await btn.click(); await p.waitForTimeout(2000)
    note('4-alerte', 'panneau', (await text(p, '[data-test="presence-incident-drawer"]')).slice(0, 400))
    await p.screenshot({ path: `${OUT}/recipe-4-alerte-panneau.jpg`, type: 'jpeg', quality: 55 })
    const ask = p.locator('[data-test="presence-ask"]')
    if (await ask.count()) { await p.locator('[data-test="presence-ask-message"] input').fill('Bonjour Bob, tout va bien ? Merci de pointer ou de nous dire ce qu\'il se passe.'); await ask.click(); await p.waitForTimeout(1500) }
    note('4-alerte', 'statut après demande', await text(p, '[data-test="presence-incident-status"]'))
  }
  await ctx.close()
}
// 5. escalation (11:05) for Thomas, nobody acted
setClock('2026-11-25 10:05:00'); note('5-escalade', 'incidents', incidents()); note('5-escalade', 'notifications', notif())
// replacement offered for Thomas (no approved absence) : from the incident panel to the guided replacement
{
  const { p, ctx } = await session('owner@leezr.test', { at: '2026-11-25 10:05:00' })
  await p.goto(BASE + '/company/workforce/cockpit', { waitUntil: 'networkidle' }); await p.waitForTimeout(2500)
  const h = p.locator('[data-test="cockpit-handle-1225"]')
  if (await h.count()) {
    await h.click(); await p.waitForTimeout(2000)
    const r = p.locator('[data-test="presence-replace"]')
    note('5-escalade', 'bouton Trouver un remplaçant', await r.count())
    if (await r.count()) {
      await r.click(); await p.waitForTimeout(4000)
      note('5-escalade', 'candidats', (await p.locator('[data-test="replacement-candidate"]').allInnerTexts()).map(x => x.replace(/\s+/g, ' ')).slice(0, 4))
      await p.screenshot({ path: `${OUT}/recipe-5-remplacement.jpg`, type: 'jpeg', quality: 55 })
    }
  }
  await p.goto(BASE + '/company/workforce/planning?date=2026-11-25', { waitUntil: 'networkidle' }); await p.waitForTimeout(3000)
  note('5-escalade', 'couverture', (await p.locator('[data-test="coverage-observed"]').allInnerTexts()).join(' | ') || '(vue semaine : infobulle)')
  await ctx.close()
}
// 6. end of shift without punch (17:05) : presumed absence
setClock('2026-11-25 16:05:00'); note('6-fin', 'incidents', incidents()); note('6-fin', 'notifications', notif()); await managerViews('6-fin', '2026-11-25 16:05:00')
// 7. Bob justifies a forgotten punch from his phone (dark theme)
{
  const { p, ctx } = await employeeView('7-justif', '2026-11-25 16:30:00', true)
  const j = p.locator('[data-test^="me-incident-justify-"]').first()
  note('7-justif', 'bouton Justifier', await j.count())
  if (await j.count()) {
    await j.click(); await p.waitForTimeout(1000)
    await p.locator('[data-test="me-justify-in"] input').fill('2026-11-25T09:02'); await p.locator('[data-test="me-justify-out"] input').fill('2026-11-25T17:00')
    await p.locator('[data-test="me-justify-text"] textarea').fill('La badgeuse du quai ne fonctionnait pas, j\'étais bien là (chef de quai témoin).')
    await p.screenshot({ path: `${OUT}/recipe-7-justif-form-dark.jpg`, type: 'jpeg', quality: 55 })
    await p.locator('[data-test="me-justify-send"]').click(); await p.waitForTimeout(2000)
    note('7-justif', 'portail après envoi', (await text(p, '[data-test="me-presence-incidents"]')).slice(0, 260))
    await p.screenshot({ path: `${OUT}/recipe-7-justif-sent-dark.jpg`, type: 'jpeg', quality: 55 })
  }
  await ctx.close()
}
note('7-justif', 'incidents', incidents()); note('7-justif', 'notifications', notif())
// 8. Alice decides from « Demandes & validations » : forgotten punch regularised (the punch is recorded with the reason)
{
  const { p, ctx } = await session('owner@leezr.test', { at: '2026-11-25 16:45:00' })
  await p.goto(BASE + '/company/workforce/requests', { waitUntil: 'networkidle' }); await p.waitForTimeout(2500)
  note('8-decision', 'boîte de travail', (await text(p, '[data-test="requests-list"]')).slice(0, 300))
  await p.screenshot({ path: `${OUT}/recipe-8-demandes.jpg`, type: 'jpeg', quality: 55 })
  const id = sql("select id from workforce_presence_incidents where company_id=1 and employee_id=3 and local_date='2026-11-25'")
  await p.locator(`[data-test="request-handle-presence-${id}"]`).first().click(); await p.waitForTimeout(2000)
  await p.locator('[data-test="presence-qualification"]').click(); await p.locator('.v-overlay--active .v-list-item').filter({ hasText: 'Oubli de pointage' }).first().click()
  await p.waitForTimeout(500)
  await p.locator('[data-test="presence-reason"] textarea').fill('Panne de badgeuse confirmée par le chef de quai.')
  await p.screenshot({ path: `${OUT}/recipe-8-decision-form.jpg`, type: 'jpeg', quality: 55 })
  await p.locator('[data-test="presence-decide"]').click(); await p.waitForTimeout(2500)
  note('8-decision', 'panneau après décision', (await text(p, '[data-test="presence-incident-drawer"]')).slice(0, 500))
  await p.screenshot({ path: `${OUT}/recipe-8-decision-done.jpg`, type: 'jpeg', quality: 55 })
  await ctx.close()
}
note('8-decision', 'incidents', incidents()); note('8-decision', 'pointage enregistré', sql("select clock_in, clock_out, source, json_unquote(json_extract(metadata,'$.reason')) from workforce_time_entries where employee_id=3 and date='2026-11-25'"))
{ const { ctx } = await employeeView('8-decision', '2026-11-25 17:00:00'); await ctx.close() }
// 9. next day : timesheets — Thomas refused (day to qualify), then qualified unjustified by the owner, then approved
setClock('2026-11-26 08:00:00')
{
  const { p, ctx } = await session('owner@leezr.test', { at: '2026-11-26 08:00:00' })
  const api = (url, method = 'GET', body) => p.evaluate(async ([u, m, bd]) => {
    const x = document.cookie.split('; ').find(c => c.startsWith('XSRF-TOKEN='))?.split('=')[1]
    const r = await fetch('/api' + u, { method: m, credentials: 'include', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-Company-Id': '1', ...(x ? { 'X-XSRF-TOKEN': decodeURIComponent(x) } : {}) }, body: bd ? JSON.stringify(bd) : undefined })
    return { status: r.status, body: await r.json().catch(() => null) }
  }, [url, method, body])
  const sheets = {}
  for (const e of [3, 1225]) {
    const g = await api('/workforce/timesheets', 'POST', { employee_id: e, period_start: '2026-11-25', period_end: '2026-11-26' })
    sheets[e] = g.body?.id || g.body?.period?.id
    note('9-feuilles', `génération ${e}`, g.status)
    note('9-feuilles', `soumission ${e}`, (await api(`/workforce/timesheets/${sheets[e]}/submit`, 'POST', {})).status)
  }
  const refused = await api(`/workforce/timesheets/${sheets[1225]}/approve`, 'POST', { approval_note: 'ok' })
  note('9-feuilles', 'approbation Thomas (non qualifié)', [refused.status, refused.body?.message])
  await p.goto(BASE + `/company/workforce/time/${sheets[1225]}`, { waitUntil: 'networkidle' }); await p.waitForTimeout(2500)
  note('9-feuilles', 'bandeau feuille Thomas', (await text(p, '[data-test="ts-presence-to-qualify"]')).slice(0, 300))
  await p.screenshot({ path: `${OUT}/recipe-9-feuille-bloquee.jpg`, type: 'jpeg', quality: 55, fullPage: true })
  await p.locator('[data-test^="ts-presence-open-"]').first().click(); await p.waitForTimeout(2000)
  await p.locator('[data-test="presence-qualification"]').click(); await p.locator('.v-overlay--active .v-list-item').filter({ hasText: 'Absence injustifiée' }).first().click()
  await p.locator('[data-test="presence-reason"] textarea').fill('Aucune nouvelle malgré la demande de justification et deux appels.')
  await p.locator('[data-test="presence-decide"]').click(); await p.waitForTimeout(2500)
  await p.screenshot({ path: `${OUT}/recipe-9-qualification.jpg`, type: 'jpeg', quality: 55 })
  for (const e of [1225, 3]) note('9-feuilles', `approbation ${e} après qualification`, (await api(`/workforce/timesheets/${sheets[e]}/approve`, 'POST', { approval_note: 'ok' })).status)
  note('9-feuilles', 'lignes du 25', sql("select p.employee_id, l.planned_minutes, l.worked_minutes from workforce_timesheet_lines l join workforce_timesheet_periods p on p.id=l.timesheet_period_id where p.id in (" + sheets[3] + ',' + sheets[1225] + ") and l.date like '2026-11-25%'"))
  // 10. reporting and payroll preparation
  await p.goto(BASE + '/company/workforce/communications', { waitUntil: 'networkidle' }); await p.waitForTimeout(1500)
  const tab = p.getByRole('tab', { name: /Reporting/ }); if (await tab.count()) { await tab.first().click(); await p.waitForTimeout(2500) }
  const rep = (await p.locator('main').innerText()).replace(/\s+/g, ' ')
  note('10-aval', 'reporting', ['Retards constatés', 'Absences injustifiées', 'Absences justifiées', 'Journées à qualifier'].map(k => around(rep, k, 60)))
  await p.screenshot({ path: `${OUT}/recipe-10-reporting.jpg`, type: 'jpeg', quality: 55, fullPage: true })
  note('10-aval', 'paie : synthèse Thomas', (await api('/workforce/planning/presence-incidents?status=closed&from=2026-11-25&to=2026-11-25')).body?.incidents?.map(i => [i.employee.name, i.type_label, i.qualification_label]))
  await ctx.close()
}
note('10-aval', 'notifications (bilan)', notif())
fs.writeFileSync(`${OUT}/../recipe-log.json`, JSON.stringify(LOG, null, 1))
await b.close()
