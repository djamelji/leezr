// CU (ADR-907) — browser recipe on a MARKED clone (127.0.0.1:8842) : Platform (referentials, JobDomain creation),
// then four companies : Logistique FR (existing), Restauration FR, Coiffure FR, Services GB (Market without validated
// rules). Usage : PWFILE=… CNF=… DB=… OUT=… node cu-recipe.mjs <phase>   (phase = platform | companies)
import { createRequire } from 'node:module'
import fs from 'node:fs'
import { execSync } from 'node:child_process'
const require = createRequire((process.env.LEEZR_ROOT || process.cwd()) + '/package.json')
const { chromium } = require('playwright')
const BASE = 'http://127.0.0.1:8842'
const PW = fs.readFileSync(process.env.PWFILE, 'utf8').trim()
const { OUT, DB, CNF } = process.env
const LOG = []
const note = (k, v) => { LOG.push({ k, v }); console.log(`[${k}] ${typeof v === 'string' ? v : JSON.stringify(v)}`) }
const sql = q => execSync(`mysql --defaults-extra-file=${CNF} -N ${DB} -e "${q.replace(/"/g, '\\"')}"`).toString().trim()
const b = await chromium.launch({ channel: 'chrome', headless: true })
async function login(email, { platform = false, mobile = false } = {}) {
  const ctx = await b.newContext({ locale: 'fr-FR', timezoneId: 'Europe/Paris', viewport: mobile ? { width: 390, height: 844 } : { width: 1440, height: 1000 } })
  const p = await ctx.newPage()
  await p.goto(BASE + (platform ? '/platform/login' : '/login'), { waitUntil: 'networkidle' })
  await p.fill('input[type="email"]', email); await p.fill('input[type="password"]', PW); await p.keyboard.press('Enter')
  await p.waitForURL(u => !u.pathname.endsWith('/login'), { timeout: 20000 })
  await p.waitForTimeout(1200)
  return { p, ctx }
}
const txt = async (p, sel = 'main') => (await p.locator(sel).first().innerText().catch(() => '')).replace(/\s+/g, ' ')
const shot = (p, n, full = false) => p.screenshot({ path: `${OUT}/${n}.jpg`, type: 'jpeg', quality: 55, fullPage: full })
const api = (p, url, method = 'GET', body) => p.evaluate(async ([u, m, bd]) => {
  const x = document.cookie.split('; ').find(c => c.startsWith('XSRF-TOKEN='))?.split('=')[1]
  const cid = document.cookie.split('; ').find(c => c.startsWith('currentCompanyId='))?.split('=')[1]
  const r = await fetch('/api' + u, { method: m, credentials: 'include', headers: { 'Content-Type': 'application/json', Accept: 'application/json', ...(cid ? { 'X-Company-Id': decodeURIComponent(cid) } : {}), ...(x ? { 'X-XSRF-TOKEN': decodeURIComponent(x) } : {}) }, body: bd ? JSON.stringify(bd) : undefined })
  return { status: r.status, body: await r.json().catch(() => null) }
}, [url, method, body])

async function bulkApply(p, tag, empIds, date, tplName) {
  await p.goto(BASE + `/company/workforce/planning?date=${date}`, { waitUntil: 'networkidle' }); await p.waitForTimeout(1500)
  await p.locator('[data-test="plan-view-planning"]').click(); await p.waitForTimeout(2000)
  const mod = process.platform === 'darwin' ? 'Meta' : 'Control'
  for (const e of empIds) await p.locator(`[data-droppable="1"][data-emp="${e}"][data-date="${date}"]`).first().click({ modifiers: [mod] })
  await p.locator('[data-test="selection-bar"]').getByRole('combobox').first().click()
  await p.getByRole('option', { name: tplName }).first().click()
  await p.locator('[data-test="bulk-apply"]').click()
  await p.locator('[data-test="bulk-confirm"]').waitFor({ timeout: 15000 })
  await shot(p, `${tag}-1-apercu-serie`)
  const [r] = await Promise.all([p.waitForResponse(x => /bulk-template$/.test(x.url()) && x.request().method() === 'POST', { timeout: 20000 }).catch(() => null), p.locator('[data-test="bulk-confirm"]').click()])
  if (r && r.status() === 422 && await p.locator('[data-test="overstaffing-confirm"]').isVisible().catch(() => false)) await p.locator('[data-test="overstaffing-confirm"]').click()
  await p.waitForTimeout(2500)
  note(`${tag} application en série`, r ? r.status() : 'aucune requête')
  note(`${tag} créneaux créés (heure murale, fuseau)`, sql(`select employee_id, date_format(start_at,'%Y-%m-%d %H:%i'), date_format(end_at,'%Y-%m-%d %H:%i'), timezone, round(timestampdiff(minute, convert_tz(start_at, timezone, '+00:00'), convert_tz(end_at, timezone, '+00:00'))/60,2) from workforce_shifts where employee_id in (${empIds.join(',')}) and date='${date}' and status<>'cancelled'`))
  await shot(p, `${tag}-2-grille-apres`)
}

