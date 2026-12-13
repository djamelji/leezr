// Finalisation Lot 2 (ADR-907) — browser recipe on the MARKED clone (FICTITIOUS) : a driver (Collab Interne 1218, main
// position « Livreur ») becomes internal trainer ; tomorrow morning delivery, afternoon training ; the planning says
// which function each shift exercises ; the trainer function is removed at a future date ; a shift as trainer after that
// date is refused. Owner, desktop + mobile.
import { createRequire } from 'node:module'
import fs from 'node:fs'
const require = createRequire((process.env.LEEZR_ROOT || process.cwd()) + '/package.json')
const { chromium } = require('playwright')
const { BASE, OUT } = process.env
const PW = fs.readFileSync(process.env.PWFILE, 'utf8').trim()
const LOG = [], errors = []
const note = (k, v) => { LOG.push({ k, v }); console.log(`[${k}] ${typeof v === 'string' ? v : JSON.stringify(v)}`) }
const b = await chromium.launch({ channel: 'chrome', headless: true })
const ctx = await b.newContext({ locale: 'fr-FR', viewport: { width: 1440, height: 900 } })
const o = await ctx.newPage()
o.on('pageerror', e => errors.push(`js ${e.message}`))
o.on('response', r => { if (r.url().includes('/api/') && r.status() >= 500) errors.push(`${r.status()} ${new URL(r.url()).pathname}`) })
await o.goto(BASE + '/login', { waitUntil: 'networkidle' }); await o.fill('input[type="email"]', 'owner@leezr.test'); await o.fill('input[type="password"]', PW); await o.keyboard.press('Enter'); await o.waitForURL(u => !u.pathname.endsWith('/login'))
const shot = (p, n) => p.screenshot({ path: `${OUT}/${n}.jpg`, type: 'jpeg', quality: 55 })
const txt = async (p, sel) => (await p.locator(sel).first().innerText().catch(() => '')).replace(/\s+/g, ' ').trim().slice(0, 400)
const toast = async p => (await p.locator('.v-snackbar__content').last().innerText().catch(() => '')).replace(/\s+/g, ' ').trim()
const setDate = (p, scope, v) => p.locator(scope).first().evaluate((root, v) => { const el = [...root.querySelectorAll('input')].find(i => i._flatpickr); el._flatpickr.setDate(v, true) }, v)
const iso = d => d.toISOString().slice(0, 10)
const tomorrow = iso(new Date(Date.now() + 2 * 864e5)) // Saturday 28 : no shift yet for him (the C2.3 fixture fills Mon–Fri)
const later = iso(new Date(Date.now() + 10 * 864e5))
const after = iso(new Date(Date.now() + 12 * 864e5))

// 1. the file : add « Formateur interne » (permanent, allowance), the main position stays
await o.goto(BASE + '/company/people/employee-1218/employment', { waitUntil: 'networkidle' }); await o.waitForTimeout(2500)
await o.locator('[data-test="functions-panel"]').scrollIntoViewIfNeeded()
note('1a. poste principal', await txt(o, '[data-test="functions-main"]'))
await o.locator('[data-test="functions-add"]').click(); await o.waitForTimeout(400)
await o.locator('[data-test="functions-role"]').click(); await o.getByRole('option', { name: 'Formateur interne' }).click()
await o.locator('.v-dialog input[type="number"]').first().fill('80')
await o.locator('.v-dialog').getByLabel('Motif').fill('Formation des nouveaux livreurs')
await o.locator('[data-test="functions-save"]').click(); await o.waitForTimeout(1500)
note('1b. fonctions', await txt(o, '[data-test="functions-panel"]'))
await shot(o, '01-fiche-fonction-ajoutee')

