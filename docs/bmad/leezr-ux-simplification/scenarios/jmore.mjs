// UX audit — complements : real replacement, 15-minute absence, module activation. MARKED clone only.
import { login, browser, BASE, shot, note } from './jlib.mjs'
import { rec } from './jlib.mjs'
import { save, pick, setDate } from '../../leezr-workforce-6/audit-global/scenarios/lib.mjs'
const ov = async p => (await p.locator('.v-overlay--active').last().innerText().catch(() => '')).replace(/\s+/g, ' ').slice(0, 900)
const J = {}
// 05 — replacement : the shift menu proposes it only when the person is absent that day
{ const p = await login('owner@leezr.test'); const r = rec(p, '05 remplacer')
  await r.go('/company/workforce/planning', 'menu Planning')
  let found = false
  for (const m of await p.locator('[data-test=shift-menu]').all()) {
    await m.click().catch(() => {}); await p.waitForTimeout(500)
    if (await p.locator('.v-overlay--active [data-test=find-replacement]').count()) { found = true; r.J.clicks++; r.J.steps.push('menu du créneau de la personne absente'); break }
    await p.keyboard.press('Escape'); r.J.misses = (r.J.misses || 0) + 1
  }
  r.J.menuSearch = found ? 'trouvé' : 'aucun créneau à remplacer visible'
  if (found) {
    await r.c(p.locator('[data-test=find-replacement]'), 'Trouver un remplaçant'); r.J.cands = await ov(p)
    await r.c(p.locator('[data-test=replacement-candidate]'), 'choix du candidat')
    await r.c(p.locator('[data-test=confirm-replacement]'), 'Créer le remplacement'); r.J.after = await ov(p)
  }
  await shot(p, 'j05-end'); J['05'] = r.done(); await p.context().close() }
// 04 — 15-minute absence for a named person
{ const p = await login('owner@leezr.test'); const r = rec(p, '04 absence 15 min')
  await r.go('/company/workforce/leave', 'menu Absences')
  await r.c(p.locator('[data-test=leave-declare-absence]'), 'Déclarer une absence')
  const dlg = p.locator('.v-overlay--active').last()
  await pick(p, '.v-overlay--active .v-autocomplete, .v-overlay--active .v-select', 'Sal').then(() => { r.J.clicks += 2; r.J.fields++ }).catch(() => r.J.steps.push('✗ collaborateur'))
  await r.c(dlg.getByText('Heures', { exact: true }), 'mode Heures')
  r.J.hoursForm = await ov(p)
  r.J.labels = (await dlg.locator('.v-label, label').allInnerTexts()).map(s => s.trim()).filter(Boolean)
  await shot(p, 'j04-hours')
  J['04'] = r.done(); await p.context().close() }
// 12 — activate a module and its dependencies
{ const p = await login('owner@leezr.test'); const r = rec(p, '12 activer un module')
  await r.go('/company/modules', 'menu Modules')
  await r.f(p.locator('.layout-page-content input').first(), 'flotte', 'recherche')
  await p.waitForTimeout(1000)
  r.J.list = (await p.locator('.layout-page-content').innerText()).replace(/\s+/g, ' ').slice(300, 1100)
  const card = p.locator('.layout-page-content .v-card').filter({ has: p.getByText('Gestion de flotte', { exact: true }) }).last()
  r.J.card = (await card.innerText().catch(() => '')).replace(/\s+/g, ' ')
  r.J.cardButtons = (await card.locator('button').allInnerTexts()).map(s => s.trim())
  await r.c(card.getByRole('button', { name: /Activer|Ajouter|Essayer/ }), 'Activer')
  r.J.dialog = await ov(p)
  await shot(p, 'j12-activate')
  J['12'] = r.done(); await p.context().close() }
note('journeys', J); save('jmore'); await browser.close()
