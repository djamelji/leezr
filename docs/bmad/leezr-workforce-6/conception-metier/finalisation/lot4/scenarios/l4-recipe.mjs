// Finalisation Lot 4 (ADR-907) — browser recipe on the MARKED clone (FICTITIOUS, l4-fixture.php) :
//  Lucie (forfait jours, period from 1 June) declares her days on her phone ; her file shows the contractual period,
//  the balance, then a workload review « heavy, rest not respected » raises alerts ; Testor (forfait heures 20 h / month)
//  shows the overrun to qualify ; a payroll preparation shows the refused lines and their reasons.
import { createRequire } from 'node:module'
import fs from 'node:fs'
const require = createRequire((process.env.LEEZR_ROOT || process.cwd()) + '/package.json')
const { chromium } = require('playwright')
const { BASE, OUT } = process.env
const PW = fs.readFileSync(process.env.PWFILE, 'utf8').trim()
const LOG = [], errors = []
const note = (k, v) => { LOG.push({ k, v }); console.log(`[${k}] ${typeof v === 'string' ? v : JSON.stringify(v)}`) }
const b = await chromium.launch({ channel: 'chrome', headless: true })
async function login(email, mobile = false) {
  const p = await (await b.newContext({ locale: 'fr-FR', viewport: mobile ? { width: 390, height: 844 } : { width: 1440, height: 900 }, isMobile: mobile, hasTouch: mobile })).newPage()
  p.on('pageerror', e => errors.push(`${email} js ${e.message}`))
  p.on('response', r => { if (r.url().includes('/api/') && r.status() >= 500) errors.push(`${email} ${r.status()} ${new URL(r.url()).pathname}`) })
  await p.goto(BASE + '/login', { waitUntil: 'networkidle' }); await p.fill('input[type="email"]', email); await p.fill('input[type="password"]', PW); await p.keyboard.press('Enter')
  await p.waitForURL(u => !u.pathname.endsWith('/login'), { timeout: 20000 }); await p.waitForTimeout(1000)

  return p
}
const shot = (p, n) => p.screenshot({ path: `${OUT}/${n}.jpg`, type: 'jpeg', quality: 55 })
const txt = async (p, sel) => (await p.locator(sel).first().innerText().catch(() => '')).replace(/\s+/g, ' ').trim().slice(0, 500)
const api = (p, m, path, body) => p.evaluate(async ({ m, path, body }) => { const g = n => (document.cookie.match(new RegExp(n + '=([^;]+)')) || [])[1]; const r = await fetch(path, { method: m, credentials: 'include', headers: { Accept: 'application/json', 'X-Locale': 'fr', 'X-XSRF-TOKEN': decodeURIComponent(g('XSRF-TOKEN') || ''), 'X-Company-Id': decodeURIComponent(g('currentCompanyId') || ''), ...(body ? { 'Content-Type': 'application/json' } : {}) }, body: body ? JSON.stringify(body) : undefined }); return { s: r.status, j: await r.json().catch(() => null) } }, { m, path, body })

// 1. Lucie (mobile) declares two days and a half day
const l = await login('lucie.290594@leezr-test.invalid', true)
await l.goto(BASE + '/company/workforce/me', { waitUntil: 'networkidle' }); await l.waitForTimeout(2500)
for (const [d, kind] of [['2026-11-23', 'worked'], ['2026-11-24', 'worked'], ['2026-11-25', 'half_am']]) note(`1. Lucie déclare ${d}`, (await api(l, 'POST', '/api/workforce/me/day-declarations', { date: d, kind })).s)
await l.reload({ waitUntil: 'networkidle' }); await l.waitForTimeout(2500)
note('1b. compteur mobile', await txt(l, '[data-test="my-forfait-counter"]'))
await l.locator('[data-test="my-forfait-counter"]').scrollIntoViewIfNeeded().catch(() => {}); await shot(l, '01-mobile-forfait-periode-contrat')

// 2. owner : Lucie's file — contractual period, balance ; a workload review through the screen raises alerts
const o = await login('owner@leezr.test')
await o.goto(BASE + '/company/people/employee-1220/time', { waitUntil: 'networkidle' }); await o.waitForTimeout(3000)
await o.locator('[data-test="tracking-counter"]').scrollIntoViewIfNeeded()
note('2a. compteur', await txt(o, '[data-test="tracking-counter"]'))
await o.locator('[data-test="tracking-review-add"]').click(); await o.waitForTimeout(400)
await o.locator('[data-test="tracking-review-workload"]').click(); await o.getByRole('option', { name: 'charge lourde' }).click()
await o.locator('.v-dialog').getByLabel(/Repos quotidien/).uncheck()
await o.locator('[data-test="tracking-review-save"]').click(); await o.waitForTimeout(1800)
note('2b. alertes de charge', await txt(o, '[data-test="tracking-counter"]'))
await o.locator('[data-test="tracking-counter"]').scrollIntoViewIfNeeded(); await shot(o, '02-fiche-forfait-jours-solde-alertes')

// 3. Testor : hours package overrun
await o.goto(BASE + '/company/people/employee-16/time', { waitUntil: 'networkidle' }); await o.waitForTimeout(3000)
await o.locator('[data-test="tracking-hours-counter"]').scrollIntoViewIfNeeded().catch(() => {})
note('3. forfait heures', await txt(o, '[data-test="tracking-hours-counter"]'))
await shot(o, '03-fiche-forfait-heures-depassement')

// 4. payroll preparation : the refused lines and their reasons
// the clone already holds a November run (copied from the local base) : it is RECOMPUTED on the clone ; otherwise created
const run = await api(o, 'POST', '/api/workforce/payroll', { period_start: '2026-11-01', period_end: '2026-11-30' })
let id = run.j?.id ?? run.j?.run?.id
if (!id) {
  const list = (await api(o, 'GET', '/api/workforce/payroll')).j
  id = (Array.isArray(list) ? list : (list?.data || list?.runs || [])).find(r => String(r.period_start).startsWith('2026-11-01'))?.id
  note('4a. lot de novembre existant (recalcul sur le clone)', [run.s, run.j?.message, id])
  note('4b. recalcul', (await api(o, 'POST', `/api/workforce/payroll/${id}/recompute`)).s)
} else {
  note('4a. lot de paie créé', id)
  note('4b. calcul', (await api(o, 'POST', `/api/workforce/payroll/${id}/compute`)).s)
}
await o.goto(BASE + `/company/workforce/payroll/${id}`, { waitUntil: 'networkidle' }); await o.waitForTimeout(3000)
await o.locator('[data-test="payroll-anomalies"]').scrollIntoViewIfNeeded().catch(() => {})
note('4c. lignes refusées et motifs', await txt(o, '[data-test="payroll-anomalies"]'))
await shot(o, '04-paie-lignes-refusees-motifs')
note('errors', errors)
fs.writeFileSync(`${OUT}/l4-recipe-log.json`, JSON.stringify(LOG, null, 1))
await b.close()
