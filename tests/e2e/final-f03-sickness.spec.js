// Final Workforce recipe F03 — sickness, in a browser, on a recipe clone only (fictitious data, restored afterwards).
// On the clone the « Congé maladie » type is a legacy seed whose policy the Company has not confirmed (ADR-962.69/70) :
//   HR confirms its policy (category Maladie, document required, extension possible) ;
//   HR declares the sick leave on the employee's day ; the employee sends the medical certificate from the absence file, then extends it ;
//   HR finds the file in the queue, accepts the document and approves.
import { expect, test } from '@playwright/test'
import { apiRequest, loginCompany } from './helpers.js'

const DB = process.env.E2E_DB_DATABASE

test.skip(!DB || !/^leezr_(audit|clone|recipe)/.test(DB) || !process.env.E2E_F03, 'needs a marked recipe clone and the F03 snapshot')

const SHOTS = 'docs/bmad/final-recipe'
const EMPLOYEE = 3 // Bob

test('F03 : sickness declared, certificate sent, extended, reviewed by HR', async ({ browser }) => {
  test.setTimeout(180000)
  const ownerCtx = await browser.newContext()
  const bobCtx = await browser.newContext()
  const owner = await ownerCtx.newPage()
  const bob = await bobCtx.newPage()
  try {
    await loginCompany(owner, 'owner@leezr.test')
    await loginCompany(bob, 'bob@leezr.test')

    // ── HR confirms the policy of the sickness type ──
    await owner.goto('/company/workforce/leave/config', { waitUntil: 'load' })
    await owner.waitForLoadState('networkidle')
    const row = owner.locator('tr', { hasText: 'Congé maladie' }).first()
    await expect(row).toBeVisible({ timeout: 15000 })
    await row.getByRole('button', { name: /Modifier|Edit/ }).first().click()
    const drawer = owner.locator('.v-navigation-drawer--active').last()
    await drawer.locator('[data-test="absence-policy-category"]').click()
    await owner.getByRole('option', { name: 'Maladie', exact: true }).first().click()
    await drawer.locator('[data-test="absence-policy-justification"]').click()
    await owner.getByRole('option', { name: 'Obligatoire' }).first().click()
    const ext = drawer.getByLabel('Prolongation possible')
    if (!(await ext.isChecked())) await ext.check()
    const saved = owner.waitForResponse(r => /\/workforce\/leaves\/types\/\d+$/.test(r.url()) && r.request().method() === 'PUT')
    await drawer.locator('button[type="submit"]').click()
    expect((await saved).status(), 'policy saved').toBeLessThan(300)

    // ── HR declares the sick leave on Bob's day (a non-balance absence is never declared for oneself, ADR-910 R2 ;
    //    the workday drawer posts exactly this) ──
    const types = await apiRequest(owner, { method: 'GET', path: '/api/workforce/leaves/types' })
    const typeRows = Array.isArray(types.json) ? types.json : (types.json?.data ?? types.json?.types ?? [])
    const sick = typeRows.find(t => t.code === 'sick_leave')
    expect(sick, 'sick leave type').toBeTruthy()
    const decl = await apiRequest(owner, { method: 'POST', path: `/api/workforce/employees/${EMPLOYEE}/workday/absence`,
      body: { date: '2027-03-08', date_to: '2027-03-09', leave_type_id: sick.id, reason: 'Recette F03 : arrêt maladie' } })
    expect(decl.status, `sick leave declared (got ${decl.status} ${JSON.stringify(decl.json).slice(0, 200)})`).toBeLessThan(300)
    const leaveId = decl.json.leave_request_id
    expect(leaveId, 'leave id').toBeTruthy()

    // ── the employee sends the certificate from the absence file ──
    await bob.goto('/company/my-space/absences', { waitUntil: 'networkidle' })
    await bob.locator(`[data-test="my-absence-open-${leaveId}"]`).click()
    const file = bob.locator('[data-test="absence-file"]').last()
    await expect(file).toBeVisible({ timeout: 15000 })
    await expect(file.locator('[data-test="absence-file-justification"]'), 'the document is said to be required').toBeVisible()
    await file.locator('[data-test="absence-file-input"] input[type="file"], input[type="file"]').first()
      .setInputFiles({ name: 'arret-de-travail.pdf', mimeType: 'application/pdf', buffer: Buffer.from('%PDF-1.4\n% recette F03\n') })
    const sent = bob.waitForResponse(r => r.url().includes(`/workforce/absences/${leaveId}/documents`) && r.request().method() === 'POST')
    await file.locator('[data-test="absence-file-send"]').click()
    expect((await sent).status(), 'certificate sent').toBeLessThan(300)

    // ── the employee extends the sick leave ──
    // the application date field (flatpickr, typed in the screen's format, then confirmed)
    const until = file.locator('[data-test="absence-file-extend-to"] input:visible').first()
    await until.click()
    await until.pressSequentially('12/03/2027')
    await until.press('Enter')
    await file.locator('[data-test="absence-file-extend-reason"] textarea, [data-test="absence-file-extend-reason"] input').first().fill('Prolongation recette F03')
    const extended = bob.waitForResponse(r => r.url().includes(`/workforce/absences/${leaveId}/extend`))
    await file.locator('[data-test="absence-file-extend"]').click()
    expect((await extended).status(), 'extension filed').toBe(201)
    await bob.screenshot({ path: `${SHOTS}/f03-sickness-file-employee.png` })

    // ── HR : the file is in the queue, the document is accepted, the absence approved ──
    await owner.goto('/company/workforce/leave/files', { waitUntil: 'networkidle' })
    await expect(owner.locator('[data-test="absence-queue"]')).toBeVisible({ timeout: 15000 })
    const all = owner.locator('[data-test="absence-queue-all"]')
    if (await all.count()) await all.click()
    await owner.locator(`[data-test="absence-queue-open-${leaveId}"]`).click()
    const hr = owner.locator('[data-test="absence-file"]').last()
    await expect(hr).toBeVisible({ timeout: 15000 })
    const accept = hr.locator('[data-test^="absence-file-accept-"]').first()
    await expect(accept).toBeVisible()
    const reviewed = owner.waitForResponse(r => /\/documents\/\d+\/review$/.test(r.url()))
    await accept.click()
    expect((await reviewed).status(), 'document accepted').toBeLessThan(300)
    await owner.screenshot({ path: `${SHOTS}/f03-sickness-file-hr.png` })

    // the declarer (owner) validates this type : the declaration was approved at once (pending only otherwise)
    if (decl.json.status === 'pending') expect((await apiRequest(owner, { method: 'POST', path: `/api/workforce/leaves/${leaveId}/approve` })).status).toBeLessThan(400)
    const show = await apiRequest(owner, { method: 'GET', path: `/api/workforce/absences/${leaveId}` })
    expect(show.status).toBe(200)
    expect(JSON.stringify(show.json), 'the extension is linked to the file').toContain('2027-03-12')
  }
  finally {
    await ownerCtx.close()
    await bobCtx.close()
  }
})
