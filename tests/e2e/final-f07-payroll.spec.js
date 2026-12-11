// Final Workforce recipe F07 — one representative payroll path, in a browser, on a recipe clone only (fictitious data,
// removed afterwards). Scene (outside the browser) : Bob, week of 8 June 2026, shifts 09:00 → 17:00 ;
// Mon punched until 19:00 (beyond), Tue until 13:00. In the browser :
//   HR declares Tuesday afternoon absent (partial absence, unpaid type) on Bob's day ;
//   the June sheet is generated, read (beyond-threshold hours, partial absence), submitted, approved and LOCKED ;
//   a June payroll period is created and computed : Bob's line carries the worked time, the hours beyond and the absence ;
//   the calculated lines are exported (partial export : the other people of June are missing, the period stays open).
import { expect, test } from '@playwright/test'
import { apiRequest, clickAndExpectApi, loginCompany } from './helpers.js'

const DB = process.env.E2E_DB_DATABASE

test.skip(!DB || !/^leezr_(audit|clone|recipe)/.test(DB) || !process.env.E2E_F07, 'needs a marked recipe clone and the F07 scene')

const SHOTS = 'docs/bmad/final-recipe'
const EMPLOYEE = 3 // Bob
const FROM = '2026-06-01'
const TO = '2026-06-30'

async function setPicker(page, testid, iso) {
  const input = page.locator(`[data-test="${testid}"] input`).first()
  await input.waitFor({ state: 'attached', timeout: 10000 })
  await input.evaluate((el, d) => el._flatpickr.setDate(d, true), iso)
}

