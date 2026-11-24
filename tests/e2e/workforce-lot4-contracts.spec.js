// ADR-894 (Lot 4) — contracts and amendments as a manager uses them : the contract sheet opens from the registry (same
// components as the person file), the amendment drawer STACKS over it, shows the provisions and before → after at the
// effective date, the amendment is created then cancelled with a reason (replayable) ; the documents area is filtered.
// Runs only against a marked clone (playwright.config.js / ADR-831).
import { test, expect } from '@playwright/test'
import { loginCompany } from './helpers.js'

test.use({ ignoreHTTPSErrors: true, timezoneId: 'Europe/Paris', locale: 'fr-FR' })

const inDays = n => { const d = new Date(); d.setDate(d.getDate() + n); return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}` }

test('registre → fiche contrat → avenant (avant/après) → annulation motivée', async ({ page }) => {
  test.setTimeout(150000)
  await loginCompany(page)
  await page.setViewportSize({ width: 1440, height: 1000 })
  await page.goto('/company/workforce/contracts', { waitUntil: 'networkidle' })
  const row = page.locator('tbody tr').filter({ hasText: /Actif/ }).first()
  await row.click()
  const sheet = page.locator('[data-test="contract-sheet"]')
  await expect(sheet).toBeVisible()
  await expect(sheet.locator('[data-test="contract-sheet-open-file"]')).toBeVisible()

  // close any amendment still open on this contract (the recipe stays replayable)
  for (let i = 0; i < 5; i++) {
    const c = sheet.locator('[data-test^="amendment-cancel-"]').first()
    if (!(await c.count())) break
    await c.click()
    await page.locator('[data-test="amendment-cancel-reason"] textarea').fill('E2E lot 4 : remise à zéro')
    await page.locator('[data-test="amendment-cancel-confirm"]').click()
    await page.waitForTimeout(1200)
  }

  const add = sheet.locator('[data-test="amendment-new"]')
  await add.waitFor({ state: 'visible' })
  await add.click()
  await page.locator('[data-test="amendment-date"] input').fill(inDays(12))
  await page.locator('[data-test="amendment-hours"] input').fill('31')
  // the drawer is ABOVE the sheet : its actions are reachable ; before → after is shown
  await expect(page.locator('[data-test="amendment-diff-weekly_hours"]')).toContainText('31 h')
  await page.locator('[data-test="amendment-disposition-position"]').click()
  await expect(page.locator('[data-test="amendment-diff-job_role_id"]')).toBeVisible()
  await page.locator('[data-test="amendment-disposition-position"]').click()
  const created = page.waitForResponse(r => /\/contracts\/\d+\/amendments$/.test(r.url()) && r.request().method() === 'POST')
  await page.locator('[data-test="amendment-create"]').click()
  expect((await created).status()).toBe(201)

  const item = sheet.locator('[data-test^="amendment-next-"]').first()
  await expect(item).toContainText(/document|soumettre/i)
  const cancel = sheet.locator('[data-test^="amendment-cancel-"]').first()
  await cancel.click()
  await page.locator('[data-test="amendment-cancel-reason"] textarea').fill('E2E lot 4')
  const cancelled = page.waitForResponse(r => /\/amendments\/\d+\/cancel$/.test(r.url()))
  await page.locator('[data-test="amendment-cancel-confirm"]').click()
  expect((await cancelled).status()).toBe(200)
})

test('fiche collaborateur : zone Documents filtrée', async ({ page }) => {
  test.setTimeout(120000)
  await loginCompany(page)
  await page.goto('/company/workforce/contracts', { waitUntil: 'networkidle' })
  await page.locator('tbody tr').filter({ hasText: /Actif/ }).first().click()
  await page.locator('[data-test="contract-sheet-open-file"]').click()
  await page.waitForURL(/\/company\/people\/employee-\d+/)
  await page.locator('[data-test="person-doc-filter"]').waitFor()
  await page.locator('[data-test="person-doc-filter-signatures"]').click()
  await expect(page.locator('[data-test="person-documents-requested-title"]')).toHaveCount(0)
  await page.locator('[data-test="person-doc-filter-all"]').click()
  await expect(page.locator('[data-test="person-doc-filter-all"]')).toHaveClass(/text-primary/)
})
