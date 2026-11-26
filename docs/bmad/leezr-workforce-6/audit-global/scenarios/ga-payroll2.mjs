// Global audit — C6 continued : validation WITH a note despite 54 excluded employees and unqualified overtime, export,
// reopen, history. Clone only.
import { login, api, note, save, browser, sql } from './lib.mjs'
const step = async (k, f) => { try { const v = await f(); if (v !== undefined) note(k, v) } catch (e) { note(k, `ERREUR ${e.message.split('\n')[0].slice(0, 220)}`) } }
const pay = await login('pay@leezr.test')
await step('N1 anomalies du run (niveaux)', async () => sql(`SELECT CONCAT('error=',(SELECT COUNT(*) FROM JSON_TABLE(anomalies,'$[*]' COLUMNS(sev VARCHAR(20) PATH '$.severity')) t WHERE sev='error'),' warning=',(SELECT COUNT(*) FROM JSON_TABLE(anomalies,'$[*]' COLUMNS(sev VARCHAR(20) PATH '$.severity')) t WHERE sev='warning'),' info=',(SELECT COUNT(*) FROM JSON_TABLE(anomalies,'$[*]' COLUMNS(sev VARCHAR(20) PATH '$.severity')) t WHERE sev='info')) FROM workforce_payroll_runs WHERE id=13`))
await step('N1b calcul brut→net', async () => { const r = await api(pay, 'POST', '/api/workforce/payroll/13/compute-calculations', {}); return `${r.s} ${(r.j?.message ?? r.j?.status ?? '').slice(0, 200)}` })
await step('N2 validation avec une simple note', async () => { const r = await api(pay, 'POST', '/api/workforce/payroll/13/validate', { validation_note: 'ok' }); return `${r.s} ${(r.j?.message ?? r.j?.status ?? r.j?.data?.status ?? '').slice(0, 300)}` })
await step('N3 export CSV', async () => { const r = await api(pay, 'POST', '/api/workforce/payroll/13/export', { format: 'csv' }); return `${r.s} ${(r.j?.message ?? r.j?.status ?? JSON.stringify(r.j)).slice(0, 300)}` })
await step('N4 réouverture contrôlée (motif)', async () => { const r = await api(pay, 'POST', '/api/workforce/payroll/13/reopen', { reason: 'Audit : correction' }); return `${r.s} ${(r.j?.message ?? r.j?.status ?? '').slice(0, 300)}` })
await step('N5 historique des décisions', async () => { const r = await api(pay, 'GET', '/api/workforce/payroll/13/history'); return JSON.stringify(r.j).slice(0, 700) })
await step('N6 export DSN possible ?', async () => { const r = await api(pay, 'GET', '/api/workforce/dsn'); return `${r.s} ${JSON.stringify(r.j).slice(0, 200)}` })
save('payroll2'); await browser.close()
