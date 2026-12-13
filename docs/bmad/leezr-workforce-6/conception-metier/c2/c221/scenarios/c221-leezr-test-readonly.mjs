// leezr.test — READ ONLY : the planning shows the compliance of the current week ; no click that writes.
import { createRequire } from 'node:module'; import fs from 'node:fs'
const require = createRequire((process.env.LEEZR_ROOT || process.cwd()) + '/package.json'); const { chromium } = require('playwright')
const BASE = 'https://leezr.test', PW = fs.readFileSync(process.env.PWFILE, 'utf8').trim(), OUT = process.env.OUT
const b = await chromium.launch({ channel: 'chrome', headless: true })
const p = await (await b.newContext({ ignoreHTTPSErrors: true, locale: 'fr-FR', timezoneId: 'Europe/Paris', viewport: { width: 1600, height: 1000 } })).newPage()
const errs = [], writes = [], R = {}
p.on('pageerror', e => errs.push('js ' + e.message.slice(0, 100))); p.on('response', r => { if (r.url().includes('/api/') && r.status() >= 500) errs.push(r.status() + ' ' + r.url()) })
p.on('request', r => { if (r.url().includes('/api/') && !['GET', 'HEAD'].includes(r.method()) && !/login|broadcasting|heartbeat|presence|csrf/.test(r.url())) writes.push(r.method() + ' ' + r.url().replace(BASE, '')) })
await p.goto(BASE + '/login', { waitUntil: 'networkidle' }); await p.fill('input[type="email"]', 'owner@leezr.test'); await p.fill('input[type="password"]', PW); await p.keyboard.press('Enter'); await p.waitForURL(u => !u.pathname.endsWith('/login'))
const st = {}; p.on('response', r => { if (r.url().includes('/planning/compliance')) st.compliance = r.status() })
await p.goto(BASE + '/company/workforce/planning', { waitUntil: 'networkidle' }); await p.waitForTimeout(3000)
R.bar = (await p.locator('[data-test="plan-compliance-bar"]').innerText().catch(() => 'ABSENT')).replace(/\s+/g, ' ')
await p.screenshot({ path: `${OUT}/09-leezr-test-planning.jpg`, type: 'jpeg', quality: 55 })
if (await p.locator('[data-test="plan-compliance-open"]').count()) { await p.locator('[data-test="plan-compliance-open"]').click(); await p.waitForTimeout(800); R.detail = (await p.locator('[data-test="compliance-board-dialog"]').innerText()).replace(/\s+/g, ' ').slice(0, 700); await p.screenshot({ path: `${OUT}/10-leezr-test-detail.jpg`, type: 'jpeg', quality: 55 }) }
R.status = st; R.errs = errs; R.writes = writes
console.log(JSON.stringify(R, null, 1)); fs.writeFileSync(`${OUT}/../c221-leezr-test-log.json`, JSON.stringify(R, null, 1)); await b.close()