const phase = process.argv[2]
if (phase === 'platform') {
  const { p, ctx } = await login('admin@leezr.com', { platform: true })
  await p.goto(BASE + '/platform/workforce/referentials', { waitUntil: 'networkidle' }); await p.waitForTimeout(2000)
  await p.getByRole('tab', { name: /Congés/ }).first().click(); await p.waitForTimeout(800)
  await p.locator('[data-test="ref-market-GB"]').click(); await p.waitForTimeout(800)
  note('P1 référentiels GB (congés)', (await txt(p)).slice(0, 500)); await shot(p, 'p1-referentiels-gb')
  await p.locator('[data-test="ref-market-FR"]').click(); await p.waitForTimeout(800)
  note('P1 référentiels FR (congés)', (await txt(p)).slice(0, 300))
  for (const [key, label] of [['restauration', 'Restauration'], ['coiffure', 'Coiffure']]) {
    await p.goto(BASE + '/platform/catalog/jobdomains', { waitUntil: 'networkidle' }); await p.waitForTimeout(1500)
    if ((await txt(p)).includes(label)) { note(`P2 JobDomain ${label}`, 'existe déjà'); continue }
    await p.getByRole('button', { name: /Ajouter|JobDomain|métier/i }).first().click(); await p.waitForTimeout(600)
    const dlg = p.locator('.v-dialog').last()
    await dlg.locator('input').nth(0).fill(key); await dlg.locator('input').nth(1).fill(label)
    await shot(p, `p2-creation-${key}`)
    const [r] = await Promise.all([p.waitForResponse(x => /\/jobdomains$/.test(x.url()) && x.request().method() === 'POST', { timeout: 15000 }).catch(() => null), dlg.getByRole('button', { name: /Créer/ }).click()])
    note(`P2 création JobDomain ${label}`, r ? r.status() : 'aucune requête'); await p.waitForTimeout(1500)
  }
  note('P2 JobDomains en base', sql("select j.key, j.label, coalesce(json_length(json_extract(j.workforce_presets,'$.org_profiles')),0) from jobdomains j order by j.id"))
  await ctx.close()
}
if (phase === 'companies') {
  const fx = JSON.parse(fs.readFileSync(`${OUT}/../fixture-out.json`, 'utf8'))
  note('F fixture', fx)
  for (const [tag, email] of [['gb', 'cu-gb@leezr.invalid'], ['resto', 'cu-resto@leezr.invalid'], ['coiffure', 'cu-coiffure@leezr.invalid']]) {
    const { p, ctx } = await login(email)
    const emps = Object.values(fx[tag].employees)
    note(`${tag} société`, { market: fx[tag].market, jobdomain: fx[tag].jobdomain, refus_workforce: fx[tag].workforce_refused, devise_contrat: fx[tag].currency })
    note(`${tag} profils d'organisation (JobDomain)`, (await api(p, '/workforce/organization/profile')).body?.available_profiles ?? null)
    await bulkApply(p, tag, emps, '2026-11-27', 'Journée 09:00–17:00')
    const leave = await api(p, '/workforce/leaves/types'); note(`${tag} types d'absence`, [leave.status, (leave.body?.data || leave.body || []).map?.(t => t.code)])
    // a week of work then the timesheet compliance : weekly check verifiable in FR, not verifiable without the Market rule (GB)
    const ts = await api(p, '/workforce/timesheets', 'POST', { employee_id: emps[0], period_start: '2026-11-23', period_end: '2026-11-29' })
    const tsid = ts.body?.id || ts.body?.period?.id
    const comp = tsid ? await api(p, `/workforce/timesheets/${tsid}/compliance`) : null
    note(`${tag} conformité hebdomadaire`, [ts.status, comp?.status, (comp?.body?.results || []).filter(r => /weekly/.test(r.rule_key)).map(r => `${r.rule_key}:${r.status}`)])
    await p.goto(BASE + '/company/workforce/settings/worktime', { waitUntil: 'networkidle' }); await p.waitForTimeout(2000)
    note(`${tag} temps de travail (cadre)`, (await txt(p)).slice(0, 420)); await shot(p, `${tag}-3-cadre`)
    await ctx.close()
  }
  // Logistique FR (existing company, French behaviour preserved) — owner
  {
    const { p, ctx } = await login('owner@leezr.test')
    note('logi profils d\'organisation (JobDomain)', (await api(p, '/workforce/organization/profile')).body?.available_profiles ?? null)
    await bulkApply(p, 'logi-jour', [1348, 1344], '2026-11-27', 'Journée 09:00–17:00')
    await bulkApply(p, 'logi-nuit-dst', [1348], '2026-10-24', 'Nuit 22:00–06:00') // DST : Sat 24 → Sun 25 October, the night lasts 9 h
    await p.goto(BASE + '/company/people/employee-3', { waitUntil: 'networkidle' }); await p.waitForTimeout(2000)
    const tab = p.getByRole('tab', { name: /Documents & contrats/ }); if (await tab.count()) { await tab.click(); await p.waitForTimeout(1500) }
    note('logi contrat historique (Bob)', (await txt(p)).slice(0, 380)); await shot(p, 'logi-contrat-historique')
    await ctx.close()
  }
  {
    const { p, ctx } = await login('manager@leezr.test')
    await p.goto(BASE + '/company/workforce/planning', { waitUntil: 'networkidle' }); await p.waitForTimeout(2000)
    note('manager planning (permissions)', [p.url(), (await txt(p)).slice(0, 160)])
    const r = await api(p, '/workforce/organization/profile'); note('manager profil d\'organisation (API)', r.status)
    await shot(p, 'manager-planning')
    await ctx.close()
  }
}
fs.writeFileSync(`${OUT}/../cu-${phase}-log.json`, JSON.stringify(LOG, null, 1))
await b.close()
