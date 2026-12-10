// ADR-962.67 — the Leezr role (access) and the professional position (work) are two things :
// (1) adding a person asks the position first, then the access ; the basic access role is preselected ;
// (2) under an active contract the position changes through a dated amendment (« Changer de poste » opens it,
//     on « position », saying the access does not change) ; the direct edit is locked unless correcting with a reason.
import { execFileSync } from 'node:child_process'
import { expect, test } from '@playwright/test'
import { loginCompany } from './helpers.js'

const DB = process.env.E2E_DB_DATABASE
const tinker = php => execFileSync('php', ['artisan', 'tinker', `--execute=${php}`], { env: { ...process.env, DB_DATABASE: DB }, encoding: 'utf8' }).trim().split('\n').pop()
const shot = (page, name) => page.screenshot({ path: `docs/bmad/ui962-h5/adr96267-${name}.png`, fullPage: false })

test.describe.configure({ mode: 'serial' })
test.skip(!DB || !/^leezr_(audit|clone|recipe)/.test(DB), 'needs a marked recipe clone')

test('adding a person : position first, then access with the basic role preselected', async ({ page }) => {
  await loginCompany(page)
  const companyId = await page.evaluate(() => document.cookie.match(/currentCompanyId=(\d+)/)?.[1])
  const basic = tinker(`echo optional(\\App\\Company\\RBAC\\CompanyRole::defaultAccess(${companyId}))->name ?? '';`)
  await page.goto('/company/people', { waitUntil: 'load' })
  await page.waitForLoadState('networkidle')
  await page.locator('[data-test="people-add"]').click()
  await page.locator('[data-test="people-add-quick"]').click({ timeout: 5000 }).catch(() => {})
  const drawer = page.locator('[data-test="person-add-drawer"]')
  const position = drawer.locator('[data-test="person-add-position"]')
  const access = drawer.locator('[data-test="person-add-access"]')
  await expect(position).toBeVisible({ timeout: 15000 })
  await expect(access).toBeVisible()
  const [py, ay] = [(await position.boundingBox()).y, (await access.boundingBox()).y]
  expect(py).toBeLessThan(ay)
  await expect(drawer).toContainText('Sans effet sur ses accès à Leezr')
  await drawer.locator('[data-test="person-add-access-yes"]').click()
  const role = drawer.locator('[data-test="person-add-role"]')
  await expect(role).toBeVisible()
  if (basic) await expect(role).toContainText(basic)
  await expect(drawer).toContainText("Ce qu'elle peut voir et faire dans l'application")
  await shot(page, 'add-drawer')
})

test('under an active contract : change of position by amendment, correction only with a reason', async ({ page }) => {
  await loginCompany(page)
  const companyId = await page.evaluate(() => document.cookie.match(/currentCompanyId=(\d+)/)?.[1])
  const id = tinker(`echo \\App\\Core\\Workforce\\Employee::withoutGlobalScopes()->where('company_id',${companyId})->where('status','active')->whereHas('contracts', fn($q)=>$q->withoutGlobalScopes()->where('is_current',1)->where('status','active'))->orderBy('id')->value('id');`)
  expect(Number(id)).toBeGreaterThan(0)
  await page.goto(`/company/people/employee-${id}`, { waitUntil: 'load' })
  await page.locator('[data-test="person-edit"]').click({ timeout: 30000 })
  const select = page.locator('[data-test="employment-job-role"]').first()
  await expect(select).toBeVisible({ timeout: 15000 })
  await expect(select.locator('input').first()).toBeDisabled()
  await expect(page.getByText('Un contrat est en cours : le poste change par avenant daté.')).toBeVisible()
  const correct = page.locator('[data-test="employment-correct-position"]')
  await expect(correct).toBeVisible()
  await correct.click()
  await expect(page.locator('[data-test="employment-correction-reason"]')).toBeVisible()
  await expect(select.locator('input').first()).toBeEnabled()
  await shot(page, 'file-correction')
  await page.locator('[data-test="employment-change-position"]').click()
  await expect(page.locator('[data-test="amendment-position-no-access-change"]')).toBeVisible({ timeout: 15000 })
  await shot(page, 'file-amendment')
})
