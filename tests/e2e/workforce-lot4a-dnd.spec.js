// Smart Planning Lot 4A (ADR-718) — drag-and-drop RÉEL (événements pointeur, pas seulement HTTP).
// Démontre : modèle glissé → cellule (POST + persistance), brouillon déplacé (PUT), shift publié
// verrouillé (aucun PUT au drag), recalcul de couverture (refetch), captures light/dark.
import { test, expect } from '@playwright/test'
import { loginCompany, apiRequest, trackCreatedShifts, cleanupShifts } from './helpers.js'

test.use({ ignoreHTTPSErrors: true })

// ADR-720 §9 — hygiène : nettoyer les shifts créés par chaque test (pas d'accumulation entre runs).
let created
test.beforeEach(({ page }) => { created = trackCreatedShifts(page) })
test.afterEach(async ({ page }) => { await cleanupShifts(page, created) })

// Drag pointeur réel : hover (point actionnable fiable) → appuie → franchit le seuil → glisse → relâche.
async function pointerDrag(page, source, target) {
  await target.scrollIntoViewIfNeeded() // cible visible (salarié libre parfois loin dans la liste)
  await source.scrollIntoViewIfNeeded()
  await source.hover()
  await page.mouse.down()
  const s = await source.boundingBox()
  await page.mouse.move(s.x + s.width / 2 + 10, s.y + s.height / 2 + 10) // seuil anti-clic
  const t = await target.boundingBox()
  // Déplacement en plusieurs paliers (évite de déclencher l'auto-scroll de bord au survol intermédiaire).
  await page.mouse.move(t.x + t.width / 2, t.y + t.height / 2, { steps: 16 })
  await page.waitForTimeout(120)
  await page.mouse.move(t.x + t.width / 2, t.y + t.height / 2) // re-centre après un éventuel auto-scroll
  await page.waitForTimeout(120)
  await page.mouse.up()
}

async function cells(page) {
  return page.$$eval('[data-droppable="1"]', els => els.map(e => ({
    emp: Number(e.dataset.emp), date: e.dataset.date, dayidx: Number(e.dataset.dayidx),
    hasShift: !!e.querySelector('.plan-shift'),
    hasAbsence: !!e.querySelector('.plan-absence'),
  })))
}

// Salarié avec CAPACITÉ réelle prouvée : on sonde (création test → 201, puis suppression) sur la fenêtre
// exacte utilisée par le test. Déterministe quelle que soit la donnée accumulée (évite salariés sans
// contrat OU déjà à 48h/semaine). Renvoie l'emp + ses jours libres (≥2 pour les scénarios de déplacement).
async function schedulableEmployee(page, start = '06:15', end = '06:45', needDates = 2) {
  const map = await cells(page)
  const byEmp = new Map()
  for (const c of map) {
    if (!byEmp.has(c.emp)) byEmp.set(c.emp, [])
    byEmp.get(c.emp).push(c)
  }
  for (const [emp, list] of byEmp) {
    const free = list.filter(c => !c.hasShift && !c.hasAbsence).map(c => c.date)
    if (free.length < needDates) continue
    // Sonde la capacité réelle sur le 1er créneau (évite salariés sans contrat ou saturés à 48h).
    const r = await apiRequest(page, { method: 'POST', path: '/api/workforce/planning/shifts', body: { employee_id: emp, date: free[0], start_at: `${free[0]} ${start}:00`, end_at: `${free[0]} ${end}:00`, timezone: 'Europe/Paris' } })
    if (r.status === 201) {
      await apiRequest(page, { method: 'DELETE', path: `/api/workforce/planning/shifts/${r.json.id}` })

      return { emp, dates: free }
    }
  }

  return null
}

async function gotoGrid(page) {
  await page.goto('/company/workforce/time?tab=planning', { waitUntil: 'networkidle' })
  await page.waitForTimeout(800)
  await page.locator('[data-test="plan-view-planning"]').click()
  await page.waitForTimeout(1000)
  await expect(page.locator('.planning-grid').first()).toBeVisible()
  // ADR-831 (D-21 bis) — the template palette is folded by default (ADR-779, remembered preference) : open it.
  const paletteToggle = page.locator('[data-test="template-palette-toggle"]')
  if ((await paletteToggle.getAttribute('aria-expanded')) !== 'true')
    await paletteToggle.click()
}

const cell = (page, emp, date) => page.locator(`[data-droppable="1"][data-emp="${emp}"][data-date="${date}"]`).first()

