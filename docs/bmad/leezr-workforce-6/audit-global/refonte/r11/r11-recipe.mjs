// ADR-910 R1.1 — securing the pre-payroll, in a real browser AND through the API, on the MARKED clone leezr_audit_r911
// (fresh copy of leezr WITH the manual operations of 26/11, + r910 fixtures + r11-fixture.php, after `system:sync`).
// Part 1 — company 1, October 2026 (54 expected) : the exclusions of the R0 recipe are refused, the legitimate ones are
//          demonstrated (four eyes), the hours not valued are decided, a partial export leaves the period open.
// Part 2 — « Atelier Paie R11 » : a period completed legitimately (exclusion on evidence, hours decided), the export
//          consequences confirmed in the browser, hours carried to November.
import { login, api, shot, note, save, browser, BASE, sql, txt, pick } from '../../scenarios/lib.mjs'

const step = async (k, f) => { try { const v = await f(); if (v !== undefined) note(k, v) } catch (e) { note(k, `ERREUR ${e.message.split('\n')[0].slice(0, 220)}`) } }
const RUN = Number(sql("SELECT id FROM workforce_payroll_runs WHERE company_id=1 AND period_start='2026-10-01' ORDER BY id DESC LIMIT 1"))
const pop = async (ctx, run) => (await api(ctx, 'GET', `/api/workforce/payroll/${run}/population`)).j
const person = (p, name) => p.people.find(x => x.name.startsWith(name))
const goto = async (ctx, run) => { await ctx.goto(BASE + `/company/workforce/payroll/${run}`, { waitUntil: 'networkidle' }); await ctx.waitForTimeout(2200) }

const owner = await login('owner@leezr.test')
const pay = await login('pay@leezr.test')

// ── Part 1 : company 1 ──
await step('A1 population de départ : effectifs et causes réelles des manquants', async () => {
  const p = await pop(owner, RUN)
  const causes = {}
  for (const x of p.people.filter(x => x.state === 'missing')) causes[x.reasons[0]?.type] = (causes[x.reasons[0]?.type] || 0) + 1

  return { counts: p.counts, causes_des_manquants: causes, consequences: p.consequences }
})
await goto(owner, RUN); await shot(owner, 'a1-population-company1')

await step('A2 contournements API refusés (motifs de la recette R0, sans preuve)', async () => {
  const p = await pop(owner, RUN)
  const nadia = person(p, 'Nadia'), karim = person(p, 'Karim')
  const tries = [['no_activity', nadia, {}], ['left_before_period', nadia, {}], ['other', nadia, {}], ['unpaid_suspension', nadia, {}],
    ['other_payroll_circuit', nadia, {}], ['other_payroll_circuit', karim, { reference: 'Convention X' }]]
  const out = []
  for (const [reason, who, extra] of tries) {
    const r = await api(owner, 'POST', `/api/workforce/payroll/${RUN}/exclusions`, { employee_id: who.employee_id, reason, note: 'Tentative de contournement (recette)', ...extra })
    out.push(`${reason} ${who.name} → ${r.s} ${(r.j?.message || '').slice(0, 110)}`)
  }

  return out
})

await step('A3 interface : la boîte d’exclusion ne propose que des motifs vérifiables ; suspension sans preuve refusée', async () => {
  const p = await pop(owner, RUN)
  const nadia = person(p, 'Nadia')
  await owner.locator(`[data-test="pop-exclude-${nadia.employee_id}"]`).click(); await owner.waitForTimeout(600)
  await owner.locator('[data-test="pop-exclude-reason"] .v-field').first().click(); await owner.waitForTimeout(400)
  const options = await owner.locator('.v-overlay--active .v-list-item').allInnerTexts()
  await owner.locator('.v-overlay--active .v-list-item', { hasText: 'Suspension' }).first().click(); await owner.waitForTimeout(300)
  await owner.locator('[data-test="pop-exclude-note"] input').fill('Suspendue sans solde (affirmation sans preuve)')
  await shot(owner, 'a3-exclusion-dialog')
  const [r] = await Promise.all([owner.waitForResponse(x => /exclusions$/.test(x.url()), { timeout: 10000 }).catch(() => null), owner.locator('[data-test="pop-exclude-confirm"]').click()])
  await owner.waitForTimeout(800); await shot(owner, 'a3-exclusion-refused')
  const hint = await txt(owner, '.v-dialog .text-caption')
  await owner.keyboard.press('Escape')

  return { options, response: r?.status(), hint }
})

