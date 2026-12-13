// C3.1-UX (ADR-907) — browser recipe on a MARKED clone : Régularisations filters, the shared date field and the
// « Nouvelle période » form, light / dark × desktop / mobile, real clicks and real keyboard.
//   PWFILE=… OUT=… node c31-ux-recipe.mjs
import { createRequire } from 'node:module'
import fs from 'node:fs'
const require = createRequire((process.env.LEEZR_ROOT || process.cwd()) + '/package.json')
const { chromium } = require('playwright')
const BASE = 'http://127.0.0.1:8842'
const PW = fs.readFileSync(process.env.PWFILE, 'utf8').trim()
const { OUT } = process.env
const LOG = []
const errors = []
const note = (k, v) => { LOG.push({ k, v }); console.log(`[${k}] ${typeof v === 'string' ? v : JSON.stringify(v)}`) }
const b = await chromium.launch({ channel: 'chrome', headless: true })

for (const theme of ['light', 'dark']) {
  for (const device of ['desktop', 'mobile']) {
    const tag = `${theme}-${device}`
    const mobile = device === 'mobile'
    const ctx = await b.newContext({ locale: 'fr-FR', timezoneId: 'Europe/Paris', colorScheme: theme, viewport: mobile ? { width: 390, height: 844 } : { width: 1440, height: 1000 }, ...(mobile ? { isMobile: true, hasTouch: true, userAgent: 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1' } : {}) })
    const p = await ctx.newPage()
    const posts = []
    p.on('pageerror', e => errors.push(`${tag} js ${e.message}`))
    p.on('console', m => { if (m.type() === 'error') errors.push(`${tag} console ${m.text().slice(0, 160)}`) })
    p.on('request', r => { if (r.method() === 'POST' && r.url().includes('/api/workforce/payroll')) posts.push(new URL(r.url()).pathname) })
    p.on('response', r => { if (r.url().includes('/api/') && r.status() >= 500) errors.push(`${tag} ${r.status()} ${new URL(r.url()).pathname}`) })
    await p.goto(BASE + '/login', { waitUntil: 'networkidle' })
    await p.fill('input[type="email"]', 'owner@leezr.test'); await p.fill('input[type="password"]', PW); await p.keyboard.press('Enter')
    await p.waitForURL(u => !u.pathname.endsWith('/login'), { timeout: 20000 })
    const themeCookie = (await ctx.cookies()).find(c => /-theme$/.test(c.name))?.name || '-theme'
    await ctx.addCookies([{ name: themeCookie, value: theme, url: BASE }])

    // 1 Régularisations : filters fully visible, no page overflow, a filter works
    await p.goto(`${BASE}/company/workforce/payroll/regularizations`, { waitUntil: 'networkidle' }); await p.waitForTimeout(1500)
    const geo = await p.evaluate(() => {
      const f = document.querySelector('[data-test="payroll-reg-filters"]')
      const btns = [...f.querySelectorAll('button')]
      const r = f.getBoundingClientRect()
      return {
        pageOverflow: document.documentElement.scrollWidth > window.innerWidth + 1,
        labels: btns.map(x => x.innerText.trim()),
        clipped: btns.filter(x => x.scrollWidth > x.clientWidth + 1).length,
        overlap: btns.some((x, i) => i && Math.abs(x.getBoundingClientRect().top - btns[i - 1].getBoundingClientRect().top) < 2 && x.getBoundingClientRect().left < btns[i - 1].getBoundingClientRect().right - 1),
        rows: new Set(btns.map(x => Math.round(x.getBoundingClientRect().top))).size,
        allVisible: btns.every(x => { const q = x.getBoundingClientRect(); return q.left >= 0 && q.right <= window.innerWidth }),
        filtersScroll: f.scrollWidth > f.clientWidth + 1, width: Math.round(r.width),
      }
    })
    note(`${tag} filtres`, geo)
    await p.getByRole('button', { name: /^Intégrée/ }).click(); await p.waitForTimeout(1200)
    note(`${tag} filtre Intégrée`, (await p.locator('[data-test="payroll-regularizations"] tbody').innerText()).replace(/\s+/g, ' ').slice(0, 120))
    await p.screenshot({ path: `${OUT}/ux-${tag}-01-regularisations.jpg`, type: 'jpeg', quality: 60 })

    // 2 Nouvelle période : proposal, readable display, French calendar, keyboard, bounds, validation before sending
    await p.goto(`${BASE}/company/workforce/payroll`, { waitUntil: 'networkidle' }); await p.waitForTimeout(1200)
    await p.locator('[data-test="pr-create-open"]').first().click(); await p.waitForTimeout(1500)
    const fields = async () => p.evaluate(() => ['pr-start', 'pr-end'].map(k => {
      const box = document.querySelector(`[data-test="${k}"]`)
      const inputs = [...box.querySelectorAll('input')]
      return { iso: inputs[0]?.value, shown: inputs.filter(i => i.type !== 'hidden' && i.offsetParent !== null).map(i => `${i.type}:${i.value}`).join(' | ') }
    }))
    note(`${tag} période proposée`, { prefilled: await p.locator('[data-test="pr-prefilled"]').count(), fields: await fields() })
    await p.screenshot({ path: `${OUT}/ux-${tag}-02-nouvelle-periode.jpg`, type: 'jpeg', quality: 60 })
    if (!mobile) {
      await p.locator('[data-test="pr-start"] input:visible').first().click(); await p.waitForTimeout(500)
      const cal = p.locator('.flatpickr-calendar.open')
      note(`${tag} calendrier`, { month: (await cal.locator('.cur-month').innerText().catch(() => '?')).trim(), weekdays: (await cal.locator('.flatpickr-weekdays').innerText()).replace(/\s+/g, ' ').trim() })
      await p.screenshot({ path: `${OUT}/ux-${tag}-03-calendrier.jpg`, type: 'jpeg', quality: 60 })
      await p.keyboard.press('Escape')
      // keyboard : an end before the start
      const end = p.locator('[data-test="pr-end"] input:visible').first()
      await end.click(); await end.press('ControlOrMeta+a'); await end.press('Backspace'); await end.type('15/11/2026'); await end.press('Enter'); await p.keyboard.press('Escape'); await p.waitForTimeout(500)
    } else {
      // mobile : the native date input of the device ; typing an end before the start
      const end = p.locator('[data-test="pr-end"] input[type="date"]').first()
      note(`${tag} champ natif`, { count: await p.locator('[data-test="pr-end"] input[type="date"]').count(), min: await end.getAttribute('min') })
      await end.fill('2026-11-15'); await end.blur(); await p.waitForTimeout(500)
    }
    note(`${tag} fin saisie avant le début`, await fields())
    await p.locator('[data-test="pr-create-submit"]').click(); await p.waitForTimeout(1200)
    note(`${tag} envoi bloqué`, { posts: posts.length, messages: (await p.locator('.v-navigation-drawer--active .v-messages__message').allInnerTexts()) })
    if (!mobile) { // Escape closes the calendar, not the drawer
      await p.locator('[data-test="pr-start"] input:visible').first().click(); await p.waitForTimeout(300); await p.keyboard.press('Escape'); await p.waitForTimeout(300)
      note(`${tag} Échap`, { calendarOpen: await p.locator('.flatpickr-calendar.open').count(), drawerOpen: await p.locator('.v-navigation-drawer--active [data-test="pr-start"]').count() })
    }
    await p.screenshot({ path: `${OUT}/ux-${tag}-04-fin-avant-debut.jpg`, type: 'jpeg', quality: 60 })
    if (tag === 'light-desktop') {
      // a valid end typed on the keyboard, then the real creation (clone only)
      const end = p.locator('[data-test="pr-end"] input:visible').first()
      const proposedEnd = (await fields())[0].iso.slice(0, 8) + '28' // a valid day of the proposed month, typed dd/mm/yyyy
      const typed = proposedEnd.split('-').reverse().join('/')
      await end.click(); await end.press('ControlOrMeta+a'); await end.press('Backspace'); await end.type(typed); await end.press('Enter'); await p.keyboard.press('Escape'); await p.waitForTimeout(500)
      note(`${tag} fin tapée au clavier`, await fields())
      await p.locator('[data-test="pr-create-submit"]').click(); await p.waitForTimeout(2500)
      note(`${tag} création`, { posts, url: new URL(p.url()).pathname })
    }
    await ctx.close()
  }
}
// 3 another migrated screen : leave request dates (French calendar, end bounded by the start)
{
  const ctx = await b.newContext({ locale: 'fr-FR', viewport: { width: 1440, height: 1000 } })
  const p = await ctx.newPage()
  p.on('pageerror', e => errors.push(`leave js ${e.message}`))
  await p.goto(BASE + '/login', { waitUntil: 'networkidle' })
  await p.fill('input[type="email"]', 'owner@leezr.test'); await p.fill('input[type="password"]', PW); await p.keyboard.press('Enter')
  await p.waitForURL(u => !u.pathname.endsWith('/login'), { timeout: 20000 })
  await p.goto(`${BASE}/company/workforce/time/entries`, { waitUntil: 'networkidle' }); await p.waitForTimeout(1500)
  const from = p.locator('.app-picker-field').first()
  note('pointages filtre (autre écran)', { count: await p.locator('.app-picker-field').count(), shown: await from.locator('input:visible').first().getAttribute('placeholder') })
  await from.locator('input:visible').first().click(); await p.waitForTimeout(400)
  note('pointages calendrier', (await p.locator('.flatpickr-calendar.open .flatpickr-weekdays').innerText().catch(() => '?')).replace(/\s+/g, ' ').trim())
  await p.screenshot({ path: `${OUT}/ux-autre-ecran-pointages.jpg`, type: 'jpeg', quality: 60 })
  await ctx.close()
}
note('erreurs (5xx / JS / console)', errors)
fs.writeFileSync(`${OUT}/../c31-ux-log.json`, JSON.stringify(LOG, null, 2))
await b.close()
