// Final Workforce recipe F02 — RTT, in a browser, on a recipe clone only (fictitious data, restored afterwards).
// Precondition (outside the browser) : the RTT type is « to configure » ; the monthly acquisition of the last elapsed
// month has run and credited NO RTT (checked by the recipe script). In the browser :
//   HR configures the RTT explicitly (its agreement's figure — M-D.1, none proposed — and the month the right applies
//   from) → the elapsed month is credited ;
//   the employee requests one RTT day, HR approves → the balance drops ; paid leave is untouched (checked outside).
import { expect, test } from '@playwright/test'
import { apiRequest, loginCompany } from './helpers.js'

const DB = process.env.E2E_DB_DATABASE

test.skip(!DB || !/^leezr_(audit|clone|recipe)/.test(DB) || !process.env.E2E_F02, 'needs a marked recipe clone and the F02 precondition')

const SHOTS = 'docs/bmad/final-recipe'
const EMPLOYEE = 3 // Bob

async function rtt(page) {
  const res = await apiRequest(page, { method: 'GET', path: `/api/workforce/employees/${EMPLOYEE}/leave-balances` })
  expect(res.status).toBe(200)
  const rows = Array.isArray(res.json) ? res.json : (res.json?.data ?? [])
  const row = rows.find(r => r.leave_type_code === 'rtt')

  return row ? (row.usable ?? row.available ?? 0) : 0
}

test('F02 : RTT acquired only once configured, then requested and consumed', async ({ browser }) => {
  test.setTimeout(180000)
  const ownerCtx = await browser.newContext()
  const bobCtx = await browser.newContext()
  const owner = await ownerCtx.newPage()
  const bob = await bobCtx.newPage()
  try {
    await loginCompany(owner, 'owner@leezr.test')
    await loginCompany(bob, 'bob@leezr.test')
    expect(await rtt(owner), 'not configured : nothing acquired').toBe(0)

    // ── HR configures the RTT explicitly ──
    await owner.goto('/company/workforce/leave/config', { waitUntil: 'load' })
    await owner.waitForLoadState('networkidle')
    const flag = owner.locator('[data-test="acquisition-to-configure-rtt"]')
    // M-D.1 : the list shows no figure for an RTT still to decide (the stored 12 days were never the Company's)
    await expect(owner.locator('[data-test="entitlement-to-decide-rtt"]')).toBeVisible({ timeout: 15000 })
    await expect(flag, 'the type says it is to configure').toBeVisible({ timeout: 15000 })
    await owner.screenshot({ path: `${SHOTS}/f02-rtt-to-configure.png` })
    await owner.locator('tr', { has: flag }).getByRole('button', { name: /Modifier|Edit/ }).first().click()
    const drawer = owner.locator('.v-navigation-drawer--active').last()
    // the month the right applies from : the current month is proposed (the browser's December 2026), in the app's language
    await expect(drawer.locator('[data-test="acquisition-from"]')).toContainText(/décembre 2026/i)
    // the type's policy is a decision of the Company (ADR-962.69) : the document rule and the payroll effect are chosen
    await drawer.locator('[data-test="absence-policy-justification"]').click()
    await owner.getByRole('option', { name: 'Non requis' }).first().click()
    await drawer.locator('[data-test="absence-policy-payroll"]').click()
    await owner.getByRole('option', { name: 'Rémunérée' }).first().click()
    // M-D.1 : no figure proposed — the field opens EMPTY ; opening the acquisition without the agreement's figure is refused
    const days = drawer.locator('[data-test="leave-type-entitlement"] input')
    await expect(days).toBeEnabled()
    await expect(days).toHaveValue('')
    let sent = 0
    const count = r => { if (/\/workforce\/leaves\/types\/\d+$/.test(r.url()) && r.method() === 'PUT') sent++ }
    owner.on('request', count)
    await drawer.locator('button[type="submit"]').click()
    await expect(drawer.locator('[data-test="leave-type-entitlement"]')).toContainText(/nombre de jours prévu par votre accord/)
    await expect(days).toBeInViewport()
    expect(sent, 'nothing sent without the figure (the server refuses it too)').toBe(0)
    owner.off('request', count)
    await owner.screenshot({ path: `${SHOTS}/f02-rtt-figure-required.png` })
    await days.fill('12') // the recipe's FICTITIOUS agreement figure — Leezr proposes none
    const saved = owner.waitForResponse(r => /\/workforce\/leaves\/types\/\d+$/.test(r.url()) && r.request().method() === 'PUT')
    await drawer.locator('button[type="submit"]').click()
    expect((await saved).status(), 'configuration saved').toBeLessThan(300)
    await expect(flag).toHaveCount(0, { timeout: 15000 })
    const acquired = await rtt(owner)
    expect(acquired, 'the elapsed month is credited once configured').toBeGreaterThan(0)

    // ── the employee requests one RTT day, HR approves ──
    await bob.goto('/company/my-space/absences', { waitUntil: 'networkidle' })
    await bob.locator('[data-test="me-request-leave"]').click()
    await bob.locator('[data-test="me-leave-type"]').click()
    await bob.getByRole('option', { name: /^RTT/ }).first().click()
    await bob.locator('[data-test="me-leave-from"] input').fill('2027-02-01')
    await bob.locator('[data-test="me-leave-to"] input').fill('2027-02-01')
    await bob.locator('[data-test="me-leave-days"] input').fill('1')
    await bob.locator('[data-test="me-leave-reason"] textarea').first().fill('Recette F02 : RTT')
    await expect(bob.locator('[data-test="me-leave-balance"]')).toContainText(/Solde disponible/)
    await bob.screenshot({ path: `${SHOTS}/f02-rtt-request-mobile-or-desktop.png` })
    const created = bob.waitForResponse(r => r.url().endsWith('/api/workforce/me/leaves') && r.request().method() === 'POST')
    await bob.locator('[data-test="me-leave-submit"]').click()
    expect((await created).status(), 'RTT request created').toBe(201)

    const pending = await apiRequest(owner, { method: 'GET', path: '/api/workforce/leaves?status=pending' })
    const rows = Array.isArray(pending.json) ? pending.json : (pending.json?.data ?? [])
    const req = rows.find(r => r.employee_id === EMPLOYEE && (r.reason || '').includes('Recette F02'))
    expect(req, 'pending RTT request found').toBeTruthy()
    const approve = await apiRequest(owner, { method: 'POST', path: `/api/workforce/leaves/${req.id}/approve` })
    expect(approve.status).toBeLessThan(400)
    expect(await rtt(owner), 'one day consumed').toBe(acquired - 100)
  }
  finally {
    await ownerCtx.close()
    await bobCtx.close()
  }
})
