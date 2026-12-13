// Conception métier — OBSERVATION ONLY (read paths ; the only writes are none) on the marked clone leezr_audit_p1h.
// Usage : PWFILE=… OUT=… node obs-conception.mjs
import { createRequire } from 'node:module'
import fs from 'node:fs'
const require = createRequire((process.env.LEEZR_ROOT || process.cwd()) + '/package.json')
const { chromium } = require('playwright')
const BASE = 'http://127.0.0.1:8842'
const PW = fs.readFileSync(process.env.PWFILE, 'utf8').trim()
const OUT = process.env.OUT
const LOG = []
const note = (k, v) => { LOG.push({ k, v }); console.log(`[${k}] ${typeof v === 'string' ? v : JSON.stringify(v)}`) }
const b = await chromium.launch({ channel: 'chrome', headless: true })
async function login(email, { platform = false, mobile = false } = {}) {
  const ctx = await b.newContext({ locale: 'fr-FR', timezoneId: 'Europe/Paris', viewport: mobile ? { width: 390, height: 844 } : { width: 1440, height: 1000 } })
  const p = await ctx.newPage()
  await p.goto(BASE + (platform ? '/platform/login' : '/login'), { waitUntil: 'networkidle' })
  await p.fill('input[type="email"]', email); await p.fill('input[type="password"]', PW); await p.keyboard.press('Enter')
  await p.waitForURL(u => !u.pathname.endsWith('/login'), { timeout: 20000 }).catch(() => {})
  await p.waitForTimeout(1500)
  return { p, ctx }
}
const txt = async (p, sel = 'main') => (await p.locator(sel).first().innerText().catch(() => '')).replace(/\s+/g, ' ')
const shot = (p, n) => p.screenshot({ path: `${OUT}/${n}.jpg`, type: 'jpeg', quality: 55 })

{ // ── O1 responsable : convention collective, temps de travail, heures sup
  const { p, ctx } = await login('owner@leezr.test')
  await p.goto(BASE + '/company/workforce/settings/worktime', { waitUntil: 'networkidle' }); await p.waitForTimeout(2500)
  note('O1 Temps de travail — cadre applicable', (await txt(p)).slice(0, 1400)); await shot(p, 'o1-cadre-applicable')
  for (const s of ['rest', 'hours']) {
    const tab = p.locator(`[data-test="wt-section-${s}"]`); if (await tab.count()) { await tab.click(); await p.waitForTimeout(800); note(`O1 section ${s}`, (await txt(p, '[data-test="working-time-setup"]')).slice(0, 900)) }
  }
  await shot(p, 'o1-horaires')
  // O2 planning : actions offered on a published shift (week grid)
  await p.goto(BASE + '/company/workforce/planning', { waitUntil: 'networkidle' }); await p.waitForTimeout(2000)
  await p.locator('[data-test="plan-view-planning"]').click(); await p.waitForTimeout(2500)
  const menu = p.locator('[data-test="shift-menu"]').first()
  if (await menu.count()) { await menu.click(); await p.waitForTimeout(700); note('O2 menu d\'un créneau', (await p.locator('.v-overlay--active .v-list-item').allInnerTexts()).map(x => x.trim())); await shot(p, 'o2-menu-creneau'); await p.keyboard.press('Escape') }
  // O3 absences : the company form (partial day ?)
  await p.goto(BASE + '/company/workforce/leave', { waitUntil: 'networkidle' }); await p.waitForTimeout(2500)
  note('O3 Absences (page)', (await txt(p)).slice(0, 700))
  const add = p.getByRole('button', { name: /Nouvelle|Ajouter|Déclarer|Saisir/i }).first()
  if (await add.count()) { await add.click(); await p.waitForTimeout(1200); note('O3 formulaire d\'absence', (await txt(p, '.v-overlay--active, .v-navigation-drawer--active')).slice(0, 900)); await shot(p, 'o3-formulaire-absence') }
  // O4 timesheet of Recette B3 (overtime, premium hours)
  await p.goto(BASE + '/company/workforce/time?tab=timesheets', { waitUntil: 'networkidle' }); await p.waitForTimeout(2000)
  note('O4 feuilles de temps', (await txt(p)).slice(0, 600))
  // O5 employee file : contract fields (category ? regime ?)
  await p.goto(BASE + '/company/people/employee-1233', { waitUntil: 'networkidle' }); await p.waitForTimeout(2500)
  const contrat = p.getByRole('tab', { name: /Documents & contrats/ }); if (await contrat.count()) { await contrat.click(); await p.waitForTimeout(1500) }
  note('O5 fiche › contrat', (await txt(p)).slice(0, 900)); await shot(p, 'o5-contrat')
  const add2 = p.locator('[data-test="contract-add"]'); if (await add2.count()) { await add2.click(); await p.waitForTimeout(1200); note('O5 formulaire de contrat', (await txt(p, '.v-overlay--active, .v-navigation-drawer--active')).slice(0, 1200)); await shot(p, 'o5-formulaire-contrat') }
  await ctx.close()
}
{ // ── O6 salarié mobile : demande d'absence
  const { p, ctx } = await login('bob@leezr.test', { mobile: true })
  await p.goto(BASE + '/company/workforce/me', { waitUntil: 'networkidle' }); await p.waitForTimeout(2500)
  note('O6 portail salarié', (await txt(p)).slice(0, 700))
  const req = p.getByRole('button', { name: /absence|congé/i }).first()
  if (await req.count()) { await req.click(); await p.waitForTimeout(1200); note('O6 formulaire de demande', (await txt(p, '.v-overlay--active, .v-navigation-drawer--active, .v-dialog')).slice(0, 900)); await shot(p, 'o6-demande-absence-mobile') }
  await ctx.close()
}
{ // ── O7 Platform : market rules, referentials, JobDomain conventions
  const { p, ctx } = await login('admin@leezr.com', { platform: true })
  await p.goto(BASE + '/platform/workforce/referentials', { waitUntil: 'networkidle' }); await p.waitForTimeout(2500)
  note('O7 référentiels Workforce', (await txt(p)).slice(0, 1200)); await shot(p, 'o7-referentiels')
  await p.goto(BASE + '/platform/markets/FR', { waitUntil: 'networkidle' }); await p.waitForTimeout(2500)
  note('O7 Market FR', (await txt(p)).slice(0, 900))
  const rules = p.getByRole('tab', { name: /Règles|Rules|Workforce|Travail/i }).first(); if (await rules.count()) { await rules.click(); await p.waitForTimeout(1500); note('O7 Market FR › règles', (await txt(p)).slice(0, 1500)); await shot(p, 'o7-market-fr-regles') }
  await p.goto(BASE + '/platform/jobdomains', { waitUntil: 'networkidle' }); await p.waitForTimeout(2000)
  const logi = p.getByText(/Logistique/i).first(); if (await logi.count()) { await logi.click(); await p.waitForTimeout(2500) }
  note('O7 JobDomain (url)', p.url())
  const tabs = await p.getByRole('tab').allInnerTexts(); note('O7 JobDomain onglets', tabs.map(x => x.trim()))
  for (const name of tabs.filter(x => /Identit|Convention|Général/i.test(x)).slice(0, 1)) { await p.getByRole('tab', { name }).first().click(); await p.waitForTimeout(1500) }
  note('O7 JobDomain › identité / conventions', (await txt(p)).slice(0, 1500)); await shot(p, 'o7-jobdomain-conventions')
  await ctx.close()
}
fs.writeFileSync(`${OUT}/observations-log.json`, JSON.stringify(LOG, null, 1))
await b.close()