// C2.3.1 — deterministic drag : the target row is ISOLATED (grid search on the employee's name, so it is the first row,
// next to the palette), the target cell is CENTRED inside the scroll container (far from the 48 px auto-scroll edges)
// before the drag starts, and the element under the pointer is checked to BE the target before release. No more skip
// on « target not reached » : the POST must leave and the shift must appear.
async function isolateRow(page, emp) {
  const e = await apiRequest(page, { method: 'GET', path: '/api/workforce/employees?per_page=1000' })
  const list = Array.isArray(e.json) ? e.json : (e.json?.data || e.json?.employees || [])
  const p = list.find(x => Number(x.id) === Number(emp)) || {}
  const full = `${p.first_name || ''} ${p.last_name || ''}`.trim()
  expect(full, 'employee name readable').not.toBe('')
  await page.locator('[data-test="grid-search"] input').fill(full)
  await page.waitForTimeout(400)
  // the search may keep homonyms : the target row must be visible, and be the first one
  await expect(page.locator(`[data-droppable="1"][data-emp="${emp}"]`).first()).toBeVisible()
  const firstEmp = await page.locator('[data-droppable="1"]').first().getAttribute('data-emp')
  expect(Number(firstEmp), 'target row first after the search').toBe(Number(emp))
}

async function centreInGrid(target) {
  await target.evaluate(el => {
    const sc = el.closest('.planning-scroll')
    el.scrollIntoView({ block: 'center', inline: 'center' })
    if (sc) {
      const r = sc.getBoundingClientRect(), c = el.getBoundingClientRect()
      sc.scrollTop += (c.top + c.height / 2) - (r.top + r.height / 2)
      sc.scrollLeft += (c.left + c.width / 2) - (r.left + r.width / 2)
    }
  })
}

async function deterministicDrag(page, source, target) {
  await centreInGrid(target)
  await expect(source).toBeInViewport()
  await expect(target).toBeInViewport()
  const s = await source.boundingBox()
  const t = await target.boundingBox()
  const edge = await target.evaluate(el => {
    const r = el.closest('.planning-scroll')?.getBoundingClientRect()
    const c = el.getBoundingClientRect(), x = c.left + c.width / 2, y = c.top + c.height / 2

    return r ? Math.min(x - r.left, r.right - x, y - r.top, r.bottom - y) : 999
  })
  expect(edge, 'target away from the auto-scroll edges').toBeGreaterThan(48)
  const tx = t.x + t.width / 2, ty = t.y + t.height / 2
  await page.mouse.move(s.x + s.width / 2, s.y + s.height / 2)
  await page.mouse.down()
  await page.mouse.move(s.x + s.width / 2 + 10, s.y + s.height / 2 + 10) // threshold (not a click)
  await page.mouse.move(tx, ty, { steps: 12 })
  await page.waitForTimeout(150)
  // the element under the pointer IS the target cell (no drift) — then release
  const under = await page.evaluate(([x, y]) => {
    const c = document.elementFromPoint(x, y)?.closest('[data-droppable="1"]')

    return c ? { emp: Number(c.dataset.emp), date: c.dataset.date } : null
  }, [tx, ty])
  await page.mouse.move(tx, ty)
  await page.mouse.up()

  return under
}

test('A — modèle glissé vers une cellule : création serveur + persistance après reload', async ({ page }) => {
  test.setTimeout(120000)
  await loginCompany(page)

  const name = 'E2E-DnD-' + Date.now().toString().slice(-5)
  const tpl = await apiRequest(page, { method: 'POST', path: '/api/workforce/planning/templates', body: { name, start_time: '06:15', end_time: '06:45', color: '#3b82f6' } })
  expect(tpl.status).toBeLessThan(300)

  await gotoGrid(page)
  const row = await schedulableEmployee(page, '06:15', '06:45', 1) // même fenêtre que le modèle glissé
  expect(row, 'a schedulable employee with a free day exists on the recipe clone').not.toBeNull()
  const date = row.dates[0]
  await isolateRow(page, row.emp)

  // the palette is filtered on the dragged template (shared E2E bases accumulate templates : the card may be off-screen)
  await page.getByPlaceholder(/Rechercher un modèle|Search a template|Search templates/i).fill(name)
  const card = page.locator('[data-test="palette-template"]', { hasText: name }).first()
  await expect(card).toBeVisible()
  const target = cell(page, row.emp, date)
  const [resp, under] = await Promise.all([
    page.waitForResponse(r => /\/planning\/shifts$/.test(r.url()) && r.request().method() === 'POST', { timeout: 20000 }),
    deterministicDrag(page, card, target),
  ])
  expect(under, 'released on the target cell').toEqual({ emp: row.emp, date })
  expect(resp.status()).toBe(201)
  const createdShift = await resp.json()
  expect(createdShift.employee_id).toBe(row.emp)
  expect((createdShift.date || '').slice(0, 10)).toBe(date)

  // the shift appears in the cell (without reload), then persists after reload (server authority)
  await expect(target.locator('.plan-shift').first()).toBeVisible({ timeout: 10000 })
  await gotoGrid(page)
  const after = (await cells(page)).find(c => c.emp === row.emp && c.date === date)
  expect(after?.hasShift).toBeTruthy()
})

