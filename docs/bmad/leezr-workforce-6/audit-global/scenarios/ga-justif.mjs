// Global audit — supporting documents, end to end, on the clone (simulated antivirus of the recipe server : EICAR →
// infected). Absence ids come from ga-absences (env SICK, AT, P2). Time passing is SIMULATED on the clone only by moving
// a due date into the past (documented), then the isolated command is run — never the global scheduler.
import { login, api, shot, note, save, browser, BASE, setDate, txt, sql, art } from './lib.mjs'

const { SICK, AT, PDF, EICAR } = process.env
const SAL = 1237
const step = async (k, f) => { try { const v = await f(); if (v !== undefined) note(k, v) } catch (e) { note(k, `ERREUR ${e.message.split('\n')[0].slice(0, 160)}`) } }
const file = async (p, id) => { const r = await api(p, 'GET', `/api/workforce/absences/${id}`); return { s: r.s, just: r.j?.file?.justification, auth: r.j?.file?.authorization, docs: (r.j?.documents || []).map(d => `${d.id}:${d.kind}/${d.review_status}/${d.name ? 'nom visible' : 'nom masqué'}`), events: (r.j?.events || []).map(e => e.event), rights: r.j?.rights } }

// ── 1. the employee, on mobile : Mes absences → the file → EICAR then a real document ──
const s = await login('salarie@leezr.test', { mobile: true })
await s.goto(BASE + '/company/workforce/me', { waitUntil: 'networkidle' }); await s.waitForTimeout(2000)
await s.locator('[data-test="my-absences"]').scrollIntoViewIfNeeded().catch(() => {}); await shot(s, 'jus-1-mes-absences-mobile')
await step('J1 « Mes absences » (attendus, lignes)', async () => { const r = await api(s, 'GET', '/api/workforce/me/absences'); return { s: r.s, expected: r.j?.expected, rows: (r.j?.absences || []).slice(0, 8).map(a => `${a.id} ${a.type} ${a.date_from} ${a.start_time ?? ''} ${a.justification}`) } })
async function send(path, label) {
  await s.goto(BASE + '/company/workforce/me', { waitUntil: 'networkidle' }); await s.waitForTimeout(1500)
  const open = s.locator(`[data-test="my-absence-open-${SICK}"]`)
  if (!(await open.isVisible().catch(() => false))) return 'bouton d’ouverture introuvable'
  await open.click(); await s.waitForTimeout(1500)
  const input = s.locator('[data-test="absence-file-input"] input[type="file"]')
  if (!(await input.count())) { await shot(s, `jus-${label}-pas-de-champ`); return 'pas de champ fichier dans le dossier' }
  await input.setInputFiles(path)
  const [r] = await Promise.all([s.waitForResponse(x => /\/documents$/.test(x.url()), { timeout: 15000 }).catch(() => null), s.locator('[data-test="absence-file-send"]').click()])
  await s.waitForTimeout(900); await shot(s, `jus-${label}`)
  const j = r ? await r.json().catch(() => ({})) : {}
  const out = { s: r?.status() ?? 'aucune requête', msg: j.message, just: j.file?.file?.justification, toast: await txt(s, '.v-snackbar') }
  await s.keyboard.press('Escape').catch(() => {})
  return out
}
await step('J2 EICAR envoyé par le salarié (doit être refusé et rien conservé)', () => send(EICAR, '2-eicar'))
await step('J2b quarantaine vidée / aucun document conservé', async () => sql(`SELECT COUNT(*) FROM workforce_absence_documents WHERE leave_request_id=${SICK}`))
await step('J3 document valide envoyé', () => send(PDF, '3-valide'))
const docId = () => sql(`SELECT MAX(id) FROM workforce_absence_documents WHERE leave_request_id=${SICK}`)

