// P1-E/F — « Copier la semaine » made explicit (E) ; night / Sunday / public-holiday hours in the timesheet, the
// reporting and the export (F). Marked clone + recipe clock only.
import { note, setClock, session, text, shot, api, sql, artisan, b, save, OUT, BASE } from './p1-lib.mjs'

setClock('2026-11-26T16:40:00Z')
if (!process.env.ONLY_F) {
// ── E. copy last week into this week (partial : existing shifts are never overwritten)
{
  const { p, ctx } = await session('owner@leezr.test', { at: '2026-11-26 16:40:00' })
  await p.goto(BASE + '/company/workforce/planning', { waitUntil: 'networkidle' }); await p.waitForTimeout(2000)
  await p.locator('[data-test="plan-view-planning"]').click(); await p.waitForTimeout(1500)
  await p.locator('[data-test="grid-more"]').click(); await p.locator('[data-test="copy-week"]').click(); await p.waitForTimeout(600)
  await p.locator('[data-test="copy-week-preview"]').click(); await p.waitForTimeout(2500)
  note('E', 'portée', await text(p, '[data-test="copy-week-scope"]'))
  note('E', 'motifs', await text(p, '[data-test="copy-week-blocked-reasons"]'))
  note('E', 'dépassement', (await text(p, '[data-test="copy-week-overstaffing"]')).slice(0, 300))
  note('E', 'bouton', await text(p, '[data-test="copy-week-confirm"]'))
  await shot(p, 'e1-copie-apercu')
  const reason = p.locator('[data-test="copy-week-reason"] textarea')
  if (await reason.count()) await reason.fill('Renfort de fin de mois')
  const before = sql("select count(*) from workforce_shifts where company_id=1 and date between '2026-11-22' and '2026-11-28' and status='draft'")
  const [r] = await Promise.all([p.waitForResponse(x => /copy-week\/apply$/.test(x.url()), { timeout: 20000 }).catch(() => null), p.locator('[data-test="copy-week-confirm"]').click()])
  await p.waitForTimeout(2000)
  note('E', 'application', r ? [r.status(), (await r.json().catch(() => ({}))).created_count] : 'aucune')
  note('E', 'résultat affiché', await text(p, '[data-test="copy-week-result"]'))
  note('E', 'brouillons de la semaine avant / après', [before, sql("select count(*) from workforce_shifts where company_id=1 and date between '2026-11-22' and '2026-11-28' and status='draft'")])
  note('E', 'publiés de la semaine (inchangés)', sql("select count(*) from workforce_shifts where company_id=1 and date between '2026-11-22' and '2026-11-28' and status='published'"))
  await shot(p, 'e2-copie-resultat')
  await ctx.close()
}
}
// ── F. premium hours : the timesheet of 9–22 November for Recette B3
note('F', 'fixture', artisan('e2e:php docs/bmad/leezr-workforce-6/p1/scenarios/p1-fixture-premium.php'))
{
  let { p, ctx } = await session('owner@leezr.test', { at: '2026-11-26 16:40:00' })
  const sheet = async (label, from, to) => {
    const g = await api(p, '/workforce/timesheets', 'POST', { employee_id: 1233, period_start: from, period_end: to })
    const id = g.body?.id || g.body?.period?.id
    note('F', `${label} génération / soumission / approbation`, [g.status, (await api(p, `/workforce/timesheets/${id}/submit`, 'POST', {})).status, (await api(p, `/workforce/timesheets/${id}/approve`, 'POST', { approval_note: 'ok' })).status])
    note('F', `${label} lignes (nuit / dimanche / férié / plage)`, sql("select date_format(date,'%Y-%m-%d'), worked_minutes, json_extract(metadata,'$.night_minutes'), json_extract(metadata,'$.sunday_minutes'), json_extract(metadata,'$.holiday_minutes'), json_unquote(json_extract(metadata,'$.holiday_name')), json_unquote(json_extract(metadata,'$.night_window')) from workforce_timesheet_lines where timesheet_period_id=" + id + ' and worked_minutes>0'))
    await p.goto(BASE + `/company/workforce/time/${id}`, { waitUntil: 'networkidle' }); await p.waitForTimeout(2500)
    note('F', `${label} feuille : totaux`, (await text(p, 'main')).match(/Nuit (?:plage[^A-Z]{0,20}|\d+h\d+)|Dimanche \d+h\d+|Jours fériés \d+h\d+/g))
    for (const d of [from, to, '2026-11-11', '2026-11-22', '2026-11-23']) { const v = await text(p, `[data-test="ts-premium-${d}"]`); if (v && v !== '—') note('F', `${label} ligne ${d}`, v) }
    await shot(p, `f-${label}-feuille`, true)
  }
  // 1. before any night window : holiday measured, night said « not defined »
  await sheet('f1', '2026-11-09', '2026-11-15')
  // 2. the owner defines the night window in Réglages › Temps de travail & pauses (21:00–06:00, the company's choice)
  await p.goto(BASE + '/company/workforce/settings/worktime', { waitUntil: 'networkidle' }); await p.waitForTimeout(2500)
  await p.locator('[data-test="wt-section-hours"]').click(); await p.waitForTimeout(800)
  const ns = p.locator('[data-test="wt-field-night_work_start"] input'), ne = p.locator('[data-test="wt-field-night_work_end"] input')
  note('F', 'champs plage de nuit', [await ns.count(), await ne.count()])
  if (await ns.count()) {
    await ns.scrollIntoViewIfNeeded(); await ns.fill('21:00'); await ne.fill('06:00')
    await shot(p, 'f2-reglage-nuit')
    const [r] = await Promise.all([p.waitForResponse(x => ['PUT', 'POST'].includes(x.request().method()) && /working-time|worktime|work-time/.test(x.url()), { timeout: 15000 }).catch(() => null), p.locator('[data-test="wt-save"]').click()])
    note('F', 'enregistrement plage de nuit', r ? r.status() : 'aucune requête')
  }
  // 3. the next week : night and Sunday hours measured
  await sheet('f3', '2026-11-16', '2026-11-22')
  // 4. after the window's effective date (26/11) : Friday 27 night, 21:00 → 02:00
  note('F', 'horloge 29/11', setClock('2026-11-29T08:00:00Z'))
  await ctx.close(); ({ p, ctx } = await session('owner@leezr.test', { at: '2026-11-29 08:00:00' })) // 3 days later : a new session
  await sheet('f4', '2026-11-27', '2026-11-28')
  await p.goto(BASE + '/company/workforce/communications', { waitUntil: 'networkidle' }); await p.waitForTimeout(1500)
  const tab = p.getByRole('tab', { name: /Reporting/ }); if (await tab.count()) { await tab.first().click(); await p.waitForTimeout(2500) }
  const rep = await text(p, 'main')
  note('F', 'reporting', ['Heures de nuit', 'Heures du dimanche', 'Heures de jours fériés'].map(k => { const i = rep.indexOf(k); return i < 0 ? null : rep.slice(i, i + 80) }))
  await shot(p, 'f4-reporting', true)
  // the time export, through its dialog (Temps & pointages › Exporter) : custom period, « daily » dataset, preview
  await p.goto(BASE + '/company/workforce/time', { waitUntil: 'networkidle' }); await p.waitForTimeout(2000)
  await p.locator('[data-test="time-export-open"]').first().click(); await p.waitForTimeout(1000)
  await p.locator('[data-test="time-export-range"]').click(); await p.locator('.v-overlay--active .v-list-item').filter({ hasText: /personnalisée/i }).click()
  await p.locator('[data-test="time-export-from"] input').fill('2026-11-09'); await p.locator('[data-test="time-export-to"] input').fill('2026-11-28')
  const daily = p.locator('[data-test="time-export-dataset-daily"] input')
  if (!(await daily.isChecked())) await daily.check()
  for (const other of ['entries', 'breaks', 'planning', 'leaves']) { const c = p.locator(`[data-test="time-export-dataset-${other}"] input`); if (await c.count() && await c.isChecked()) await c.uncheck() }
  const [pv] = await Promise.all([p.waitForResponse(x => /exports\/time\/preview/.test(x.url()), { timeout: 20000 }).catch(() => null), p.locator('[data-test="time-export-preview"]').click()])
  await p.waitForTimeout(1500)
  const body = pv ? await pv.json().catch(() => null) : null
  const d = body?.datasets?.daily
  const cols = d?.columns || []
  const at = c => cols.indexOf(c)
  note('F', 'export journalier (dialogue)', [pv?.status(), cols.slice(at('night_minutes'), at('holiday') + 1),
    (d?.rows || []).filter(r => ['2026-11-11', '2026-11-22', '2026-11-27', '2026-11-28'].includes(r[0]) && String(r[1]).length).map(r => [r[0], ...r.slice(at('night_minutes'), at('holiday') + 1)])])
  note('F', 'aperçu affiché', (await text(p, '[data-test="time-export-preview-daily"]')).slice(0, 400))
  // the CSV itself (same filters as the dialog) : the lines of the four days, night / Sunday / holiday columns
  const csv = await p.evaluate(async () => {
    const r = await fetch('/api/workforce/exports/time/download?dataset=daily&from=2026-11-09&to=2026-11-28&employee_ids[]=1233', { credentials: 'include', headers: { 'X-Company-Id': '1' } })
    return { status: r.status, text: await r.text() }
  })
  const lines = csv.text.replace(/^\uFEFF/, '').split(/\r?\n/)
  const cells = l => l.split(';').map(x => x.replace(/^"|"$/g, ''))
  const head = cells(lines[0])
  const col = (label, key) => (head.indexOf(label) >= 0 ? head.indexOf(label) : head.indexOf(key))
  const idx = [col('Heures de nuit (min)', 'night_minutes'), col('Heures du dimanche (min)', 'sunday_minutes'), col('Heures jour férié (min)', 'holiday_minutes'), col('Jour férié', 'holiday')]
  note('F', 'CSV en-têtes ajoutés', idx.map(i => head[i]))
  const pick = l => { const c = cells(l); return [c[0], ...idx.map(i => c[i])] }
  note('F', 'CSV journalier', [csv.status, lines.filter(l => /^2026-11-(11|22|27|28)/.test(l)).map(pick)])
  await shot(p, 'f5-export-apercu')
  await ctx.close()
}
save(`${OUT}/../p1-ef-log.json`)
await b.close()
