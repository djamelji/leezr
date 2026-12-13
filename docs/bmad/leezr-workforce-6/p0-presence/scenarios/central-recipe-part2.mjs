// P0 présence — end of the central recipe (after central-recipe.mjs, same clone, clock 2026-11-26 08:00) :
// Bob's forgotten punch could not be recorded because a punch of his was left open since October (existing overlap
// rule, honest refusal). The manager closes that old punch through the EXISTING correction (reason), decides Bob's
// incident in the panel, then the timesheet generated before the regularisation is refused as outdated, rejected,
// reopened, regenerated, submitted and approved with the real hours. Finally : Bob's portal, reporting, payroll data.
import { createRequire } from 'node:module'
import fs from 'node:fs'
import { execSync } from 'node:child_process'

const require = createRequire((process.env.LEEZR_ROOT || process.cwd()) + '/package.json')
const { chromium } = require('playwright')
const BASE = 'http://127.0.0.1:8842'
const PW = fs.readFileSync(process.env.PWFILE, 'utf8').trim()
const { OUT, DB } = process.env
const LOG = JSON.parse(fs.existsSync(`${OUT}/../recipe-log.json`) ? fs.readFileSync(`${OUT}/../recipe-log.json`, 'utf8') : '[]')
const note = (stage, what, value) => { LOG.push({ stage, what, value }); console.log(`[${stage}] ${what}: ${typeof value === 'string' ? value : JSON.stringify(value)}`) }
const sql = q => execSync(`mysql --defaults-extra-file=${process.env.CNF} -N ${DB} -e "${q.replace(/"/g, '\\"')}"`).toString().trim()
const at = '2026-11-26 08:00:00'

const b = await chromium.launch({ channel: 'chrome', headless: true })
async function session(email, mobile = false) {
  const ctx = await b.newContext({ locale: 'fr-FR', timezoneId: 'Europe/Paris', viewport: mobile ? { width: 390, height: 844 } : { width: 1440, height: 1000 } })
  const p = await ctx.newPage()
  await p.clock.install({ time: new Date(at.replace(' ', 'T') + 'Z') })
  await p.goto(BASE + '/login', { waitUntil: 'networkidle' })
  await p.fill('input[type="email"]', email); await p.fill('input[type="password"]', PW); await p.keyboard.press('Enter')
  await p.waitForURL(u => !u.pathname.endsWith('/login'), { timeout: 20000 })
  const api = (url, method = 'GET', body) => p.evaluate(async ([u, m, bd]) => {
    const x = document.cookie.split('; ').find(c => c.startsWith('XSRF-TOKEN='))?.split('=')[1]
    const r = await fetch('/api' + u, { method: m, credentials: 'include', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'Accept-Language': 'fr', 'X-Company-Id': '1', ...(x ? { 'X-XSRF-TOKEN': decodeURIComponent(x) } : {}) }, body: bd ? JSON.stringify(bd) : undefined })
    return { status: r.status, body: await r.json().catch(() => null) }
  }, [url, method, body])

  return { p, ctx, api }
}
const text = async (p, sel) => (await p.locator(sel).first().innerText().catch(() => '')).replace(/\s+/g, ' ')

const { p, ctx, api } = await session('owner@leezr.test')
// 8b. the October punch left open : closed with a reason through the existing correction endpoint
const old = sql("select id from workforce_time_entries where company_id=1 and employee_id=3 and clock_out is null order by clock_in limit 1")
note('8b-ancien-pointage', 'pointage ouvert', sql(`select id, date, clock_in from workforce_time_entries where id=${old}`))
note('8b-ancien-pointage', 'clôture (correction existante, motif)', (await api(`/workforce/time-entries/${old}`, 'PUT', { clock_out: sql(`select date_format(date_add(clock_in, interval 8 hour), '%Y-%m-%dT%H:%i:%sZ') from workforce_time_entries where id=${old}`), reason: 'Recette P0 : sortie oubliée du 21 octobre, clôturée par le responsable' })).status)
// 8c. the manager decides Bob's incident in the panel (from Demandes & validations)
await p.goto(BASE + '/company/workforce/requests', { waitUntil: 'networkidle' }); await p.waitForTimeout(2500)
const id = sql("select id from workforce_presence_incidents where company_id=1 and employee_id=3 and local_date='2026-11-25'")
await p.locator(`[data-test="request-handle-presence-${id}"]`).first().click(); await p.waitForTimeout(2000)
await p.locator('[data-test="presence-qualification"]').click(); await p.locator('.v-overlay--active .v-list-item').filter({ hasText: 'Oubli de pointage' }).first().click()
await p.waitForTimeout(400)
await p.locator('[data-test="presence-reason"] textarea').fill('Panne de badgeuse confirmée par le chef de quai.')
await p.locator('[data-test="presence-decide"]').click(); await p.waitForTimeout(2500)
note('8c-decision', 'panneau après décision', (await text(p, '[data-test="presence-incident-drawer"]')).slice(0, 420))
await p.screenshot({ path: `${OUT}/recipe-8c-decision-done.jpg`, type: 'jpeg', quality: 55 })
note('8c-decision', 'incident', sql(`select type, status, qualification, fact_active from workforce_presence_incidents where id=${id}`))
note('8c-decision', 'pointage enregistré', sql("select clock_in, clock_out, source, json_unquote(json_extract(metadata,'$.reason')) from workforce_time_entries where employee_id=3 and date='2026-11-25'"))
note('8c-decision', 'historique', sql(`select event, actor_kind from workforce_presence_incident_events where incident_id=${id} order by id`).replace(/\n/g, ' · '))

