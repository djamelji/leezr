// ADR-905.2 — two real planning defects found while settling the historical E2E failures (regression proofs) :
//  1. the « ⋯ » menu of the planning header (secondary actions : Modèles view, bulk creation…) disappeared for good once
//     the page had shown the Modèles view (non-reactive slot test in TimeSpaceHeader) ;
//  2. on a day already holding shifts, the hour agenda left no room to draw a time range (a shift filled its column).
import { expect, test } from '@playwright/test'
import { apiRequest, loginCompany } from './helpers.js'

const SHOTS = 'docs/bmad/leezr-workforce-6/stabilisation-e2e/captures'

test('planning « ⋯ » comes back on the week view after the Modèles view', async ({ page }) => {
  await loginCompany(page)
  await page.setViewportSize({ width: 1440, height: 900 })
  await page.goto('/company/workforce/planning', { waitUntil: 'networkidle' })
  const more = page.locator('[data-test="planning-actions-more"]')
  await expect(more, '« ⋯ » on the week view').toBeVisible({ timeout: 15000 })
  await more.click()
  // ADR-962.28 (C-057) — the library left the planning : the menu links to its Réglages page, back returns with « ⋯ »
  await page.locator('[data-test="plan-open-library"]').click()
  await expect(page.locator('[data-test="template-new"]')).toBeVisible({ timeout: 10000 })
  await expect(more, 'no « ⋯ » on the library page (its own header)').toHaveCount(0)
  await page.goBack()
  await expect(more, '« ⋯ » is back on the week view').toBeVisible({ timeout: 10000 })
  await more.click()
  await expect(page.locator('[data-test="plan-open-library"]'), 'secondary actions reachable again').toBeVisible()
  await page.screenshot({ path: `${SHOTS}/905-2-menu-retour-semaine.png` })
})

test('a time range can be drawn on a day that already holds a shift', async ({ page }) => {
  await loginCompany(page)
  await page.setViewportSize({ width: 1440, height: 900 })
  // Self-contained : the day holds a shift over the very hours of the drag (09:00–12:00), created here, removed after.
  const today = await page.evaluate(() => { const d = new Date(); return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}` })
  const emps = (await apiRequest(page, { path: '/api/workforce/employees?per_page=40' })).json
  let shiftId = null
  for (const e of (emps.data ?? emps)) {
    const body = { employee_id: e.id, date: today, start_at: `${today} 09:00:00`, end_at: `${today} 12:00:00`, timezone: 'Europe/Paris' }
    let r = await apiRequest(page, { method: 'POST', path: '/api/workforce/planning/shifts', body })
    if (r.status === 422 && r.json?.code === 'overstaffing_requires_confirmation')
      r = await apiRequest(page, { method: 'POST', path: '/api/workforce/planning/shifts', body: { ...body, overstaffing_ack: r.json.signature } })
    if (r.status === 201) { shiftId = r.json.id; break }
  }
  expect(shiftId, 'a shift 09:00–12:00 today').toBeTruthy()
  await page.goto('/company/workforce/planning', { waitUntil: 'networkidle' })
  await page.locator('[data-test="plan-view-calendar"]').click()
  const agenda = page.locator('[data-test="day-style"] button', { hasText: /Agenda/ })
  await agenda.click()
  await page.locator('.fc-timegrid-slot-lane[data-time="09:00:00"]').first().waitFor()
  // G.1 (ADR-909) — real cause of the former flakiness : `scrollIntoViewIfNeeded` on 11:30 did not guarantee that the WHOLE
  // gesture 09:00 → 11:30 was inside the viewport ; with more content above (e.g. an overlap alert left by another spec of
  // the shard) the release point fell below the window (measured y = 951 for a 900 px viewport) : FullCalendar resolves no
  // range there. The range is now CENTRED, and both ends of the gesture are proven to be on the calendar before dragging.
  await page.locator('.fc-timegrid-slot-lane[data-time="10:00:00"]').first().evaluate(el => el.scrollIntoView({ block: 'center' }))
  await page.waitForTimeout(300)
  await expect(page.locator('.fc-timegrid-col:not(.fc-timegrid-axis) .fc-timegrid-event').first(), 'the day shows the shift created above').toBeVisible({ timeout: 15000 })
  const col = await page.locator('.fc-timegrid-col:not(.fc-timegrid-axis)').first().boundingBox()
  const events = await page.locator('.fc-timegrid-col:not(.fc-timegrid-axis) .fc-timegrid-col-events').first().boundingBox()
  expect(col.x + col.width - (events.x + events.width), 'a free band stays on the right of the column').toBeGreaterThanOrEqual(24)
  await page.screenshot({ path: `${SHOTS}/905-2-bande-libre.png` })
  const a = await page.locator('.fc-timegrid-slot-lane[data-time="09:00:00"]').first().boundingBox()
  const b = await page.locator('.fc-timegrid-slot-lane[data-time="11:30:00"]').first().boundingBox()
  const x = col.x + col.width - 12
  const onCalendar = ([px, py]) => !!document.elementFromPoint(px, py)?.closest('.fc-timegrid-body')
  expect(await page.evaluate(onCalendar, [x, a.y + 4]), 'the gesture starts on the calendar').toBe(true)
  expect(await page.evaluate(onCalendar, [x, b.y + b.height - 3]), 'the gesture ends on the calendar (inside the viewport, under no floating button)').toBe(true)
  await page.mouse.move(x, a.y + 4)
  await page.mouse.down()
  await page.mouse.move(x, a.y + 40, { steps: 5 })
  await page.mouse.move(x, b.y + b.height - 3, { steps: 8 })
  await page.mouse.up()
  await expect(page.locator('[data-test="shift-start"] input')).toHaveValue('09:00')
  await expect(page.locator('[data-test="shift-end"] input')).toHaveValue('12:00')
  await page.waitForTimeout(700) // drawer transition, for a readable proof
  await page.screenshot({ path: `${SHOTS}/905-2-plage-preremplie.png` })
  await apiRequest(page, { method: 'DELETE', path: `/api/workforce/planning/shifts/${shiftId}` })
})
