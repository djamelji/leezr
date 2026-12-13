// C1 (ADR-907) — browser recipe on a MARKED clone (127.0.0.1:8842). Usage : PWFILE=… CNF=… DB=… OUT=… node c1-recipe.mjs <phase>
// phase platform : Market FR rules (statuses, legacy modes, no reviewer), geography, four-eyes publication of a version
//                  (same value, explicit mode) landing « to review », GB not configured, conventions not applied.
// phase companies : Logistique FR, Restauration FR, Coiffure FR, Services GB — rules screen, establishments, warnings.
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
const sql = q => execSync(`mysql --defaults-extra-file=${CNF} -N ${DB}`, { input: q }).toString().trim()
const b = await chromium.launch({ channel: 'chrome', headless: true })
async function login(email, { platform = false } = {}) {
  const ctx = await b.newContext({ locale: 'fr-FR', timezoneId: 'Europe/Paris', viewport: { width: 1440, height: 1000 } })
  const p = await ctx.newPage()
  await p.goto(BASE + (platform ? '/platform/login' : '/login'), { waitUntil: 'networkidle' })
  await p.fill('input[type="email"]', email); await p.fill('input[type="password"]', PW); await p.keyboard.press('Enter')
  await p.waitForURL(u => !u.pathname.endsWith('/login'), { timeout: 20000 })
  await p.waitForTimeout(1200)
  return { p, ctx }
}
const txt = async (p, sel = 'main') => (await p.locator(sel).first().innerText().catch(() => '')).replace(/\s+/g, ' ')
const shot = (p, n, full = false) => p.screenshot({ path: `${OUT}/${n}.jpg`, type: 'jpeg', quality: 55, fullPage: full })
const api = (p, url, method = 'GET', body, prefix = '/api') => p.evaluate(async ([u, m, bd, px]) => {
  const x = document.cookie.split('; ').find(c => c.startsWith('XSRF-TOKEN='))?.split('=')[1]
  const cid = document.cookie.split('; ').find(c => c.startsWith('currentCompanyId='))?.split('=')[1]
  const r = await fetch(px + u, { method: m, credentials: 'include', headers: { 'Content-Type': 'application/json', Accept: 'application/json', ...(cid && px === '/api' ? { 'X-Company-Id': decodeURIComponent(cid) } : {}), ...(x ? { 'X-XSRF-TOKEN': decodeURIComponent(x) } : {}) }, body: bd ? JSON.stringify(bd) : undefined })
  return { status: r.status, body: await r.json().catch(() => null) }
}, [url, method, body, prefix])
const papi = (p, url, method, body) => api(p, url, method, body, '/api/platform')

