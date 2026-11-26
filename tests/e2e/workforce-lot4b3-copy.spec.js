// Smart Planning Lot 4B.3-A (ADR-721) — copier-coller & copie de semaine (UI réelle).
// Prouve : copier un shift (menu) → coller (persistance) ; copier la semaine (preview → commit → persistance).
import { test, expect } from '@playwright/test'
import { loginCompany, apiRequest, trackCreatedShifts, cleanupShifts, cleanEmployeeRange } from './helpers.js'

test.use({ ignoreHTTPSErrors: true })

let created
test.beforeEach(({ page }) => { created = trackCreatedShifts(page) })
test.afterEach(async ({ page }) => { await cleanupShifts(page, created) })

async function gotoGrid(page) {
  await page.goto('/company/workforce/time?tab=planning', { waitUntil: 'networkidle' })
  await page.waitForTimeout(800)
  await page.locator('[data-test="plan-view-planning"]').click()
  await page.waitForTimeout(1000)
  await expect(page.locator('.planning-grid').first()).toBeVisible()
}
const cell = (page, emp, date) => page.locator(`[data-droppable="1"][data-emp="${emp}"][data-date="${date}"]`).first()

async function gridCells(page) {
  return page.$$eval('[data-droppable="1"]', els => els.map(e => ({
    emp: Number(e.dataset.emp), date: e.dataset.date,
    hasShift: !!e.querySelector('.plan-shift'), hasAbsence: !!e.querySelector('.plan-absence'),
  })))
}

// G.1 (ADR-909) — DETERMINISTIC week-copy fixture : the person is chosen WITHOUT absence on the target Monday, the target
// is emptied, the source is created last week, and the PRODUCT's preview (limited to that person) must classify the copy
// as applicable — otherwise the next candidate is tried, and the test FAILS with the product's reasons (never a silent skip).
async function weekCopyCandidate(page, startHm, endHm) {
  const days = await page.evaluate(() => { const d = new Date(); const day = (d.getDay() + 6) % 7; d.setDate(d.getDate() - day); const cur = d.toISOString().slice(0, 10); d.setDate(d.getDate() - 7); return { cur, prev: d.toISOString().slice(0, 10) } })
  const cells = await gridCells(page)
  const free = [...new Set(cells.filter(c => c.date === days.cur && !c.hasAbsence).map(c => c.emp))]
  const tried = []
  for (const emp of free.slice(0, 8)) {
    await cleanEmployeeRange(page, emp, days.cur, days.cur)
    const mk = await apiRequest(page, { method: 'POST', path: '/api/workforce/planning/shifts', body: { employee_id: emp, date: days.prev, start_at: `${days.prev} ${startHm}:00`, end_at: `${days.prev} ${endHm}:00`, timezone: 'Europe/Paris' } })
    if (mk.status !== 201) { tried.push(`${emp} source ${mk.status} ${mk.json?.message ?? ''}`); continue }
    const pv = await apiRequest(page, { method: 'POST', path: '/api/workforce/planning/shifts/copy-week/preview', body: { from_week_start: days.prev, to_week_start: days.cur, employee_ids: [emp] } })
    if ((pv.json?.applicable_count ?? 0) >= 1) return { emp, ...days, sourceId: mk.json.id, tried }
    tried.push(`${emp} preview ${JSON.stringify((pv.json?.operations || []).map(o => [o.status, o.reason ?? o.reason_code ?? o.message ?? null]))}`)
    await apiRequest(page, { method: 'DELETE', path: `/api/workforce/planning/shifts/${mk.json.id}` })
  }
  return { emp: null, tried, free: free.length }
}

// N salariés distincts avec capacité prouvée (sonde 30 min create+delete) sur la MÊME date.
async function capableCells(page, n) {
  const map = await gridCells(page)
  const byDate = {}
  for (const c of map) { if (!c.hasShift && !c.hasAbsence) (byDate[c.date] ||= []).push(c) }
  for (const date of Object.keys(byDate)) {
    const found = []
    for (const c of byDate[date]) {
      const r = await apiRequest(page, { method: 'POST', path: '/api/workforce/planning/shifts', body: { employee_id: c.emp, date, start_at: `${date} 05:05:00`, end_at: `${date} 05:35:00`, timezone: 'Europe/Paris' } })
      if (r.status === 201) { await apiRequest(page, { method: 'DELETE', path: `/api/workforce/planning/shifts/${r.json.id}` }); found.push(c.emp) }
      if (found.length === n) return { date, emps: found }
    }
  }

  return null
}

