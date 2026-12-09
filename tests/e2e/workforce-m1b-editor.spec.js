// Refonte Smart Planning — M1.b (ADR-724) : ÉDITEUR VISUEL de composition depuis la VRAIE interface.
// Un responsable crée un modèle (horaires + 3 activités + 1 pause positionnée), le sauvegarde, le retrouve
// après reload, l'applique à un salarié, voit les activités matérialisées, modifie le modèle source sans
// effet rétroactif, puis refait le parcours sur mobile (scroll/boutons). Validation d'incohérence vérifiée.
// Les ACTIONS passent par l'UI ; les lectures de vérification peuvent interroger l'API.
import { test, expect } from '@playwright/test'
import { loginCompany, apiRequest, trackCreatedShifts, cleanupShifts, openPlanningTemplates } from './helpers.js'

// G.1 (ADR-909) — DETERMINISTIC target : a free cell the SERVER accepts for this template's hours (proven by a create +
// delete through the API : no legal-rest refusal, no overstaffing confirmation). Before, the first free cell was taken
// blindly : in a full shard, earlier specs leave shifts that make the product rightly refuse it (« Repos quotidien
// insuffisant », « dépasse le besoin de couverture ») ; its dialog / message then covered the grid and every further
// click waited until the 180 s test timeout.
async function plannableCellIndex(page, tpl) {
  const cells = await page.$$eval('[data-droppable="1"]', els => els.map((e, i) => ({ i, emp: Number(e.dataset.emp), date: e.dataset.date, busy: !!e.querySelector('.plan-shift') || !!e.querySelector('.plan-absence') })))
  const hm = v => String(v || '').slice(0, 5)
  const tried = []
  for (const c of cells.filter(x => !x.busy && x.emp && x.date).slice(0, 40)) {
    const end = hm(tpl.end_time) <= hm(tpl.start_time) ? new Date(new Date(`${c.date}T12:00:00Z`).getTime() + 864e5).toISOString().slice(0, 10) : c.date
    const r = await apiRequest(page, { method: 'POST', path: '/api/workforce/planning/shifts', body: { employee_id: c.emp, date: c.date, start_at: `${c.date} ${hm(tpl.start_time)}:00`, end_at: `${end} ${hm(tpl.end_time)}:00`, timezone: 'Europe/Paris', schedule_template_id: tpl.id } })
    if (r.status === 201) { await apiRequest(page, { method: 'DELETE', path: `/api/workforce/planning/shifts/${r.json.id}` }); return { idx: c.i, tried } }
    tried.push(`${c.emp}@${c.date}: ${r.status} ${(r.json?.message || r.json?.code || '').slice(0, 60)}`)
  }
  return { idx: null, tried: tried.slice(0, 6) }
}

test.use({ ignoreHTTPSErrors: true })

const API = '/api/workforce/planning'
let created
const createdTemplateIds = new Set()

test.beforeEach(({ page }) => { created = trackCreatedShifts(page) })
test.afterEach(async ({ page }) => {
  await cleanupShifts(page, created)
  for (const id of createdTemplateIds) await apiRequest(page, { method: 'DELETE', path: `${API}/templates/${id}` })
  createdTemplateIds.clear()
})

async function openTemplatesTab(page) {
  await openPlanningTemplates(page) // ADR-830 : « Plus » menu since ADR-824
  await page.waitForTimeout(600)
}
async function fillCore(page, name) {
  await page.locator('[data-test="template-name"] input').fill(name)
  await page.locator('[data-test="template-start"] input').fill('02:00')
  await page.locator('[data-test="template-end"] input').fill('04:00')
}
async function addActivity(page, label, start, end) {
  await page.locator('[data-test="template-add-activity"]').click()
  const row = page.locator('[data-test="template-activity-row"]').last()
  await row.locator('input[type="text"]').first().fill(label)
  await row.locator('[data-test="template-activity-start"] input').fill(start)
  await row.locator('[data-test="template-activity-end"] input').fill(end)
}

