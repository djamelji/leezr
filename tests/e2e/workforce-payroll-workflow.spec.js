// @ts-check
import { execFileSync } from 'node:child_process'
import { expect, test } from '@playwright/test'
import { loginCompany, clickAndExpectApi, apiRequest } from './helpers'

// Payroll run lifecycle driven by the manager (owner) on the isolated local base:
//   create run → compute → (compute-calculations) → validate → export (JSON).
// Each step is a real API call + a UI status transition; final state persists.
// NO real payment is ever involved — the furthest step is a JSON export that only flips the
// run status to 'exported'. DSN submission and official payslips are explicitly NOT touched.
// Replayable via a targeted reset (e2e:reset-payroll).

const FROM = '2026-04-01'
const TO = '2026-04-30'

test.beforeAll(() => {
  execFileSync('php', ['artisan', 'e2e:reset-payroll', '--company=1', `--from=${FROM}`, `--to=${TO}`],
    { cwd: process.cwd(), stdio: 'pipe' })
  // Prepare real payroll data: a LOCKED timesheet for Bob (who has an active monthly
  // compensation plan) so compute produces a genuine payroll line → validate/export are reachable.
  execFileSync('php', ['artisan', 'e2e:prepare-payroll', '--employee=3', '--company=1', `--from=${FROM}`, `--to=${TO}`],
    { cwd: process.cwd(), stdio: 'pipe' })
})
test.beforeEach(() => test.setTimeout(120000))

async function setPicker(page, testid, iso) {
  const input = page.locator(`[data-test="${testid}"] input`).first()
  await input.waitFor({ state: 'attached', timeout: 10000 })
  await input.evaluate((el, d) => el._flatpickr.setDate(d, true), iso)
}

async function runStatus(page, id) {
  const res = await apiRequest(page, { method: 'GET', path: `/api/workforce/payroll/${id}` })

  return res.json?.status ?? res.json?.run?.status
}

