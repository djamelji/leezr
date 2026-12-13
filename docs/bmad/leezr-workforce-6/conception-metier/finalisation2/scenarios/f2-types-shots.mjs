// Finalisation 2 — captures of the absence types settings (owner = HR ; salarie@ sees no « new type ») on the marked clone.
import { createRequire } from 'node:module'
import fs from 'node:fs'
const require = createRequire((process.env.LEEZR_ROOT || process.cwd()) + '/package.json')
const { chromium } = require('playwright')
const { BASE, OUT } = process.env
const PW = fs.readFileSync(process.env.PWFILE, 'utf8').trim()
const errors = []
const b = await chromium.launch({ channel: 'chrome', headless: true })
async function login(email, { mobile = false, dark = false } = {}) {
  const p = await (await b.newContext({ locale: 'fr-FR', colorScheme: dark ? 'dark' : 'light', viewport: mobile ? { width: 390, height: 844 } : { width: 1440, height: 900 }, isMobile: mobile, hasTouch: mobile })).newPage()
  p.on('pageerror', e => errors.push(`${email} js ${e.message}`))
  p.on('response', r => { if (r.url().includes('/api/') && r.status() >= 500) errors.push(`${email} ${r.status()} ${new URL(r.url()).pathname}`) })
  await p.goto(BASE + '/login', { waitUntil: 'networkidle' }); await p.fill('input[type="email"]', email); await p.fill('input[type="password"]', PW); await p.keyboard.press('Enter')
  await p.waitForURL(u => !u.pathname.endsWith('/login'), { timeout: 20000 }); await p.waitForTimeout(800)
  if (dark) { await p.evaluate(() => { document.cookie = 'Vuexy-theme=dark; path=/' }); await p.reload({ waitUntil: 'networkidle' }) }

  return p
}
const shot = (p, n) => p.screenshot({ path: `${OUT}/${n}.jpg`, type: 'jpeg', quality: 55 })
for (const [tag, opt] of [['desktop', {}], ['dark-mobile', { mobile: true, dark: true }]]) {
  const o = await login('owner@leezr.test', opt)
  await o.goto(BASE + '/company/workforce/leave/types', { waitUntil: 'networkidle' }); await o.waitForTimeout(2500)
  await shot(o, `07-${tag}-types`)
  // a system type (Market) : policy editable, identity fixed
  const sysRow = o.locator('tr:has-text("Congés payés") button[aria-label="Modifier"]').first()
  if (await sysRow.count()) { await sysRow.click(); await o.waitForTimeout(1200) }
  console.log(`[${tag}] note système`, await o.locator('[data-test="leave-type-system-note"]').count(), 'politique', await o.locator('[data-test="absence-policy-fields"]').isVisible().catch(() => false))
  await o.locator('[data-test="absence-policy-fields"]').scrollIntoViewIfNeeded().catch(() => {}); await shot(o, `08-${tag}-type-systeme-politique`)
}
const s = await login('salarie@leezr.test')
await s.goto(BASE + '/company/workforce/leave/types', { waitUntil: 'networkidle' }); await s.waitForTimeout(2000)
console.log('[salarié] bouton nouveau type visible', await s.locator('button:has-text("Nouveau type")').count())
console.log('[ERRORS]', JSON.stringify(errors))
await b.close()