test('M1.b — éditeur visuel : création composée, reload, application, modif sans effet rétroactif', async ({ page }) => {
  test.setTimeout(180000)
  await loginCompany(page)
  await openTemplatesTab(page)

  // 1-2) Nouveau modèle + horaires
  await page.locator('[data-test="template-new"]').click()
  await expect(page.locator('[data-test="template-submit"]')).toBeVisible()
  const name = 'M1b ' + Date.now()
  await fillCore(page, name)

  // 3) Composer 3 activités + 1 pause
  await page.locator('[data-test="template-toggle-composition"]').click()
  await addActivity(page, 'Brief', '02:00', '02:30')
  await addActivity(page, 'Prépa', '02:30', '02:50')
  await addActivity(page, 'Route', '03:10', '04:00')
  await page.locator('[data-test="template-add-break"]').click()
  const brk = page.locator('[data-test="template-break-row"]').last()
  await brk.locator('[data-test="template-break-start"] input').fill('02:50')
  await brk.locator('[data-test="template-break-end"] input').fill('03:10')

  // 4) Aperçu visible
  await expect(page.locator('[data-test="template-composition-preview"]')).toBeVisible()

  // 5-bis) Incohérence immédiate : une activité hors plage → alerte, puis on la retire.
  await addActivity(page, 'HorsPlage', '05:00', '06:00')
  await expect(page.locator('[data-test="template-composition-issue"]').first()).toBeVisible()
  await page.locator('[data-test="template-activity-row"]').last().locator('[data-test="template-activity-remove"]').click()
  await expect(page.locator('[data-test="template-composition-issue"]')).toHaveCount(0)

  // 5) Enregistrer (vraie soumission UI → 201 avec composition).
  const [mkRes] = await Promise.all([
    page.waitForResponse(r => /\/planning\/templates$/.test(r.url()) && r.request().method() === 'POST', { timeout: 20000 }),
    page.locator('[data-test="template-submit"]').click(),
  ])
  expect(mkRes.status()).toBe(201)
  const tpl = await mkRes.json()
  createdTemplateIds.add(tpl.id)
  expect(tpl.metadata?.composition?.schema_version).toBe(1)
  expect(tpl.metadata?.composition?.activities).toHaveLength(3)
  expect(tpl.metadata?.composition?.breaks).toHaveLength(1)

  // 6) Reload + édition → la composition est retrouvée dans l'UI.
  await openTemplatesTab(page)
  await page.locator(`[data-test="template-edit-${tpl.id}"]`).click()
  await page.waitForTimeout(400)
  await expect(page.locator('[data-test="template-toggle-composition"]')).toBeVisible()
  // La composition est pré-dépliée (ADR : showComposition si activités présentes).
  await expect(page.locator('[data-test="template-activity-row"]')).toHaveCount(3)
  await page.locator('[data-test="template-cancel"]').click()
  await expect(page.locator('.v-navigation-drawer__scrim')).toHaveCount(0)

  // 7) Appliquer à un salarié via l'UI (palette armée + clic cellule libre). Base DEV → probe résiliente.
  // ADR-962.28 (C-057) — the library is its own page : back to the planning (week view) to apply the template
  await page.goto('/company/workforce/planning', { waitUntil: 'domcontentloaded' })
  await page.locator('[data-test="plan-view-planning"]').click()
  await page.waitForTimeout(900)
  // Ouvrir la palette si repliée, puis armer le modèle.
  // ADR-831 (D-21 bis) — the palette toggle is `template-palette-toggle` (folded by default, ADR-779) : the old
  // icon-based lookup missed it and the application step was silently skipped. The new template MUST be offered.
  const card = page.locator(`[data-test="palette-template"][data-template-id="${tpl.id}"]`)
  const paletteToggle = page.locator('[data-test="template-palette-toggle"]')
  if ((await paletteToggle.getAttribute('aria-expanded')) !== 'true')
    await paletteToggle.click()
  await expect(card, 'the new template is offered in the palette').toHaveCount(1, { timeout: 10000 })
  await card.click()
  await page.waitForTimeout(300)

  const target = await plannableCellIndex(page, tpl)
  expect(target.idx, `a cell the server accepts for this template : ${JSON.stringify(target.tried)}`).not.toBeNull()
  const [resp] = await Promise.all([
    page.waitForResponse(r => /\/planning\/shifts$/.test(r.url()) && r.request().method() === 'POST', { timeout: 15000 }).catch(() => null),
    page.locator('[data-droppable="1"]').nth(target.idx).click({ timeout: 10000 }),
  ])
  expect(resp?.status(), `applying the template to the proven cell : ${resp ? JSON.stringify(await resp.json().catch(() => null)).slice(0, 200) : 'no request'}`).toBe(201)
  const shift = await resp.json()

  // 8) Activités matérialisées (lecture de vérification).
  const act1 = await apiRequest(page, { method: 'GET', path: `${API}/activities?shift_id=${shift.id}` })
  const list1 = (act1.json?.data ?? act1.json ?? [])
  expect(list1).toHaveLength(3)
  expect(list1.every(a => a.source === 'template')).toBeTruthy()
  const labelsBefore = list1.map(a => a.label).sort()

  // 9) Modifier le modèle source via l'UI (changer un libellé d'activité) + enregistrer.
  await openPlanningTemplates(page, { navigate: false })
  await page.waitForTimeout(500)
  await page.locator(`[data-test="template-edit-${tpl.id}"]`).click()
  await page.waitForTimeout(400)
  await page.locator('[data-test="template-activity-row"]').first().locator('input[type="text"]').first().fill('Brief MODIFIÉ')
  const [upd] = await Promise.all([
    page.waitForResponse(r => new RegExp(`/planning/templates/${tpl.id}$`).test(r.url()) && r.request().method() === 'PUT', { timeout: 20000 }),
    page.locator('[data-test="template-submit"]').click(),
  ])
  expect(upd.status()).toBe(200)

  // 10) Le shift déjà créé reste inchangé.
  const act2 = await apiRequest(page, { method: 'GET', path: `${API}/activities?shift_id=${shift.id}` })
  const list2 = (act2.json?.data ?? act2.json ?? [])
  expect(list2).toHaveLength(3)
  expect(list2.map(a => a.label).sort()).toEqual(labelsBefore)
})

