// Global audit — weekly rest : 7 consecutive days Mon 28 Dec → Sun 3 Jan for Nina (no rest in the civil week). Clone only.
import { login, api, note, save, browser, sql } from './lib.mjs'
const m = await login('manager@leezr.test'), NINA = 1819, ids = []
for (const d of ['2026-12-28', '2026-12-29', '2026-12-30', '2026-12-31', '2027-01-01', '2027-01-02', '2027-01-03']) { const r = await api(m, 'POST', '/api/workforce/planning/shifts', { employee_id: NINA, date: d, start_at: `${d} 08:00:00`, end_at: `${d} 15:00:00`, timezone: 'Europe/Paris' }); ids.push(r.j?.id ?? `${d}:${r.s} ${(r.j?.message ?? '').slice(0, 90)}`) }
note('W1 création 7 jours consécutifs (dont 1er janvier)', ids)
const ok = ids.filter(x => typeof x === 'number')
const pv = await api(m, 'POST', '/api/workforce/planning/shifts/publish/preview', { shift_ids: ok })
note('W2 aperçu', { status: pv.j?.status, blocking: (pv.j?.blocking || []).length, unverif: (pv.j?.critical_unverifiable || []).length, ack: pv.j?.needs_acknowledgement, emp: JSON.stringify(pv.j?.employees ?? '').slice(0, 600) })
const r = await api(m, 'POST', '/api/workforce/planning/shifts/publish', { shift_ids: ok })
note('W3 publication API sans accusé', `${r.s} ${r.j?.code ?? ''} ${(r.j?.message ?? '').slice(0, 120)} → ${sql(`SELECT GROUP_CONCAT(DISTINCT status) FROM workforce_shifts WHERE id IN (${ok.join(',') || 0})`)}`)
save('planning2'); await browser.close()
