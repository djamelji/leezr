import { test } from '@playwright/test'
import fs from 'node:fs'
import { loginCompany, loginPlatform } from './helpers.js'

/*
 * M-E.2 journeys — exploration dump (characterisation only, recipe clone): for a profile and a list of URLs,
 * records final URL, visible buttons/tabs, 4xx/5xx and page errors. No assertion on target behaviour.
 * EXPLORE_EMAIL, EXPLORE_URLS (comma separated), EXPLORE_TAG, EXPLORE_MOBILE=1, EXPLORE_PLATFORM=1
 */
test.skip(!process.env.E2E_BASE_URL || !process.env.EXPLORE_URLS, 'recipe clone only, on demand')
test.use({ locale: 'fr-FR' })
test.setTimeout(300_000)
const OUT = '/private/tmp/claude-501/s/330569825461/scratchpad/me2/journeys'

test('explore', async ({ page }) => {
  const mobile = process.env.EXPLORE_MOBILE === '1'
  await page.setViewportSize(mobile ? { width: 390, height: 844 } : { width: 1440, height: 900 })
  const api = []; const errors = []
  page.on('pageerror', e => errors.push(String(e.message).slice(0, 200)))
  page.on('response', x => { if (x.status() >= 400) api.push(`${x.request().method()} ${new URL(x.url()).pathname} ${x.status()}`) })
  if (process.env.EXPLORE_PLATFORM === '1') await loginPlatform(page, process.env.EXPLORE_EMAIL)
  else await loginCompany(page, process.env.EXPLORE_EMAIL)
  const tag = process.env.EXPLORE_TAG || 'x'
  const res = []
  let i = 0
  for (const u of process.env.EXPLORE_URLS.split(',')) {
    i++
    const a0 = api.length
    await page.goto(u, { waitUntil: 'networkidle' }).catch(() => {})
    await page.waitForTimeout(1500)
    const buttons = await page.$$eval('main button, main a[href], main [role=tab], .v-main button, .v-main a[href], .v-main [role=tab]', els => [...new Set(els.filter(e => e.offsetParent !== null).map(e => `${e.tagName}:${(e.innerText || e.getAttribute('aria-label') || '').trim().replace(/\s+/g, ' ').slice(0, 50)}${e.getAttribute('href') ? ' ->' + e.getAttribute('href') : ''}`))]).catch(() => [])
    const text = (await page.locator('.v-main, main').first().innerText().catch(() => '')).slice(0, 2500).replace(/\n+/g, ' | ')
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)
    await page.screenshot({ path: `${OUT}/explore-${tag}-${i}.jpg`, type: 'jpeg', quality: 55, fullPage: true })
    res.push({ u, final: new URL(page.url()).pathname + new URL(page.url()).search, overflow, api: api.slice(a0), buttons, text })
  }
  fs.writeFileSync(`${OUT}/explore-${tag}.json`, JSON.stringify({ errors, res }, null, 1))
  console.log('EXPLORE done', tag, errors.length, api.length)
})
