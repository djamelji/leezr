// Global audit — leave counters (C5) : the same balance read from every screen, closing preview of company 1 (hypothetical,
// blocked), monthly accrual idempotency (clone only : leave:accrue run twice for the same month), consumption.
import { login, api, note, save, browser, BASE, sql, art, shot } from './lib.mjs'
const step = async (k, f) => { try { const v = await f(); if (v !== undefined) note(k, v) } catch (e) { note(k, `ERREUR ${e.message.split('\n')[0].slice(0, 220)}`) } }
const o = await login('owner@leezr.test'), s = await login('salarie@leezr.test'), SAL = 1237, BOB = 3
const bal = (rows, e) => (rows || []).filter(r => r.employee_id === e).map(r => `${r.leave_type_code}: acq=${r.accrued} rés=${r.reserved} pris=${r.consumed} ajust=${r.adjusted} dispo=${r.available}`)
await step('L1 soldes de Bob (écran Soldes, API)', async () => { const r = await api(o, 'GET', '/api/workforce/leaves/balances?per_page=500'); return bal(r.j?.data ?? r.j, BOB) })
await step('L2 grand livre de Bob (somme des mouvements par type)', async () => sql(`SELECT GROUP_CONCAT(CONCAT(t.code,': ',x.s) SEPARATOR ' | ') FROM (SELECT leave_type_id, SUM(amount_hundredths) s FROM workforce_leave_ledger_entries WHERE employee_id=${BOB} GROUP BY leave_type_id) x JOIN workforce_leave_types t ON t.id=x.leave_type_id`))
await step('L2b colonnes du grand livre', async () => sql(`SELECT GROUP_CONCAT(COLUMN_NAME) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='workforce_leave_ledger_entries'`))
await step('L3 table des soldes (cache) de Bob', async () => sql(`SELECT GROUP_CONCAT(CONCAT(leave_type_id,': ',IFNULL(accrued_hundredths,'?'),'/',IFNULL(consumed_hundredths,'?'),'/',IFNULL(reserved_hundredths,'?')) SEPARATOR ' | ') FROM workforce_leave_balances WHERE employee_id=${BOB}`))
await step('L4 soldes vus par le salarié Sal (Mon activité)', async () => { const r = await api(s, 'GET', '/api/workforce/me/leaves'); return JSON.stringify(r.j?.balances ?? r.j?.data?.balances ?? Object.keys(r.j || {})).slice(0, 500) })
await step('L5 soldes de Sal vus par le propriétaire', async () => { const r = await api(o, 'GET', '/api/workforce/leaves/balances?per_page=500'); return bal(r.j?.data ?? r.j, SAL) })
await step('L6 aperçu de clôture société 1 (hypothétique ?)', async () => { const r = await api(o, 'GET', '/api/workforce/leaves/closing-preview'); return JSON.stringify(r.j).slice(0, 1200) })
await o.goto(BASE + '/company/workforce/leave/balances', { waitUntil: 'networkidle' }); await o.waitForTimeout(2500); await shot(o, 'c5-soldes')
await step('L7 écran Soldes : aperçu de clôture visible ? texte', async () => (await o.locator('main').innerText()).replace(/\s+/g, ' ').match(/(clôture|hypoth|perdrai|expir)[^.]{0,200}/gi)?.slice(0, 5))
await step('L8 acquisition mensuelle décembre 2026 — 1er passage (clone)', async () => art('leave:accrue', '--period=2026-12', '--company=1').trim().split('\n').slice(-3).join(' / ').slice(0, 300))
const before = sql(`SELECT COUNT(*) FROM workforce_leave_ledger_entries WHERE company_id=1`)
await step('L9 acquisition décembre — 2e passage (idempotence)', async () => { const out = art('leave:accrue', '--period=2026-12', '--company=1').trim().split('\n').slice(-2).join(' / '); return `${out.slice(0, 200)} ; écritures avant=${before} après=${sql(`SELECT COUNT(*) FROM workforce_leave_ledger_entries WHERE company_id=1`)}` })
await step('L10 acquisition anticipée d’un mois futur (mars 2027) acceptée ?', async () => { try { return art('leave:accrue', '--period=2027-03', '--company=1').trim().split('\n').slice(-2).join(' / ').slice(0, 300) } catch (e) { return `refus : ${String(e.stdout || e.message).slice(0, 200)}` } })
await step('L11 demande de CP par Sal 2 jours ouvrés (14–15 déc.) : estimation proposée', async () => { const r = await api(s, 'POST', '/api/workforce/me/leaves/deduction-preview', { leave_type_id: 1, date_from: '2026-12-19', date_to: '2026-12-21' }); return `${r.s} ${JSON.stringify(r.j).slice(0, 400)}` })
save('c5'); await browser.close()
