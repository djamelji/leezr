import { writeFileSync } from 'node:fs'
import { test, expect } from './support/guarded.js'
import { loginCompany } from './helpers.js'

/*
 * RELEASE-FIX-01 (B) — status colours : the shipped palette (legacy) against the accessible proposal, on REAL screens
 * (buttons, badges, alerts, notifications, tables, interactive states, forms), light and dark. Each run captures and
 * measures one scheme : the scheme is the clone's platform setting theme.status_colors, switched between two runs.
 *   E2E_BASE_URL=… E2E_DB_DATABASE=… E2E_OUT=<dir> E2E_TAG=legacy|accessible npx playwright test tests/e2e/status-colours-compare-recipe.spec.js
 * The contrast audit follows the element's real function : text 4.5:1 (3:1 when large), icon / non-text 3:1, label on
 * a filled status 4.5:1, measured on the colour actually painted behind it (ancestors composited).
 */
test.skip(!process.env.E2E_BASE_URL, 'recipe clone only')
test.use({ locale: 'fr-FR' })
test.setTimeout(6 * 60 * 1000)

const OUT = process.env.E2E_OUT || '/tmp'
const TAG = process.env.E2E_TAG || 'legacy'
const PAGES = ['/home', '/company/people', '/company/billing/overview', '/company/members', '/company/modules', '/company/notifications', '/company/settings']

async function audit(page) {
  return page.evaluate(() => {
    const parse = c => {
      const m = c.match(/rgba?\(([^)]+)\)/)
      if (!m) return null
      const [r, g, b, a = 1] = m[1].split(/[ ,/]+/).filter(Boolean).map(Number)

      return { r, g, b, a }
    }
    const over = (top, base) => ({ r: top.r * top.a + base.r * (1 - top.a), g: top.g * top.a + base.g * (1 - top.a), b: top.b * top.a + base.b * (1 - top.a), a: 1 })
    const painted = el => {
      const layers = []
      for (let e = el; e; e = e.parentElement) {
        const c = parse(getComputedStyle(e).backgroundColor)
        if (c && c.a > 0) { layers.push(c); if (c.a >= 1) break }
      }
      let acc = { r: 255, g: 255, b: 255, a: 1 }
      for (const l of layers.reverse()) acc = over(l, acc)

      return acc
    }
    const lum = c => [c.r, c.g, c.b].map(v => { v /= 255; return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4 }).reduce((s, v, i) => s + v * [0.2126, 0.7152, 0.0722][i], 0)
    const ratio = (a, b) => { const [x, y] = [lum(a), lum(b)].sort((p, q) => q - p); return (x + 0.05) / (y + 0.05) }
    const statusOf = el => (el.className && typeof el.className === 'string' && el.className.match(/(success|warning|error|info)/)?.[1]) || null
    const rows = []
    const seen = new Set()
    for (const el of document.querySelectorAll('.v-chip, .v-alert, .v-btn, .v-badge__badge, [class*="text-success"], [class*="text-warning"], [class*="text-error"], [class*="text-info"], .v-snackbar__wrapper')) {
      if (!el.getClientRects().length || seen.has(el)) continue
      seen.add(el)
      const st = statusOf(el) || statusOf(el.closest('[class*="success"],[class*="warning"],[class*="error"],[class*="info"]') || document.body)
      if (!st) continue
      const cs = getComputedStyle(el)
      const fg = parse(cs.color)
      if (!fg) continue
      const bg = painted(el)
      const size = parseFloat(cs.fontSize)
      const bold = Number(cs.fontWeight) >= 700
      const hasText = [...el.childNodes].some(n => n.nodeType === 3 && n.textContent.trim()) || !!el.querySelector('.v-chip__content, .v-btn__content, .v-alert__content')?.textContent.trim()
      const iconOnly = !hasText && !!el.querySelector('.v-icon, i, svg')
      const filled = /variant-(flat|elevated)/.test(el.className) || (el.classList.contains('v-badge__badge'))
      const textless = !hasText && !iconOnly && !el.textContent.trim()
      // a text-less mark (the Leezr status dot, a badge dot) : a graphic, its own paint against what surrounds it (3:1)
      const role = textless ? 'graphic' : iconOnly ? 'icon' : filled ? 'label-on-fill' : 'text'
      const need = role === 'icon' || role === 'graphic' ? 3 : (role === 'text' && (size >= 24 || (size >= 18.66 && bold)) ? 3 : 4.5)
      const own = parse(cs.backgroundColor)
      const r = role === 'graphic'
        ? ratio(own && own.a > 0 ? over(own, painted(el.parentElement)) : over(fg, painted(el.parentElement)), painted(el.parentElement))
        : ratio(over(fg, bg), bg)
      rows.push({ kind: el.className.match(/v-(chip|alert|btn|badge)/)?.[0] || 'text', cls: String(el.className).slice(0, 60), status: st, role, ratio: Math.round(r * 1000) / 1000, need, pass: r >= need })
    }

    return rows
  })
}

for (const scheme of ['light', 'dark']) {
  test(`status colours ${TAG} — ${scheme}`, async ({ page }) => {
    await page.emulateMedia({ colorScheme: scheme })
    await page.setViewportSize({ width: 1440, height: 900 })
    await loginCompany(page)
    const all = []
    for (const p of PAGES) {
      await page.goto(p, { waitUntil: 'load' })
      await page.waitForTimeout(2500)
      if (scheme === 'dark')
        await page.evaluate(() => document.querySelectorAll('.v-theme--light').forEach(e => e.classList.replace('v-theme--light', 'v-theme--dark')))
      await page.waitForTimeout(500)
      // an interactive state : the first status button focused (keyboard)
      const btn = page.locator('.v-btn[class*="success"], .v-btn[class*="error"], .v-btn[class*="warning"]').first()
      if (await btn.count())
        await btn.focus().catch(() => {})
      const rows = (await audit(page)).map(r => ({ page: p, ...r }))
      all.push(...rows)
      await page.screenshot({ path: `${OUT}/status-${TAG}-${scheme}${p.replace(/\//g, '-')}.jpg`, type: 'jpeg', quality: 60, fullPage: true })
    }
    const fails = all.filter(r => !r.pass)
    test.info().annotations.push({ type: 'audit', description: JSON.stringify({ scheme, tag: TAG, measured: all.length, fails: fails.length, byStatus: Object.fromEntries(['success', 'warning', 'error', 'info'].map(s => [s, { n: all.filter(r => r.status === s).length, fail: fails.filter(r => r.status === s).length, min: Math.min(...all.filter(r => r.status === s).map(r => r.ratio), 99) }])), worst: fails.sort((a, b) => a.ratio - b.ratio).slice(0, 8) }) })
    writeFileSync(`${OUT}/status-${TAG}-${scheme}.json`, JSON.stringify({ all, fails }, null, 1))
    expect(all.length).toBeGreaterThan(0)
  })
}
