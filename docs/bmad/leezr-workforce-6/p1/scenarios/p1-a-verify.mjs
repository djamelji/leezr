// P1-A — what the P0 already solves, checked in the browser before any change (one tolerance, named facts, counters).
import { note, setClock, session, text, shot, api, sql, b, save, OUT, BASE } from './p1-lib.mjs'

const incidents = () => sql("select employee_id, type, status from workforce_presence_incidents where company_id=1 and local_date='2026-11-26' order by employee_id")
note('A0', 'détection 09:10 (tolérance 15)', setClock('2026-11-26T08:10:00Z')); note('A0', 'incidents', incidents())
// 1. the owner sets the arrival tolerance to 5 min in Réglages › Temps de travail (one setting)
{
  const { p, ctx } = await session('owner@leezr.test', { at: '2026-11-26 08:10:00' })
  await p.goto(BASE + '/company/workforce/settings/timetracking', { waitUntil: 'networkidle' }); await p.waitForTimeout(2000)
  await p.locator('[data-test="time-policy-edit-company"]').click(); await p.waitForTimeout(800)
  const f = p.locator('[data-test="presence-arrival_tolerance_minutes"] input')
  await f.scrollIntoViewIfNeeded(); await f.fill('5')
  await shot(p, 'a1-reglage-tolerance')
  const [r] = await Promise.all([p.waitForResponse(x => /time-polic/.test(x.url()) && ['PUT', 'POST'].includes(x.request().method())), p.locator('[data-test="time-policy-save"]').click()])
  note('A1', 'enregistrement politique', r.status())
  await ctx.close()
}
note('A1', 'détection après réglage', setClock('2026-11-26T08:10:00Z')); note('A1', 'incidents', incidents())
// 2. the same instant on every screen
{
  const { p, ctx } = await session('owner@leezr.test', { at: '2026-11-26 08:10:00' })
  await p.goto(BASE + '/company/workforce/cockpit', { waitUntil: 'networkidle' }); await p.waitForTimeout(2500)
  note('A2', 'Vue RH (en-tête + compteurs)', (await text(p, 'main')).slice(0, 900))
  await shot(p, 'a2-vue-rh', true)
  await p.goto(BASE + '/company/workforce/time?date=2026-11-26', { waitUntil: 'networkidle' }); await p.waitForTimeout(2500)
  note('A2', 'Temps & pointages', (await text(p, 'main')).slice(0, 1200))
  await shot(p, 'a2-temps', true)
  await p.goto(BASE + '/company/workforce/requests', { waitUntil: 'networkidle' }); await p.waitForTimeout(2500)
  note('A2', 'Demandes', (await text(p, 'main')).slice(0, 700))
  await shot(p, 'a2-demandes', true)
  await p.goto(BASE + '/company/workforce/communications', { waitUntil: 'networkidle' }); await p.waitForTimeout(1500)
  const tab = p.getByRole('tab', { name: /Reporting/ }); if (await tab.count()) { await tab.first().click(); await p.waitForTimeout(2500) }
  note('A2', 'Reporting', (await text(p, 'main')).slice(0, 1500))
  await shot(p, 'a2-reporting', true)
  note('A2', 'API cockpit', JSON.stringify((await api(p, '/workforce/hr-cockpit')).body?.summary ?? null).slice(0, 600))
  await ctx.close()
}
save(`${OUT}/../p1-a-log.json`)
await b.close()
