// C3 (ADR-907) — browser recipe on a MARKED clone (127.0.0.1:8842), real clicks. Usage :
//   PWFILE=… OUT=… IDS='{"lea":…}' node c3-recipe.mjs <owner|manager|employee>
// owner : the eight reference cases from the planning (« Voir la journée »), the Vue RH and Temps & pointages ;
// manager : the same panel within his rights ; employee : « Ma journée » on a phone, then the justification.
import { createRequire } from 'node:module'
import fs from 'node:fs'
const require = createRequire((process.env.LEEZR_ROOT || process.cwd()) + '/package.json')
const { chromium } = require('playwright')
const BASE = 'http://127.0.0.1:8842'
const PW = fs.readFileSync(process.env.PWFILE, 'utf8').trim()
const { OUT } = process.env
const IDS = JSON.parse(process.env.IDS)
const LOG = []
const note = (k, v) => { LOG.push({ k, v }); console.log(`[${k}] ${typeof v === 'string' ? v : JSON.stringify(v)}`) }
const b = await chromium.launch({ channel: 'chrome', headless: true })
const errors = []
async function login(email, { mobile = false } = {}) {
  const ctx = await b.newContext({ locale: 'fr-FR', timezoneId: 'Europe/Paris', viewport: mobile ? { width: 390, height: 844 } : { width: 1440, height: 1000 }, ...(mobile ? { isMobile: true, hasTouch: true } : {}) })
  const p = await ctx.newPage()
  p.on('pageerror', e => errors.push(`js ${email} ${e.message}`))
  p.on('response', r => { const u = r.url(); if (u.includes('/api/') && r.status() >= 500) errors.push(`${r.status()} ${new URL(u).pathname}`) })
  await p.goto(BASE + '/login', { waitUntil: 'networkidle' })
  await p.fill('input[type="email"]', email); await p.fill('input[type="password"]', PW); await p.keyboard.press('Enter')
  await p.waitForURL(u => !u.pathname.endsWith('/login'), { timeout: 20000 })
  await p.waitForTimeout(1200)

  return p
}
const txt = async (p, sel) => (await p.locator(sel).first().innerText().catch(() => '')).replace(/\s+/g, ' ')
const shot = (p, n) => p.screenshot({ path: `${OUT}/${n}.jpg`, type: 'jpeg', quality: 60 })
const drawer = '[data-test="workday-drawer"]'
async function openDay(p, emp, date) {
  await p.goto(`${BASE}/company/workforce/planning?date=${date}`, { waitUntil: 'networkidle' }); await p.waitForTimeout(1500)
  const cell = p.locator(`[data-emp="${emp}"][data-date="${date}"]`).first()
  await cell.scrollIntoViewIfNeeded()
  await cell.locator('[data-test="shift-menu"]').first().click()
  await p.locator('[data-test="open-workday"]').click()
  await p.locator(`${drawer} [data-test="workday-totals"]`).waitFor({ timeout: 15000 }); await p.waitForTimeout(600)
}
async function pick(p, field, option) {
  await p.locator(field).first().click(); await p.waitForTimeout(300)
  await p.getByRole('option', { name: option }).first().click(); await p.waitForTimeout(300)
}
async function decide(p, qualification, reason, type = null) {
  const d = p.locator('[data-test="presence-incident-drawer"]')
  await d.locator('[data-test="presence-qualification"]').waitFor({ timeout: 15000 })
  await pick(p, '[data-test="presence-incident-drawer"] [data-test="presence-qualification"]', qualification)
  if (type) await pick(p, '[data-test="presence-incident-drawer"] [data-test="presence-absence-type"]', type)
  await d.locator('[data-test="presence-reason"] textarea').first().fill(reason)
  await d.locator('[data-test="presence-decide"]').click(); await p.waitForTimeout(2000)
  await p.keyboard.press('Escape'); await p.waitForTimeout(800)
}