// ── 2. who can read the CONTENT (health) ──
const m = await login('manager@leezr.test'), rh = await login('rh-nopay@leezr.test'), o = await login('owner@leezr.test'), ops = await login('ops@leezr.test'), pay = await login('pay@leezr.test')
const resto = await login('cu-resto@leezr.invalid'), bob = await login('bob@leezr.test')
await step('J4 lecture du contenu par rôle (statut HTTP)', async () => { const d = docId(); const out = {}; for (const [k, p] of Object.entries({ manager: m, rh, owner: o, ops, pay, autre_société: resto, collègue_bob: bob, salarié: s })) { const r = await p.evaluate(async u => { const g = n => decodeURIComponent((document.cookie.match(new RegExp(n + '=([^;]+)')) || [])[1] || ''); const x = await fetch(u, { credentials: 'include', headers: { 'X-Company-Id': g('currentCompanyId').replace(/"/g, ''), Accept: 'application/json' } }); return `${x.status} ${x.headers.get('content-type')}` }, `/api/workforce/absences/${SICK}/documents/${d}`); out[k] = r } return out })
await step('J5 dossier vu par le manager (noms de fichiers, droits)', () => file(m, SICK))
await step('J5b dossier vu par la paie et l’exploitation', async () => ({ pay: (await file(pay, SICK)).s, ops: (await file(ops, SICK)).s }))

// ── 3. HR refuses (UI drawer), the employee sends a replacement, HR accepts ──
await rh.goto(BASE + '/company/workforce/leave', { waitUntil: 'networkidle' }); await rh.waitForTimeout(1500); await shot(rh, 'jus-4-rh-demandes')
await step('J6 la RH trouve-t-elle les justificatifs à examiner depuis l’écran Absences ?', async () => { const t = await rh.locator('main').innerText(); return { mentionJustificatif: /justificatif/i.test(t), mentionAExaminer: /à examiner|à vérifier|transmis/i.test(t), filtres: (await rh.locator('.v-select, .v-btn-toggle, .v-chip').allInnerTexts()).slice(0, 12) } })
await step('J7 refus du document par la RH (motif)', async () => { const r = await api(rh, 'POST', `/api/workforce/absences/${SICK}/documents/${docId()}/review`, { accept: false, reason: 'Document illisible' }); return `${r.s} ${r.j?.file?.justification ?? r.j?.message ?? ''}` })
await step('J8 le salarié voit le refus et son motif', async () => { const r = await api(s, 'GET', `/api/workforce/absences/${SICK}`); return { just: r.j?.file?.justification, docs: (r.j?.documents || []).map(d => `${d.review_status}:${d.review_reason ?? ''}`) } })
await step('J9 nouvelle transmission', () => send(PDF, '5-remplacement'))
await step('J10 acceptation par la RH', async () => { const r = await api(rh, 'POST', `/api/workforce/absences/${SICK}/documents/${docId()}/review`, { accept: true }); return `${r.s} ${r.j?.file?.justification ?? r.j?.message ?? ''}` })
await step('J10b le manager peut-il accepter un justificatif ?', async () => { const r = await api(m, 'POST', `/api/workforce/absences/${SICK}/documents/${docId()}/review`, { accept: true }); return `${r.s}` })

// ── 4. deadline : simulated passage of time on the clone, isolated command ──
await step('J11 échéance de l’AT avant', async () => sql(`SELECT CONCAT(justification_status,' due=',IFNULL(justification_due_at,'∅')) FROM workforce_leave_requests WHERE id=${AT}`))
sql(`UPDATE workforce_leave_requests SET justification_due_at = NOW() - INTERVAL 2 HOUR WHERE id=${AT}`) // clone only : the deadline is in the past
await step('J12 commande isolée en simulation', async () => art('workforce:absence-justifications').trim().split('\n').slice(-4).join(' / '))
await step('J13 commande isolée --apply (clone marqué)', async () => { try { return art('workforce:absence-justifications', '--apply').trim().split('\n').slice(-4).join(' / ') } catch (e) { return `refus/erreur : ${String(e.stdout || e.message).slice(0, 200)}` } })
await step('J14 état de l’AT après échéance', async () => sql(`SELECT CONCAT(justification_status,' late_at=',IFNULL(justification_late_at,'∅'), ' auth=', authorization_status) FROM workforce_leave_requests WHERE id=${AT}`))
await step('J15 notifications (sujet) reçues pour l’AT — aucune mention de santé attendue', async () => sql(`SELECT GROUP_CONCAT(CONCAT(notifiable_id,':',LEFT(JSON_UNQUOTE(JSON_EXTRACT(data,'$.title')),70)) SEPARATOR ' | ') FROM notifications WHERE created_at > NOW() - INTERVAL 30 MINUTE`).slice(0, 900))

// ── 5. complement request (manager), extension (employee), history ──
await step('J16 demande de complément par le manager sur la maladie', async () => { const r = await api(m, 'POST', `/api/workforce/absences/${SICK}/request-document`, { reason: 'Merci de fournir le volet employeur', delay_hours: 72 }); return `${r.s} ${r.j?.file?.justification ?? r.j?.message ?? ''}` })
await step('J17 prolongation par le salarié jusqu’au 10/12 (alors que 9–11 est déjà un AT)', async () => { const r = await api(s, 'POST', `/api/workforce/absences/${SICK}/extend`, { date_to: '2026-12-10', reason: 'Prolongation prescrite' }); return `${r.s} ${r.j?.message ?? JSON.stringify(r.j?.extension ?? {}).slice(0, 160)}` })
await step('J18 historique du dossier vu par la RH', async () => (await file(rh, SICK)).events)
await step('J19 historique vu par le salarié', async () => (await file(s, SICK)).events)
await step('J20 audit société (journal) des actions de justificatif', async () => sql(`SELECT GROUP_CONCAT(DISTINCT action) FROM company_audit_logs WHERE company_id=1 AND created_at > NOW() - INTERVAL 40 MINUTE`).slice(0, 600))
save('justif')
await browser.close()
