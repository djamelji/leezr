// C3.1 (ADR-907) — browser recipe on a MARKED clone (127.0.0.1:8842), real clicks, cross effects checked.
//   PWFILE=… OUT=… IDS='{…}' node c31-recipe.mjs <before|owner|manager|employee|final>
import { createRequire } from 'node:module'
import fs from 'node:fs'
const require = createRequire((process.env.LEEZR_ROOT || process.cwd()) + '/package.json')
const { chromium } = require('playwright')
const BASE = 'http://127.0.0.1:8842'
const PW = fs.readFileSync(process.env.PWFILE, 'utf8').trim()
const { OUT } = process.env
const IDS = JSON.parse(process.env.IDS || '{}')
const LOG = []
const errors = []
const note = (k, v) => { LOG.push({ k, v }); console.log(`[${k}] ${typeof v === 'string' ? v : JSON.stringify(v)}`) }
const b = await chromium.launch({ channel: 'chrome', headless: true })
async function login(email, { mobile = false } = {}) {
  const ctx = await b.newContext({ locale: 'fr-FR', timezoneId: 'Europe/Paris', viewport: mobile ? { width: 390, height: 844 } : { width: 1440, height: 1000 }, ...(mobile ? { isMobile: true, hasTouch: true } : {}) })
  const p = await ctx.newPage()
  p.on('pageerror', e => errors.push(`js ${email} ${e.message}`))
  p.on('response', r => { const u = r.url(); if (u.includes('/api/') && r.status() >= 500) errors.push(`${r.status()} ${new URL(u).pathname}`) })
  await p.goto(BASE + '/login', { waitUntil: 'networkidle' })
  await p.fill('input[type="email"]', email); await p.fill('input[type="password"]', PW); await p.keyboard.press('Enter')
  await p.waitForURL(u => !u.pathname.endsWith('/login'), { timeout: 20000 }); await p.waitForTimeout(1200)

  return p
}
const txt = async (p, sel) => (await p.locator(sel).first().innerText().catch(() => '')).replace(/\s+/g, ' ')
const shot = (p, n) => p.screenshot({ path: `${OUT}/${n}.jpg`, type: 'jpeg', quality: 60 })
const drawer = '[data-test="workday-drawer"]'
const api = (p, url, method = 'GET', body) => p.evaluate(async ([u, m, bd]) => {
  const x = document.cookie.split('; ').find(c => c.startsWith('XSRF-TOKEN='))?.split('=')[1]
  const cid = document.cookie.split('; ').find(c => c.startsWith('currentCompanyId='))?.split('=')[1]
  const r = await fetch('/api' + u, { method: m, credentials: 'include', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-Locale': 'fr', ...(cid ? { 'X-Company-Id': decodeURIComponent(cid) } : {}), ...(x ? { 'X-XSRF-TOKEN': decodeURIComponent(x) } : {}) }, body: bd ? JSON.stringify(bd) : undefined })
  return { status: r.status, body: await r.json().catch(() => null) }
}, [url, method, body])
async function openDay(p, emp, date) {
  await p.goto(`${BASE}/company/workforce/planning?date=${date}`, { waitUntil: 'networkidle' }); await p.waitForTimeout(1500)
  const cell = p.locator(`[data-emp="${emp}"][data-date="${date}"]`).first()
  await cell.scrollIntoViewIfNeeded()
  await cell.locator('[data-test="shift-menu"]').first().click()
  await p.locator('[data-test="open-workday"]').click()
  await p.locator(`${drawer} [data-test="workday-totals"]`).waitFor({ timeout: 15000 }); await p.waitForTimeout(600)
}
async function pick(p, field, option) {
  await p.locator(field).first().click(); await p.waitForTimeout(300)
  await p.getByRole('option', { name: option }).first().click(); await p.waitForTimeout(300)
}

const phase = process.argv[2]
if (phase === 'before' || phase === 'final') {
  const p = await login('owner@leezr.test')
  await p.goto(`${BASE}/company/workforce/cockpit`, { waitUntil: 'networkidle' }); await p.waitForTimeout(2000)
  note(`${phase} Vue RH alerte détection`, (await p.locator('[data-test="presence-detection-health"]').count()) ? await txt(p, '[data-test="presence-detection-health"]') : 'aucune alerte (détection active)')
  note(`${phase} santé API`, (await api(p, '/workforce/planning/presence-detection/health')).body)
  await shot(p, `${phase === 'before' ? '01' : '20'}-vue-rh-detection-${phase}`)
}
if (phase === 'owner') {
  const p = await login('owner@leezr.test')
  // 1 announced absence, then the replacement : no overstaffing prompt for a holder replaced on his need
  await openDay(p, IDS.bruno, '2026-11-26')
  await p.locator(`${drawer} [data-test="workday-declare-absence"]`).click(); await p.waitForTimeout(400)
  await pick(p, `${drawer} [data-test="workday-absence-type"]`, 'Maladie')
  await p.locator(`${drawer} [data-test="workday-reason"] textarea`).first().fill('A appelé à 7 h, fièvre (recette C3.1)')
  await p.locator(`${drawer} [data-test="workday-submit"]`).click(); await p.waitForTimeout(1800)
  note('1 absence annoncée', await txt(p, `${drawer} [data-test="workday-totals"]`)); await shot(p, '02-absence-annoncee')
  const cov0 = (await api(p, '/workforce/planning/coverage/summary?from=2026-11-26&to=2026-11-26')).body
  await p.locator(`${drawer} [data-test="workday-replace"]`).click(); await p.waitForTimeout(2500)
  const nadia = p.locator('[data-test="replacement-candidate"]:visible', { hasText: 'Nadia Remplaçante' }).first()
  await nadia.waitFor({ timeout: 20000 }); await nadia.evaluate(el => el.scrollIntoView({ block: 'center' })); await p.waitForTimeout(300); await nadia.click()
  await shot(p, '03-remplacement-choix')
  await p.locator('[data-test="confirm-replacement"]:visible').first().click(); await p.waitForTimeout(2500)
  note('2 confirmation de sureffectif demandée ?', await p.getByRole('button', { name: /Confirmer malgré le dépassement/ }).count())
  await openDay(p, IDS.bruno, '2026-11-26')
  note('2 Bruno remplacé', await txt(p, drawer)); await shot(p, '04-bruno-remplace')
  const cov1 = (await api(p, '/workforce/planning/coverage/summary?from=2026-11-26&to=2026-11-26')).body
  note('2 couverture jeudi 26 (avant → après remplacement)', { avant: cov0?.daily?.['2026-11-26'] ?? cov0, apres: cov1?.daily?.['2026-11-26'] ?? cov1 })
  await p.keyboard.press('Escape'); await p.waitForTimeout(600)
  // 3 partial absence : Léa leaves at 12:00, the 5 h left qualified (cross : incident closed, timesheet unblocked)
  await openDay(p, IDS.lea, '2026-11-24')
  await p.locator(`${drawer} [data-test^="workday-qualify-"]`).first().click()
  const d = p.locator('[data-test="presence-incident-drawer"]')
  await d.locator('[data-test="presence-qualification"]').waitFor({ timeout: 15000 })
  await pick(p, '[data-test="presence-incident-drawer"] [data-test="presence-qualification"]', 'Absence partielle')
  await pick(p, '[data-test="presence-incident-drawer"] [data-test="presence-absence-type"]', 'Maladie')
  await d.locator('[data-test="presence-reason"] textarea').first().fill('Malaise, rentrée chez elle (recette C3.1)')
  await d.locator('[data-test="presence-decide"]').click(); await p.waitForTimeout(2000); await p.keyboard.press('Escape'); await p.waitForTimeout(600)
  await openDay(p, IDS.lea, '2026-11-24')
  note('3 absence partielle', await txt(p, `${drawer} [data-test="workday-segments"]`) + ' | ' + await txt(p, `${drawer} [data-test="workday-totals"]`)); await shot(p, '05-absence-partielle')
  // 4 the manager's role gets the dedicated profile « Qualification du temps manquant » (never time_manage)
  const roles = (await api(p, '/company/roles')).body
  const mgrRole = (roles?.roles || roles || []).find?.(r => r.key === 'recette-manager')
  note('4 rôle manager', mgrRole ? { id: mgrRole.id, key: mgrRole.key } : roles?.message || 'introuvable')
  // 5 late correction after validation → payroll preparation : a later period, the adjustment included once
  await openDay(p, IDS.val, '2026-11-23')
  await p.locator(`${drawer} [data-test="workday-regularize"]`).click(); await p.waitForTimeout(400)
  await p.locator(`${drawer} [data-test="workday-from"] input`).fill('17:00'); await p.locator(`${drawer} [data-test="workday-to"] input`).fill('18:00')
  await p.locator(`${drawer} [data-test="workday-reason"] textarea`).first().fill('Inventaire non pointé (recette C3.1)')
  await p.locator(`${drawer} [data-test="workday-submit"]`).click(); await p.waitForTimeout(1800)
  note('5 régularisation (journée)', await txt(p, '[data-test="workday-regularization"]')); await shot(p, '06-correction-tardive')
  await prepaie(p)
}
async function prepaie(p) {
  // the December period is created through the same API as the « Nouvelle période » drawer (its date pickers are
  // flatpickr widgets) — the subject here is the processing of the regularisation
  const created = await api(p, '/workforce/payroll', 'POST', { period_start: '2026-12-01', period_end: '2026-12-31' })
  note('5 période de décembre créée', [created.status, created.body?.id ?? created.body?.run?.id ?? created.body?.message])
  await p.goto(`${BASE}/company/workforce/payroll?tab=regularizations`, { waitUntil: 'networkidle' }); await p.waitForTimeout(800)
  await p.locator('[data-test="pd-tab-regularizations"]').click(); await p.waitForTimeout(1500)
  note('5 pré-paie : régularisations à traiter', await txt(p, '[data-test="payroll-regularizations"]')); await shot(p, '08-pre-paie-a-traiter')
  await p.locator('[data-test^="payroll-reg-include-"]').first().click(); await p.waitForTimeout(600)
  await p.locator('[data-test="payroll-reg-note"] textarea').first().fill('Paie de décembre (recette C3.1)')
  await p.locator('[data-test="payroll-reg-confirm"]').click(); await p.waitForTimeout(1800)
  await p.locator('[data-test="payroll-reg-filter-included"]').click(); await p.waitForTimeout(1200)
  note('5 pré-paie : intégrée', await txt(p, '[data-test="payroll-regularizations"]')); await shot(p, '09-pre-paie-integree')
  const runs = (await api(p, '/workforce/payroll')).body
  const dec = (runs?.data || runs?.runs || []).find?.(r => String(r.period_start).startsWith('2026-12-01'))
  if (dec) {
    await p.goto(`${BASE}/company/workforce/payroll/${dec.id}`, { waitUntil: 'networkidle' }); await p.waitForTimeout(1800)
    note('5 période de décembre : ajustements', await txt(p, '[data-test="pr-regularization-adjustments"]')); await shot(p, '10-periode-ajustement')
  }
  await openDay(p, IDS.val, '2026-11-23')
  note('5 journée de Val (statut)', await txt(p, '[data-test="workday-regularization"]'))
  note('5 feuille verrouillée inchangée', (await api(p, `/workforce/timesheets?employee_id=${IDS.val}`)).body?.data?.map?.(t => [t.status, t.total_worked_minutes]))
}
if (phase === 'grant') {
  // the owner gives the manager's role the dedicated profile « Qualification du temps manquant » (never time_manage)
  const p = await login('owner@leezr.test')
  await p.goto(`${BASE}/company/roles`, { waitUntil: 'networkidle' }); await p.waitForTimeout(2000)
  await p.locator('.v-select').filter({ hasText: /Paramètres de l'entreprise|Module/ }).first().click(); await p.waitForTimeout(500)
  await p.getByRole('option', { name: 'Ressources humaines', exact: true }).first().click(); await p.waitForTimeout(1500)
  // the chip « Manager equipe » inside the capability card « Qualification du temps manquant »
  const chipBox = await p.evaluate(() => {
    const title = [...document.querySelectorAll('*')].find(el => el.childElementCount === 0 && el.textContent.trim() === 'Qualification du temps manquant')
    let card = title
    while (card && ![...card.querySelectorAll('*')].some(el => /^Manager equipe/.test(el.textContent.trim()) && el.childElementCount <= 2)) card = card.parentElement
    const chip = [...card.querySelectorAll('.v-chip, button, [role="button"]')].find(el => /^Manager equipe/.test(el.textContent.trim()))
    chip.scrollIntoView({ block: 'center' })
    const r = chip.getBoundingClientRect()

    return { x: r.left + r.width / 2, y: r.top + r.height / 2, text: chip.textContent.trim() }
  })
  await p.waitForTimeout(400); await shot(p, '15-role-avant')
  await p.mouse.click(chipBox.x, chipBox.y); await p.waitForTimeout(600)
  note('4 puce cliquée', chipBox.text)
  await p.getByRole('button', { name: /Voir les changements/ }).click(); await p.waitForTimeout(1200)
  await shot(p, '16-role-changements')
  await p.getByRole('button', { name: /Enregistrer|Appliquer|Confirmer/ }).last().click(); await p.waitForTimeout(2000)
  const roles = (await api(p, '/company/roles')).body
  const r = (roles?.roles || roles || []).find?.(x => x.key === 'recette-manager')
  note('4 droits du rôle manager après attribution', (r?.permissions || []).map(x => x.key || x).filter(k => /presence_qualify|time_manage/.test(k)))
}
if (phase === 'prepaie') {
  const p = await login('owner@leezr.test')
  await prepaie(p)
}
if (phase === 'manager') {
  const p = await login('manager@leezr.test')
  await openDay(p, IDS.tom, '2026-11-24')
  note('6 manager : bouton Qualifier', await p.locator(`${drawer} [data-test^="workday-qualify-"]`).count())
  await shot(p, '11-manager-journee-tom')
  if (await p.locator(`${drawer} [data-test^="workday-qualify-"]`).count()) {
    await p.locator(`${drawer} [data-test^="workday-qualify-"]`).first().click()
    const d = p.locator('[data-test="presence-incident-drawer"]')
    await d.locator('[data-test="presence-qualification"]').waitFor({ timeout: 15000 })
    await pick(p, '[data-test="presence-incident-drawer"] [data-test="presence-qualification"]', /^Justifié/)
    await d.locator('[data-test="presence-reason"] textarea').first().fill('Bouchons signalés (recette C3.1)')
    await d.locator('[data-test="presence-decide"]').click(); await p.waitForTimeout(2000); await p.keyboard.press('Escape'); await p.waitForTimeout(600)
    await openDay(p, IDS.tom, '2026-11-24')
    note('6 manager : retard qualifié', await txt(p, `${drawer} [data-test="workday-segments"]`)); await shot(p, '12-manager-retard-qualifie')
  }
}
if (phase === 'employee') {
  const p = await login('bob@leezr.test', { mobile: true })
  await p.goto(`${BASE}/company/workforce/me`, { waitUntil: 'networkidle' }); await p.waitForTimeout(1500)
  await p.locator('[data-test="my-workday-date"] input').fill('2026-11-24')
  await p.locator('[data-test="my-workday-open"]').click()
  await p.locator(`${drawer} [data-test="workday-totals"]`).waitFor({ timeout: 15000 }); await p.waitForTimeout(800)
  note('7 Bob ma journée', await txt(p, drawer)); await shot(p, '13-bob-ma-journee')
  await p.goto(`${BASE}/company/workforce/me`, { waitUntil: 'networkidle' }); await p.waitForTimeout(1500) // back to « Mon activité »
  const j = p.locator('[data-test^="me-incident-justify-"]').first()
  if (await j.count()) {
    await j.click(); await p.waitForTimeout(600)
    await pick(p, '[data-test="me-justify-kind"]', /Autre|autre/)
    await p.locator('[data-test="me-justify-text"] textarea').first().fill('Rendez-vous chez le médecin, justificatif remis (recette C3.1)')
    await p.locator('[data-test="me-justify-send"]').click(); await p.waitForTimeout(1800)
    note('7 Bob justification envoyée', await txt(p, '[data-test="me-presence-incidents"]')); await shot(p, '14-bob-justifie')
  }
}
note('erreurs (5xx / JS)', errors)
fs.writeFileSync(`${OUT}/../c31-${phase}-log.json`, JSON.stringify(LOG, null, 2))
await b.close()
