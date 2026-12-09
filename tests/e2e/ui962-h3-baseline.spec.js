// ADR-962 (H3) — baseline / after of the daily Workforce journeys, per profile. For each profile : every entry of its
// menu is opened and any dead end is recorded (403 answered while loading, access state, not-found, blank page,
// redirect elsewhere) ; the home is captured on desktop and phone. Label : UI962_H3_LABEL (before | after).
// Accounts : the project's fixture users of « Leezr Logistics » (FIXTURE_PASSWORD) + the recipe owner (UI962_ACCOUNTS),
// never printed.
import fs from 'node:fs'
import path from 'node:path'
import { test } from '@playwright/test'
import { FIXTURE_PASSWORD, loginCompany } from './helpers.js'

const LABEL = process.env.UI962_H3_LABEL || 'before'
const OUT = path.resolve(`docs/bmad/ui-audit-962/captures/h3-${LABEL}`)
fs.mkdirSync(OUT, { recursive: true })

const recipe = process.env.UI962_ACCOUNTS
  ? fs.readFileSync(process.env.UI962_ACCOUNTS, 'utf8').trim().split('\n').map(l => l.split(/\s+/))
  : []
const owner = recipe.find(l => l[0] === 'owner')
const driver = recipe.find(l => l[0] === 'driver') // no employee file : « Mon espace » only with something of their own

const PROFILES = [
  { key: 'owner', email: owner?.[1], secret: owner?.[2] },
  { key: 'rh', email: 'rh-nopay@leezr.test' },
  { key: 'ops', email: 'ops@leezr.test' },
  { key: 'manager', email: 'manager@leezr.test' },
  { key: 'salarie', email: 'salarie@leezr.test' },
  { key: 'driver', email: driver?.[1], secret: driver?.[2] },
]

async function menuLinks(page) {
  // open every collapsed group so that its children are in the DOM and visible
  for (const g of await page.locator('.layout-vertical-nav .nav-group:not(.open) > .nav-group-label').all())
    await g.click({ timeout: 2000 }).catch(() => {})
  await page.waitForTimeout(300)

  return page.$$eval('.layout-vertical-nav a[href]', as => [...new Set(as.map(a => a.getAttribute('href')))]
    .filter(h => h && h.startsWith('/') && !h.startsWith('/logout')))
}

async function inspect(page, href) {
  const denied = []
  const onResp = r => { if (r.url().includes('/api/') && [403, 404].includes(r.status())) denied.push(`${r.status()} ${new URL(r.url()).pathname}`) }
  page.on('response', onResp)
  // live pages refresh on their own and never go idle : load + a fixed settle time
  await page.goto(href, { waitUntil: 'load', timeout: 20000 }).catch(() => {})
  await page.waitForTimeout(1800)
  page.off('response', onResp)

  const state = await page.evaluate(() => {
    const main = document.querySelector('.layout-page-content, main') || document.body
    const txt = main.innerText || ''
    const sel = '[data-test$="not-found"], [data-test*="access-denied"], [data-test*="no-access"], .app-access-state'

    return {
      dead: !!document.querySelector(sel),
      words: txt.split(/\s+/).filter(Boolean).length,
      forbiddenText: /\b403\b|n'avez pas accès|accès refusé/i.test(txt),
      height: document.documentElement.scrollHeight,
    }
  })
  const landed = new URL(page.url()).pathname

  return { href, landed, redirected: landed !== href.split('?')[0], denied, ...state }
}

for (const p of PROFILES) {
  test(`h3 ${LABEL} — ${p.key}`, async ({ browser }) => {
    test.skip(!p.email, 'no account')
    test.setTimeout(420000)
    const desk = await browser.newPage({ viewport: { width: 1440, height: 900 } })
    await loginCompany(desk, p.email, p.secret || FIXTURE_PASSWORD)
    await desk.goto('/home', { waitUntil: 'load' })
    await desk.waitForTimeout(2500)
    await desk.screenshot({ path: path.join(OUT, `${p.key}-home-desktop.png`), fullPage: true })

    const links = await menuLinks(desk)
    const pages = []
    for (const href of links) pages.push(await inspect(desk, href))
    const deadEnds = pages.filter(x => x.dead || x.forbiddenText || x.denied.length || x.words < 15)
    fs.writeFileSync(path.join(OUT, `nav-${p.key}.json`), `${JSON.stringify({ profile: p.key, label: LABEL, entries: links.length, deadEnds: deadEnds.length, pages }, null, 2)}\n`)
    await desk.close()

    const phone = await browser.newPage({ viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true })
    await loginCompany(phone, p.email, p.secret || FIXTURE_PASSWORD)
    await phone.goto('/home', { waitUntil: 'load' })
    await phone.waitForTimeout(2500)
    await phone.screenshot({ path: path.join(OUT, `${p.key}-home-mobile.png`), fullPage: true })
    await phone.close()
  })
}
