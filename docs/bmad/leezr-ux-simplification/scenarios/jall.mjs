// UX audit — journeys 02 → 13, real clicks on the MARKED clone. Each journey counts clicks / fields / screens / backs
// and dumps what the user sees at each decisive step. Writes happen on the clone only.
import { login, browser, BASE, shot, note, sql } from './jlib.mjs'
import { rec } from './jlib.mjs'
import { save, pick, setDate } from '../../leezr-workforce-6/audit-global/scenarios/lib.mjs'
const only = process.argv.slice(2)
const ov = async p => (await p.locator('.v-overlay--active').last().innerText().catch(() => '')).replace(/\s+/g, ' ').slice(0, 900)
const pg = async p => (await p.locator('.layout-page-content').innerText().catch(() => '')).replace(/\s+/g, ' ').slice(0, 900)
const J = {}
async function run(id, who, fn, platform = false) {
  if (only.length && !only.includes(id)) return
  const p = await login(who, { platform }); const r = rec(p, id)
  try { await fn(p, r) } catch (e) { r.J.blocked = 'exception ' + e.message.slice(0, 120) }
  await shot(p, `j${id}-end`); J[id] = r.done(); await p.context().close()
}
await run('02', 'owner@leezr.test', async (p, r) => {
  await r.go('/company/people', 'menu Personnes')
  await r.f(p.locator('[data-test=people-search] input'), 'Bob', 'recherche')
  await p.waitForTimeout(1200)
  await r.c(p.locator('[data-test^=people-row-employee]').filter({ hasText: 'Bob' }), 'ligne Bob Dupont')
  r.J.preview = await ov(p)
  if (!new URL(p.url()).pathname.includes('employee-')) await r.c(p.getByRole('button', { name: /Ouvrir la fiche|Voir la fiche|fiche/i }).or(p.getByRole('link', { name: /fiche/i })), 'ouvrir la fiche')
  await r.c(p.locator('.v-tab', { hasText: 'Informations & emploi' }), 'onglet Informations & emploi')
  await r.c(p.getByRole('button', { name: 'Ajouter une fonction' }), 'Ajouter une fonction')
  r.J.dialog = await ov(p)
  const s = p.locator('.v-overlay--active .v-select, .v-overlay--active .v-autocomplete').first()
  if (await s.count()) { await s.locator('.v-field').click(); await p.waitForTimeout(400); r.J.options = (await p.locator('.v-overlay--active .v-list-item').allInnerTexts()).slice(0, 12); await p.locator('.v-overlay--active .v-list-item', { hasText: /ormat/ }).first().click().catch(() => p.keyboard.press('Escape')); r.J.clicks += 2; r.J.fields++ }
  await r.c(p.locator('.v-overlay--active button').filter({ hasText: /^(Ajouter|Enregistrer|Valider|Créer)/ }).last(), 'enregistrer la fonction')
  r.J.after = await ov(p) || (await pg(p))
})
await run('03', 'owner@leezr.test', async (p, r) => {
  await r.go('/company/workforce/planning', 'menu Planning')
  await r.c(p.locator('[data-test=prepare-week-open]'), 'Préparer ma semaine')
  r.J.dialog = await ov(p)
  for (let i = 0; i < 5; i++) { const b = p.locator('.v-overlay--active button:not([disabled])').filter({ hasText: /^(Continuer|Suivant|Prévisualiser|Appliquer|Créer|Publier|Générer)/ }).last(); if (!(await b.count())) break; const t = (await b.innerText()).trim(); await r.c(b, `« ${t} »`); r.J['s' + i] = await ov(p) }
  r.J.publish = await p.getByRole('button', { name: /Publier/ }).count()
})
await run('04a', 'owner@leezr.test', async (p, r) => {
  await r.go('/company/workforce/leave', 'menu Absences')
  await r.c(p.locator('[data-test=leave-declare-absence]'), 'Déclarer une absence')
  r.J.dialog = await ov(p)
  r.J.fieldsShown = (await p.locator('.v-overlay--active .v-label, .v-overlay--active label').allInnerTexts()).map(s => s.trim()).filter(Boolean).slice(0, 25)
})
await run('04b', 'owner@leezr.test', async (p, r) => {
  await r.go('/company/workforce/leave', 'menu Absences')
  await r.c(p.locator('[data-test=leave-new]'), 'Nouvelle demande')
  r.J.dialog = await ov(p)
  r.J.fieldsShown = (await p.locator('.v-overlay--active .v-label, .v-overlay--active label').allInnerTexts()).map(s => s.trim()).filter(Boolean).slice(0, 25)
})
await run('05', 'owner@leezr.test', async (p, r) => {
  await r.go('/company/workforce/planning', 'menu Planning')
  await r.c(p.locator('[data-test=shift-menu]'), 'menu du créneau')
  r.J.menu = await ov(p)
  await r.c(p.locator('.v-overlay--active').getByText(/remplaç/i), 'Trouver un remplaçant')
  r.J.cands = await ov(p)
  await r.c(p.locator('[data-test=replacement-candidate]'), 'choix du candidat')
  await r.c(p.locator('[data-test=confirm-replacement]'), 'Créer le remplacement')
  r.J.after = await ov(p)
})
await run('06', 'owner@leezr.test', async (p, r) => {
  await r.go('/company/workforce/leave', 'menu Absences')
  await r.c(p.locator('[data-test=asn-tab-files]'), 'onglet Justificatifs & dossiers')
  r.J.list = await pg(p)
  await r.c(p.locator('[data-test^=absence-queue-open]'), 'Dossier')
  r.J.file = await ov(p)
  r.J.actions = (await p.locator('.v-overlay--active button').allInnerTexts()).map(s => s.trim()).filter(Boolean)
})
await run('07', 'owner@leezr.test', async (p, r) => {
  await r.go('/company/workforce/time', 'menu Temps & pointages')
  await r.c(p.locator('[data-test=asn-tab-entries]'), 'onglet Présences')
  await r.c(p.locator('[data-test=entry-correct]'), 'Corriger le pointage')
  r.J.dialog = await ov(p)
  r.J.fieldsShown = (await p.locator('.v-overlay--active .v-label, .v-overlay--active label').allInnerTexts()).map(s => s.trim()).filter(Boolean)
})
await run('07b', 'owner@leezr.test', async (p, r) => {
  await r.go('/company/workforce/requests', 'menu Demandes & validations')
  await r.c(p.getByRole('button', { name: 'Ouvrir' }), 'Ouvrir (pointage à corriger)')
  r.J.where = new URL(p.url()).pathname + ' ' + (await ov(p)).slice(0, 600)
})
await run('08', 'owner@leezr.test', async (p, r) => {
  await r.go('/company/workforce/requests', 'menu Demandes & validations')
  await r.c(p.getByRole('button', { name: 'Traiter' }), 'Traiter (incident de présence)')
  r.J.dialog = await ov(p) || await pg(p)
  r.J.actions = (await p.locator('.v-overlay--active button').allInnerTexts()).map(s => s.trim()).filter(Boolean)
})
await run('09', 'owner@leezr.test', async (p, r) => {
  await r.go('/company/workforce/time/timesheets', 'menu Temps › Feuilles de temps')
  r.J.list = await pg(p)
  r.J.bulk = await p.locator('.layout-page-content input[type=checkbox]').count()
  await r.c(p.locator('[data-test=ts-kpi-submitted]'), 'filtre Soumises')
  await r.c(p.locator('.layout-page-content tbody tr').first(), 'ouvrir une feuille')
  r.J.sheet = (await ov(p)) || (await pg(p))
  r.J.actions = (await p.locator('.v-overlay--active button, .layout-page-content button').allInnerTexts()).map(s => s.trim()).filter(Boolean).slice(-15)
})
await run('10', 'owner@leezr.test', async (p, r) => {
  await r.go('/company/workforce/payroll', 'menu Préparation de la paie')
  await r.c(p.getByText('Vérifier & valider'), 'Vérifier & valider')
  r.J.run = await pg(p)
  r.J.tabs = await p.locator('.layout-page-content .v-tab').allInnerTexts()
  r.J.buttons = [...new Set((await p.locator('.layout-page-content button').allInnerTexts()).map(s => s.trim()).filter(Boolean))].slice(0, 40)
})
await run('11', 'owner@leezr.test', async (p, r) => {
  await r.go('/company/settings', 'menu Réglages')
  await r.c(p.getByText('Paramètres RH', { exact: true }), 'Paramètres RH')
  r.J.page = await pg(p); r.J.path = new URL(p.url()).pathname
  r.J.tabs = await p.locator('.layout-page-content .v-tab').allInnerTexts()
})
await run('12', 'owner@leezr.test', async (p, r) => {
  await r.go('/company/modules', 'menu Modules')
  const card = p.locator('.layout-page-content .v-card').filter({ hasText: 'Gestion de flotte' }).first()
  r.J.card = (await card.innerText().catch(() => '')).replace(/\s+/g, ' ')
  await r.c(card.getByRole('button', { name: /Détails/ }), 'Détails Gestion de flotte')
  r.J.details = await ov(p) || await pg(p)
  r.J.actions = (await p.locator('.v-overlay--active button').allInnerTexts()).map(s => s.trim()).filter(Boolean)
})
await run('13', 'admin@leezr.com', async (p, r) => {
  await r.go('/platform/settings/general', 'menu Paramètres')
  await r.c(p.locator('.v-tab', { hasText: 'International' }), 'onglet International')
  await r.c(p.locator('.v-tab', { hasText: 'Marchés' }), 'sous-onglet Marchés')
  r.J.markets = await pg(p)
  await r.c(p.locator('.layout-page-content tbody tr').filter({ hasText: /France|FR/ }).first(), 'ligne France')
  r.J.market = (await ov(p)) || (await pg(p)); r.J.path = new URL(p.url()).pathname
  r.J.tabs = await p.locator('.layout-page-content .v-tab').allInnerTexts()
  await r.go('/platform/workforce/referentials', 'menu Référentiels Workforce (règles, conventions)')
  await r.c(p.locator('.v-tab', { hasText: 'Conventions' }), 'onglet Conventions')
  r.J.conv = await pg(p)
}, true)
note('journeys', J); save(`jall-${only.join('-') || 'all'}`); await browser.close()
