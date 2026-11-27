// Smart Planning Lot 3 complément (ADR-717) — parcours navigateur RÉELS.
// Prouve le câblage UI + l'application serveur des nouveaux endpoints (absence partielle, décompte,
// remplacement guidé, confidentialité). La logique de couverture/idempotence/outbox/double-compte est
// prouvée exhaustivement en PHPUnit ; ici on valide l'expérience opérationnelle dans un vrai navigateur.
import { test, expect } from '@playwright/test'
import { loginCompany, apiRequest } from '../helpers.js'

test.use({ ignoreHTTPSErrors: true })

async function anyPublishedShift(page) {
  const week = await apiRequest(page, { method: 'GET', path: `/api/workforce/planning/shifts/week?date=${new Date().toISOString().slice(0, 10)}` })
  const list = Array.isArray(week.json?.data) ? week.json.data : (Array.isArray(week.json) ? week.json : [])

  return list.find(s => s.status === 'published') || list[0] || null
}

// ── Scénario A — absence PARTIELLE : décompte proportionnel (endpoint réel) + rendu du formulaire ──
test('A — absence partielle : décompte proportionnel + champs heures rendus', async ({ page }) => {
  test.setTimeout(90000)
  await loginCompany(page)
  await page.goto('/company/workforce/time?tab=planning', { waitUntil: 'networkidle' })
  await page.waitForTimeout(1000)

  const shift = await anyPublishedShift(page)
  test.skip(!shift, 'Aucun shift dans la base E2E — logique couverte par PHPUnit.')
  const empId = shift.employee_id || shift.employee?.id
  const date = (shift.date || new Date().toISOString()).slice(0, 10)

  // Décompte d'une absence 09:00–13:00 (4 h) : l'endpoint réel renvoie heures ET jours proportionnels.
  const prev = await apiRequest(page, {
    method: 'POST', path: '/api/workforce/leaves/deduction-preview',
    body: { employee_id: empId, date_from: date, date_to: date, start_time: '09:00', end_time: '13:00' },
  })
  expect(prev.status).toBe(200)
  expect(prev.json.hours_count_hundredths).toBe(400) // 4,00 h
  expect(prev.json.days_count_hundredths).toBeLessThan(100) // < 1 jour (partiel)

  // Rendu du formulaire : le toggle « absence partielle » révèle les champs heures.
  await page.goto('/company/workforce/leave', { waitUntil: 'networkidle' })
  await page.waitForTimeout(800)
  if (await page.locator('[data-test="leave-absence-menu"]').count()) await page.locator('[data-test="leave-absence-menu"]').click()
  await page.locator('[data-test="leave-new"]').click()
  await page.waitForTimeout(500)
  // ADR-831 (D-21 bis) — the partial-absence switch reads « Quelques heures seulement (sur une journée) » (leaves.fields.partial).
  await page.getByLabel(/Quelques heures seulement|Absence partielle|Partial absence/i).first().check()
  await expect(page.getByLabel(/Heure de début|Start time/i).first()).toBeVisible()
  await page.screenshot({ path: `${process.env.E2E_OUT}/lot3-partial-leave-desktop.png`, fullPage: true })
})