const phase = process.argv[2]
if (phase === 'platform') {
  const { p } = await login('admin@leezr.com', { platform: true })
  await p.goto(BASE + '/platform/markets/FR', { waitUntil: 'networkidle' }); await p.waitForTimeout(1200)
  await p.getByRole('tab', { name: /Règles/ }).click(); await p.waitForTimeout(2500)
  note('P1 bandeau relecteur', await txt(p, '[data-test="market-rule-no-reviewer"]'))
  note('P1 règle daily_hours_max', await txt(p, '[data-test="market-rule-daily_hours_max"]'))
  await shot(p, 'p1-regles-fr-a-revoir', true)
  // geography : admitted zone + a recipe subdivision (geography only, no rule value)
  await p.locator('[data-test="market-zones-edit"]').click(); await p.waitForTimeout(600)
  await p.locator('[data-test="market-zones-input"] input').fill('Indian/Reunion'); await p.waitForTimeout(600)
  await p.getByRole('option', { name: 'Indian/Reunion' }).first().click(); await p.keyboard.press('Escape')
  await p.locator('[data-test="market-zones-save"]').click(); await p.waitForTimeout(1500)
  if (!(await p.locator('[data-test="market-subdivision-recette-territoire"]').count())) {
    await p.locator('[data-test="market-subdivision-add"]').click(); await p.waitForTimeout(600)
    await p.locator('[data-test="market-subdivision-key"] input').fill('recette-territoire')
    await p.locator('[data-test="market-subdivision-name"] input').fill('Territoire de recette')
    await p.locator('[data-test="market-subdivision-zone"]').click(); await p.getByRole('option', { name: 'Indian/Reunion' }).click()
    await p.locator('[data-test="market-subdivision-save"]').click(); await p.waitForTimeout(1500)
  }
  note('P2 géographie', await txt(p, '[data-test="market-geography"]'))
  await shot(p, 'p2-geographie-fr')
  // super-admin is not a designated reviewer
  const rules = (await papi(p, '/markets/FR/rules')).body
  const v = rules.rules.find(r => r.rule_key === 'daily_hours_max').versions[0]
  note('P3 revue par super-admin', (await papi(p, `/markets/FR/rules/versions/${v.id}/legal-review`, 'POST', { decision: 'validated', note: 'tentative de recette (doit être refusée)' })).status)
  note('P3 relecteurs désignés / peut relire', [rules.legal_reviewers, rules.can_legal_review])
  // four eyes : admin proposes a new version of time.geo_retention (SAME value, explicit mode), gov-mgr publishes
  const cur = rules.rules.find(r => r.rule_key === 'time.geo_retention').versions[0]
  const d = new Date(Date.now() + 3 * 864e5).toISOString().slice(0, 10)
  const prop = await papi(p, '/markets/FR/rules/proposals', 'POST', { domain: 'workforce_time', rule_key: 'time.geo_retention', value: cur.value, effective_from: d, reference: 'Recette C1 (clone) — circuit de publication, valeur inchangée', articulation: { days: { mode: 'ceiling' } } })
  note('P4 proposition (auteur)', [prop.status, prop.body?.proposal?.status])
  note('P4 auteur valide lui-même', (await papi(p, `/markets/FR/rules/proposals/${prop.body?.proposal?.id}/approve`, 'POST')).status)
  const { p: g } = await login('gov-mgr@leezr.com', { platform: true })
  note('P4 publication (2e opérateur)', (await papi(g, `/markets/FR/rules/proposals/${prop.body?.proposal?.id}/approve`, 'POST')).status)
  await p.reload({ waitUntil: 'networkidle' }); await p.getByRole('tab', { name: /Règles/ }).click(); await p.waitForTimeout(2500)
  note('P4 version publiée', await txt(p, '[data-test="market-rule-time.geo_retention"]'))
  await p.locator('[data-test="market-rule-time.geo_retention"]').scrollIntoViewIfNeeded(); await shot(p, 'p4-quatre-yeux-a-revoir')
  // GB : defined rules without a version
  await p.goto(BASE + '/platform/markets/GB', { waitUntil: 'networkidle' }); await p.waitForTimeout(1200)
  await p.getByRole('tab', { name: /Règles/ }).click(); await p.waitForTimeout(2500)
  note('P5 GB non configuré', await txt(p, '[data-test="market-rule-not-configured"]'))
  await shot(p, 'p5-gb-non-configure', true)
  // conventions : listed, not applied
  await p.goto(BASE + '/platform/workforce/referentials', { waitUntil: 'networkidle' }); await p.waitForTimeout(1200)
  await p.locator('[data-test="ref-tab-conventions"]').click(); await p.waitForTimeout(2500)
  note('P6 conventions', await txt(p, '[data-test="ref-conventions"]'))
  await shot(p, 'p6-conventions-non-appliquees', true)
  await p.locator('[data-test="ref-tab-time"]').click(); await p.waitForTimeout(1500)
  note('P6 référentiels temps FR', await txt(p, '[data-test="ref-time-rules"]'))
  await shot(p, 'p6-referentiels-statuts')
}