await step('A4 autre circuit de paie : refusé si Leezr enregistre du temps (Camille), sinon référence, attente, pas d’auto-approbation, approbation par la paie (Nadia)', async () => {
  let p = await pop(owner, RUN)
  const cam = person(p, 'Camille'), nad = person(p, 'Nadia')
  const camTry = await api(owner, 'POST', `/api/workforce/payroll/${RUN}/exclusions`, { employee_id: cam.employee_id, reason: 'other_payroll_circuit', note: 'Payée par la filiale', reference: 'Convention CL-2026' })
  await goto(owner, RUN)
  await owner.locator(`[data-test="pop-exclude-${nad.employee_id}"]`).click(); await owner.waitForTimeout(600)
  await pick(owner, '[data-test="pop-exclude-reason"]', 'Autre circuit')
  await owner.locator('[data-test="pop-exclude-reference"] input').fill('Avenant de détachement NB-2026-09')
  await owner.locator('[data-test="pop-exclude-note"] input').fill('Détachée chez la filiale, payée par elle')
  await shot(owner, 'a4-exclusion-other-circuit-dialog')
  const [r] = await Promise.all([owner.waitForResponse(x => /exclusions$/.test(x.url()), { timeout: 10000 }).catch(() => null), owner.locator('[data-test="pop-exclude-confirm"]').click()])
  await owner.waitForTimeout(900)
  p = await pop(owner, RUN)
  const afterPropose = person(p, 'Nadia')
  const validateNow = await api(pay, 'POST', `/api/workforce/payroll/${RUN}/validate`, {})
  const self = await api(owner, 'POST', `/api/workforce/payroll/${RUN}/exclusions/${nad.employee_id}/approve`)
  await goto(pay, RUN); await shot(pay, 'a4-exclusion-pending')
  const [a] = await Promise.all([pay.waitForResponse(x => /approve$/.test(x.url()), { timeout: 10000 }).catch(() => null), pay.locator(`[data-test="pop-approve-${nad.employee_id}"]`).click()])
  await pay.waitForTimeout(900); await shot(pay, 'a4-exclusion-approved')
  p = await pop(owner, RUN)
  const fin = person(p, 'Nadia')

  return { camille: `${camTry.s} ${(camTry.j?.message || '').slice(0, 140)}`, nadiaPropose: r?.status(), stateAfterPropose: afterPropose.state, problem: afterPropose.exclusion?.problem,
    validateWhilePending: validateNow.s, selfApproval: `${self.s} ${(self.j?.message || '').slice(0, 90)}`, approveByPay: a?.status(), final: fin.state, evidence: fin.exclusion?.evidence }
})
await step('A5 heures non valorisées de Karim : quantité, variables manquantes, décision dans l’interface (paie)', async () => {
  let p = await pop(pay, RUN)
  const k = person(p, 'Karim')
  const before = { state: k.state, minutes: k.hours_not_valued?.minutes, missing_variables: k.reasons?.[0]?.missing_variables, amount: k.amount_status }
  await goto(pay, RUN)
  await pay.locator(`[data-test="pop-hours-decide-${k.employee_id}"]`).click(); await pay.waitForTimeout(600)
  await pay.locator('.v-dialog .v-radio', { hasText: 'Transmettre' }).first().click()
  await pay.locator('[data-test="pop-hours-note"] input').fill('25 h transmises au cabinet de paie, à valoriser selon la convention')
  await shot(pay, 'a5-hours-dialog')
  await Promise.all([pay.waitForResponse(x => /hours-decisions$/.test(x.url()), { timeout: 10000 }).catch(() => null), pay.locator('[data-test="pop-hours-confirm"]').click()])
  await pay.waitForTimeout(900); await shot(pay, 'a5-hours-decided')
  p = await pop(pay, RUN)
  const after = person(p, 'Karim')

  return { before, after: { state: after.state, amount: after.amount_status, decision: after.hours_not_valued?.decision?.decision } }
})

await step('A6 validation toujours refusée : la période reste incomplète', async () => {
  const v = await api(pay, 'POST', `/api/workforce/payroll/${RUN}/validate`, { validation_note: 'ok' })

  return `${v.s} ${(v.j?.message || '').slice(0, 260)}`
})

await step('A7 export partiel depuis l’écran : lignes calculées seulement, période ouverte', async () => {
  await goto(pay, RUN)
  const label = await txt(pay, '[data-test="pop-partial"]')
  const dl = pay.waitForEvent('download', { timeout: 15000 }).catch(() => null)
  await pay.locator('[data-test="pop-partial"]').click()
  const d = await dl
  await pay.waitForTimeout(900); await shot(pay, 'a7-partial-export')

  return { button: label, file: d?.suggestedFilename(), status: sql(`SELECT status FROM workforce_payroll_runs WHERE id=${RUN}`),
    recorded: sql(`SELECT JSON_EXTRACT(metadata,'$.partial_exports[0].covers') FROM workforce_payroll_runs WHERE id=${RUN}`) + ' / ' + sql(`SELECT JSON_EXTRACT(metadata,'$.partial_exports[0].expected') FROM workforce_payroll_runs WHERE id=${RUN}`) }
})