test('copier un shift (menu) puis coller dans une autre cellule → persistance', async ({ page }) => {
  test.setTimeout(120000)
  await loginCompany(page)
  await gotoGrid(page)

  const cap = await capableCells(page, 2) // 2 salariés avec capacité, même jour
  test.skip(!cap, 'Pas de 2 salariés avec capacité le même jour (base E2E).')
  const [srcEmp, dstEmp] = cap.emps
  const date = cap.date

  // M6.E — précondition DÉTERMINISTE : source = EXACTEMENT un shift (srcEmp), cible = cellule VIDE (dstEmp).
  await cleanEmployeeRange(page, srcEmp, date, date)
  await cleanEmployeeRange(page, dstEmp, date, date)
  const mk = await apiRequest(page, { method: 'POST', path: '/api/workforce/planning/shifts', body: { employee_id: srcEmp, date, start_at: `${date} 05:05:00`, end_at: `${date} 05:35:00`, timezone: 'Europe/Paris' } })
  expect(mk.status).toBe(201)

  await gotoGrid(page)
  // Ouvre le menu du shift → Copier.
  const src = cell(page, srcEmp, date)
  await src.scrollIntoViewIfNeeded()
  await src.locator('[data-test="shift-menu"]').first().click()
  await page.locator('[data-test="copy-shift"]').click()
  await expect(page.locator('[data-test="clipboard-chip"]')).toBeVisible()

  // Colle sur la cellule libre de dstEmp (même jour, autre salarié). Attend la révélation du bouton (hover)
  // avant le clic → plus de course « bouton pas encore monté » (force: pointer-events hover-only).
  const dst = cell(page, dstEmp, date)
  await dst.scrollIntoViewIfNeeded()
  await dst.hover()
  const pasteBtn = dst.locator('[data-test="paste-cell"]')
  await pasteBtn.waitFor({ state: 'visible', timeout: 10000 })
  const copied = page.waitForResponse(r => /\/planning\/shifts\/copy$/.test(r.url()) && r.request().method() === 'POST' && r.status() !== 422, { timeout: 30000 })
  await pasteBtn.click({ force: true })
  // ADR-893 (lot 4B1) — when the day's coverage rule is already met, pasting asks to confirm the overstaffing
  // (no write before). The cloned data carries such a rule : confirm it through the real dialog.
  const confirm = page.locator('[data-test="overstaffing-confirm"]')
  if (await confirm.isVisible({ timeout: 5000 }).catch(() => false) || await confirm.waitFor({ state: 'visible', timeout: 5000 }).then(() => true).catch(() => false)) {
    const reason = page.locator('[data-test="overstaffing-reason"] textarea, [data-test="overstaffing-reason"] input').first()
    if (await reason.isVisible().catch(() => false)) await reason.fill('E2E — renfort volontaire')
    await confirm.click()
  }
  const resp = await copied
  expect(resp.status()).toBe(201)

  // Persistance après rechargement.
  await gotoGrid(page)
  const after = await gridCells(page)
  expect(after.find(c => c.emp === dstEmp && c.date === date)?.hasShift).toBeTruthy()
})

test('copier la semaine : prévisualisation → confirmation → persistance', async ({ page }) => {
  test.setTimeout(150000)
  await loginCompany(page)
  await gotoGrid(page)

  const cand = await weekCopyCandidate(page, '05:05', '05:35')
  expect(cand.emp, `a person whose week copy is applicable (candidates ${cand.free ?? '?'}) : ${JSON.stringify(cand.tried)}`).toBeTruthy()
  const emp = cand.emp
  // M6.E — the whole target week of THIS person is empty (the source, last Monday 05:05, is really re-created)
  const curSunday = await page.evaluate(m => { const d = new Date(m + 'T00:00:00'); d.setDate(d.getDate() + 6); return d.toISOString().slice(0, 10) }, cand.cur)
  await cleanEmployeeRange(page, emp, cand.cur, curSunday)

  await gotoGrid(page)
  await page.locator('[data-test="grid-more"]').click() // ADR-823 : action déplacée dans le menu « Plus »
  await page.locator('[data-test="copy-week"]').click()
  const [prev] = await Promise.all([
    page.waitForResponse(r => /\/planning\/shifts\/copy-week\/preview$/.test(r.url()) && r.request().method() === 'POST', { timeout: 20000 }),
    page.locator('[data-test="copy-week-preview"]').click(),
  ])
  expect(prev.status()).toBe(200)

  const confirm = page.locator('[data-test="copy-week-confirm"]')
  await expect(confirm, 'the copy of this person is applicable (proven by the preview above)').toBeVisible({ timeout: 10000 })
  const [resp] = await Promise.all([
    page.waitForResponse(r => /\/planning\/shifts\/copy-week\/apply$/.test(r.url()) && r.request().method() === 'POST', { timeout: 20000 }),
    confirm.click(),
  ])
  expect(resp.status(), `copy-week apply: ${JSON.stringify(await resp.json().catch(() => null)).slice(0, 300)}`).toBe(201)
  expect((await resp.json()).created_count).toBeGreaterThanOrEqual(1)
})
