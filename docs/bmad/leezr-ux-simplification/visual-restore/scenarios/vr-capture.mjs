// Visual restore — the SAME screens captured on two builds served on the SAME marked clone : BEFORE the redesign
// (f9849122, port 8887) and the current one (port 8885). Read only (no click that writes). Clone only.
import fs from 'node:fs'
import { chromium } from 'playwright'

const PW = fs.readFileSync(process.env.PWFILE, 'utf8').trim()
const OUT = process.env.OUT
const TAG = process.env.TAG // before | after
const BASE = process.env.BASE
const RUN = process.env.RUN_ID
const PERSON = process.env.PERSON
const browser = await chromium.launch({ channel: 'chrome', headless: true })
const SCREENS = {
  'owner@leezr.test': [['home', '/home'], ['requests', '/company/workforce/requests'], ['cockpit', '/company/workforce/cockpit'], ['people', '/company/people'],
    ['person', `/company/people/employee-${PERSON}`], ['planning', '/company/workforce/planning'], ['time', '/company/workforce/time'],
    ['timesheets', '/company/workforce/time/timesheets'], ['leave', '/company/workforce/leave/requests'], ['payroll', `/company/workforce/payroll/${RUN}`], ['payroll-list', '/company/workforce/payroll']],
  'salarie@leezr.test': [['emp-home', '/home'], ['emp-me', '/company/workforce/me']],
}
const VARIANTS = [['desktop-light', false, false], ['desktop-dark', false, true], ['mobile-light', true, false], ['mobile-dark', true, true]]
for (const [email, screens] of Object.entries(SCREENS)) {
  for (const [v, mobile, dark] of VARIANTS) {
    const ctx = await browser.newContext({ locale: 'fr-FR', timezoneId: 'Europe/Paris', colorScheme: dark ? 'dark' : 'light', viewport: mobile ? { width: 390, height: 844 } : { width: 1440, height: 900 }, isMobile: mobile, hasTouch: mobile })
    const p = await ctx.newPage()
    await p.goto(BASE + '/login', { waitUntil: 'networkidle' })
    await p.fill('input[type="email"]', email); await p.fill('input[type="password"]', PW); await p.keyboard.press('Enter')
    await p.waitForURL(u => !u.pathname.endsWith('/login'), { timeout: 25000 }); await p.waitForTimeout(800)
    if (dark) { await p.evaluate(() => { document.cookie = 'Vuexy-theme=dark; path=/' }); await p.reload({ waitUntil: 'networkidle' }) }
    for (const [name, url] of screens) {
      if (mobile && !['home', 'requests', 'payroll', 'timesheets', 'emp-home', 'emp-me', 'person'].includes(name)) continue
      await p.goto(BASE + url, { waitUntil: 'networkidle' }).catch(() => {})
      await p.waitForTimeout(2500)
      await p.screenshot({ path: `${OUT}/${name}-${v}-${TAG}.jpg`, type: 'jpeg', quality: 60, fullPage: true }).catch(() => {})
    }
    await ctx.close()
  }
}
await browser.close()
console.log('done', TAG)
