// ADR-914 audit (temporary, NOT committed) — scenarios 11 (sick leave + supporting document), 13 (extension) and
// 18 (contractor acts) played with real gestures on the MARKED clone leezr_audit_fa1. Writes only on the clone.
import fs from 'node:fs'
import { execFileSync } from 'node:child_process'
import { expect, test } from '@playwright/test'
import { loginCompany } from '../helpers.js'
import { CLONE_ENV } from '../recipe-fixtures'

test.skip(!process.env.AUDIT_PASSWORD_FILE, 'audit only')
test.use({ locale: 'fr-FR' })
const PASSWORD = fs.readFileSync(process.env.AUDIT_PASSWORD_FILE, 'utf8').trim()
const OUT = `${process.env.E2E_OUT}/s914`
const RUN = Date.now().toString(36)
const iso = d => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
const sql = q => execFileSync('mysql', ['-uroot', '-N', CLONE_ENV.DB_DATABASE, '-e', q]).toString().trim()
const shot = (page, n) => page.screenshot({ path: `${OUT}/${n}.jpg`, type: 'jpeg', quality: 60, fullPage: true })
const api = (page, path, method = 'GET', body = null) => page.evaluate(async ([p, m, b]) => {
  const cid = JSON.parse(decodeURIComponent((document.cookie.match(/(?:^|; )currentCompanyId=([^;]+)/) || [])[1] || 'null'))
  const xsrf = decodeURIComponent((document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/) || [])[1] || '')
  const r = await fetch('/api' + p, { method: m, credentials: 'include', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': xsrf, ...(cid ? { 'X-Company-Id': String(cid) } : {}) }, body: b ? JSON.stringify(b) : undefined })

  return { status: r.status, body: await r.json().catch(() => ({})) }
}, [path, method, body])
const setPicker = async (page, testid, d) => {
  const input = page.locator(`[data-test="${testid}"] input`).first()
  await input.waitFor({ state: 'attached', timeout: 10000 })
  await input.evaluate((el, v) => { el._flatpickr.setDate(v, true) }, d)
}
const pickFirst = async (page, testid, text = null) => {
  await page.locator(`[data-test="${testid}"]`).click()
  const items = page.locator('.v-overlay--active .v-list-item')
  await (text ? items.filter({ hasText: text }) : items).first().click()
}

test.beforeAll(() => fs.mkdirSync(OUT, { recursive: true }))

test('11 + 13 — arrêt maladie déclaré, justificatif exigé, puis prolongé', async ({ page }) => {
  test.setTimeout(5 * 60 * 1000)
  page.setDefaultTimeout(20000)
  await page.setViewportSize({ width: 1440, height: 900 })
  await loginCompany(page, 'owner@leezr.test', PASSWORD)
  await page.goto('/company/workforce/leave', { waitUntil: 'networkidle' })
  if (await page.locator('[data-test="leave-absence-menu"]').count()) await page.locator('[data-test="leave-absence-menu"]').click()
  await page.locator('[data-test="leave-new"]').click()
  await pickFirst(page, 'leave-employee', 'Bob')
  await pickFirst(page, 'leave-type', 'Arrêt maladie (recette)')
  const from = new Date('2027-03-01T00:00:00'); from.setDate(from.getDate() + (parseInt(RUN.slice(-2), 36) % 20) * 7)
  const to = new Date(from); to.setDate(to.getDate() + 1)
  await setPicker(page, 'leave-from', iso(from))
  await setPicker(page, 'leave-to', iso(to))
  await shot(page, '11-declaration')
  const [lr] = await Promise.all([
    page.waitForResponse(r => /\/api\/workforce\/leaves$/.test(r.url()) && r.request().method() === 'POST'),
    page.locator('[data-test="leave-submit"]').click(),
  ])
  expect(lr.status(), (await lr.text()).slice(0, 200)).toBe(201)
  const leave = await lr.json()
  if (leave.status === 'pending' && await page.locator(`[data-test="leave-approve-${leave.id}"]`).count()) {
    await page.locator(`[data-test="leave-approve-${leave.id}"]`).click()
    await page.locator('[data-test="leave-confirm"]').click()
    await page.waitForTimeout(1200)
  }

  // the HR queue shows the file : document expected, with its deadline
  await page.goto('/company/workforce/leave/files', { waitUntil: 'networkidle' })
  await page.locator('[data-test="absence-queue-all"]').click().catch(() => {})
  await page.waitForTimeout(800)
  await page.locator(`[data-test="absence-queue-open-${leave.id}"]`).click()
  await expect(page.locator('[data-test="absence-file-justification"]')).toBeVisible()
  await expect(page.locator('[data-test="absence-file-due"]')).toBeVisible()
  await shot(page, '11-dossier-justificatif-exige')

  // 13 — extension : new end date + reason, from the same file
  const until = new Date(to); until.setDate(until.getDate() + 3)
  await setPicker(page, 'absence-file-extend-to', iso(until))
  await page.locator('[data-test="absence-file-extend-reason"] input').fill('Prolongation par le médecin (recette)')
  const [ex] = await Promise.all([
    page.waitForResponse(r => new RegExp(`/absences/${leave.id}/extend$`).test(r.url())),
    page.locator('[data-test="absence-file-extend"]').click(),
  ])
  expect(ex.status(), (await ex.text()).slice(0, 200)).toBeLessThan(300)
  await page.waitForTimeout(1000)
  await shot(page, '13-prolongee')
  const after = sql(`select date_to from workforce_leave_requests where id=${leave.id}`)
  const children = sql(`select count(*) from workforce_leave_requests where employee_id=${leave.employee_id} and date_from > '${iso(to)}' and date_from <= '${iso(until)}'`)
  console.log('S13', JSON.stringify({ leave: leave.id, date_to_before: iso(to), date_to_after: after, extension_rows: children, extend_response: (await ex.json().catch(() => ({}))) }).slice(0, 600))
  expect(after >= iso(until) || Number(children) > 0, 'the absence covers the extended period').toBe(true)
})

test('18 — prestations d’un indépendant : type, déclaration, validation, export séparé', async ({ page, browser }) => {
  test.setTimeout(5 * 60 * 1000)
  page.setDefaultTimeout(20000)
  const emp = Number(sql(`select e.id from workforce_employees e join users u on u.id=e.user_id where u.email='salarie@leezr.test' and e.company_id=1`))
  expect(emp).toBeGreaterThan(0)
  await page.setViewportSize({ width: 1440, height: 900 })
  await loginCompany(page, 'owner@leezr.test', PASSWORD)

  // HR : act type created in the Workforce settings (real gestures)
  await page.goto('/company/workforce/settings/timetracking', { waitUntil: 'networkidle' })
  await page.locator('[data-test="acts-settings"]').scrollIntoViewIfNeeded()
  await page.locator('[data-test="acts-type-add"]').click()
  await page.locator('[data-test="acts-type-name"] input').fill(`Livraison recette ${RUN}`)
  await page.locator('[data-test="acts-type-unit"] input').fill('livraison')
  await page.locator('[data-test="acts-type-save"]').click()
  await page.waitForTimeout(1200)
  await shot(page, '18-type-cree')
  const typeId = Number(sql(`select id from workforce_act_types where company_id=1 and name='Livraison recette ${RUN}'`))
  expect(typeId).toBeGreaterThan(0)
  const rate = await api(page, '/workforce/acts/rates', 'POST', { act_type_id: typeId, scope: 'company', amount: 12.5, currency: 'EUR', effective_from: '2026-01-01' })
  expect(rate.status, JSON.stringify(rate.body).slice(0, 200)).toBeLessThan(300)
  const st = await api(page, `/workforce/employees/${emp}/worker-status`, 'PUT', { worker_status: 'independent', reason: 'recette ADR-914', confirm_incoherence: true })
  console.log('S18 status', st.status, JSON.stringify(st.body).slice(0, 300))
  expect(st.status).toBeLessThan(300)
  const pol = await api(page, '/workforce/time-policies', 'POST', { name: `Prestations recette ${RUN}`, mode: 'D', acts_tracking: true, validation: 'manager' })
  console.log('S18 policy', pol.status, JSON.stringify(pol.body).slice(0, 200))
  expect(pol.status).toBeLessThan(300)
  const polId = pol.body.policy?.id || pol.body.id
  const asg = await api(page, '/workforce/time-policies/assign', 'POST', { scope: 'employee', scope_id: emp, policy_id: polId, effective_from: iso(new Date()), reason: 'recette ADR-914' })
  console.log('S18 assign', asg.status, JSON.stringify(asg.body).slice(0, 200))
  expect(asg.status).toBeLessThan(300)

  // the contractor declares from « Mon espace » (own browser, mobile)
  const ctx = await browser.newContext({ viewport: { width: 390, height: 844 }, locale: 'fr-FR' })
  const me = await ctx.newPage()
  await loginCompany(me, 'salarie@leezr.test', PASSWORD)
  await me.goto('/company/workforce/me', { waitUntil: 'networkidle' })
  await me.locator('[data-test="my-acts"]').scrollIntoViewIfNeeded()
  await pickFirst(me, 'my-acts-type', `Livraison recette ${RUN}`)
  await me.locator('[data-test="my-acts-quantity"] input').fill('3')
  const [dr] = await Promise.all([
    me.waitForResponse(r => /\/workforce\/me\/acts$/.test(r.url()) && r.request().method() === 'POST'),
    me.locator('[data-test="my-acts-send"]').click(),
  ])
  expect(dr.status(), (await dr.text()).slice(0, 200)).toBeLessThan(300)
  await me.waitForTimeout(800)
  await shot(me, '18-declaree-mobile')
  const leaveTypes = await api(me, '/workforce/me/leave-balances').catch(() => null)
  await ctx.close()

  // HR decides, then the settlement export carries it and the payroll export does not
  const rec = sql(`select concat(id, ',', lock_version) from workforce_act_records where act_type_id=${typeId} order by id desc limit 1`).split(',').map(Number)
  const dec = await api(page, `/workforce/acts/${rec[0]}/decide`, 'POST', { approve: true, version: rec[1] })
  expect(dec.status, JSON.stringify(dec.body).slice(0, 200)).toBeLessThan(300)
  const today = iso(new Date())
  const settle = await api(page, `/workforce/acts/export?from=${today}&to=${today}&kind=settlement&format=json`)
  const payroll = await api(page, `/workforce/acts/export?from=${today}&to=${today}&kind=payroll&format=json`)
  console.log('S18 exports', JSON.stringify({ settlement: settle.body.rows?.filter(r => JSON.stringify(r).includes(String(RUN))).length ?? settle.body.rows?.length, payroll_rows_for_type: payroll.body.rows?.filter(r => JSON.stringify(r).includes(`recette ${RUN}`)).length, leave_balances_status: leaveTypes?.status }))
  expect(settle.status).toBe(200)
  expect(JSON.stringify(settle.body.rows || [])).toContain(`recette ${RUN}`)
  expect(JSON.stringify(payroll.body.rows || [])).not.toContain(`recette ${RUN}`)

  // restore the clone persona (status back to employee)
  await api(page, `/workforce/employees/${emp}/worker-status`, 'PUT', { worker_status: 'employee', reason: 'fin de recette ADR-914', confirm_incoherence: true })
})
