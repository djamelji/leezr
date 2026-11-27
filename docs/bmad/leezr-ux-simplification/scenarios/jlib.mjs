// UX audit — journey recorder : counts clicks, fields, screens (route + overlay titles), back-navigations. Clone only.
import { login, note, browser, BASE, sql, shot } from '../../leezr-workforce-6/audit-global/scenarios/lib.mjs'
export { login, note, browser, BASE, sql, shot }
export function rec(p, name) {
  const J = { name, clicks: 0, fields: 0, backs: 0, screens: [], steps: [], blocked: null }
  const seen = new Set()
  const mark = async label => {
    await p.waitForTimeout(900)
    const path = new URL(p.url()).pathname
    const ov = (await p.locator('.v-overlay--active .v-card-title, .v-overlay--active .v-toolbar-title, .v-navigation-drawer--active.v-navigation-drawer--temporary .v-card-title, .v-navigation-drawer--right.v-navigation-drawer--active h5, .v-navigation-drawer--right.v-navigation-drawer--active .text-h5').last().innerText({ timeout: 500 }).catch(() => '')).trim().split('\n')[0]
    const key = path + (ov ? ' ⟂ ' + ov : '')
    if (!seen.has(key)) { seen.add(key); J.screens.push(key) }
    J.steps.push(`${label} → ${key}`)
  }
  return {
    J,
    async go(path, label) { await p.goto(BASE + path, { waitUntil: 'networkidle' }).catch(() => {}); J.clicks++; await mark(label || 'menu ' + path) },
    async c(loc, label, opt = {}) { try { await loc.first().click({ timeout: 6000, ...opt }); J.clicks++; await mark(label); return true } catch (e) { J.steps.push(`✗ ${label} (introuvable)`); return false } },
    async f(loc, v, label) { try { await loc.first().fill(String(v), { timeout: 5000 }); J.fields++; J.steps.push(`saisie ${label}`); return true } catch { J.steps.push(`✗ saisie ${label}`); return false } },
    async sel(loc, option, label) { try { await loc.first().click({ timeout: 5000 }); await p.waitForTimeout(400); await p.locator('.v-overlay--active .v-list-item', { hasText: option }).first().click({ timeout: 5000 }); J.fields++; J.clicks++; J.steps.push(`choix ${label} = ${option}`); return true } catch { J.steps.push(`✗ choix ${label}`); return false } },
    async back(label) { await p.goBack().catch(() => {}); J.backs++; J.clicks++; await mark('retour ' + label) },
    text: async () => (await p.locator('.v-overlay--active').last().innerText().catch(() => '') || await p.locator('.layout-page-content').innerText().catch(() => '')).replace(/\s+/g, ' ').slice(0, 900),
    done(n) { note(`J ${name}`, { clicks: J.clicks, fields: J.fields, screens: J.screens.length, backs: J.backs, blocked: J.blocked, ...(n || {}) }); return J },
  }
}
// generic wizard walker : fills the visible required fields of the active dialog/drawer with plausible values, then
// presses its forward button ; stops when no forward button remains. Every action is counted.
export async function walk(p, r, { values = {}, max = 10, forward = /^(Continuer|Suivant|Créer|Enregistrer|Valider|Terminer|Lancer|Envoyer|Ajouter|Confirmer|Embaucher|Publier)/ } = {}) {
  const pages = []
  for (let i = 0; i < max; i++) {
    const scope = p.locator('.v-overlay--active .v-card, .v-navigation-drawer--active.v-navigation-drawer--temporary').last()
    if (!(await scope.count())) break
    pages.push((await scope.innerText().catch(() => '')).replace(/\s+/g, ' ').slice(0, 400))
    for (const fld of await scope.locator('.v-input').all()) {
      const label = ((await fld.locator('label').first().innerText().catch(() => '')) || '').trim()
      if (!/\*/.test(label) && !Object.keys(values).some(k => label.startsWith(k))) continue
      const key = Object.keys(values).find(k => label.startsWith(k))
      const inp = fld.locator('input:not([type=hidden]), textarea').first()
      const isSelect = await fld.locator('.v-select, .v-autocomplete, .v-combobox').count() || /v-select|v-autocomplete/.test(await fld.getAttribute('class') || '')
      const cur = await inp.inputValue().catch(() => '')
      if (isSelect) { if (await fld.locator('.v-select__selection, .v-chip').count()) continue
        await fld.locator('.v-field').first().click().catch(() => {}); await p.waitForTimeout(400)
        const opt = key ? p.locator('.v-overlay--active .v-list-item', { hasText: values[key] }) : p.locator('.v-overlay--active .v-list-item:not(.v-list-item--disabled)')
        if (await opt.first().click({ timeout: 2500 }).then(() => true).catch(() => false)) { r.J.clicks += 2; r.J.fields++; r.J.steps.push(`choix ${label}`) }
        else await p.keyboard.press('Escape')
        continue }
      if (cur) continue
      const type = await inp.getAttribute('type')
      const v = key ? values[key] : type === 'email' ? `ux${Date.now() % 1e6}@leezr-test.invalid` : /date/i.test(label) ? '2026-12-07' : /heure|time/i.test(label) ? '09:00' : 'Audit UX'
      if (inp._flat || await inp.evaluate(e => !!e._flatpickr).catch(() => false)) await inp.evaluate((e, v) => e._flatpickr.setDate(v, true), v)
      else await inp.fill(String(v)).catch(() => {})
      r.J.fields++; r.J.steps.push(`saisie ${label}`)
    }
    const btn = scope.locator('button:not([disabled])').filter({ hasText: forward }).last()
    if (!(await btn.count())) break
    const name = (await btn.innerText()).trim()
    if (!(await r.c(btn, `bouton « ${name} »`))) break
    await p.waitForTimeout(800)
  }
  return pages
}
