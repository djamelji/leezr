import { createRequire } from 'node:module'; import fs from 'node:fs'
const require = createRequire((process.env.LEEZR_ROOT || process.cwd()) + '/package.json'); const { chromium } = require('playwright')
const BASE = 'http://127.0.0.1:8842', PW = fs.readFileSync(process.env.PWFILE, 'utf8').trim(), OUT = process.env.OUT
const b = await chromium.launch({ channel: 'chrome', headless: true }); const R = { clicks: 0, steps: [] }
const p = await (await b.newContext({ locale: 'fr-FR', timezoneId: 'Europe/Paris', viewport: { width: 1440, height: 1000 } })).newPage(); const errs = []; p.on('pageerror', e => errs.push(e.message.slice(0, 100)))
await p.goto(BASE + '/login', { waitUntil: 'networkidle' }); await p.fill('input[type="email"]', 'owner@leezr.test'); await p.fill('input[type="password"]', PW); await p.keyboard.press('Enter'); await p.waitForURL(u => !u.pathname.endsWith('/login'))
const click = async (loc, label) => { await loc.click(); R.clicks++; await p.waitForTimeout(1500); R.steps.push(`${label} → ${p.url().replace(BASE, '')}`) }
await p.goto(BASE + '/company/workforce/cockpit', { waitUntil: 'networkidle' }); await p.waitForTimeout(2000)
// 1. the manager clicks on the late employee in Vue RH
await click(p.locator('[data-test="cockpit-row-1237"]').first(), 'Vue RH : clic sur Sal (en retard)')
R.afterRowClick = (await p.locator('.v-navigation-drawer--active, .v-overlay--active').last().innerText().catch(() => '')).replace(/\s+/g, ' ').slice(0, 500)
await p.screenshot({ path: `${OUT}/t-cockpit-late-click.jpg`, type: 'jpeg', quality: 55 })
R.replaceInPanel = await p.getByText(/remplaç/i).count()
// 2. go to planning, find Sal's shift, open its menu, find a replacement
await p.goto(BASE + '/company/workforce/planning', { waitUntil: 'networkidle' }); R.clicks++; await p.waitForTimeout(2500)
const salRow = p.locator('[class*="wk-row"], tr, [data-test^="plan-row"]').filter({ hasText: 'Sal Arie' }).first()
R.salRowFound = await salRow.count()
await click(salRow.locator('[data-test="shift-menu"]').first(), 'Planning : menu du créneau de Sal')
R.menu = (await p.locator('.v-overlay--active').last().innerText().catch(() => '')).replace(/\s+/g, ' ').slice(0, 300)
const find = p.locator('[data-test="find-replacement"]').first()
if (await find.count()) {
  await click(find, 'Menu : Trouver un remplaçant')
  R.candidates = (await p.locator('[data-test="replacement-candidate"]').allInnerTexts()).map(x => x.replace(/\s+/g, ' ')).slice(0, 6)
  await p.screenshot({ path: `${OUT}/t-replacement-candidates.jpg`, type: 'jpeg', quality: 55 })
  if (R.candidates.length) {
    await click(p.locator('[data-test="replacement-candidate"]').first(), 'Choix du premier candidat')
    const [resp] = await Promise.all([p.waitForResponse(r => /\/replace$/.test(r.url()), { timeout: 10000 }).catch(() => null), p.locator('[data-test="confirm-replacement"]').click().catch(() => {})])
    R.clicks++; R.replaceResponse = resp ? [resp.status(), (await resp.json().catch(() => ({})))?.message] : 'no request'
    await p.waitForTimeout(2000); await p.screenshot({ path: `${OUT}/t-replacement-done.jpg`, type: 'jpeg', quality: 55 })
  }
}
// 3. what does Vue RH show now for Sal and the replacement ?
await p.goto(BASE + '/company/workforce/cockpit', { waitUntil: 'networkidle' }); await p.waitForTimeout(2000)
R.cockpitAfter = (await p.locator('[data-test="cockpit-today"]').innerText().catch(() => '')).replace(/\s+/g, ' ').slice(0, 600)
R.errs = errs
console.log(JSON.stringify(R, null, 1)); await b.close()