// 9b. Bob's sheet was generated BEFORE the regularisation : refused as outdated, then the existing cycle
const sheet = sql("select id from workforce_timesheet_periods where company_id=1 and employee_id=3 and period_start='2026-11-25'")
const r1 = await api(`/workforce/timesheets/${sheet}/approve`, 'POST', { approval_note: 'ok' })
note('9b-feuille-bob', 'approbation (feuille d\'avant la régularisation)', [r1.status, r1.body?.code, r1.body?.message])
note('9b-feuille-bob', 'refus', (await api(`/workforce/timesheets/${sheet}/reject`, 'POST', { rejection_reason: 'Régularisation du 25 à reprendre' })).status)
note('9b-feuille-bob', 'réouverture', (await api(`/workforce/timesheets/${sheet}/reopen`, 'POST', {})).status)
const regen = await api('/workforce/timesheets', 'POST', { employee_id: 3, period_start: '2026-11-25', period_end: '2026-11-26' })
note('9b-feuille-bob', 'régénération', regen.status)
note('9b-feuille-bob', 'soumission', (await api(`/workforce/timesheets/${sheet}/submit`, 'POST', {})).status)
await new Promise(r => setTimeout(r, 1100))
note('9b-feuille-bob', 'approbation', (await api(`/workforce/timesheets/${sheet}/approve`, 'POST', { approval_note: 'ok' })).status)
note('9b-feuille-bob', 'ligne du 25 (prévu / pointé)', sql(`select planned_minutes, worked_minutes from workforce_timesheet_lines where timesheet_period_id=${sheet} and date like '2026-11-25%'`))
await p.goto(BASE + `/company/workforce/time/${sheet}`, { waitUntil: 'networkidle' }); await p.waitForTimeout(2000)
await p.screenshot({ path: `${OUT}/recipe-9b-feuille-bob-approuvee.jpg`, type: 'jpeg', quality: 55, fullPage: true })

// 10. downstream : Vue RH / Temps for the 25th, reporting, payroll preparation data, planning coverage
await p.goto(BASE + '/company/workforce/time?date=2026-11-25', { waitUntil: 'networkidle' }); await p.waitForTimeout(2500)
const tm = (await p.locator('main').innerText()).replace(/\s+/g, ' ')
note('10-aval', 'Temps du 25 · Bob', tm.slice(tm.indexOf('Bob Dupont'), tm.indexOf('Bob Dupont') + 120))
await p.screenshot({ path: `${OUT}/recipe-10-temps-25.jpg`, type: 'jpeg', quality: 55 })
const rep = (await api('/workforce/reporting?months=3')).body
note('10-aval', 'reporting (presence_incidents)', rep?.presence_incidents || rep?.summary?.presence_incidents || '(route du reporting à lire à l\'écran)')
note('10-aval', 'paie (synthèse décisions, nov.)', sql("select employee_id, coalesce(qualification,'-'), count(*) from workforce_presence_incidents where company_id=1 and local_date between '2026-11-01' and '2026-11-30' and employee_id in (3,1225) group by 1,2"))
await p.goto(BASE + '/company/workforce/planning?date=2026-11-25', { waitUntil: 'networkidle' }); await p.waitForTimeout(3000)
const dayBtn = p.getByRole('button', { name: /^Jour$/ }); if (await dayBtn.count()) { await dayBtn.first().click(); await p.waitForTimeout(2500) }
note('10-aval', 'couverture du 25 (vue jour)', (await p.locator('[data-test="day-figures"]').allInnerTexts()).join(' | ').replace(/\s+/g, ' '))
await p.screenshot({ path: `${OUT}/recipe-10-planning-couverture.jpg`, type: 'jpeg', quality: 55 })
await ctx.close()

// 11. Bob receives the motivated decision on his phone
{
  const s = await session('bob@leezr.test', true)
  await s.p.goto(BASE + '/company/workforce/me', { waitUntil: 'networkidle' }); await s.p.waitForTimeout(2500)
  note('11-salarie', 'portail Bob', (await text(s.p, '[data-test="me-presence-incidents"]')).slice(0, 320))
  await s.p.screenshot({ path: `${OUT}/recipe-11-bob-decision.jpg`, type: 'jpeg', quality: 55, fullPage: true })
  await s.ctx.close()
}
note('11-salarie', 'notifications de Bob', sql("select topic_key, title from notification_events where recipient_id=(select id from users where email='bob@leezr.test') and topic_key in ('workforce.presence_reminder','workforce.request_decided') order by id"))
fs.writeFileSync(`${OUT}/../recipe-log.json`, JSON.stringify(LOG, null, 1))
await b.close()
