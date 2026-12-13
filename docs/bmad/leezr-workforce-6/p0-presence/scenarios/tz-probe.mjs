import { createRequire } from 'node:module'; import fs from 'node:fs'
const require = createRequire((process.env.LEEZR_ROOT || process.cwd()) + '/package.json'); const { chromium } = require('playwright')
const BASE = 'http://127.0.0.1:8842', PW = fs.readFileSync(process.env.PWFILE, 'utf8').trim(), OUT = process.env.OUT
const pick = (txt, name) => { const i = txt.indexOf(name); return i < 0 ? null : txt.slice(i, i + 140).replace(/\s+/g, ' ') }
const b = await chromium.launch({ channel: 'chrome', headless: true }); const res = {}
for (const tz of ['Africa/Casablanca', 'Europe/Paris', 'UTC', 'America/New_York']) {
  const R = res[tz] = { api: {} }
  for (const [who, email] of [['manager', 'owner@leezr.test'], ['employee', 'salarie@leezr.test']]) {
    const ctx = await b.newContext({ locale: 'fr-FR', timezoneId: tz, viewport: who === 'employee' ? { width: 390, height: 844 } : { width: 1440, height: 1000 } }); const p = await ctx.newPage()
    p.on('response', async r => { const u = r.url(); if (/workforce\/(cockpit|time\/cockpit|time-board|time\/board|me\/today|me\/shifts|planning\/shifts\?)/.test(u)) { try { const j = await r.text(); for (const n of ['1348', '1237']) { const k = j.indexOf(`"employee_id":${n}`); if (k >= 0) R.api[u.split('/api/')[1].split('?')[0] + '#' + n] = j.slice(k, k + 260) } } catch {} } })
    await p.goto(BASE + '/login', { waitUntil: 'networkidle' }); await p.fill('input[type="email"]', email); await p.fill('input[type="password"]', PW); await p.keyboard.press('Enter'); await p.waitForURL(u => !u.pathname.endsWith('/login')); await p.waitForTimeout(1200)
    if (who === 'manager') {
      for (const [k, path] of [['planning', '/company/workforce/planning'], ['vueRH', '/company/workforce/cockpit'], ['time', '/company/workforce/time']]) {
        await p.goto(BASE + path, { waitUntil: 'networkidle' }); await p.waitForTimeout(2500); const t = await p.locator('main').innerText()
        R[k] = { nadia: pick(t, 'Nadia'), sal: pick(t, 'Sal Arie') }
        if (tz === 'America/New_York' || tz === 'Africa/Casablanca') await p.screenshot({ path: `${OUT}/tz-${tz.split('/').pop()}-${k}.jpg`, type: 'jpeg', quality: 50 })
      }
    } else {
      await p.goto(BASE + '/company/workforce/me', { waitUntil: 'networkidle' }); await p.waitForTimeout(2000); const t = (await p.locator('main').innerText()).replace(/\s+/g, ' ')
      R.employee = (t.match(/[^.]{0,60}\d{2}:\d{2}\s*[–-]\s*\d{2}:\d{2}[^.]{0,30}/) || [null])[0]
    }
    await ctx.close()
  }
}
console.log(JSON.stringify(res, null, 1)); await b.close()
