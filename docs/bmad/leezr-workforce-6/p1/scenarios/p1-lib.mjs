// P1 — shared helpers of the browser recipes (MARKED clone served on 127.0.0.1:8842 with RECIPE_CLOCK_FILE).
import { createRequire } from 'node:module'
import fs from 'node:fs'
import { execSync } from 'node:child_process'

const require = createRequire((process.env.LEEZR_ROOT || process.cwd()) + '/package.json')
const { chromium } = require('playwright')
export const BASE = 'http://127.0.0.1:8842'
export const ROOT = (process.env.LEEZR_ROOT || process.cwd())
const PW = fs.readFileSync(process.env.PWFILE, 'utf8').trim()
export const { CLOCK, OUT, DB } = process.env
const env = { ...process.env, APP_ENV: 'local', DB_DATABASE: DB, RECIPE_CLOCK_FILE: CLOCK, CACHE_STORE: 'database' }
export const LOG = []
export const note = (stage, what, value) => { LOG.push({ stage, what, value }); console.log(`[${stage}] ${what}: ${typeof value === 'string' ? value : JSON.stringify(value)}`) }
export const sql = q => execSync(`mysql --defaults-extra-file=${process.env.CNF} -N ${DB} -e "${q.replace(/"/g, '\\"')}"`).toString().trim()
export const artisan = cmd => execSync(`php artisan ${cmd}`, { cwd: ROOT, env, stdio: 'pipe' }).toString().trim()
export const setClock = utc => { fs.writeFileSync(CLOCK, utc); return artisan('workforce:detect-presence-incidents --company=1') }
export const b = await chromium.launch({ channel: 'chrome', headless: true })
export async function session(email, { mobile = false, dark = false, at } = {}) {
  const ctx = await b.newContext({ locale: 'fr-FR', timezoneId: 'Europe/Paris', viewport: mobile ? { width: 390, height: 844 } : { width: 1440, height: 1000 } })
  if (dark) await ctx.addCookies([{ name: '-theme', value: 'dark', url: BASE }])
  const p = await ctx.newPage()
  if (at) await p.clock.install({ time: new Date(at.replace(' ', 'T') + 'Z') })
  await p.goto(BASE + '/login', { waitUntil: 'networkidle' })
  await p.fill('input[type="email"]', email); await p.fill('input[type="password"]', PW); await p.keyboard.press('Enter')
  await p.waitForURL(u => !u.pathname.endsWith('/login'), { timeout: 20000 })
  return { p, ctx }
}
export const text = async (p, sel) => (await p.locator(sel).first().innerText().catch(() => '')).replace(/\s+/g, ' ')
export const shot = (p, name, full = false) => p.screenshot({ path: `${OUT}/${name}.jpg`, type: 'jpeg', quality: 55, fullPage: full })
export const api = (p, url, method = 'GET', body) => p.evaluate(async ([u, m, bd]) => {
  const x = document.cookie.split('; ').find(c => c.startsWith('XSRF-TOKEN='))?.split('=')[1]
  const r = await fetch('/api' + u, { method: m, credentials: 'include', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-Company-Id': '1', ...(x ? { 'X-XSRF-TOKEN': decodeURIComponent(x) } : {}) }, body: bd ? JSON.stringify(bd) : undefined })
  return { status: r.status, body: await r.json().catch(() => null) }
}, [url, method, body])
export const save = file => fs.writeFileSync(file, JSON.stringify(LOG, null, 1))