test('M1.b — éditeur mobile : drawer scrollable, composition, boutons accessibles', async ({ page }) => {
  test.setTimeout(120000)
  await page.setViewportSize({ width: 390, height: 844 })
  await loginCompany(page)
  await openTemplatesTab(page)
  await page.locator('[data-test="template-new"]').click()
  await expect(page.locator('[data-test="template-name"] input')).toBeVisible()
  await page.locator('[data-test="template-name"] input').fill('M1b mobile ' + Date.now())
  await page.locator('[data-test="template-start"] input').fill('08:00')
  await page.locator('[data-test="template-end"] input').fill('12:00')
  await page.locator('[data-test="template-toggle-composition"]').click()
  await page.locator('[data-test="template-add-activity"]').click()
  const row = page.locator('[data-test="template-activity-row"]').last()
  await row.locator('input[type="text"]').first().fill('Prépa')
  await row.locator('[data-test="template-activity-start"] input').fill('08:00')
  await row.locator('[data-test="template-activity-end"] input').fill('09:00')
  // Le drawer scrolle : le bouton Enregistrer reste atteignable.
  const submit = page.locator('[data-test="template-submit"]')
  await submit.scrollIntoViewIfNeeded()
  await expect(submit).toBeVisible()
  await expect(page.locator('[data-test="template-composition-preview"]')).toBeVisible()
  // Annuler (pas de persistance mobile nécessaire pour ce scénario).
  await page.locator('[data-test="template-cancel"]').scrollIntoViewIfNeeded()
  await page.locator('[data-test="template-cancel"]').click()
})