// 2. planning : tomorrow 07:00–12:00 as Livreur, 13:00–16:00 as Formateur interne (drawer, function select)
async function createShift(from, to, fn) {
  await o.goto(BASE + '/company/workforce/planning', { waitUntil: 'networkidle' }); await o.waitForTimeout(2500)
  await o.locator('[data-test="shift-add"]').click(); await o.waitForTimeout(600)
  await o.locator('[data-test="shift-employee"] input').fill('Collab'); await o.waitForTimeout(600); await o.getByRole('option', { name: /Collab Interne/ }).first().click()
  await setDate(o, '[data-test="shift-date"]', tomorrow); await o.waitForTimeout(800)
  await o.locator('[data-test="shift-start"] input').fill(from); await o.locator('[data-test="shift-end"] input').fill(to)
  await o.locator('[data-test="shift-function"]').waitFor({ timeout: 8000 })
  await o.locator('[data-test="shift-function"]').click(); await o.getByRole('option', { name: new RegExp(fn) }).click()
  const [r] = await Promise.all([o.waitForResponse(x => /\/planning\/shifts$/.test(x.url()) && x.request().method() === 'POST'), o.locator('[data-test="shift-submit"]').click()])
  await o.waitForTimeout(1200)

  const j = await r.json().catch(() => ({}))

  return [r.status(), j.job_role_id ?? j.message ?? null]
}
note('2a. matin livraison', await createShift('07:00', '12:00', 'Livreur'))
note('2b. après-midi formation', await createShift('13:00', '16:00', 'Formateur interne'))
await o.locator('[data-test="shift-menu"]').first().waitFor({ timeout: 5000 }).catch(() => {})
await o.locator('[data-test="grid-search"] input').fill('Collab').catch(() => {}); await o.waitForTimeout(800)
note('2c. grille (titres de fonction)', (await o.locator('.plan-shift').allInnerTexts().catch(() => [])).map(x => x.replace(/\s+/g, ' ')).filter(x => /Livreur|Formateur/.test(x)))
await o.locator('.plan-shift', { hasText: 'Formateur' }).first().scrollIntoViewIfNeeded().catch(() => {}); await shot(o, '02-planning-livraison-et-formation')
await o.goto(BASE + '/company/people/employee-1218/employment', { waitUntil: 'networkidle' }); await o.waitForTimeout(2500)
note('2d. heures par fonction', await txt(o, '[data-test="functions-planned"]'))

// 3. removal at a future date ; a training shift after that date is refused
await o.locator('[data-test="functions-panel"]').scrollIntoViewIfNeeded()
await o.locator('[data-test^="functions-end-"]').first().click(); await o.waitForTimeout(400)
await setDate(o, '[data-test="functions-end-date"]', later)
await o.locator('[data-test="functions-tr-reason"] input').fill('Fin du programme de formation')
await o.locator('[data-test="functions-tr-confirm"]').click(); await o.waitForTimeout(1500)
note('3a. retrait programmé', await txt(o, '[data-test="functions-panel"]'))
await shot(o, '03-fiche-retrait-programme')
const refused = await o.evaluate(async ({ d }) => { const g = n => (document.cookie.match(new RegExp(n + '=([^;]+)')) || [])[1]
  const r = await fetch('/api/workforce/planning/shifts', { method: 'POST', credentials: 'include', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': decodeURIComponent(g('XSRF-TOKEN') || ''), 'X-Company-Id': decodeURIComponent(g('currentCompanyId') || '') },
    body: JSON.stringify({ employee_id: 1218, date: d, start_at: `${d} 13:00:00`, end_at: `${d} 16:00:00`, timezone: 'Europe/Paris', job_role_id: Number((await (await fetch('/api/workforce/job-roles', { headers: { Accept: 'application/json', 'X-Company-Id': decodeURIComponent(g('currentCompanyId') || '') }, credentials: 'include' })).json()).find(j => j.title === 'Formateur interne')?.id) }) })

  return [r.status, (await r.json()).message] }, { d: after })
note('3b. formation après le retrait', refused)
// mobile view of the file
const m = await (await b.newContext({ locale: 'fr-FR', viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true, storageState: await ctx.storageState() })).newPage()
await m.goto(BASE + '/company/people/employee-1218/employment', { waitUntil: 'networkidle' }); await m.waitForTimeout(2500)
await m.locator('[data-test="functions-panel"]').scrollIntoViewIfNeeded(); await shot(m, '04-mobile-fonctions')
note('errors', errors)
fs.writeFileSync(`${OUT}/l2-recipe-log.json`, JSON.stringify(LOG, null, 1))
await b.close()
