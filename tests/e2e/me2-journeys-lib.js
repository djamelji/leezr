// M-E.2 journeys — shared recorder for the characterisation specs (tests/e2e/me2-journeys-*.spec.js).
// Records, per journey: distinct screens, clicks, inputs, API responses >= 400, page errors, 403 pages, horizontal
// overflow, one screenshot per step. It never asserts target behaviour.
import fs from 'node:fs'

export const OUT = '/private/tmp/claude-501/s/330569825461/scratchpad/me2/journeys'
// The clone's server clock is frozen (RECIPE_CLOCK_FILE); the browser clock is aligned on it so that "today" agrees.
export const CLONE_NOW = new Date('2027-01-20T06:00:00Z')

export class Journey {
  constructor(page, name, profile, viewport = 'desktop') {
    this.page = page; this.name = name; this.profile = profile; this.viewport = viewport
    this.clicks = 0; this.inputs = 0; this.screens = []; this.api = []; this.errors = []; this.forbidden = []
    this.overflow = []; this.console = []; this.shots = []; this.notes = []; this.steps = []
    this._resp = r => {
      const u = new URL(r.url())
      if (r.status() >= 400 && !u.pathname.match(/\.(js|css|png|svg|woff2?)$/)) this.api.push(`${r.request().method()} ${u.pathname} ${r.status()}`)
    }
    this._err = e => this.errors.push(String(e.message).slice(0, 200))
    this._nav = f => {
      if (f !== page.mainFrame()) return
      const p = new URL(f.url()).pathname
      if (this.screens[this.screens.length - 1] !== p) this.screens.push(p)
      if (/\/403$/.test(p)) this.forbidden.push(p)
    }
    this._con = m => { if (m.type() === 'error' && !/429|Too Many/.test(m.text())) this.console.push(m.text().slice(0, 200)) }
    page.on('console', this._con)
    page.on('response', this._resp); page.on('pageerror', this._err); page.on('framenavigated', this._nav)
  }

  slug() { return `${this.name}-${this.profile.split('@')[0]}-${this.viewport}`.replace(/[^a-z0-9-]/gi, '_') }

  async click(loc, opts = {}) { this.clicks++; await loc.click({ timeout: 8000, ...opts }); await this.settle() }
  async fill(loc, v) { this.inputs++; await loc.fill(v, { timeout: 8000 }) }
  async settle(ms = 900) { await this.page.waitForLoadState('networkidle').catch(() => {}); await this.page.waitForTimeout(ms) }

  async step(label) {
    await this.settle(600)
    const ov = await this.page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth).catch(() => 0)
    if (ov > 0) this.overflow.push(`${label}: +${ov}px`)
    const file = `${OUT}/${this.slug()}-${String(this.steps.length + 1).padStart(2, '0')}-${label.replace(/[^a-z0-9]+/gi, '_')}.jpg`
    await this.page.screenshot({ path: file, type: 'jpeg', quality: 55 }).catch(() => {})
    this.steps.push({ label, url: new URL(this.page.url()).pathname + new URL(this.page.url()).search, clicks: this.clicks, inputs: this.inputs, shot: file })
  }

  // Visible text + actionable controls of the top-most dialog (or main area) — exploration aid written to the json
  async dump(label) {
    const d = await this.page.evaluate(() => {
      const dialogs = [...document.querySelectorAll('.v-overlay--active .v-card, [role=dialog], .v-navigation-drawer--active.v-navigation-drawer--temporary')].filter(e => e.offsetParent !== null || e.getClientRects().length)
      const root = dialogs[dialogs.length - 1] || document.querySelector('.v-main') || document.body
      const ctl = [...root.querySelectorAll('button, a[href], input, textarea, [role=tab], .v-select, .v-autocomplete')].filter(e => e.getClientRects().length)
        .map(e => `${e.tagName}${e.disabled || e.readOnly ? '(disabled)' : ''}:${(e.innerText || e.getAttribute('aria-label') || e.getAttribute('placeholder') || e.name || e.type || '').trim().replace(/\s+/g, ' ').slice(0, 40)}${e.getAttribute('href') ? ' ->' + e.getAttribute('href') : ''}`)
      return { inDialog: !!dialogs.length, text: root.innerText.replace(/\n+/g, ' | ').slice(0, 2000), ctl: [...new Set(ctl)].slice(0, 80) }
    }).catch(e => ({ err: String(e) }))
    this.notes.push({ label, ...d })
    return d
  }

  note(s) { this.notes.push(s) }

  finish(extra = {}) {
    this.page.off('console', this._con); this.page.off('response', this._resp); this.page.off('pageerror', this._err); this.page.off('framenavigated', this._nav)
    const r = { name: this.name, profile: this.profile, viewport: this.viewport, screens: this.screens, distinctScreens: new Set(this.screens.filter(s => !/login$/.test(s))).size, clicks: this.clicks, inputs: this.inputs, api: this.api, errors: this.errors, console: this.console, forbidden: this.forbidden, overflow: this.overflow, steps: this.steps, notes: this.notes, ...extra }
    fs.writeFileSync(`${OUT}/J-${this.slug()}.json`, JSON.stringify(r, null, 1))
    console.log('JOURNEY', this.slug(), `screens=${r.distinctScreens} clicks=${r.clicks} inputs=${r.inputs} api>=400=${JSON.stringify(r.api)} errors=${r.errors.length} console=${r.console.length} 403=${r.forbidden.length} overflow=${JSON.stringify(r.overflow)}`)
    return r
  }
}

export async function safe(j, label, fn) {
  try { await fn() }
  catch (e) { j.note({ label, blocked: String(e.message).split('\n')[0].slice(0, 250) }); await j.step(`${label}-blocked`) }
}
