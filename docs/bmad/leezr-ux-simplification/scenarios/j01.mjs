import { login, browser, BASE, shot, note, sql } from './jlib.mjs'
import { rec } from './jlib.mjs'
import { save, pick, setDate } from '../../leezr-workforce-6/audit-global/scenarios/lib.mjs'
const p = await login('owner@leezr.test')
const r = rec(p, '01 recruter et configurer')
const dump = async k => { r.J[k] = (await p.locator('.v-overlay--active').last().innerText().catch(() => '')).replace(/\s+/g, ' ').slice(0, 700); r.J[k + 'dt'] = await p.evaluate(() => [...document.querySelectorAll('.v-overlay--active [data-test]')].filter(e => e.getBoundingClientRect().width > 0).map(e => e.dataset.test).join(' ')) }
await r.go('/company/people', 'menu Équipe › Personnes')
await r.c(p.locator('[data-test=people-add]'), 'Ajouter une personne')
await r.c(p.locator('[data-test=people-hire]'), 'Embauche complète')
await r.f(p.locator('[data-test=onb-first-name] input'), 'Ugo', 'Prénom')
await r.f(p.locator('[data-test=onb-last-name] input'), 'Audit', 'Nom')
await r.f(p.locator('[data-test=onb-email] input'), `ugo${Date.now() % 1e5}@leezr-test.invalid`, 'E-mail')
await setDate(p, '[data-test=onb-hire-date]', '2026-12-07').then(() => { r.J.fields++; r.J.clicks += 2 }).catch(() => r.J.steps.push('✗ date'))
await pick(p, '[data-test=onb-position]', 'Chauffeur').then(() => { r.J.fields++; r.J.clicks += 2 }).catch(async () => { await p.keyboard.press('Escape'); await pick(p, '[data-test=onb-position]', '').catch(() => r.J.steps.push('✗ poste')) })
await r.c(p.locator('[data-test=onb-next]'), 'Continuer (étape 1)')
await dump('step2'); await shot(p, 'j01-step2')
for (let i = 3; i < 9; i++) {
  const nx = p.locator('.v-overlay--active [data-test=onb-next], .v-overlay--active [data-test^=onb-finish], .v-overlay--active [data-test=onb-submit]').last()
  if (!(await nx.count())) break
  r.J['label' + i] = (await nx.innerText()).trim()
  await r.c(nx, `bouton « ${r.J['label' + i]} » (étape ${i - 1})`); await dump('step' + i); await shot(p, 'j01-step' + i)
}
for (let k = 0; k < 12; k++) {
  const b = p.locator('.v-overlay--active button:not([disabled]), .layout-page-content button:not([disabled])').filter({ hasText: /^(Compléter sur place|Continuer|Suivant|Valider|Finaliser|Terminer|Créer le collaborateur|Enregistrer et continuer)/ }).last()
  if (!(await b.count())) break
  const t = (await b.innerText()).trim(); await r.c(b, `« ${t} »`); await dump('more' + k); await shot(p, 'j01-more' + k)
  // fill visible empty required text inputs (recruit-side completion on site)
  for (const inp of await p.locator('.v-overlay--active input[type=text]:visible, .layout-page-content input[type=text]:visible').all()) { if (!(await inp.inputValue().catch(() => 'x'))) { await inp.fill('Audit UX').catch(() => {}); r.J.fields++ } }
}
r.J.after = (await p.locator('.layout-page-content').innerText()).replace(/\s+/g, ' ').slice(0, 900); r.J.url = p.url()
r.done(); note('steps', r.J); save('j01'); await browser.close()
