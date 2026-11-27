// UX audit — page texts (owner + salarié mobile) for the inventory. MARKED clone only. Read-only.
import { login, shot, note, save, browser, BASE, sql } from '../../leezr-workforce-6/audit-global/scenarios/lib.mjs'
const emp = sql("SELECT e.id FROM workforce_employees e JOIN users u ON u.id=e.user_id WHERE u.email='salarie@leezr.test' LIMIT 1")
const pages = { settings: '/company/settings', modules: '/company/modules', person: `/company/people/employee-${emp}`, requests: '/company/workforce/requests',
  people: '/company/people', hiring: '/company/workforce/hiring', time: '/company/workforce/time', payroll: '/company/workforce/payroll', leavecfg: '/company/workforce/leave/config' }
const p = await login('owner@leezr.test')
for (const [k, u] of Object.entries(pages)) {
  await p.goto(BASE + u, { waitUntil: 'networkidle' }).catch(() => {}); await p.waitForTimeout(1500)
  note(k, { path: new URL(p.url()).pathname, text: (await p.locator('.layout-page-content').innerText().catch(() => '')).replace(/\n+/g, ' ¦ ').slice(0, 3500),
    tabs: await p.locator('.layout-page-content .v-tab').allInnerTexts() })
  await shot(p, `text-owner-${k}`)
}
// person file : each tab
const tabs = await p.goto(BASE + pages.person, { waitUntil: 'networkidle' }).then(() => p.waitForTimeout(1500)).then(() => p.locator('.layout-page-content .v-tab').allInnerTexts())
for (const t of tabs) { await p.locator('.layout-page-content .v-tab', { hasText: t }).first().click().catch(() => {}); await p.waitForTimeout(1200)
  note(`person-tab ${t}`, (await p.locator('.layout-page-content').innerText().catch(() => '')).replace(/\n+/g, ' ¦ ').slice(0, 1500)); await shot(p, `text-owner-person-${t.replace(/[^a-z0-9]+/gi, '_')}`) }
await p.context().close()
const m = await login('salarie@leezr.test', { mobile: true })
for (const u of ['/home', '/company/workforce/me', '/company/workforce/time', '/company/my-space/overview']) {
  await m.goto(BASE + u, { waitUntil: 'networkidle' }).catch(() => {}); await m.waitForTimeout(1500)
  note(`mobile ${u}`, { h: Math.round(await m.evaluate(() => document.documentElement.scrollHeight / innerHeight * 10)) / 10, text: (await m.locator('.layout-page-content').innerText().catch(() => '')).replace(/\n+/g, ' ¦ ').slice(0, 1800) })
  await m.screenshot({ path: `${process.env.OUT}/mobile-salarie${u.replace(/\//g, '_')}.jpg`, type: 'jpeg', quality: 50, fullPage: true })
}
save('ux-text'); await browser.close()
