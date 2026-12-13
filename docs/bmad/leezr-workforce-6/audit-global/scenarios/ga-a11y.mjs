// Global audit — accessibility (axe-core, WCAG 2 A/AA) and keyboard reachability of the main action on key Workforce
// pages, desktop and mobile. Clone only, read only.
import { createRequire } from 'node:module'
import { login, note, save, browser, BASE } from './lib.mjs'
const require = createRequire((process.env.LEEZR_ROOT || process.cwd()) + '/package.json'); const { AxeBuilder } = require('@axe-core/playwright')
const pages = [['owner', '/company/workforce/planning'], ['owner', '/company/workforce/leave'], ['owner', '/company/workforce/leave/config'], ['owner', '/company/workforce/time'], ['owner', '/company/workforce/payroll'], ['owner', '/company/workforce/requests'], ['owner', '/company/people/employee-1237'], ['salarie', '/company/workforce/me']]
const who = { owner: 'owner@leezr.test', salarie: 'salarie@leezr.test' }
const out = {}
for (const mobile of [false, true]) {
  const ctx = {}
  for (const [w, path] of pages) {
    ctx[w] ??= await login(who[w], { mobile })
    const p = ctx[w]
    await p.goto(BASE + path, { waitUntil: 'networkidle' }); await p.waitForTimeout(1800)
    const r = await new AxeBuilder({ page: p }).withTags(['wcag2a', 'wcag2aa']).analyze().catch(e => ({ violations: [], err: e.message }))
    const v = r.violations.filter(x => ['critical', 'serious'].includes(x.impact)).map(x => `${x.impact}:${x.id}×${x.nodes.length}`)
    // keyboard : Tab 25 times, record whether focus is ever invisible (no outline / no ring) and the reached labels
    const reached = []
    for (let i = 0; i < 25; i++) { await p.keyboard.press('Tab'); reached.push(await p.evaluate(() => { const a = document.activeElement; if (!a || a === document.body) return '∅'; const cs = getComputedStyle(a); const vis = cs.outlineStyle !== 'none' || cs.boxShadow !== 'none' || a.matches(':focus-visible'); return `${(a.innerText || a.getAttribute('aria-label') || a.tagName).trim().slice(0, 24)}${vis ? '' : '[focus invisible]'}` })) }
    out[`${mobile ? 'mobile' : 'desktop'} ${path}`] = { axe: v, focusInvisible: reached.filter(x => x.includes('invisible')).length, firstTabs: reached.slice(0, 8) }
  }
  for (const p of Object.values(ctx)) await p.context().close()
}
note('A11Y', out); save('a11y'); await browser.close()
