// P1-B/C/D — the manager handles a no-show and organises a replacement (B), employees justify from their phone (C),
// the day's facts, counters and coverage at the end of the day (D). Marked clone + recipe clock only.
import { note, setClock, session, text, shot, sql, artisan, b, save, OUT, BASE } from './p1-lib.mjs'

const inc = () => sql("select employee_id, type, status, coalesce(qualification,'-') from workforce_presence_incidents where company_id=1 and local_date='2026-11-26' order by employee_id")
const notif = () => sql("select u.email, n.topic_key, count(*) from notification_events n join users u on u.id=n.recipient_id where n.topic_key like 'workforce.presence%' and n.created_at >= '2026-11-25' group by u.email, n.topic_key order by 1,2")
// ── B. 11:30 — Bob still not there ; the owner handles him from the Vue RH row (count the clicks)
note('B', 'détection 11:30', setClock('2026-11-26T10:30:00Z')); note('B', 'incidents', inc()); note('B', 'notifications', notif())
{
  const { p, ctx } = await session('owner@leezr.test', { at: '2026-11-26 10:30:00' })
  await p.goto(BASE + '/company/workforce/cockpit', { waitUntil: 'networkidle' }); await p.waitForTimeout(2500)
  let clicks = 0
  await p.locator('[data-test="cockpit-handle-3"]').click(); clicks++; await p.waitForTimeout(1800)
  note('B', 'panneau (Bob)', (await text(p, '[data-test="presence-incident-drawer"]')).slice(0, 420))
  await p.locator('[data-test="presence-ask-message"] input').fill('Bonjour Bob, vous étiez attendu à 09:00 : tout va bien ?')
  await p.locator('[data-test="presence-ask"]').click(); clicks++; await p.waitForTimeout(1500)
  note('B', 'statut après demande', await text(p, '[data-test="presence-incident-status"]'))
  await shot(p, 'b1-panneau-bob')
  await p.locator('[data-test="presence-replace"]').click(); clicks++; await p.waitForTimeout(4000)
  const cands = (await p.locator('[data-test="replacement-candidate"]').allInnerTexts()).map(x => x.replace(/\s+/g, ' '))
  note('B', 'candidats', cands.slice(0, 5))
  await shot(p, 'b2-remplacement-candidats')
  const pick = p.locator('[data-test="replacement-candidate"]').filter({ hasText: /Disponible|Available/ }).first()
  await pick.click(); clicks++
  const [r] = await Promise.all([p.waitForResponse(x => /\/replace$/.test(x.url()) && x.request().method() === 'POST', { timeout: 15000 }).catch(() => null), p.locator('[data-test="confirm-replacement"]').click()]); clicks++
  note('B', 'remplacement (réponse)', r ? [r.status(), (await r.text()).slice(0, 200)] : 'aucune requête')
  if (r && r.status() === 422 && await p.locator('[data-test="overstaffing-confirm"]').isVisible().catch(() => false)) {
    note('B', 'confirmation de sureffectif', (await text(p, '.v-dialog.v-overlay--active')).slice(0, 220)); await shot(p, 'b3-sureffectif')
    const [r2] = await Promise.all([p.waitForResponse(x => /\/replace$/.test(x.url()) && x.request().method() === 'POST', { timeout: 15000 }).catch(() => null), p.locator('[data-test="overstaffing-confirm"]').click()]); clicks++
    note('B', 'remplacement après confirmation', r2 ? r2.status() : 'aucune requête')
  }
  await p.waitForTimeout(2000); await shot(p, 'b3-remplacement-fait')
  note('B', 'clics depuis la ligne de Bob', clicks)
  await ctx.close()
}
note('B', 'créneaux du jour', sql("select id, employee_id, status, date_format(start_at,'%H:%i'), date_format(end_at,'%H:%i'), coalesce(json_unquote(json_extract(metadata,'$.replaces_shift_id')),'-') from workforce_shifts where company_id=1 and date='2026-11-26' and status<>'cancelled' order by id"))
note('B', 'incidents', inc())
// ── C. phones : Nadia arrived at 10:20 (late) and explains it ; Bob declares his absence (dark theme)
artisan(`e2e:php docs/bmad/leezr-workforce-6/p1/scenarios/p1-fixture-noon.php`)
note('C', 'détection 11:40', setClock('2026-11-26T10:40:00Z')); note('C', 'incidents', inc())
for (const [who, email, dark] of [['alice', 'admin@leezr.test', false], ['bob', 'bob@leezr.test', true]]) {
  const { p, ctx } = await session(email, { mobile: true, dark, at: '2026-11-26 10:40:00' })
  await p.goto(BASE + '/company/workforce/me', { waitUntil: 'networkidle' }); await p.waitForTimeout(2500)
  note('C', `${who} : À régulariser`, (await text(p, '[data-test="me-presence-incidents"]')).slice(0, 260))
  await shot(p, `c1-${who}-mobile${dark ? '-dark' : ''}`)
  await p.locator('[data-test^="me-incident-justify-"]').first().click(); await p.waitForTimeout(1000)
  note('C', `${who} : motif proposé par défaut`, await text(p, '[data-test="me-justify-kind"]'))
  if (who === 'bob') {
    await p.locator('[data-test="me-justify-kind"]').click(); await p.locator('.v-overlay--active .v-list-item').filter({ hasText: /absent/i }).first().click(); await p.waitForTimeout(500)
    const types = p.locator('[data-test="me-justify-absence-type"]')
    if (await types.count()) { await types.click(); await p.waitForTimeout(400); note('C', 'types proposés', (await p.locator('.v-overlay--active .v-list-item').allInnerTexts()).map(x => x.trim()).slice(0, 8)); await p.locator('.v-overlay--active .v-list-item').filter({ hasText: /maladie/i }).first().click().catch(() => p.keyboard.press('Escape')) }
  }
  await p.locator('[data-test="me-justify-text"] textarea').fill(who === 'bob' ? 'Fièvre ce matin, arrêt de travail envoyé par mon médecin.' : 'Train supprimé ce matin (grève), arrivée à 10:20.')
  await shot(p, `c2-${who}-declaration${dark ? '-dark' : ''}`)
  await p.locator('[data-test="me-justify-send"]').click(); await p.waitForTimeout(2000)
  note('C', `${who} : après envoi`, (await text(p, '[data-test="me-presence-incidents"]')).slice(0, 260))
  await shot(p, `c3-${who}-envoye${dark ? '-dark' : ''}`)
  await ctx.close()
}
note('C', 'incidents', inc()); note('C', 'notifications', notif())
// ── D. 17:30 — named facts, counters on every screen, planned vs real coverage
artisan(`e2e:php docs/bmad/leezr-workforce-6/p1/scenarios/p1-fixture-evening.php`)
note('D', 'détection 17:30', setClock('2026-11-26T16:30:00Z')); note('D', 'incidents', inc())
{
  const { p, ctx } = await session('owner@leezr.test', { at: '2026-11-26 16:30:00' })
  await p.goto(BASE + '/company/workforce/cockpit', { waitUntil: 'networkidle' }); await p.waitForTimeout(2500)
  note('D', 'Vue RH', (await text(p, 'main')).slice(0, 900)); await shot(p, 'd1-vue-rh', true)
  await p.goto(BASE + '/company/workforce/time?date=2026-11-26', { waitUntil: 'networkidle' }); await p.waitForTimeout(2500)
  note('D', 'Temps', (await text(p, 'main')).slice(0, 1300)); await shot(p, 'd2-temps', true)
  await p.goto(BASE + '/company/workforce/requests', { waitUntil: 'networkidle' }); await p.waitForTimeout(2500)
  note('D', 'Demandes', (await text(p, 'main')).slice(0, 400)); await shot(p, 'd3-demandes')
  await p.goto(BASE + '/company/workforce/planning?date=2026-11-26', { waitUntil: 'networkidle' }); await p.waitForTimeout(2500)
  await p.locator('[data-test="plan-view-calendar"]').click(); await p.waitForTimeout(2500)
  note('D', 'Planning jour (couverture)', (await text(p, '[data-test="day-timeline"]')).slice(0, 300)); await shot(p, 'd4-planning-jour')
  await p.locator('[data-test="plan-view-planning"]').click(); await p.waitForTimeout(2500)
  note('D', 'Planning semaine (couverture 26)', await p.locator('[data-test="day-cov-2026-11-26"]').getAttribute('title').catch(() => null)); await shot(p, 'd5-planning-semaine')
  await ctx.close()
}
save(`${OUT}/../p1-bcd-log.json`)
await b.close()
