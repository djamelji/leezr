// @ts-check
// DOC-SIGN-01 — owner's bug, real journey on a marked recipe clone (scripts/recipe/reference-env.sh) :
// employee record → amendment (avenant) → document → electronic signature → HR cancels the amendment from the record.
// Two sessions are open at the same time : HR (employee record) and the EMPLOYEE (« Mes signatures »). Expected : the
// request is cancelled, the employee's row leaves « to sign » WITHOUT a reload, counters / documents registry follow,
// the document stays in the file (history). Fixtures : DOCSIGN_EMPLOYEE_EMAIL (an employee of Leezr Logistics with an
// account and an active contract), password of the campaign (AUDIT_PASSWORD_FILE).
import { test, expect } from '@playwright/test'
import { apiRequest, FIXTURE_PASSWORD, loginCompany, openPersonRubric } from './helpers.js'
import { REF } from './recipe-refs.js'

const OWNER = process.env.DOCSIGN_OWNER_EMAIL || 'owner@leezr.test'
const EMPLOYEE = process.env.DOCSIGN_EMPLOYEE_EMAIL
const SHOTS = process.env.DOCSIGN_SHOTS || 'test-results/doc-sign-01'
const PHASE = process.env.DOCSIGN_PHASE || 'after' // before | after (label of the screenshots)

test.describe.configure({ mode: 'serial' })

