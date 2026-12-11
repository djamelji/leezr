// Final Workforce recipe F01 — night work, in a browser, on a recipe clone only (fictitious data, removed afterwards).
// Precondition (recipe scene) : one published slot 19 Jan 22:00 → 20 Jan 06:00 (Paris) for Alice, punched 22:02 → 06:00.
// Checked in the HR session : the punch belongs to the night slot of the 19th (never to the 20th), the worked time is
// real (7 h 58), no presence incident (2 min is within the tolerance), the timesheet day carries the same figures and no
// late / early anomaly ; the employee file shows no incident.
import { expect, test } from '@playwright/test'
import { apiRequest, loginCompany } from './helpers.js'

const DB = process.env.E2E_DB_DATABASE
const EMPLOYEE = process.env.E2E_INCIDENT_EMPLOYEE

test.skip(!DB || !/^leezr_(audit|clone|recipe)/.test(DB) || !EMPLOYEE || !process.env.E2E_F01, 'needs a marked recipe clone and the F01 scene')

const SHOTS = 'docs/bmad/final-recipe'

test('F01 : a slot across midnight keeps its punch, its real duration and no false anomaly', async ({ page }) => {
  test.setTimeout(120000)
  await loginCompany(page)

  const day = await apiRequest(page, { method: 'GET', path: `/api/workforce/employees/${EMPLOYEE}/workday?date=2027-01-19` })
  expect(day.status).toBe(200)
  expect(day.json.totals.planned, 'planned 8 h across midnight').toBe(480)
  expect(day.json.totals.worked, 'real worked time').toBe(478)
  const next = await apiRequest(page, { method: 'GET', path: `/api/workforce/employees/${EMPLOYEE}/workday?date=2027-01-20` })
  expect(next.json.totals.worked, 'the night punch never counts on the 20th').toBe(0)

  const incidents = await apiRequest(page, { method: 'GET', path: `/api/workforce/planning/presence-incidents?employee_id=${EMPLOYEE}&status=all&from=2027-01-19&to=2027-01-20` })
  expect(incidents.json.incidents, 'no false late / early / unplanned').toEqual([])

  const sheet = await apiRequest(page, { method: 'POST', path: '/api/workforce/timesheets', body: { employee_id: Number(EMPLOYEE), period_start: '2027-01-19', period_end: '2027-01-20' } })
  expect(sheet.status, `timesheet generated (got ${sheet.status})`).toBeLessThan(300)
  const sheetId = sheet.json?.id ?? sheet.json?.data?.id ?? sheet.json?.timesheet?.id
  expect(sheetId).toBeTruthy()

  await page.goto(`/company/workforce/time/${sheetId}`, { waitUntil: 'load' })
  await page.waitForLoadState('networkidle')
  await expect(page.getByText(/7\s?h\s?58|7:58/).first(), 'the night worked time on the sheet').toBeVisible({ timeout: 15000 })
  // each civil day compares what is planned ON it with what is worked ON it : no false gap, no negative rest
  const lines = await apiRequest(page, { method: 'GET', path: `/api/workforce/timesheets/${sheetId}` })
  const rows = (lines.json.lines ?? lines.json.data?.lines ?? lines.json.timesheet?.lines ?? []).map(l => [String(l.date).slice(0, 10), l.planned_minutes, l.worked_minutes])
  expect(rows).toEqual([['2027-01-19', 120, 118], ['2027-01-20', 360, 360]])
  await expect(page.getByText(/−6h02|-6h02/)).toHaveCount(0)
  await expect(page.getByText(/constaté -7h58|constaté −7h58/)).toHaveCount(0)
  await expect(page.getByText(/Arrivée tardive|Départ anticipé/)).toHaveCount(0)
  await page.screenshot({ path: `${SHOTS}/f01-night-timesheet.png` })

  await page.goto(`/company/people/employee-${EMPLOYEE}/time`, { waitUntil: 'load' })
  const history = page.locator('[data-test="person-presence-history"]')
  await history.scrollIntoViewIfNeeded({ timeout: 15000 })
  await expect(history.locator('[data-test^="person-presence-row-"]')).toHaveCount(0)
})
