import { expect, test } from '@playwright/test'
import fs from 'node:fs'
import { loginCompany, loginPlatform } from './helpers.js'

/*
 * M-E.2 journeys — reconnaissance (characterisation only, recipe clone). Records landing page, navigation entries,
 * errors and 4xx/5xx per profile. Asserts nothing about target behaviour.
 */
test.skip(!process.env.E2E_BASE_URL, 'recipe clone only')
test.use({ locale: 'fr-FR' })
test.setTimeout(180_000)
const OUT = '/private/tmp/claude-501/s/330569825461/scratchpad/me2/journeys'

function rec(page) {
  const r = { errors: [], api: [], urls: [] }
  page.on('pageerror', e => r.errors.push(String(e.message).slice(0, 200)))
  page.on('response', x => { if (x.status() >= 400) r.api.push(`${x.request().method()} ${new URL(x.url()).pathname} ${x.status()}`) })
  page.on('framenavigated', f => { if (f === page.mainFrame()) r.urls.push(new URL(f.url()).pathname) })
  return r
}
async function nav(page) {
  return page.$$eval('nav a[href], aside a[href], .layout-vertical-nav a[href], .layout-horizontal-nav a[href]', as => [...new Set(as.map(a => `${a.textContent.trim().replace(/\s+/g, ' ').slice(0, 40)} -> ${a.getAttribute('href')}`))])
}
const COMPANY = ['salarie@leezr.test', 'owner@leezr.test', 'manager@leezr.test', 'rh-nopay@leezr.test', 'ops@leezr.test', 'consultation@leezr.test', 'pay@leezr.test']
const PLATFORM = ['admin@leezr.com', 'finance-reader@leezr.com', 'support-only@leezr.com']

for (const email of COMPANY) {
  test(`recon company ${email}`, async ({ page }) => {
    await page.setViewportSize({ width: 1440, height: 900 })
    const r = rec(page)
    await loginCompany(page, email)
    await page.waitForLoadState('networkidle')
    const landing = new URL(page.url()).pathname
    const tag = email.split('@')[0]
    await page.screenshot({ path: `${OUT}/recon-${tag}-landing.jpg`, type: 'jpeg', quality: 60 })
    const links = await nav(page)
    const text = (await page.locator('main, .layout-page-content').first().innerText().catch(() => '')).slice(0, 1500)
    fs.writeFileSync(`${OUT}/recon-${tag}.json`, JSON.stringify({ email, landing, links, text, ...r }, null, 1))
    console.log('RECON', tag, landing, links.length, JSON.stringify(r.api))
    expect(landing).not.toMatch(/login$/)
  })
}
for (const email of PLATFORM) {
  test(`recon platform ${email}`, async ({ page }) => {
    await page.setViewportSize({ width: 1440, height: 900 })
    const r = rec(page)
    await loginPlatform(page, email)
    await page.waitForLoadState('networkidle')
    const landing = new URL(page.url()).pathname
    const tag = email.split('@')[0]
    await page.screenshot({ path: `${OUT}/recon-p-${tag}-landing.jpg`, type: 'jpeg', quality: 60 })
    const links = await nav(page)
    const text = (await page.locator('main, .layout-page-content').first().innerText().catch(() => '')).slice(0, 1500)
    fs.writeFileSync(`${OUT}/recon-p-${tag}.json`, JSON.stringify({ email, landing, links, text, ...r }, null, 1))
    console.log('RECON', tag, landing, links.length, JSON.stringify(r.api))
    expect(landing).not.toMatch(/login$/)
  })
}
