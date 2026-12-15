import { expect, test } from './support/guarded.js'

/*
 * MF-3B — commercial rebuild, browser recipe on the marked recipe clone (ADR-830/831 ; never the DEV).
 *   E2E_BASE_URL=http://127.0.0.1:8983 E2E_DB_DATABASE=leezr_recipe_md1 npx playwright test tests/e2e/mf3b-commercial-recipe.spec.js --reporter=line
 */
test.skip(!process.env.E2E_BASE_URL, 'recipe clone only')
test.use({ locale: 'fr-FR' })
test.setTimeout(3 * 60 * 1000)

test.beforeEach(async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 })
})

test('public pricing : real plans, per-employee options never shown as charged, plan carried to the signup', async ({ page }) => {
  await page.goto('/', { waitUntil: 'networkidle' })
  await page.locator('[data-test="landing-nav-pricing"]').click()
  await expect(page.locator('[data-test="landing-plan-pro"]')).toBeVisible()
  await expect(page.locator('[data-test="landing-option-workforce_payroll"]')).toContainText('Sans supplément aujourd\'hui')
  await expect(page.locator('[data-test="landing-option-workforce_leave"]')).toContainText('19,00')
  await page.locator('[data-test="landing-pricing-yearly"] input').check({ force: true })
  await expect(page.locator('[data-test="landing-plan-pro"]')).toContainText('290,00')
  await page.locator('[data-test="landing-plan-cta-pro"]').click()
  await expect(page).toHaveURL(/\/register\?plan=pro&interval=yearly/)
  await expect(page.locator('[data-test="register-live-offer"]')).toContainText('Pro')
})

test('signup : size + needs give ONE recommendation, applied on click, its requirements and price in view', async ({ page }) => {
  await page.goto('/register?plan=starter', { waitUntil: 'networkidle' })
  await page.getByText('Logistique', { exact: false }).first().click()
  await page.getByLabel('Nom de l\'entreprise').fill('Recette MF3B Funnel')

  const siret = page.getByRole('textbox', { name: /SIRET/ })

  await expect(siret).toHaveCount(2, { timeout: 15000 }).catch(() => {})
  await siret.last().fill('73282932000074')
  await page.getByLabel('Rue', { exact: true }).fill('1 rue du Port')
  await page.getByLabel('Ville', { exact: true }).fill('Lyon')
  await page.getByLabel('Code postal', { exact: true }).fill('69002')
  await page.getByLabel('Email', { exact: true }).fill('compta@mf3b.test')
  await expect(page.locator('[data-test="register-company-optional"]')).toBeVisible() // optional details folded
  await page.getByRole('button', { name: 'Suivant' }).click()
  await page.waitForTimeout(1500)
  for (let i = 0; i < 3 && !(await page.locator('[data-test="register-needs"]').isVisible().catch(() => false)); i++)
    await page.locator('.v-window-item--active .custom-input').last().click().then(() => page.getByRole('button', { name: 'Suivant' }).click())

  await expect(page.locator('[data-test="register-recommendation"]')).toHaveCount(0) // nothing before the person answers
  await page.locator('[data-test="register-needs-size-m"]').click()
  await page.locator('[data-test="register-need-planning"]').click()
  await page.locator('[data-test="register-need-payroll"]').click()

  const reco = page.locator('[data-test="register-recommendation"]')

  await expect(reco).toContainText('Pro')
  await expect(reco).toContainText('Absences et congés') // the paid requirement of Paie, said
  await expect(page.locator('[data-test="register-live-offer"]')).toContainText('Starter') // not applied behind the person's back
  await page.locator('[data-test="register-recommendation-apply"]').click()
  await expect(reco).toContainText('Recommandation appliquée')

  const offer = page.locator('[data-test="register-live-offer"]')

  await expect(offer).toContainText('Pro')
  await expect(offer).toContainText('Planning')
  await expect(offer).toContainText('Absences et congés')
  await expect(page.locator('[data-test="register-live-offer-total"]')).toContainText('77,00') // 29 + 29 + 19, HT
  await page.screenshot({ path: `${process.env.E2E_OUT || '/tmp'}/mf3b-funnel-recommendation.jpg`, type: 'jpeg', quality: 60, fullPage: true })
})
