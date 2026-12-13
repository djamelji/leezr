// ADR-914 phase A — comparative captures (before = reference server, after = modified server), same screens, same
// profiles, desktop and phone, light and dark. Read only.
//   PWFILE=<file> BASE=http://127.0.0.1:8886 TAG=before OUT=<dir> node pa-captures.mjs
import { createRequire } from 'node:module'
import fs from 'node:fs'

const require = createRequire((process.env.LEEZR_ROOT || process.cwd()) + '/package.json')
const { chromium } = require('playwright')
const PW = fs.readFileSync(process.env.PWFILE, 'utf8').trim()
const { BASE, TAG, OUT } = process.env
fs.mkdirSync(OUT, { recursive: true })

const SHOTS = [
  ['owner', 'owner@leezr.test', '/home', 'accueil'],
  ['owner', 'owner@leezr.test', '/company/settings', 'reglages'],
  ['owner', 'owner@leezr.test', '/company/workforce/planning', 'planning'],
  ['owner', 'owner@leezr.test', '/company/workforce/cockpit', 'aujourdhui'],
  ['owner', 'owner@leezr.test', '/company/workforce/requests?type=absence_policy', 'decisions-politiques'],
  ['owner', 'owner@leezr.test', '/company/modules', 'fonctionnalites'],
  ['rh-nopay', 'u-rh-nopay@leezr-test.invalid', '/home', 'rh-accueil'],
  ['rh-nopay', 'u-rh-nopay@leezr-test.invalid', '/company/workforce/leave', 'rh-absences'],
  ['planning', 'u-planning@leezr-test.invalid', '/home', 'planning-seul-accueil'],
  ['employee', 'salarie@leezr.test', '/home', 'salarie-accueil'],
]
const MODES = [['desktop', { width: 1440, height: 900 }, 'light'], ['desktop', { width: 1440, height: 900 }, 'dark'], ['phone', { width: 390, height: 844 }, 'light']]

const browser = await chromium.launch({ channel: 'chrome', headless: true })
const sessions = {}
for (const [who, email, path, name] of SHOTS.filter(s => !process.env.ONLY || process.env.ONLY.split(',').includes(s[3]))) { // ONLY=name1,name2 : retake some shots
  for (const [device, viewport, scheme] of MODES) {
    if (device === 'phone' && !['accueil', 'salarie-accueil', 'reglages'].includes(name)) continue
    if (scheme === 'dark' && !['accueil', 'reglages', 'planning'].includes(name)) continue
    const key = `${who}-${device}-${scheme}`
    if (!sessions[key]) {
      const ctx = await browser.newContext({ viewport, colorScheme: scheme, locale: 'fr-FR' })
      const p = await ctx.newPage()
      await p.goto(`${BASE}/login`, { waitUntil: 'networkidle' })
      await p.fill('input[type="email"]', email); await p.fill('input[type="password"]', PW); await p.keyboard.press('Enter')
      await p.waitForURL(u => !u.pathname.endsWith('/login'), { timeout: 30000 }).catch(() => {})
      await p.waitForTimeout(1500)
      await p.evaluate(t => { try { const s = document.querySelector('#app').__vue_app__.config.globalProperties.$pinia._s.get('config'); if (s) s.theme = t } catch {} }, scheme)
      sessions[key] = p
    }
    const page = sessions[key]
    await page.goto(`${BASE}${path}`, { waitUntil: 'networkidle' }).catch(() => {})
    await page.waitForTimeout(2200)
    await page.screenshot({ path: `${OUT}/${name}-${device}-${scheme}-${TAG}.jpg`, type: 'jpeg', quality: 60, fullPage: device === 'phone' })
  }
}
await browser.close()
console.log(`captures ${TAG} → ${OUT}`)
