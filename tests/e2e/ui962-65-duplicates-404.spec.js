// ADR-962.65 — the owner's two anomalies : (1) a person already known to the Company cannot get a second HR record —
// the add form says who it is and opens their file ; (2) unknown addresses keep a signed-in person in their own space
// (Platform operator → Platform home, never the public index ; Company user → their home) ; a missing invoice says so.
import { execFileSync } from 'node:child_process'
import { expect, test } from '@playwright/test'
import { loginCompany, loginPlatform } from './helpers.js'

const DB = process.env.E2E_DB_DATABASE
const tinker = php => execFileSync('php', ['artisan', 'tinker', `--execute=${php}`], { env: { ...process.env, DB_DATABASE: DB }, encoding: 'utf8' }).trim().split('\n').pop()
const shot = (page, name) => page.screenshot({ path: `docs/bmad/ui962-h5/adr96265-${name}.png`, fullPage: false })

test.describe.configure({ mode: 'serial' })
test.skip(!DB || !/^leezr_(audit|clone|recipe)/.test(DB), 'needs a marked recipe clone')

const openAdd = async page => {
  await page.goto('/company/people', { waitUntil: 'load' })
  await page.waitForLoadState('networkidle')
  await page.locator('[data-test="people-add"]').click()
  await page.locator('[data-test="people-add-quick"]').click({ timeout: 5000 }).catch(() => {}) // ADR-894.1 : menu (full hire · quick add)
}

test('a person already on staff : no second record, the form opens their file', async ({ page }) => {
  await loginCompany(page)
  const companyId = await page.evaluate(() => document.cookie.match(/currentCompanyId=(\d+)/)?.[1])
  const target = JSON.parse(tinker(`$e=\\App\\Core\\Workforce\\Employee::withoutGlobalScopes()->where('company_id',${companyId})->where('status','!=','terminated')->whereNotNull('email')->orderBy('id')->first(); echo json_encode(['id'=>$e->id,'email'=>$e->email,'n'=>\\App\\Core\\Workforce\\Employee::withoutGlobalScopes()->where('company_id',${companyId})->count()]);`))

  await openAdd(page)
  await page.locator('[data-test="person-add-first-name"] input').fill('Doublon')
  await page.locator('[data-test="person-add-last-name"] input').fill('Recette')
  await page.locator('[data-test="person-add-access-no"] input').check()
  await page.locator('[data-test="person-add-more"]').click()
  await page.locator('[data-test="person-add-drawer"] input[type="email"]').fill(target.email.toUpperCase())
  await page.locator('[data-test="person-add-submit"]').click()

  const alert = page.locator('[data-test="person-add-duplicate"]')
  await expect(alert).toBeVisible({ timeout: 15000 })
  await shot(page, '1-duplicate-detected')
  expect(Number(tinker(`echo \\App\\Core\\Workforce\\Employee::withoutGlobalScopes()->where('company_id',${companyId})->count();`))).toBe(target.n)

  await page.locator('[data-test="person-add-duplicate-open"]').click()
  await page.waitForURL(new RegExp(`/company/people/employee-${target.id}`))
})

test('a former employee : the form leads to their file, where the rehire is offered and allowed', async ({ page }) => {
  await loginCompany(page)
  const companyId = await page.evaluate(() => document.cookie.match(/currentCompanyId=(\d+)/)?.[1])
  const id = tinker(`$e=\\App\\Core\\Workforce\\Employee::create(['company_id'=>${companyId},'employee_number'=>'R65-'.uniqid(),'first_name'=>'Ancien','last_name'=>'Recette65','email'=>'ancien.recette65@leezr.test','status'=>'terminated','hire_date'=>'2025-01-01','termination_date'=>'2025-06-30']); echo $e->id;`)
  try {
    await openAdd(page)
    await page.locator('[data-test="person-add-first-name"] input').fill('Ancien')
    await page.locator('[data-test="person-add-last-name"] input').fill('Recette65')
    await page.locator('[data-test="person-add-access-no"] input').check()
    await page.locator('[data-test="person-add-more"]').click()
    await page.locator('[data-test="person-add-drawer"] input[type="email"]').fill('ancien.recette65@leezr.test')
    await page.locator('[data-test="person-add-submit"]').click()
    await expect(page.locator('[data-test="person-add-duplicate"]')).toContainText('ancien collaborateur')
    await page.locator('[data-test="person-add-duplicate-open"]').click()
    await page.waitForURL(new RegExp(`/company/people/employee-${id}`))
    await page.waitForLoadState('networkidle')
    await page.locator('[data-test="person-rehire-btn"]').click()
    await expect(page.locator('[data-test="person-rehire-confirm"]')).toBeVisible()
    await shot(page, '4-former-rehire-offered')
  }
  finally {
    tinker(`\\App\\Core\\Workforce\\Employee::withoutGlobalScopes()->where('email','ancien.recette65@leezr.test')->forceDelete(); echo 1;`)
  }
})

test('company user : unknown addresses stay in their space ; a missing invoice says so (phone)', async ({ page }) => {
  await loginCompany(page)
  await page.goto('/une-adresse-inconnue', { waitUntil: 'load' })
  await expect(page.locator('[data-testid="not-found-company-home"]')).toHaveAttribute('href', '/home')

  await page.goto('/company/une-adresse-inconnue', { waitUntil: 'load' })
  await expect(page.locator('[data-testid="company-not-found"]')).toBeVisible()

  await page.setViewportSize({ width: 390, height: 844 })
  await page.goto('/company/billing/invoices/99999999', { waitUntil: 'load' })
  await page.waitForLoadState('networkidle')
  await expect(page.getByText('Facture introuvable').first()).toBeVisible({ timeout: 15000 })
  await expect(page.getByRole('button', { name: 'Retour à la facturation' })).toBeVisible()
  await expect(page.getByRole('button', { name: /Réessayer/ })).toHaveCount(0) // not an error to retry
  await shot(page, '2-invoice-not-found-phone')
})

test('platform operator : an unknown address leads back to the Platform, never to the public index', async ({ page }) => {
  await loginPlatform(page)
  await page.goto('/une-adresse-inconnue', { waitUntil: 'load' })
  const btn = page.locator('[data-testid="not-found-platform-home"]')
  await expect(btn).toHaveAttribute('href', '/platform')
  await expect(btn).toBeVisible()
  await page.waitForLoadState('networkidle')
  await shot(page, '3-platform-unknown')
  await btn.click()
  await page.waitForURL(/\/platform(\/|$)/)
})

test('visitor : the public page, unchanged', async ({ page }) => {
  await page.goto('/une-adresse-inconnue', { waitUntil: 'load' })
  await expect(page.locator('[data-testid="not-found-public-home"]')).toHaveAttribute('href', '/')
})
