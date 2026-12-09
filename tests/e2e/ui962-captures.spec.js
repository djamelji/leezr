// ADR-962 — representative visual recipe of the three spaces (desktop + mobile), read-only : screenshots and measures only.
// Accounts : a local file (UI962_ACCOUNTS : lines « role email password ») created on the recipe clone ; never printed.
import fs from 'node:fs'
import path from 'node:path'
import { test } from '@playwright/test'
import { loginCompany, loginPlatform } from './helpers.js'

const accounts = Object.fromEntries(fs.readFileSync(process.env.UI962_ACCOUNTS, 'utf8').trim().split('\n').map(l => {
  const [role, email, password] = l.trim().split(/\s+/)

  return [role, { email, password }]
}))
const OUT = path.resolve('docs/bmad/ui-audit-962/captures')
fs.mkdirSync(OUT, { recursive: true })
const measures = []

const SCREENS = {
  owner: [
    ['C-066', '/home'], ['C-059', '/company/workforce/requests'], ['C-024', '/company/people'], ['C-024b', '/company/people/employee-1828'],
    ['C-038', '/company/workforce/planning'], ['C-063', '/company/workforce/time'], ['C-049', '/company/workforce/leave'],
    ['C-008', '/company/documents'], ['C-051', '/company/workforce/payroll'], ['C-052', '/company/workforce/onboarding'],
    ['C-054', '/company/settings'], ['C-021', '/company/modules'], ['C-003', '/company/billing'],
  ],
  driver: [['E-007', '/home'], ['E-001', '/company/my-space'], ['E-002', '/company/my-deliveries'], ['B6-settings', '/company/settings'], ['H0-time', '/company/workforce/time']],
  platform: [['P-023', '/platform/jobdomains/1'], ['P-016', '/platform/modules/workforce'], ['P-025', '/platform/markets/FR'], ['P-005', '/platform/billing'], ['P-030', '/platform/settings']], // + every sidebar entry
  public: [['X-019', '/register'], ['X-004', '/login']],
}

async function shoot(page, id, url, device) {
  const errors = []
  page.on('pageerror', e => errors.push(String(e.message).slice(0, 160)))
  await page.goto(url, { waitUntil: 'networkidle' }).catch(() => {})
  await page.waitForTimeout(1500)
  const m = await page.evaluate(() => {
    const main = document.querySelector('main') || document.body
    const doc = document.documentElement

    return {
      final: location.pathname + location.search,
      overflowX: doc.scrollWidth > doc.clientWidth + 2,
      height: doc.scrollHeight,
      tabs: document.querySelectorAll('[role="tab"]').length,
      buttons: main.querySelectorAll('button, a.v-btn').length,
      fields: main.querySelectorAll('input:not([type=hidden]), textarea, .v-select').length,
      tables: main.querySelectorAll('table').length,
      words: (main.innerText || '').split(/\s+/).filter(Boolean).length,
      rawKeys: ((main.innerText || '').match(/\b[a-z]+(?:\.[a-zA-Z_]+){2,}\b/g) || []).slice(0, 5),
      adr: ((main.innerText || '').match(/ADR-\d+/g) || []).slice(0, 5),
    }
  })
  await page.screenshot({ path: path.join(OUT, `${id}-${device}.png`), fullPage: device === 'mobile' })
  measures.push({ id, url, device, ...m, errors })
}

for (const device of ['desktop', 'mobile']) {
  test.describe(`ui962 ${device}`, () => {
    test.use(device === 'mobile' ? { viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true } : { viewport: { width: 1440, height: 900 } })
    for (const role of ['owner', 'driver', 'platform', 'public']) {
      test(`${role}`, async ({ page }) => {
        test.setTimeout(240000)
        if (role === 'owner' || role === 'driver') await loginCompany(page, accounts[role].email, accounts[role].password)
        if (role === 'platform') await loginPlatform(page, accounts.platform.email, accounts.platform.password)
        const screens = [...SCREENS[role]]
        if (role === 'platform') {
          await page.goto('/platform', { waitUntil: 'networkidle' })
          const hrefs = await page.evaluate(() => [...new Set([...document.querySelectorAll('nav a[href^="/platform"], .layout-vertical-nav a[href^="/platform"]')].map(a => a.getAttribute('href')))])
          hrefs.forEach((h, i) => screens.unshift([`P-nav${String(i + 1).padStart(2, '0')}`, h]))
        }
        for (const [id, url] of screens) await shoot(page, id, url, device)
        fs.writeFileSync(path.join(OUT, `measures-${device}-${role}.json`), JSON.stringify(measures.filter(x => x.device === device), null, 1))
      })
    }
  })
}
