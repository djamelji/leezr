import fs from 'node:fs'
import { test } from '@playwright/test'
import { loginCompany, loginPlatform } from './helpers.js'

/*
 * M-E.4 — coverage sweep (characterisation only, recipe clone). Visits every routable surface of the inventory
 * (docs/bmad/M-E-audit/02-surface-inventory.md, expanded with real clone ids into SWEEP_FILE) with its natural profile
 * — Platform admin, Company owner, then a partial-rights manager on the same Company URLs, the employee, anonymous for
 * public pages — and records : landing path, 403 page, blank content, uncaught JS errors, API responses >= 400.
 * It asserts nothing : the result is the JSON written to SWEEP_OUT.
 */
test.skip(!process.env.E2E_BASE_URL || !process.env.SWEEP_FILE, 'recipe clone only, on demand')
test.use({ locale: 'fr-FR' })
test.setTimeout(30 * 60 * 1000)

const CLONE_NOW = new Date(process.env.E2E_CLONE_NOW || '2027-01-20T06:00:00Z')
const LIST = process.env.SWEEP_FILE ? JSON.parse(fs.readFileSync(process.env.SWEEP_FILE, 'utf8')) : []
const OUT = process.env.SWEEP_OUT || '/private/tmp/claude-501/s/330569825461/scratchpad/me4-sweep'

async function sweep(page, profile, items) {
  const results = []
  for (const it of items) {
    const js = []
    const api = []
    const onErr = e => { if (!/^\[(?:GET|POST|PUT|DELETE)\]/.test(e.message)) js.push(e.message.slice(0, 160)) }
    const onResp = r => { if (r.url().includes('/api/') && r.status() >= 400) api.push(`${r.status()} ${r.request().method()} ${new URL(r.url()).pathname}`) }

    page.on('pageerror', onErr)
    page.on('response', onResp)
    try {
      await page.goto(it.url, { waitUntil: 'networkidle', timeout: 30000 })
    }
    catch (e) {
      js.push(`navigation: ${e.message.split('\n')[0]}`)
    }
    await page.waitForTimeout(700)

    const landed = new URL(page.url()).pathname
    const text = (await page.evaluate(() => (document.querySelector('.layout-page-content, main') || document.body)?.innerText || '').catch(() => '')).trim() // never waits for a missing element

    page.off('pageerror', onErr)
    page.off('response', onResp)
    results.push({ ...it, profile, landed, forbidden: /\/403$/.test(landed), blank: text.length < 20, words: text.split(/\s+/).length, js, api: [...new Set(api)] })
  }
  fs.mkdirSync(OUT, { recursive: true })
  fs.writeFileSync(`${OUT}/${profile}.json`, JSON.stringify(results, null, 1))
  console.log('SWEEP', profile, results.length, 'forbidden', results.filter(r => r.forbidden).length, 'blank', results.filter(r => r.blank).length, 'js', results.filter(r => r.js.length).length)
}

test.beforeEach(async ({ page }) => {
  await page.clock.install({ time: CLONE_NOW })
  await page.setViewportSize({ width: 1440, height: 900 })
})

test('platform admin', async ({ page }) => {
  await loginPlatform(page)
  await sweep(page, 'platform-admin', LIST.filter(i => i.who === 'platform'))
})

for (const [profile, email] of [['owner', 'owner@leezr.test'], ['manager', 'manager@leezr.test']]) {
  test(`company ${profile}`, async ({ page }) => {
    await loginCompany(page, email)
    await sweep(page, profile, LIST.filter(i => i.who === 'owner'))
  })
}

test('employee', async ({ page }) => {
  await loginCompany(page, 'salarie@leezr.test')
  await sweep(page, 'employee', LIST.filter(i => i.who === 'employee'))
})

test('public', async ({ page }) => {
  await sweep(page, 'public', LIST.filter(i => i.who === 'public'))
})
