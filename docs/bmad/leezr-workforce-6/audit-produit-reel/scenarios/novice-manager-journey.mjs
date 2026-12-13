import { createRequire } from 'node:module'; import fs from 'node:fs'
const require = createRequire((process.env.LEEZR_ROOT || process.cwd()) + '/package.json'); const { chromium } = require('playwright')
const BASE = 'http://127.0.0.1:8842', PW = fs.readFileSync(process.env.PWFILE, 'utf8').trim(), OUT = process.env.OUT
const b = await chromium.launch({ channel: 'chrome', headless: true }); const R = { steps: [], uniq: 'Zoé' + String(Date.now()).slice(-4) }
const p = await (await b.newContext({ locale: 'fr-FR', timezoneId: 'Europe/Paris', viewport: { width: 1440, height: 1000 } })).newPage(); const errs = []; p.on('pageerror', e => errs.push(e.message.slice(0, 100)))
let clicks = 0; const step = (name, ok, note = '') => { R.steps.push({ name, ok, clicks, url: p.url().replace(BASE, ''), note }); clicks = 0 }
const c = async loc => { await loc.click({ timeout: 8000 }); clicks++; await p.waitForTimeout(900) }
await p.goto(BASE + '/login', { waitUntil: 'networkidle' }); await p.fill('input[type="email"]', 'owner@leezr.test'); await p.fill('input[type="password"]', PW); await p.keyboard.press('Enter'); await p.waitForURL(u => !u.pathname.endsWith('/login')); await p.waitForTimeout(1500)
// 1. add an employee (from home : does a novice find « Personnes » ?)
try {
  await p.goto(BASE + '/company/people', { waitUntil: 'networkidle' }); clicks++; await p.waitForTimeout(1500)
  await c(p.locator('[data-test="people-add"]')); await c(p.locator('[data-test="people-add-quick"]'))
  await p.locator('[data-test="person-add-first-name"] input').fill(R.uniq); await p.locator('[data-test="person-add-last-name"] input').fill('Audit')
  await c(p.locator('[data-test="person-add-access-no"]').first())
  const hd = p.locator('[data-test="person-add-hire-date"] input').first(); await hd.click(); await hd.fill(new Date().toLocaleDateString('sv-SE')); await p.keyboard.press('Escape'); await p.waitForTimeout(400)
  R.submitEnabled = await p.locator('[data-test="person-add-submit"]').first().isEnabled()
  const [r] = await Promise.all([p.waitForResponse(x => x.request().method() === 'POST' && /\/api\//.test(x.url()) && !/notifications|widgets|heartbeat/.test(x.url()), { timeout: 15000 }).catch(() => null), c(p.locator('[data-test="person-add-submit"]'))])
  R.addStatus = r ? r.status() : 'no request'; await p.waitForTimeout(2000)
  step('Ajouter un salarié', R.addStatus < 400, `réponse ${R.addStatus}`)
  await p.screenshot({ path: `${OUT}/n1-after-add.jpg`, type: 'jpeg', quality: 55 })
  R.afterAddUrl = p.url().replace(BASE, '')
} catch (e) { step('Ajouter un salarié', false, e.message.slice(0, 120)) }
// 2. contract on the new file (if we landed on it) else search
try {
  if (!/people\/employee-/.test(p.url())) { await p.goto(BASE + '/company/people?q=' + R.uniq + '', { waitUntil: 'networkidle' }); clicks++; await p.waitForTimeout(1500); await c(p.locator('tbody tr, [data-test^="people-row"]').filter({ hasText: 'Inès' }).first()) }
  R.fileUrl = p.url().replace(BASE, '')
  await c(p.getByRole('tab', { name: /Contrat/ }).first())
  await c(p.locator('[data-test="contract-add"]'))
  await p.waitForTimeout(800); await p.screenshot({ path: `${OUT}/n2-contract-form.jpg`, type: 'jpeg', quality: 55 })
  const [r] = await Promise.all([p.waitForResponse(x => /contracts$/.test(x.url()) && x.request().method() === 'POST', { timeout: 15000 }).catch(() => null), c(p.locator('[data-test="contract-submit"]'))])
  R.contractStatus = r ? [r.status(), (await r.json().catch(() => ({})))?.message] : 'no request'
  await p.waitForTimeout(1500)
  const act = p.locator('[data-test="contract-activate-current"], [data-test="contract-activate"]').first()
  if (await act.count()) { await c(act); await p.waitForTimeout(1500) }
  step('Attribuer un contrat', Array.isArray(R.contractStatus) && R.contractStatus[0] < 400, JSON.stringify(R.contractStatus))
  await p.screenshot({ path: `${OUT}/n2-contract-done.jpg`, type: 'jpeg', quality: 55, fullPage: true })
} catch (e) { step('Attribuer un contrat', false, e.message.slice(0, 120)) }
// 3. configure time tracking for her (where ? person file « Temps » tab)
try {
  await c(p.getByRole('tab', { name: /Temps/ }).first()); await p.waitForTimeout(1200)
  R.timeTab = (await p.locator('main').innerText()).replace(/\s+/g, ' ').match(/(Pointage horaire|Suivi journalier|Sans pointage)[^.]{0,80}/)?.[0] || null
  R.changePolicyButton = await p.getByRole('button', { name: /Modifier|Changer|Exception/ }).count()
  step('Configurer son pointage', !!R.timeTab, `mode affiché : ${R.timeTab} · boutons de modification visibles : ${R.changePolicyButton}`)
  await p.screenshot({ path: `${OUT}/n3-time-tab.jpg`, type: 'jpeg', quality: 55, fullPage: true })
} catch (e) { step('Configurer son pointage', false, e.message.slice(0, 120)) }
// 4. plan her (planning → new shift)
try {
  await p.goto(BASE + '/company/workforce/planning', { waitUntil: 'networkidle' }); clicks++; await p.waitForTimeout(2000)
  await c(p.getByRole('button', { name: /Nouveau créneau/ }).first())
  await p.waitForTimeout(800)
  const empSel = p.locator('[data-test="shift-employee"]'); await c(empSel); await p.keyboard.type(R.uniq); await p.waitForTimeout(1200)
  const opt = p.locator('.v-overlay--active .v-list-item').filter({ hasText: R.uniq }).first(); R.inesSelectable = await opt.count()
  if (R.inesSelectable) await c(opt)
  R.shiftFormText = (await p.locator('.v-navigation-drawer--active').last().innerText().catch(() => '')).replace(/\s+/g, ' ').slice(0, 300)
  await p.screenshot({ path: `${OUT}/n4-new-shift.jpg`, type: 'jpeg', quality: 55 })
  step('Créer son planning', R.inesSelectable > 0, R.inesSelectable ? 'sélectionnable' : 'la nouvelle salariée n’apparaît pas dans la liste')
} catch (e) { step('Créer son planning', false, e.message.slice(0, 120)) }
// 5. download the month's hours (Temps & pointages → Exporter)
try {
  await p.goto(BASE + '/company/workforce/time', { waitUntil: 'networkidle' }); clicks++; await p.waitForTimeout(1500)
  await c(p.locator('[data-test="time-export-open"]'))
  R.exportDialog = (await p.locator('[data-test="time-export-dialog"]').innerText().catch(() => '')).replace(/\s+/g, ' ').slice(0, 300)
  await c(p.locator('[data-test="time-export-preview"]').first().or(p.getByRole('button', { name: /Aperçu/ }).first()))
  await p.waitForTimeout(1500); await p.screenshot({ path: `${OUT}/n5-export.jpg`, type: 'jpeg', quality: 55 })
  step('Télécharger les heures du mois', true, R.exportDialog.slice(0, 120))
} catch (e) { step('Télécharger les heures du mois', false, e.message.slice(0, 120)) }
R.errs = errs
console.log(JSON.stringify(R, null, 1)); await b.close()
