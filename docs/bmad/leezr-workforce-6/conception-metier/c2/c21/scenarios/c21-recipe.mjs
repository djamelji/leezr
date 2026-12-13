// C2.1 (ADR-907) — browser recipe on a MARKED clone (127.0.0.1:8842). FICTITIOUS conventions (c21-fixture.php).
//   PWFILE=… OUT=… IDS='{"livreur":1218,"rh":1219,"exploitation":1220,"partiel":16,"exception":15,"depot":14}' node c21-recipe.mjs <phase>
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
async function login(email, { mobile = false, platform = false } = {}) {
  const ctx = await b.newContext({ locale: 'fr-FR', timezoneId: 'Europe/Paris', viewport: mobile ? { width: 390, height: 844 } : { width: 1440, height: 1000 },
    ...(mobile ? { isMobile: true, hasTouch: true, userAgent: 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1' } : {}) })
  const p = await ctx.newPage()
  p.on('pageerror', e => errors.push(`js ${e.message}`))
  p.on('console', m => { if (m.type() === 'error') errors.push(`console ${m.text().slice(0, 160)}`) })
  p.on('response', r => { const u = r.url(); if (u.includes('/api/') && r.status() >= 500) errors.push(`${r.status()} ${new URL(u).pathname}`) })
  await p.goto(BASE + (platform ? '/platform/login' : '/login'), { waitUntil: 'networkidle' })
  await p.fill('input[type="email"]', email); await p.fill('input[type="password"]', PW); await p.keyboard.press('Enter')
  await p.waitForURL(u => !u.pathname.endsWith('/login'), { timeout: 20000 }); await p.waitForTimeout(1000)

  return p
}
const txt = async (p, sel) => (await p.locator(sel).first().innerText().catch(() => '')).replace(/\s+/g, ' ').trim()
const shot = (p, n, full = false) => p.screenshot({ path: `${OUT}/${n}.jpg`, type: 'jpeg', quality: 60, fullPage: full })
const api = (p, url, method = 'GET', body) => p.evaluate(async ([u, m, bd]) => {
  const x = document.cookie.split('; ').find(c => c.startsWith('XSRF-TOKEN='))?.split('=')[1]
  const cid = document.cookie.split('; ').find(c => c.startsWith('currentCompanyId='))?.split('=')[1]
  const r = await fetch('/api' + u, { method: m, credentials: 'include', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-Locale': 'fr', ...(cid ? { 'X-Company-Id': decodeURIComponent(cid) } : {}), ...(x ? { 'X-XSRF-TOKEN': decodeURIComponent(x) } : {}) }, body: bd ? JSON.stringify(bd) : undefined })
  return { status: r.status, body: await r.json().catch(() => null) }
}, [url, method, body])
async function pick(p, field, option) {
  await p.locator(`${field} .v-field`).first().click(); await p.waitForTimeout(400)
  await p.getByRole('option', { name: option }).first().click(); await p.waitForTimeout(300)
}
async function openContract(p, emp) {
  await p.goto(`${BASE}/company/workforce/employees/${emp}?tab=contract`, { waitUntil: 'networkidle' }); await p.waitForTimeout(1800)
}
async function provisions(p, emp, tag) {
  await openContract(p, emp)
  const card = p.locator('[data-test="regulatory-context"]')
  await card.scrollIntoViewIfNeeded()
  if (await p.locator('[data-test="rc-provisions-toggle"]').count()) { await p.locator('[data-test="rc-provisions-toggle"]').click(); await p.waitForTimeout(500) }
  note(`${tag} catégorie / convention`, `${await txt(p, '[data-test="rc-category-ref"]')} || ${await txt(p, '[data-test="rc-convention"]')}`)
  note(`${tag} dispositions`, await txt(p, '[data-test="rc-provisions"]'))
  await p.locator('[data-test="rc-provisions"]').scrollIntoViewIfNeeded().catch(() => {})
  await shot(p, tag)
}
async function contract(p, emp, fill, tag) {
  await openContract(p, emp)
  if (((await api(p, `/workforce/employees/${emp}/contracts`)).body || []).length) { note(`${tag} déjà créé`, ''); return }
  await p.locator('[data-test="contract-add"]').first().click(); await p.waitForTimeout(1500)
  await p.locator('[data-test="contract-start-date"] input:visible').first().fill('01/11/2026'); await p.keyboard.press('Enter'); await p.keyboard.press('Escape')
  await fill(p); await p.waitForTimeout(400)
  await shot(p, `${tag}-formulaire`)
  const [res] = await Promise.all([
    p.waitForResponse(r => r.url().includes(`/workforce/employees/${emp}/contracts`) && r.request().method() === 'POST', { timeout: 20000 }),
    p.locator('[data-test="contract-submit"]').click(),
  ])
  note(`${tag} création`, res.status()); await p.waitForTimeout(1500)
  await p.locator('[data-test="contract-activate-current"]').first().click(); await p.waitForTimeout(1800)
}

const phase = process.argv[2]
if (phase === 'platform') {
  const p = await login('gov-mgr@leezr.com', { platform: true })
  await p.goto(`${BASE}/platform/workforce/referentials`, { waitUntil: 'networkidle' }); await p.waitForTimeout(1500)
  await p.getByRole('tab', { name: /Conventions/ }).first().click(); await p.waitForTimeout(2000)
  for (const [label, key] of [['Personnel roulant', 'personnel_roulant'], ['Cadre', 'cadre'], ['Employé', 'employe']]) {
    await p.locator(`[data-test="ref-cc-category-add-${IDS.tst1}"]`).click(); await p.waitForTimeout(500)
    await p.locator('[data-test="ref-cat-label"] input').fill(label)
    await p.locator('[data-test="ref-cat-key"] input').fill(key)
    await p.locator('[data-test="ref-cat-source"] input').fill('FICTIF — test du moteur')
    await p.locator('[data-test="ref-cat-submit"]').click(); await p.waitForTimeout(1500)
  }
  note('platform catégories', await txt(p, `[data-test="ref-cc-categories-${IDS.tst1}"]`))
  await p.locator(`[data-test="ref-cc-categories-${IDS.tst1}"]`).scrollIntoViewIfNeeded(); await shot(p, '01-platform-categories')
}
if (phase === 'establishments') {
  const p = await login('owner@leezr.test')
  for (const [name, primary, conv] of [['Siège Paris', true, null], ['Dépôt Réunion', false, /FICTIF Entreposage/]]) {
    await p.goto(`${BASE}/company/workforce/organization/establishments`, { waitUntil: 'networkidle' }); await p.waitForTimeout(1500)
    await p.locator('[data-test="org-est-create"]').first().click(); await p.waitForTimeout(800)
    await p.locator('[data-test="org-est-name"] input').fill(name)
    if (conv) {
      await pick(p, '[data-test="org-est-convention"]', conv)
      await p.locator('[data-test="org-est-activity"] input').fill('Entreposage de marchandises (activité réelle, FICTIF)')
      await p.locator('[data-test="org-est-justification"] textarea').first().fill("Activité principale distincte de celle de l'entreprise (FICTIF)")
      await shot(p, '02-etablissement-convention')
    }
    if (primary) await p.getByLabel(/principal/i).check().catch(() => {})
    await p.locator('[data-test="org-est-submit"]').click(); await p.waitForTimeout(1500)
  }
  note('établissements', await txt(p, '[data-test="org-establishments"]'))
}
if (phase === 'contracts') {
  const p = await login('owner@leezr.test')
  await contract(p, IDS.livreur, async q => {
    await q.locator('[data-test="contract-category"] input').fill('Chauffeur livreur'); await q.keyboard.press('Tab')
    await pick(q, '[data-test="contract-category-ref"]', 'Personnel roulant')
  }, '03-livreur')
  await contract(p, IDS.exploitation, async q => {
    await pick(q, '[data-test="contract-work-model"]', /Forfait jours/)
    await q.locator('[data-test="contract-forfait-days"] input').fill('218')
    await q.locator('[data-test="contract-category"] input').fill('Cadre'); await q.keyboard.press('Tab'); await q.waitForTimeout(400)
    note('exploitation : catégorie normalisée proposée depuis le libellé', await txt(q, '[data-test="contract-category-ref"]'))
  }, '04-exploitation')
  await contract(p, IDS.rh, async q => {
    await q.locator('[data-test="contract-category"] input').fill('Responsable RH'); await q.keyboard.press('Tab')
  }, '05-rh')
  await contract(p, IDS.partiel, async q => {
    await pick(q, '[data-test="contract-time-basis"]', 'Temps partiel')
    await q.locator('[data-test="contract-weekly-hours"] input').fill('24')
    await q.locator('[data-test="contract-category"] input').fill('Employé'); await q.keyboard.press('Tab')
  }, '06-temps-partiel')
  // a convention of its own on the contract : refused without reason, accepted with one
  await contract(p, IDS.exception, async q => {
    await pick(q, '[data-test="contract-convention"]', /FICTIF Entreposage/)
    await q.locator('[data-test="contract-submit"]').click(); await q.waitForTimeout(800)
    note('exception sans motif', await txt(q, '[data-test="contract-convention-reason"]'))
    await q.locator('[data-test="contract-convention-reason"] input').fill('Salarié affecté à l\'entreposage selon accord (FICTIF)')
  }, '07-exception-motivee')
  // a contract attached to the establishment that has its own convention
  await contract(p, IDS.depot, async q => {
    await pick(q, '[data-test="contract-establishment"]', /Dépôt Réunion/)
  }, '08-depot')
  const days = (await api(p, `/workforce/employees/${IDS.exploitation}/contracts`)).body?.[0]
  note('forfait jours créé par le formulaire : durée hebdomadaire', days?.weekly_hours ?? null)
}
if (phase === 'explain') {
  const p = await login('owner@leezr.test')
  await provisions(p, IDS.livreur, '09-livreur-dispositions')
  await provisions(p, IDS.exploitation, '10-exploitation-dispositions')
  await provisions(p, IDS.rh, '11-rh-avant-correspondance')
  await p.locator('[data-test="rc-category-ref-select"] .v-field').first().click(); await p.waitForTimeout(400)
  await p.getByRole('option', { name: /^Cadre/ }).first().click(); await p.waitForTimeout(300)
  await p.locator('[data-test="rc-confirm-category"]').click(); await p.waitForTimeout(2000)
  await provisions(p, IDS.rh, '12-rh-apres-correspondance')
  await provisions(p, IDS.partiel, '13-temps-partiel-dispositions')
  await provisions(p, IDS.exception, '14-exception-motivee')
  await provisions(p, IDS.depot, '15-etablissement-convention')
}
if (phase === 'mobile') {
  const p = await login('owner@leezr.test', { mobile: true })
  await provisions(p, IDS.livreur, '16-mobile-livreur')
  note('mobile débordement', await p.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1))
}
note('erreurs (5xx / JS / console)', errors)
fs.writeFileSync(`${OUT}/../c21-${phase}-log.json`, JSON.stringify(LOG, null, 2))
await b.close()