test('B — déplacement d’un brouillon vers un autre jour (PUT réel) + persistance', async ({ page }) => {
  test.setTimeout(120000)
  await loginCompany(page)
  await gotoGrid(page)

  const row = await schedulableEmployee(page)
  test.skip(!row, 'Aucun salarié planifiable avec jours libres.')
  const from = row.dates[0]
  const to = row.dates[1]
  const mk = await apiRequest(page, { method: 'POST', path: '/api/workforce/planning/shifts', body: { employee_id: row.emp, date: from, start_at: `${from} 06:15:00`, end_at: `${from} 06:45:00`, timezone: 'Europe/Paris' } })
  test.skip(mk.status === 422, 'Capacité indisponible sur la base E2E (règle 48h).')
  expect(mk.status).toBe(201)

  await gotoGrid(page)
  const block = cell(page, row.emp, from).locator('[data-test="draggable-shift"]').first()
  const [resp] = await Promise.all([
    page.waitForResponse(r => /\/planning\/shifts\/\d+$/.test(r.url()) && r.request().method() === 'PUT', { timeout: 20000 }),
    pointerDrag(page, block, cell(page, row.emp, to)),
  ])
  expect(resp.status()).toBeLessThan(300)

  await gotoGrid(page)
  const after = await cells(page)
  expect(after.find(c => c.emp === row.emp && c.date === to)?.hasShift).toBeTruthy()
})

test('D — shift publié verrouillé : aucun PUT lors d’une tentative de drag', async ({ page }) => {
  test.setTimeout(120000)
  await loginCompany(page)
  await gotoGrid(page)

  const row = await schedulableEmployee(page)
  test.skip(!row, 'Aucun salarié planifiable avec jours libres.')
  const date = row.dates[0]
  const mk = await apiRequest(page, { method: 'POST', path: '/api/workforce/planning/shifts', body: { employee_id: row.emp, date, start_at: `${date} 06:15:00`, end_at: `${date} 06:45:00`, timezone: 'Europe/Paris' } })
  test.skip(mk.status === 422, 'Capacité indisponible sur la base E2E (règle 48h).')
  expect(mk.status).toBe(201)
  const pub = await apiRequest(page, { method: 'POST', path: '/api/workforce/planning/shifts/publish', body: { shift_ids: [mk.json.id] } })
  expect(pub.status).toBeLessThan(300)

  await gotoGrid(page)
  const locked = cell(page, row.emp, date).locator('[data-test="locked-shift"]').first()
  await expect(locked).toBeVisible()

  let putSeen = false
  page.on('request', r => { if (/\/planning\/shifts\/\d+$/.test(r.url()) && r.method() === 'PUT') putSeen = true })
  await pointerDrag(page, locked, cell(page, row.emp, row.dates[1]))
  await page.waitForTimeout(800)
  expect(putSeen, 'un shift publié ne doit pas être déplaçable').toBeFalsy()
})

test('Visuel — grille planning en light et dark', async ({ page }) => {
  test.setTimeout(90000)
  await loginCompany(page)
  await gotoGrid(page)
  await page.emulateMedia({ colorScheme: 'light' })
  await page.waitForTimeout(400)
  await page.screenshot({ path: `${process.env.E2E_OUT || 'tests/e2e/__screens__'}/lot4a-grid-light.png`, fullPage: true })
  await page.emulateMedia({ colorScheme: 'dark' })
  await page.waitForTimeout(400)
  await page.screenshot({ path: `${process.env.E2E_OUT || 'tests/e2e/__screens__'}/lot4a-grid-dark.png`, fullPage: true })
})