const phase = process.argv[2]
if (phase === 'owner') {
  const p = await login('owner@leezr.test')
  // 1 — early departure : 3 h worked kept, the 5 h left qualified as a partial absence
  await openDay(p, IDS.lea, '2026-11-24')
  note('1 Léa avant', await txt(p, `${drawer} [data-test="workday-totals"]`)); await shot(p, '1-lea-avant')
  await p.locator(`${drawer} [data-test^="workday-qualify-"]`).first().click()
  await decide(p, 'Absence partielle', 'Malaise, rentrée chez elle (recette C3)', 'Maladie')
  await openDay(p, IDS.lea, '2026-11-24')
  note('1 Léa après', await txt(p, `${drawer} [data-test="workday-segments"]`) + ' | ' + await txt(p, `${drawer} [data-test="workday-totals"]`)); await shot(p, '1-lea-apres')
  // 4 — late arrival
  await openDay(p, IDS.tom, '2026-11-24')
  note('4 Tom', await txt(p, `${drawer} [data-test="workday-segments"]`) + ' | ' + await txt(p, `${drawer} [data-test="workday-totals"]`)); await shot(p, '4-tom-retard')
  // 5 — worked during an approved absence : conflict → presence confirmed (the one-day absence is cancelled)
  await openDay(p, IDS.ines, '2026-11-24')
  note('5 Inès avant', await txt(p, `${drawer} [data-test="workday-segments"]`)); await shot(p, '5-ines-conflit')
  await p.locator(`${drawer} [data-test="workday-resolve"]`).first().click()
  await decide(p, 'Présence confirmée', 'Venue travailler, arrêt levé (recette C3)')
  await openDay(p, IDS.ines, '2026-11-24')
  note('5 Inès après', await txt(p, `${drawer} [data-test="workday-totals"]`)); await shot(p, '5-ines-resolu')
  // 6 — several periods, a break, a partial absence declared on the missing end of the afternoon
  await openDay(p, IDS.max, '2026-11-24')
  note('6 Max avant', await txt(p, `${drawer} [data-test="workday-segments"]`))
  await p.locator(`${drawer} [data-test="workday-declare-absence"]`).click(); await p.waitForTimeout(400)
  await pick(p, `${drawer} [data-test="workday-absence-type"]`, 'Maladie')
  await p.locator(`${drawer} [data-test="workday-whole-day"] input`).uncheck()
  await p.locator(`${drawer} [data-test="workday-from"] input`).fill('16:00'); await p.locator(`${drawer} [data-test="workday-to"] input`).fill('18:00')
  await p.locator(`${drawer} [data-test="workday-reason"] textarea`).first().fill('Rendez-vous médical (recette C3)')
  await p.locator(`${drawer} [data-test="workday-submit"]`).click(); await p.waitForTimeout(1800)
  note('6 Max après', await txt(p, `${drawer} [data-test="workday-segments"]`) + ' | ' + await txt(p, `${drawer} [data-test="workday-totals"]`)); await shot(p, '6-max-periodes')
  // 7 — night across midnight on the DST night
  await openDay(p, IDS.nuit, '2026-10-24')
  note('7 Noé', await txt(p, `${drawer} [data-test="workday-totals"]`) + ' | ' + await txt(p, `${drawer} [data-test="workday-segments"]`)); await shot(p, '7-nuit-changement-heure')
  // 8 — correction after validation = dated regularisation
  await openDay(p, IDS.val, '2026-11-23')
  await p.locator(`${drawer} [data-test="workday-regularize"]`).click(); await p.waitForTimeout(400)
  await p.locator(`${drawer} [data-test="workday-from"] input`).fill('17:00'); await p.locator(`${drawer} [data-test="workday-to"] input`).fill('18:00')
  await p.locator(`${drawer} [data-test="workday-reason"] textarea`).first().fill('Inventaire non pointé (recette C3)')
  await p.locator(`${drawer} [data-test="workday-submit"]`).click(); await p.waitForTimeout(1800)
  note('8 Val', await txt(p, drawer)); await shot(p, '8-val-regularisation')
  // 2 + 3 — absence announced before tomorrow's shift, then a replacement ; coverage recomputed
  await openDay(p, IDS.bruno, '2026-11-26')
  await p.locator(`${drawer} [data-test="workday-declare-absence"]`).click(); await p.waitForTimeout(400)
  await pick(p, `${drawer} [data-test="workday-absence-type"]`, 'Maladie')
  await p.locator(`${drawer} [data-test="workday-reason"] textarea`).first().fill('A appelé à 7 h, fièvre (recette C3)')
  await p.locator(`${drawer} [data-test="workday-submit"]`).click(); await p.waitForTimeout(1800)
  note('2 Bruno absence', await txt(p, `${drawer} [data-test="workday-totals"]`)); await shot(p, '2-bruno-absence-declaree')
  await replaceStep(p)
}
async function replaceStep(p) {
  await p.locator(`${drawer} [data-test="workday-replace"]`).click(); await p.waitForTimeout(2500) // the day panel closes while the replacement panel opens
  const nadia = p.locator('[data-test="replacement-candidate"]:visible', { hasText: 'Nadia Remplaçante' }).first()
  await nadia.waitFor({ timeout: 20000 }); await nadia.evaluate(el => el.scrollIntoView({ block: 'center' })); await p.waitForTimeout(300); await nadia.click(); await p.waitForTimeout(400)
  await shot(p, '3-remplacement-choix')
  await p.locator('[data-test="confirm-replacement"]:visible').first().click(); await p.waitForTimeout(2500)
  // the need of the day is 1 and another person already covers it : the existing overstaffing confirmation (ADR-906)
  const over = p.getByRole('button', { name: /Confirmer malgré le dépassement/ })
  if (await over.count()) { await shot(p, '3-depassement-besoin'); await over.first().click(); await p.waitForTimeout(2500) }
  await openDay(p, IDS.bruno, '2026-11-26')
  note('3 Bruno remplacé', await txt(p, drawer)); await shot(p, '3-bruno-remplace')
  await p.keyboard.press('Escape'); await p.waitForTimeout(500)
  note('3 couverture jeudi 26', await txt(p, 'main'))
  // Vue RH and Temps & pointages : the same panel
  await p.goto(`${BASE}/company/workforce/cockpit`, { waitUntil: 'networkidle' }); await p.waitForTimeout(1500)
  await shot(p, '9-vue-rh')
  await p.goto(`${BASE}/company/workforce/time`, { waitUntil: 'networkidle' }); await p.waitForTimeout(1500)
  const dayBtn = p.locator('[data-test^="time-day-"]').first()
  if (await dayBtn.count()) { await dayBtn.click(); await p.waitForTimeout(1500); note('9 Temps & pointages → journée', await txt(p, `${drawer} [data-test="workday-totals"]`)); await shot(p, '9-temps-journee') }
}
if (phase === 'owner2') {
  const p = await login('owner@leezr.test')
  await openDay(p, IDS.bruno, '2026-11-26')
  note('2 Bruno absence (déjà déclarée)', await txt(p, `${drawer} [data-test="workday-totals"]`))
  await replaceStep(p)
}
if (phase === 'recapture') {
  // after the UI fixes : Léa's qualified day (no « Remplacer » on a past day) and the grid (partial absence = chip, no red conflict)
  const p = await login('owner@leezr.test')
  await openDay(p, IDS.lea, '2026-11-24')
  note('1 Léa après (recapture)', await txt(p, drawer)); await shot(p, '1-lea-apres')
  await p.keyboard.press('Escape'); await p.waitForTimeout(800)
  const cell = p.locator(`[data-emp="${IDS.lea}"][data-date="2026-11-24"]`).first()
  await cell.scrollIntoViewIfNeeded(); await p.waitForTimeout(400)
  note('1 Léa grille', { conflict: await cell.locator('.wk-shift--conflict').count(), text: await txt(p, `[data-emp="${IDS.lea}"][data-date="2026-11-24"]`) })
  await shot(p, '1-lea-grille')
}
if (phase === 'manager') {
  const p = await login('manager@leezr.test')
  await p.goto(`${BASE}/company/workforce/planning?date=2026-11-24`, { waitUntil: 'networkidle' }); await p.waitForTimeout(1500)
  const cell = p.locator(`[data-emp="${IDS.tom}"][data-date="2026-11-24"]`)
  note('manager voit la ligne de Tom', await cell.count())
  if (await cell.count()) { await openDay(p, IDS.tom, '2026-11-24'); note('manager journée Tom', await txt(p, drawer)); await shot(p, 'm-manager-tom') }
  else await shot(p, 'm-manager-planning')
}
if (phase === 'employee') {
  const p = await login('bob@leezr.test', { mobile: true })
  await p.goto(`${BASE}/company/workforce/me`, { waitUntil: 'networkidle' }); await p.waitForTimeout(1500)
  await p.locator('[data-test="my-workday-date"] input').fill('2026-11-24')
  await p.locator('[data-test="my-workday-open"]').click()
  await p.locator(`${drawer} [data-test="workday-totals"]`).waitFor({ timeout: 15000 }); await p.waitForTimeout(800)
  note('Bob ma journée', await txt(p, drawer)); await shot(p, 'e-bob-ma-journee-mobile')
  await p.keyboard.press('Escape'); await p.waitForTimeout(500)
  note('Bob à justifier', await txt(p, '[data-test="my-presence-incidents"], main')); await shot(p, 'e-bob-a-justifier-mobile')
}
note('erreurs (5xx / JS)', errors)
fs.writeFileSync(`${OUT}/../c3-${phase}-log.json`, JSON.stringify(LOG, null, 2))
await b.close()
