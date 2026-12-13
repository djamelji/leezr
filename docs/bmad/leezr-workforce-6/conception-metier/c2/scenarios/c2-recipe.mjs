// C2 (ADR-907) — browser recipe on a MARKED clone (127.0.0.1:8842) : real forms, desktop and mobile.
//   PWFILE=… OUT=… IDS='{"hire":1218,"part":1219,"days":1220,"legacy":3}' node c2-recipe.mjs <phase>
import { createRequire } from 'node:module'
import fs from 'node:fs'
const require = createRequire((process.env.LEEZR_ROOT || process.cwd()) + '/package.json')
const { chromium } = require('playwright')
const BASE = 'http://127.0.0.1:8842'
const PW = fs.readFileSync(process.env.PWFILE, 'utf8').trim()
const { OUT } = process.env
const IDS = JSON.parse(process.env.IDS || '{}')
const LOG = []
const errors = []
const note = (k, v) => { LOG.push({ k, v }); console.log(`[${k}] ${typeof v === 'string' ? v : JSON.stringify(v)}`) }
const b = await chromium.launch({ channel: 'chrome', headless: true })
async function login(email, { mobile = false } = {}) {
  const ctx = await b.newContext({ locale: 'fr-FR', timezoneId: 'Europe/Paris', viewport: mobile ? { width: 390, height: 844 } : { width: 1440, height: 1000 },
    ...(mobile ? { isMobile: true, hasTouch: true, userAgent: 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1' } : {}) })
  const p = await ctx.newPage()
  p.on('pageerror', e => errors.push(`js ${e.message}`))
  p.on('console', m => { if (m.type() === 'error') errors.push(`console ${m.text().slice(0, 160)}`) })
  p.on('response', r => { const u = r.url(); if (u.includes('/api/') && r.status() >= 500) errors.push(`${r.status()} ${new URL(u).pathname}`) })
  await p.goto(BASE + '/login', { waitUntil: 'networkidle' })
  await p.fill('input[type="email"]', email); await p.fill('input[type="password"]', PW); await p.keyboard.press('Enter')
  await p.waitForURL(u => !u.pathname.endsWith('/login'), { timeout: 20000 }); await p.waitForTimeout(1000)

  return p
}
const txt = async (p, sel) => (await p.locator(sel).first().innerText().catch(() => '')).replace(/\s+/g, ' ').trim()
const shot = (p, n) => p.screenshot({ path: `${OUT}/${n}.jpg`, type: 'jpeg', quality: 60, fullPage: false })
const api = (p, url, method = 'GET', body) => p.evaluate(async ([u, m, bd]) => {
  const x = document.cookie.split('; ').find(c => c.startsWith('XSRF-TOKEN='))?.split('=')[1]
  const cid = document.cookie.split('; ').find(c => c.startsWith('currentCompanyId='))?.split('=')[1]
  const r = await fetch('/api' + u, { method: m, credentials: 'include', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-Locale': 'fr', ...(cid ? { 'X-Company-Id': decodeURIComponent(cid) } : {}), ...(x ? { 'X-XSRF-TOKEN': decodeURIComponent(x) } : {}) }, body: bd ? JSON.stringify(bd) : undefined })
  return { status: r.status, body: await r.json().catch(() => null) }
}, [url, method, body])
async function pick(p, field, option) {
  await p.locator(`${field} .v-field`).first().click(); await p.waitForTimeout(350)
  const o = p.getByRole('option', { name: option }).first()
  if (!(await o.isVisible().catch(() => false))) {
    await p.screenshot({ path: `${OUT}/debug-pick.jpg`, type: 'jpeg', quality: 50 })
    note('debug options', await p.getByRole('option').allInnerTexts())
  }
  await o.click(); await p.waitForTimeout(300)
}
async function openContract(p, emp) {
  await p.goto(`${BASE}/company/workforce/employees/${emp}?tab=contract`, { waitUntil: 'networkidle' }); await p.waitForTimeout(1800)
}
const card = async p => txt(p, '[data-test="regulatory-context"]')
async function createContract(p, emp, fill, tag) {
  await openContract(p, emp)
  if (((await api(p, `/workforce/employees/${emp}/contracts`)).body || []).length) { note(`${tag} déjà créé`, await card(p)); return }
  await p.locator('[data-test="contract-add"]').first().click(); await p.waitForTimeout(1500)
  await fill(p)
  await shot(p, `${tag}-formulaire`)
  const [res] = await Promise.all([
    p.waitForResponse(r => r.url().includes(`/workforce/employees/${emp}/contracts`) && r.request().method() === 'POST', { timeout: 20000 }),
    p.locator('[data-test="contract-submit"]').click(),
  ])
  note(`${tag} création`, res.status()); await p.waitForTimeout(1500)
  await p.locator('[data-test="contract-activate-current"]').first().click(); await p.waitForTimeout(2000)
  note(`${tag} cadre de travail`, await card(p)); await shot(p, `${tag}-cadre`)
}
async function amend(p, emp, dispositions, date, fill, tag) {
  await openContract(p, emp)
  await p.locator('[data-test="amendment-new"]').first().click(); await p.waitForTimeout(1200)
  for (const d of dispositions.on) await p.locator(`[data-test="amendment-disposition-${d}"]`).click()
  for (const d of dispositions.off || []) await p.locator(`[data-test="amendment-disposition-${d}"]`).click()
  await p.waitForTimeout(400)
  await p.locator('[data-test="amendment-date"] input').fill(date)
  await fill(p); await p.waitForTimeout(800)
  note(`${tag} avant → après`, await txt(p, '[data-test="amendment-diff"]')); await shot(p, `${tag}-avenant`)
  await p.locator('[data-test="amendment-create"]').click(); await p.waitForTimeout(2000)
  const list = await api(p, `/workforce/employees/${emp}/amendments`)
  const a = (list.body?.amendments || []).find(x => x.status === 'draft')
  await p.locator(`[data-test="amendment-submit-${a.id}"]`).click(); await p.waitForTimeout(1500)
  await p.locator(`[data-test="amendment-sign-${a.id}"]`).click(); await p.waitForTimeout(2000)
  note(`${tag} statut`, (await api(p, `/workforce/employees/${emp}/amendments`)).body?.amendments?.find(x => x.id === a.id)?.status)
}
async function at(p, emp, date) {
  await openContract(p, emp)
  await p.locator('[data-test="rc-date"] input:visible').first().click()
  await p.locator('[data-test="rc-date"] input:visible').first().press('ControlOrMeta+a')
  await p.locator('[data-test="rc-date"] input:visible').first().type(date.split('-').reverse().join('/')); await p.keyboard.press('Enter'); await p.waitForTimeout(1500)

  return card(p)
}

const phase = process.argv[2]
if (phase === 'establishments') {
  const p = await login('owner@leezr.test')
  for (const [name, tz, primary] of [['Siège Paris', null, true], ['Entrepôt Réunion', 'Indian/Reunion', false]]) {
    await p.goto(`${BASE}/company/workforce/organization/establishments`, { waitUntil: 'networkidle' }); await p.waitForTimeout(1500)
    await p.locator('[data-test="org-est-create"]').first().click(); await p.waitForTimeout(800)
    await p.locator('[data-test="org-est-name"] input').fill(name)
    if (tz) {
      await p.locator('[data-test="org-est-timezone"] input').fill(tz.split('/')[1]); await p.waitForTimeout(600)
      const opt = p.getByRole('option', { name: tz })
      if (await opt.count()) await opt.first().click()
      else note(`${name} fuseau`, `${tz} non admis par le Market : établissement créé au fuseau du Market`)
    }
    if (primary) await p.getByLabel(/principal/i).check().catch(() => {})
    await p.locator('[data-test="org-est-submit"]').click(); await p.waitForTimeout(1500)
  }
  note('établissements', await txt(p, '[data-test="org-establishments"]')); await shot(p, '01-etablissements')
}
if (phase === 'hire') {
  const p = await login('owner@leezr.test')
  // embauche CDI 35 h temps plein, établissement principal prérempli, classification saisie une fois
  await createContract(p, IDS.hire, async q => {
    await q.locator('[data-test="contract-start-date"] input:visible').first().fill('01/11/2026'); await q.keyboard.press('Enter'); await q.keyboard.press('Escape')
    note('embauche établissement prérempli', await txt(q, '[data-test="contract-establishment"]'))
    note('embauche convention par défaut', await txt(q, '[data-test="contract-convention"]'))
    await q.locator('[data-test="contract-category"] input').fill('Employé'); await q.keyboard.press('Tab')
    await q.locator('[data-test="contract-coefficient"] input').fill('150')
    await q.locator('[data-test="contract-classification"] input').fill('Préparateur de commandes')
  }, '02-embauche')
  // temps partiel 24 h, autre établissement
  await createContract(p, IDS.part, async q => {
    await q.locator('[data-test="contract-start-date"] input:visible').first().fill('01/11/2026'); await q.keyboard.press('Enter'); await q.keyboard.press('Escape')
    await pick(q, '[data-test="contract-time-basis"]', 'Temps partiel')
    await q.locator('[data-test="contract-weekly-hours"] input').fill('24')
    await pick(q, '[data-test="contract-establishment"]', /Entrepôt Réunion/)
    await q.locator('[data-test="contract-category"] input').fill('Employé'); await q.keyboard.press('Tab')
  }, '03-temps-partiel')
  // forfait jours 218 (cadre)
  await createContract(p, IDS.days, async q => {
    await q.locator('[data-test="contract-start-date"] input:visible').first().fill('01/11/2026'); await q.keyboard.press('Enter'); await q.keyboard.press('Escape')
    await pick(q, '[data-test="contract-work-model"]', /Forfait jours/)
    await q.locator('[data-test="contract-forfait-days"] input').fill('218')
    await q.locator('[data-test="contract-category"] input').fill('Cadre'); await q.keyboard.press('Tab')
    await q.locator('[data-test="contract-coefficient"] input').fill('Position 2.1')
  }, '04-forfait-jours')
}
if (phase === 'amend') {
  const p = await login('owner@leezr.test')
  // changement de régime au 1er décembre : 35 h temps plein → 28 h temps partiel
  await amend(p, IDS.hire, { on: [] }, '2026-12-01', async q => {
    await q.locator('[data-test="amendment-hours"] input').fill('28')
    await pick(q, '[data-test="amendment-time-basis"]', 'Temps partiel')
  }, '05-changement-regime')
  // changement d'établissement au 1er janvier
  await amend(p, IDS.hire, { on: ['establishment'], off: ['working_time'] }, '2027-01-01', async q => {
    await pick(q, '[data-test="amendment-establishment"]', /Entrepôt Réunion/)
  }, '06-changement-etablissement')
  // avenant de classification (forfait jours)
  await amend(p, IDS.days, { on: ['classification'], off: ['working_time'] }, '2026-12-15', async q => {
    await q.locator('[data-test="amendment-coefficient"] input').fill('Position 2.2')
  }, '07-avenant-classification')
  for (const d of ['2026-11-30', '2026-12-05', '2027-01-10']) note(`cadre embauche au ${d}`, await at(p, IDS.hire, d))
  await shot(p, '08-cadre-date')
}
if (phase === 'legacy') {
  const p = await login('owner@leezr.test')
  await openContract(p, IDS.legacy)
  note('historique : propositions', await card(p)); await shot(p, '09-contrat-historique')
  for (const k of ['rc-confirm-regime', 'rc-confirm-establishment']) {
    if (await p.locator(`[data-test="${k}"]`).count()) { await p.locator(`[data-test="${k}"]`).click(); await p.waitForTimeout(1500) }
  }
  note('historique : confirmé', await card(p)); await shot(p, '10-contrat-historique-confirme')
}
if (phase === 'mobile') {
  const p = await login('owner@leezr.test', { mobile: true })
  await openContract(p, IDS.part)
  await p.locator('[data-test="regulatory-context"]').scrollIntoViewIfNeeded()
  note('mobile cadre', await card(p))
  note('mobile débordement', await p.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1))
  await shot(p, '11-mobile-cadre')
  await openContract(p, IDS.days)
  await p.locator('[data-test="amendment-new"]').first().scrollIntoViewIfNeeded(); await p.locator('[data-test="amendment-new"]').first().click(); await p.waitForTimeout(1200)
  await p.locator('[data-test="amendment-disposition-classification"]').click(); await p.waitForTimeout(400)
  await shot(p, '12-mobile-avenant')
}
if (phase === 'coherence') {
  // after c2-coherence.php : the payroll period straddling the amendment, as payroll preparation shows it
  const p = await login('owner@leezr.test')
  await p.goto(`${BASE}/company/workforce/payroll/${IDS.run}`, { waitUntil: 'networkidle' }); await p.waitForTimeout(2500)
  const body = (await p.locator('main').innerText()).replace(/\s+/g, ' ')
  const i = body.indexOf('Régime modifié')
  note('pré-paie : signalement', i >= 0 ? body.slice(i, i + 160) : 'absent')
  await p.getByText('Régime modifié').first().scrollIntoViewIfNeeded().catch(() => {})
  await shot(p, '13-pre-paie-regime-modifie')
}
note('erreurs (5xx / JS / console)', errors)
fs.writeFileSync(`${OUT}/../c2-${phase}-log.json`, JSON.stringify(LOG, null, 2))
await b.close()
