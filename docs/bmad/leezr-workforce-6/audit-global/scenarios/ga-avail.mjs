// Global audit — availability of Sal on 7 Dec (absence 10:00–10:15 Paris, shift 08:30–17:00 Paris) with the two formats the
// screens send : naive local (Posts view) and ISO with offset (calendar reassign). Clone only, read only.
import { login, api, note, save, browser } from './lib.mjs'
const m = await login('manager@leezr.test')
const out = {}
for (const [k, a, b] of [['naïf 10:00–10:15 (vue Postes)', '2026-12-07T10:00:00', '2026-12-07T10:15:00'], ['naïf 11:00–12:00', '2026-12-07T11:00:00', '2026-12-07T12:00:00'], ['offset 10:00–10:15 (calendrier)', '2026-12-07T10:00:00%2B01:00', '2026-12-07T10:15:00%2B01:00'], ['offset 11:00–12:00', '2026-12-07T11:00:00%2B01:00', '2026-12-07T12:00:00%2B01:00'], ['naïf 18:00–19:00 (absence hors créneau)', '2026-12-07T18:00:00', '2026-12-07T19:00:00'], ['ISO Z 18:00–19:00 Paris (calendrier toISOString)', '2026-12-07T17:00:00.000Z', '2026-12-07T18:00:00.000Z'], ['ISO Z 19:00–20:00 Paris (après l’absence)', '2026-12-07T18:00:00.000Z', '2026-12-07T19:00:00.000Z']]) {
  const r = await api(m, 'GET', `/api/workforce/planning/shifts/availability?start=${a}&end=${b}`); const x = r.j?.data || r.j || []
  out[k] = (Array.isArray(x) ? x : []).find(e => e.employee_id === 1237)?.availability ?? `${r.s} non listé`
}
note('V disponibilité de Sal le 7/12', out); save('avail'); await browser.close()