// ── Part 2 : a period completed legitimately ──
const r11 = await login('r11-owner@leezr.invalid')
const R11 = (await api(r11, 'POST', '/api/workforce/payroll', { period_start: '2026-10-01', period_end: '2026-10-31' })).j?.id
await step('B1 Atelier R11 : calcul d’octobre (feuilles hebdomadaires, une semaine à cheval)', async () => {
  const c = await api(r11, 'POST', `/api/workforce/payroll/${R11}/compute`, {})
  const p = await pop(r11, R11)

  return { compute: c.s, counts: p.counts, people: p.people.map(x => `${x.name} ${x.state}${x.hours_not_valued ? ` (${x.hours_not_valued.minutes} min non valorisées)` : ''}`) }
})
await step('B2 Gamma exclue dans l’interface : suspension sans rémunération vérifiée sur son absence approuvée', async () => {
  const p = await pop(r11, R11)
  const g = person(p, 'Gamma')
  await goto(r11, R11)
  await r11.locator(`[data-test="pop-exclude-${g.employee_id}"]`).click(); await r11.waitForTimeout(600)
  await pick(r11, '[data-test="pop-exclude-reason"]', 'Suspension')
  await r11.locator('[data-test="pop-exclude-note"] input').fill('Congé sabbatique de septembre à novembre')
  await Promise.all([r11.waitForResponse(x => /exclusions$/.test(x.url()), { timeout: 10000 }).catch(() => null), r11.locator('[data-test="pop-exclude-confirm"]').click()])
  await r11.waitForTimeout(900); await shot(r11, 'b2-exclusion-on-evidence')
  const x = person(await pop(r11, R11), 'Gamma')

  return { state: x.state, evidence: x.exclusion?.evidence }
})
await step('B3 heures de Beta reportées dans l’interface', async () => {
  const b = person(await pop(r11, R11), 'Beta')
  await r11.locator(`[data-test="pop-hours-decide-${b.employee_id}"]`).click(); await r11.waitForTimeout(600)
  await r11.locator('.v-dialog .v-radio', { hasText: 'Reporter' }).first().click()
  await r11.locator('[data-test="pop-hours-note"] input').fill('À qualifier avec la relecture des règles (D-1)')
  await Promise.all([r11.waitForResponse(x => /hours-decisions$/.test(x.url()), { timeout: 10000 }).catch(() => null), r11.locator('[data-test="pop-hours-confirm"]').click()])
  await r11.waitForTimeout(900)
  const p = await pop(r11, R11)

  return { complete: p.complete, counts: p.counts, consequences: p.consequences }
})
await step('B4 brut→net puis validation dans l’interface (sans note)', async () => {
  await api(r11, 'POST', `/api/workforce/payroll/${R11}/compute-calculations`, {})
  await goto(r11, R11)
  await r11.locator('[data-test="pr-validate-open"]').click(); await r11.waitForTimeout(500)
  await Promise.all([r11.waitForResponse(x => /validate$/.test(x.url()), { timeout: 10000 }).catch(() => null), r11.locator('[data-test="pr-validate-confirm"]').click()])
  await r11.waitForTimeout(1200)

  return sql(`SELECT status FROM workforce_payroll_runs WHERE id=${R11}`)
})
await step('B5 export sans confirmer les conséquences : refusé par le serveur', async () => {
  const x = await api(r11, 'POST', `/api/workforce/payroll/${R11}/export`, { export_format: 'json' })

  return `${x.s} ${(x.j?.message || '').slice(0, 200)}`
})
await step('B6 export dans l’interface : conséquences affichées, confirmées, puis exporté', async () => {
  await goto(r11, R11)
  await r11.locator('[data-test="pr-export"]').click(); await r11.waitForTimeout(700)
  const dialog = await txt(r11, '[data-test="pr-export-consequences"]')
  await shot(r11, 'b6-export-consequences')
  await Promise.all([r11.waitForResponse(x => /export$/.test(x.url()), { timeout: 10000 }).catch(() => null), r11.locator('[data-test="pr-export-confirm"]').click()])
  await r11.waitForTimeout(1200); await shot(r11, 'b6-exported')

  return { dialog, status: sql(`SELECT status FROM workforce_payroll_runs WHERE id=${R11}`),
    snapshot: sql(`SELECT CONCAT('lignes=',JSON_LENGTH(JSON_EXTRACT(exported_snapshot,'$.lines')),' exclus=',JSON_EXTRACT(exported_snapshot,'$.population.excluded'),' beta=',JSON_EXTRACT(exported_snapshot,'$.lines')) FROM workforce_payroll_runs WHERE id=${R11}`) }
})
await step('B7 novembre : les heures reportées de Beta reviennent, toujours dues, à qualifier', async () => {
  const n = (await api(r11, 'POST', '/api/workforce/payroll', { period_start: '2026-11-01', period_end: '2026-11-30' })).j?.id
  await api(r11, 'POST', `/api/workforce/payroll/${n}/compute`, {})
  const b = person(await pop(r11, n), 'Beta')

  return { state: b.state, reasons: b.reasons.map(r => `${r.type}: ${r.message}`.slice(0, 160)) }
})

save('r11-recipe')
await browser.close()