test('F07 : overtime + partial absence → locked sheet → payroll variables → export', async ({ page }) => {
  test.setTimeout(240000)
  await loginCompany(page, 'owner@leezr.test')

  // ── partial absence declared by HR on Bob's day ──
  const types = await apiRequest(page, { method: 'GET', path: '/api/workforce/leaves/types' })
  const typeRows = Array.isArray(types.json) ? types.json : (types.json?.data ?? types.json?.types ?? [])
  const unpaid = typeRows.find(t => t.code === 'unpaid')
  expect(unpaid, 'unpaid type').toBeTruthy()
  const decl = await apiRequest(page, { method: 'POST', path: `/api/workforce/employees/${EMPLOYEE}/workday/absence`,
    body: { date: '2026-06-09', leave_type_id: unpaid.id, from: '13:00', to: '17:00', reason: 'Recette F07 : après-midi absent' } })
  expect(decl.status, `partial absence declared (${decl.status} ${JSON.stringify(decl.json).slice(0, 200)})`).toBeLessThan(300)

  // ── the June sheet ──
  const sheet = await apiRequest(page, { method: 'POST', path: '/api/workforce/timesheets', body: { employee_id: EMPLOYEE, period_start: FROM, period_end: TO } })
  expect(sheet.status, `sheet generated (${sheet.status})`).toBeLessThan(300)
  const sheetId = sheet.json?.id ?? sheet.json?.data?.id ?? sheet.json?.timesheet?.id
  const detail = await apiRequest(page, { method: 'GET', path: `/api/workforce/timesheets/${sheetId}` })
  const lines = detail.json.lines ?? detail.json.data?.lines ?? detail.json.timesheet?.lines ?? []
  const day = d => lines.find(l => String(l.date).slice(0, 10) === d) ?? {}
  console.log('F07 sheet', JSON.stringify(['2026-06-08', '2026-06-09', '2026-06-10'].map(d => [d, day(d).planned_minutes, day(d).worked_minutes, day(d).daily_overtime_minutes, day(d).leave_minutes, day(d).leave_type_code])))
  expect(day('2026-06-08').worked_minutes, 'Monday 10 h worked').toBe(600)
  expect(day('2026-06-09').worked_minutes, 'Tuesday morning worked').toBe(240)
  expect(day('2026-06-09').leave_minutes, 'Tuesday afternoon absent').toBe(240)
  await page.goto(`/company/workforce/time/${sheetId}`, { waitUntil: 'networkidle' })
  await page.screenshot({ path: `${SHOTS}/f07-sheet.png` })

  for (const step of ['submit', 'approve', 'lock']) {
    const r = await apiRequest(page, { method: 'POST', path: `/api/workforce/timesheets/${sheetId}/${step}`, body: {} })
    expect(r.status, `sheet ${step} (${r.status} ${JSON.stringify(r.json).slice(0, 200)})`).toBeLessThan(300)
  }
  await page.reload({ waitUntil: 'networkidle' })
  await expect(page.getByText(/Verrouill/).first(), 'the sheet says it is locked').toBeVisible({ timeout: 15000 })

  // ── the June payroll period ──
  await page.goto('/company/workforce/payroll', { waitUntil: 'networkidle' })
  await page.locator('[data-test="pr-create-open"]').click()
  await page.waitForTimeout(800) // the form proposes the last elapsed month first ; then the June dates are chosen
  await setPicker(page, 'pr-start', FROM)
  await setPicker(page, 'pr-end', TO)
  const created = await clickAndExpectApi(page, { urlIncludes: '/workforce/payroll', method: 'POST' },
    () => page.locator('[data-test="pr-create-submit"]').click())
  const createdRun = await created.json()
  const id = createdRun.id
  expect(String(createdRun.period_start ?? createdRun.run?.period_start).slice(0, 10), 'the June period').toBe(FROM)
  expect(id, 'payroll run created').toBeTruthy()
  await page.goto(`/company/workforce/payroll/${id}`, { waitUntil: 'networkidle' })
  await clickAndExpectApi(page, { urlIncludes: `/payroll/${id}/compute`, method: 'POST' }, () => page.locator('[data-test="pr-compute"]').click())
  await page.goto(`/company/workforce/payroll/${id}`, { waitUntil: 'networkidle' })
  const computeCalc = page.locator('[data-test="pr-compute-calc"]')
  if (await computeCalc.count()) {
    await clickAndExpectApi(page, { urlIncludes: `/payroll/${id}/compute-calculations`, method: 'POST' }, () => computeCalc.click())
    await page.goto(`/company/workforce/payroll/${id}`, { waitUntil: 'networkidle' })
  }
  const run = await apiRequest(page, { method: 'GET', path: `/api/workforce/payroll/${id}/lines` })
  const runLines = Array.isArray(run.json) ? run.json : (run.json.data ?? run.json.lines ?? [])
  const bob = runLines.find(l => l.employee_id === EMPLOYEE) ?? {}
  console.log('F07 payroll line', JSON.stringify({ worked: bob.worked_minutes, overtime: bob.total_overtime_minutes, daily: bob.daily_overtime_minutes, weekly: bob.weekly_overtime_minutes, leave_minutes: bob.leave_minutes, unpaid: bob.unpaid_leave_days_hundredths }))
  expect(bob.worked_minutes, "Bob's worked time reaches payroll").toBe(600 + 240 + 3 * 480)
  expect(bob.total_overtime_minutes, 'the hours beyond reach payroll').toBeGreaterThan(0)
  expect([bob.leave_minutes, bob.unpaid_leave_days_hundredths], 'the unpaid Tuesday afternoon reaches payroll (4 h, half a day)').toEqual([240, 50])
  await page.screenshot({ path: `${SHOTS}/f07-payroll.png` })

  // ── the 6 h beyond are not valued (no validated rate, ADR-925) : Bob is blocked until HR decides them ──
  const person = page.locator('[data-test="pop-person-3"]')
  await expect(person, 'Bob is blocked by hours to decide').toBeVisible({ timeout: 15000 })
  await page.locator('[data-test="pop-hours-decide-3"]').click()
  await page.locator('[data-test="pop-hours-decision"] input[type="radio"]').first().check()
  await page.locator('[data-test="pop-hours-note"] input').fill('Recette F07 : heures transmises pour valorisation')
  await clickAndExpectApi(page, { urlIncludes: `/payroll/${id}/hours-decisions`, method: 'POST' }, () => page.locator('[data-test="pop-hours-confirm"]').click())
  await page.goto(`/company/workforce/payroll/${id}`, { waitUntil: 'networkidle' })
  await expect(page.locator('[data-test="pop-calculated"]')).toContainText('1')

  // ── export of the calculated lines (the period is incomplete : partial export, never closed) ──
  const download = page.waitForEvent('download', { timeout: 15000 })
  await clickAndExpectApi(page, { urlIncludes: `/payroll/${id}/partial-export`, method: 'POST' }, () => page.locator('[data-test="pop-partial"]').click())
  expect((await download).suggestedFilename()).toMatch(/partiel-P\d+\.json$/)
})