test('create run → compute → refusals of an incomplete period → partial export (persisted, no payment)', async ({ page }) => {
  await loginCompany(page, 'owner@leezr.test')
  await page.goto('/company/workforce/payroll', { waitUntil: 'networkidle' })
  await page.waitForTimeout(1500)
  const stats = await apiRequest(page, { method: 'GET', path: '/api/workforce/payroll/statistics' })
  expect(stats.status).toBe(200)
  const calendar = stats.json.calendar
  expect(calendar.periods).toBeInstanceOf(Array)
  if (calendar.periods.length) {
    const first = calendar.periods[0].period_start
    await page.locator(`[data-test="pr-period-${first}"]`).click()
    await expect(page.locator('[data-test="pr-prefilled"]')).toBeVisible()
    await page.locator('[data-test="pr-create-close"]').click()
    await expect(page.locator('[data-test="pr-create-submit"]')).not.toBeInViewport()
  }

  // ─── Create run ─────────────────────────────────────────────────────────────
  await page.locator('[data-test="pr-create-open"]').click()
  await page.waitForTimeout(500)
  await setPicker(page, 'pr-start', FROM)
  await setPicker(page, 'pr-end', TO)
  const created = await clickAndExpectApi(page, { urlIncludes: '/workforce/payroll', method: 'POST' },
    () => page.locator('[data-test="pr-create-submit"]').click())
  const run = await created.json()
  const id = run.id
  expect(id, 'created payroll run id').toBeTruthy()

  // Lands on the detail page (draft).
  await page.waitForTimeout(1500)
  expect(await runStatus(page, id), 'run starts draft').toBe('draft')

  // ─── Compute (draft → computed) ──────────────────────────────────────────────
  await page.goto(`/company/workforce/payroll/${id}`, { waitUntil: 'networkidle' })
  await page.waitForTimeout(1200)
  await clickAndExpectApi(page, { urlIncludes: `/payroll/${id}/compute`, method: 'POST' },
    () => page.locator('[data-test="pr-compute"]').click())
  await page.waitForTimeout(1500)
  expect(await runStatus(page, id), 'run computed').toBe('computed')

  // compute-calculations is conditional (only when no calculations yet); run it if present.
  await page.goto(`/company/workforce/payroll/${id}`, { waitUntil: 'networkidle' })
  await page.waitForTimeout(1200)
  const computeCalc = page.locator('[data-test="pr-compute-calc"]')
  if (await computeCalc.count()) {
    await clickAndExpectApi(page, { urlIncludes: `/payroll/${id}/compute-calculations`, method: 'POST' },
      () => computeCalc.click())
    await page.waitForTimeout(1500)
    await page.goto(`/company/workforce/payroll/${id}`, { waitUntil: 'networkidle' })
    await page.waitForTimeout(1200)
  }

  // ─── ADR-910 R0 (GA-01) — an incomplete period is NEVER validated, not even with a note ──────────
  // Only Bob is prepared ; the other expected people are missing : the button stays disabled, the API refuses.
  await expect(page.locator('[data-test="payroll-population"]')).toBeVisible({ timeout: 10000 })
  await expect(page.locator('[data-test="counting-panel"]')).toHaveCount(1)
  await expect(page.locator('[data-test="pr-drafts-require-validation"]')).toBeVisible()
  await expect(page.locator('[data-test="pr-validate-open"]')).toBeDisabled()
  const refused = await apiRequest(page, { method: 'POST', path: `/api/workforce/payroll/${id}/validate`, body: { validation_note: 'ok' } })
  expect(refused.status, 'a note never validates an incomplete period').toBe(422)
  const draft = await apiRequest(page, { method: 'POST', path: '/api/workforce/documents/payslip-drafts', body: { payroll_run_id: id } })
  expect(draft.status, 'even a draft requires validation').toBe(422)
  // ─── ADR-910 R1.1 — the period cannot be emptied by exclusions ─────────────────────────────────
  // « no paid activity » is no longer a reason ; a declared circuit needs a reference AND another person's approval
  const pop = await apiRequest(page, { method: 'GET', path: `/api/workforce/payroll/${id}/population` })
  const missing = (pop.json?.people || []).filter(x => x.state === 'missing')
  expect(missing.length, 'people remain to prepare').toBeGreaterThan(0)
  const noActivity = await apiRequest(page, { method: 'POST', path: `/api/workforce/payroll/${id}/exclusions`, body: { employee_id: missing[0].employee_id, reason: 'no_activity', note: 'E2E : aucune activité sur la période' } })
  expect(noActivity.status, '« no activity » is refused').toBe(422)
  const noRef = await apiRequest(page, { method: 'POST', path: `/api/workforce/payroll/${id}/exclusions`, body: { employee_id: missing[0].employee_id, reason: 'other_payroll_circuit', note: 'E2E : payé par une autre entité' } })
  expect(noRef.status, 'a declared circuit without reference is refused').toBe(422)
  const declared = await apiRequest(page, { method: 'POST', path: `/api/workforce/payroll/${id}/exclusions`, body: { employee_id: missing[0].employee_id, reason: 'other_payroll_circuit', note: 'E2E : payé par une autre entité', reference: 'E2E-CONV-1' } })
  if (declared.status === 200) {
    // pending until ANOTHER person approves ; its author cannot
    expect(declared.json.people.find(x => x.employee_id === missing[0].employee_id).state).toBe('pending_exclusion')
    expect(declared.json.people.find(x => x.employee_id === missing[0].employee_id).needs_other_approver).toBe(true)
    const self = await apiRequest(page, { method: 'POST', path: `/api/workforce/payroll/${id}/exclusions/${missing[0].employee_id}/approve` })
    expect(self.status, 'no self-approval').toBe(422)
  }
  else {
    expect(declared.json?.message, 'refused only because Leezr records this person\'s time').toMatch(/temps|time/i)
  }
  const stillRefused = await apiRequest(page, { method: 'POST', path: `/api/workforce/payroll/${id}/validate`, body: { validation_note: 'ok' } })
  expect(stillRefused.status, 'still incomplete').toBe(422)

  // ─── Partial export from the screen : the calculated lines only, the period stays open ─────────
  await page.goto(`/company/workforce/payroll/${id}`, { waitUntil: 'networkidle' })
  await page.waitForTimeout(1200)
  await expect(page.locator('[data-test="pop-verdict"]')).not.toContainText(/est complète|is complete/)
  if (declared.status === 200) {
    await expect(page.locator(`[data-test="pop-approve-${missing[0].employee_id}"]`)).toHaveCount(0)
    await page.locator(`[data-test="pop-handoff-${missing[0].employee_id}"]`).click()
    const request = page.locator('[data-test="pop-request"]')
    await expect(request.locator('textarea').first()).toHaveValue(new RegExp(missing[0].name))
    await request.getByRole('button', { name: /Fermer|Close/i }).click()
    await expect(request).toBeHidden()
  }
  const download = page.waitForEvent('download', { timeout: 15000 })
  await clickAndExpectApi(page, { urlIncludes: `/payroll/${id}/partial-export`, method: 'POST' },
    () => page.locator('[data-test="pop-partial"]').click())
  expect((await download).suggestedFilename()).toMatch(/partiel-P\d+\.json$/)
  await page.waitForTimeout(800)
  expect(await runStatus(page, id), 'a partial export never closes the period').toBe('computed')
  await expect(page.locator('[data-test="pr-validate-open"]')).toBeDisabled()
})