if (phase === 'companies') {
  const COS = [['logi', 'owner@leezr.test', 'Europe/Paris'], ['resto', 'cu-resto@leezr.invalid', 'Europe/Paris'], ['coiffure', 'cu-coiffure@leezr.invalid', 'Europe/Paris'], ['gb', 'cu-gb@leezr.invalid', 'Europe/London']]
  for (const [tag, email, zone] of COS) {
    const { p, ctx } = await login(email)
    const wt = await api(p, '/workforce/config/work-time')
    const rows = Array.isArray(wt.body) ? wt.body : (wt.body?.rules || [])
    const dh = rows.find(r => r.key === 'daily_hours_max')
    note(`${tag} règle durée quotidienne`, dh ? { value: dh.value, source: dh.source, review: dh.market_review_status, mode: dh.articulation } : wt.status)
    await p.goto(BASE + '/company/workforce/settings/worktime', { waitUntil: 'networkidle' }).catch(() => {}); await p.waitForTimeout(2000); note(`${tag} cadre légal`, await txt(p, '[data-test="wt-legal-check"]')); await p.locator('[data-test="worktime-advanced"] button').first().click().catch(() => {}); await p.waitForTimeout(1200)
    await shot(p, `${tag}-1-regles`, true)
    // establishments : primary (Market zone), then one in a zone outside the Market (warning)
    await p.goto(BASE + '/company/workforce/organization/establishments', { waitUntil: 'networkidle' }); await p.waitForTimeout(1800)
    const made = await api(p, '/workforce/establishments')
    if (!(made.body?.establishments || []).length) {
      await p.locator('[data-test="org-est-create"]').click(); await p.waitForTimeout(600)
      await p.locator('[data-test="org-est-name"] input').fill(`Siège ${tag.toUpperCase()}`)
      await p.locator('[data-test="org-est-submit"]').click(); await p.waitForTimeout(1500)
      const w = await api(p, '/workforce/establishments', 'POST', { name: `Bureau hors zone ${tag}`, timezone: 'America/New_York' })
      note(`${tag} établissement hors fuseau admis`, [w.status, w.body?.warnings])
      await p.reload({ waitUntil: 'networkidle' }); await p.waitForTimeout(1500)
    }
    note(`${tag} établissements`, await txt(p, '[data-test="org-establishments"]'))
    await shot(p, `${tag}-2-etablissements`)
    await ctx.close()
  }
  // company 5 : the unvalidated test convention (9999) is listed, not applied
  note('société 5 convention de test', sql("select c.idcc, r.rule_key, r.review_status from convention_collective_rules r join convention_collectives c on c.id=r.convention_collective_id where c.idcc='9999'"))
}
if (phase === 'multizone') {
  // Logistique FR : an establishment in a subdivision of the Market with its own zone (both declared by Platform in the
  // platform phase), a place attached to it ; the zone of a shift created at that place is the establishment's.
  const { p } = await login('owner@leezr.test')
  await p.goto(BASE + '/company/workforce/organization/establishments', { waitUntil: 'networkidle' }); await p.waitForTimeout(1500)
  await p.locator('[data-test="org-est-create"]').click(); await p.waitForTimeout(600)
  await p.locator('[data-test="org-est-name"] input').fill('Entrepôt territoire de recette')
  await p.locator('[data-test="org-est-subdivision"]').click(); await p.getByRole('option', { name: 'Territoire de recette' }).click()
  await p.locator('[data-test="org-est-timezone"] input').fill('Indian/Reunion'); await p.waitForTimeout(500)
  await p.getByRole('option', { name: 'Indian/Reunion' }).first().click()
  await shot(p, 'logi-3-etablissement-territoire-tiroir')
  await p.locator('[data-test="org-est-submit"]').click(); await p.waitForTimeout(1500)
  const est = (await api(p, '/workforce/establishments')).body.establishments.find(e => e.name === 'Entrepôt territoire de recette')
  note('logi établissement territoire', { subdivision: est?.subdivision_key, timezone: est?.timezone })
  const loc = await api(p, '/workforce/planning/locations', 'POST', { name: 'Quai territoire de recette', type: 'internal', establishment_id: est.id })
  note('logi lieu rattaché', [loc.status, loc.body?.establishment_id, loc.body?.timezone ?? null])
  await p.goto(BASE + '/company/workforce/organization/locations', { waitUntil: 'networkidle' }); await p.waitForTimeout(1500)
  await shot(p, 'logi-4-lieu-rattache')
  note('logi fuseau du lieu (moteur)', sql(`select id, name, establishment_id from workforce_work_locations where name='Quai territoire de recette'`))
}
fs.writeFileSync(`${OUT}/../c1-${phase}-log.json`, JSON.stringify(LOG, null, 2))
await b.close()
