// ADR-914 phase A — journeys measured with real clicks in the sidebar (before / after servers). For each journey :
// reached or not, number of clicks from the Home page, final address. Read only.
//   PWFILE=<file> BASE=http://127.0.0.1:8885 OUT=<file.json> node pa-journeys.mjs
import { createRequire } from 'node:module'
import fs from 'node:fs'

const require = createRequire((process.env.LEEZR_ROOT || process.cwd()) + '/package.json')
const { chromium } = require('playwright')
const PW = fs.readFileSync(process.env.PWFILE, 'utf8').trim()
const BASE = process.env.BASE
const AFTER = process.env.TAG === 'after' // the menu differs between the two versions : the steps follow each version's menu

// [journey, email, target path regexp, labels to click in order (first match among the alternatives)]
const JOURNEYS = [
  ['décider (liste) depuis l’Accueil', 'owner@leezr.test', /\/company\/workforce\/requests/, [['À décider', 'Congés']]],
  ['ouvrir les fonctionnalités', 'owner@leezr.test', /\/company\/modules/, AFTER ? [['Réglages'], ['#settings-entry-modules']] : [['Modules']]],
  ['ouvrir les absences (RH sans « demander pour soi »)', 'u-abs-noconf@leezr-test.invalid', /\/company\/workforce\/leave/, [['Planning & temps'], ['Absences']]],
  ['ouvrir le registre des contrats (planning seul)', 'u-planning@leezr-test.invalid', /\/company\/workforce\/contracts/, [['Équipe'], ['Contrats']]],
  ['ouvrir les paramètres RH (manager)', 'manager@leezr.test', /\/company\/workforce\/settings/, [['Réglages'], ['Paramètres RH']]],
  ['ouvrir la journée de l’équipe', 'owner@leezr.test', /\/company\/workforce\/cockpit/, AFTER ? [['Planning & temps'], ['Aujourd\'hui']] : [['Équipe'], ['Vue RH']]],
]

const browser = await chromium.launch({ channel: 'chrome', headless: true })
const out = []
for (const [name, email, target, steps] of JOURNEYS) {
  const ctx = await browser.newContext({ viewport: { width: 1440, height: 900 }, locale: 'fr-FR' })
  const p = await ctx.newPage()
  await p.goto(`${BASE}/login`, { waitUntil: 'networkidle' })
  await p.fill('input[type="email"]', email); await p.fill('input[type="password"]', PW); await p.keyboard.press('Enter')
  await p.waitForURL(u => !u.pathname.endsWith('/login'), { timeout: 30000 }).catch(() => {})
  await p.goto(`${BASE}/home`, { waitUntil: 'networkidle' }); await p.waitForTimeout(1500)
  let clicks = 0
  for (const alternatives of steps) {
    if (target.test(new URL(p.url()).pathname)) break
    let done = false
    for (const label of alternatives) {
      if (label.startsWith('#')) { // an entry of the Settings hub, by its test hook (its label equals the section's)
        const el = p.locator(`[data-test="${label.slice(1)}"]`).first()
        if (await el.count()) { await el.scrollIntoViewIfNeeded(); await el.click(); clicks++; done = true; await p.waitForTimeout(1400) }
        if (done) break
        continue
      }
      const nav = p.locator('.layout-vertical-nav').getByText(label, { exact: true }).first()
      const main = p.locator('main, .layout-page-content').getByText(label, { exact: true }).first()
      const card = p.locator('[data-settings-section] .v-list-item').getByText(label, { exact: true }).first()
      for (const loc of [nav, card, main]) {
        if (!done && await loc.isVisible().catch(() => false)) { await loc.click(); clicks++; done = true; await p.waitForTimeout(1400) }
      }
      if (done) break
    }
  }
  const final = new URL(p.url()).pathname
  out.push({ journey: name, profile: email.split('@')[0], reached: target.test(final), clicks, final, refused: final.includes('403') })
  await ctx.close()
}
await browser.close()
fs.writeFileSync(process.env.OUT, JSON.stringify(out, null, 1))
for (const r of out) console.log(`${r.reached ? 'OK ' : 'NON'} ${r.clicks} clic(s) · ${r.journey} [${r.profile}] → ${r.final}`)