test('cancelling an amendment on the employee record cancels its pending signature everywhere (two sessions)', async ({ browser }) => {
  test.skip(!EMPLOYEE, 'DOCSIGN_EMPLOYEE_EMAIL required')
  test.setTimeout(240_000)
  const employeeId = REF.employee[EMPLOYEE]
  expect(employeeId, 'the fixture employee exists on the clone').toBeTruthy()

  const hrCtx = await browser.newContext()
  const empCtx = await browser.newContext()
  const hr = await hrCtx.newPage()
  const emp = await empCtx.newPage()
  await loginCompany(hr, OWNER, FIXTURE_PASSWORD)
  await loginCompany(emp, EMPLOYEE, FIXTURE_PASSWORD)

  // ── HR prepares the amendment through the real API of the record (same calls as the amendment timeline) ──
  const contracts = (await apiRequest(hr, { path: `/api/workforce/employees/${employeeId}/contracts` })).json
  const list = Array.isArray(contracts) ? contracts : (contracts?.contracts || contracts?.data || [])
  const contract = list.find(c => c.status === 'active' && c.is_current) || list.find(c => c.status === 'active')
  expect(contract, 'an active contract').toBeTruthy()
  const created = await apiRequest(hr, { method: 'POST', path: `/api/workforce/employees/${employeeId}/contracts/${contract.id}/amendments`,
    body: { type: 'working_time', effective_date: '2027-03-01', changes: { weekly_hours: 30 } } })
  expect(created.status, JSON.stringify(created.json)).toBe(201)
  let a = created.json.amendment
  const base = `/api/workforce/employees/${employeeId}/amendments/${a.id}`
  a = (await apiRequest(hr, { method: 'POST', path: `${base}/document`, body: { expected_version: a.version } })).json.amendment
  const sent = await apiRequest(hr, { method: 'POST', path: `${base}/request-signature`, body: { expected_version: a.version } })
  expect(sent.status, JSON.stringify(sent.json)).toBe(200)
  a = sent.json.amendment
  const requestId = a.signature_request_id

  // ── the employee's session : « Mes signatures » shows it to sign ──
  await emp.goto('/company/my-space/signatures')
  const row = emp.locator(`[data-test="my-signature-state-${(await myRow(emp, requestId)).id}"]`)
  await expect(row).toBeVisible({ timeout: 20_000 })
  const before = (await row.innerText()).trim()
  await emp.screenshot({ path: `${SHOTS}/${PHASE}-1-employee-to-sign.png`, fullPage: true })

  // ── HR session : employee record → Documents & contrats → cancel the amendment (real UI) ──
  await hr.goto(`/company/people/employee-${employeeId}`)
  await openPersonRubric(hr, 'Contrat')
  await hr.locator(`[data-test="amendment-cancel-${a.id}"]`).click()
  await hr.locator('[data-test="amendment-cancel-reason"] input, [data-test="amendment-cancel-reason"] textarea').first().fill('Erreur de saisie — recette DOC-SIGN-01')
  await Promise.all([
    hr.waitForResponse(r => r.url().includes(`/amendments/${a.id}/cancel`) && r.request().method() === 'POST'),
    hr.locator('[data-test="amendment-cancel-confirm"]').click(),
  ])
  // the record's own sections (generated documents, signatures) of the ACTING session, never reloaded
  let hrPendingLeft = -1
  for (let i = 0; i < 10; i++) {
    await hr.waitForTimeout(1000)
    hrPendingLeft = await hr.getByText(/^(En attente|En attente de signature)$/).count()
    if (hrPendingLeft === 0) break
  }
  await hr.screenshot({ path: `${SHOTS}/${PHASE}-2-hr-record-after-cancel.png`, fullPage: true })

  // ── truth of the engine ──
  const req = (await apiRequest(hr, { path: `/api/workforce/signature/${requestId}` })).json
  const space = (await apiRequest(emp, { path: '/api/profile/space' })).json
  const priorities = (await apiRequest(hr, { path: '/api/workforce/dashboard/priorities' })).json
  const docs = (await apiRequest(hr, { path: `/api/workforce/documents/by-employee/${employeeId}` })).json.documents
  const doc = docs.find(d => d.id === a.document_id)
  const result = {
    phase: PHASE, request_status: req.status, hr_record_pending_labels_left: hrPendingLeft, employee_row_before: before,
    signatures_to_sign: space.counts.signatures_to_sign,
    priorities_pending: (priorities.priorities || []).find(p => p.key === 'signatures_pending')?.count ?? 0,
    document_in_file: !!doc, document_signature_state: doc?.signature_status,
  }

  // ── the employee's OPEN page, never reloaded : does its row leave « to sign » by itself (live feed) ? ──
  let employeeRowAfter = null
  try {
    await expect(row).not.toHaveText(before, { timeout: 40_000 })
    employeeRowAfter = (await row.innerText()).trim()
  }
  catch { employeeRowAfter = `${(await row.innerText()).trim()} (unchanged after 40 s, no reload)` }
  result.employee_row_after_without_reload = employeeRowAfter
  // the « Signatures » tab badge (to-sign counter of the personal space) on the same, never reloaded, page
  await emp.waitForTimeout(2000)
  result.employee_tab_badge_without_reload = ((await emp.getByRole('tab', { name: /Signatures/ }).first().innerText()).match(/\d+/) || ['0'])[0]
  await emp.screenshot({ path: `${SHOTS}/${PHASE}-3-employee-after-cancel-no-reload.png`, fullPage: true })

  // documents registry (generated view)
  await hr.goto('/company/documents/people?view=generated')
  await hr.waitForTimeout(2500)
  await hr.screenshot({ path: `${SHOTS}/${PHASE}-4-documents-generated.png`, fullPage: true })

  console.log('DOC-SIGN-01 RESULT', JSON.stringify(result))
  if (PHASE === 'after') {
    expect(result.request_status).toBe('cancelled')
    expect(result.signatures_to_sign).toBe(0)
    expect(result.document_in_file).toBe(true)
    expect(result.document_signature_state).toBe('cancelled')
    expect(employeeRowAfter).not.toContain('unchanged')
    expect(result.employee_tab_badge_without_reload).toBe('0')
    expect(result.hr_record_pending_labels_left).toBe(0)
  }
  await hrCtx.close()
  await empCtx.close()
})

async function myRow(page, requestId) {
  for (let i = 0; i < 10; i++) {
    const rows = (await apiRequest(page, { path: '/api/workforce/signature/me' })).json?.signatures || []
    const r = rows.find(x => x.request_id === requestId)
    if (r) return r
    await page.waitForTimeout(1000)
  }
  throw new Error(`request ${requestId} not in « Mes signatures »`)
}
