import { test } from '@playwright/test'
import fs from 'node:fs'
import { loginCompany } from './helpers.js'
import { CLONE_NOW, OUT } from './me2-journeys-lib.js'

/*
 * M-E.2 journeys — ADR-418 sweep (« zero 403 on normal journeys »): for each company profile, every link the
 * profile is SHOWN on its normal surfaces (sidebar, home, Réglages, Mon espace) is followed once, and the landing
 * is recorded (403 page, error, API >= 400). Characterisation only; no assertion on target behaviour.
 */
test.skip(!process.env.E2E_BASE_URL, 'recipe clone only')
test.use({ locale: 'fr-FR', timezoneId: 'Europe/Paris' })
test.setTimeout(600_000)

const PROFILES = (process.env.ME2_PROFILES || 'manager,rh-nopay,ops,consultation,pay,salarie,owner').split(',')
const SURFACES = ['/home', '/company/settings', '/company/my-space/today']

for (const p of PROFILES) {
  test(`links shown to ${p}`, async ({ page }) => {
    await page.clock.setFixedTime(CLONE_NOW)
    await page.setViewportSize({ width: 1440, height: 900 })
    const email = `${p}@leezr.test`
    await loginCompany(page, email)
    const hrefs = new Map()
    for (const s of SURFACES) {
      await page.goto(s, { waitUntil: 'networkidle' })
      await page.waitForTimeout(1200)
      if (/\/403$/.test(new URL(page.url()).pathname)) { hrefs.set(`[surface] ${s}`, '403'); continue }
      // open collapsed sidebar groups so that their entries count as shown
      for (const g of await page.locator('.nav-group-label').all()) await g.click().catch(() => {})
      const found = await page.$$eval('a[href^="/"]', as => as.filter(a => a.getClientRects().length).map(a => a.getAttribute('href')))
      for (const h of found) if (!hrefs.has(h) && !/^\/(#|$)/.test(h) && !h.startsWith('/build')) hrefs.set(h, s)
    }
    const results = []
    for (const [h, from] of hrefs) {
      if (h.startsWith('[surface]')) { results.push({ href: h, from, landed: '/company/403', forbidden: true, api: [] }); continue }
      const api = []
      const on = r => { if (r.status() >= 400 && r.status() !== 429 && r.url().includes('/api/')) api.push(`${r.request().method()} ${new URL(r.url()).pathname} ${r.status()}`) }
      const errs = []
      const onErr = e => errs.push(String(e.message).slice(0, 120))
      page.on('response', on); page.on('pageerror', onErr)
      await page.goto(h, { waitUntil: 'networkidle' }).catch(() => {})
      await page.waitForTimeout(900)
      page.off('response', on); page.off('pageerror', onErr)
      const landed = new URL(page.url()).pathname
      const blank = (await page.locator('.v-main, main').first().innerText().catch(() => '')).replace(/©.*$/s, '').trim().length < 20
      results.push({ href: h, from, landed, forbidden: /\/403$/.test(landed), api, errs, blank })
    }
    fs.writeFileSync(`${OUT}/links-${p}.json`, JSON.stringify(results, null, 1))
    const bad = results.filter(r => r.forbidden || r.api.length || r.errs?.length || r.blank)
    console.log('LINKS', p, `shown=${results.length}`, `problems=${bad.length}`, JSON.stringify(bad.map(r => `${r.href} (from ${r.from}) -> ${r.landed}${r.forbidden ? ' 403' : ''}${r.blank ? ' BLANK' : ''} ${r.api.join(',')} ${(r.errs || []).join(',')}`)))
  })
}
