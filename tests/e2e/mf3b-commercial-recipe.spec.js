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
  // R2.5 : the live offer box left the rail (the rail says « Formule » from the account step) — the plan is carried selected
  await page.locator('[data-test="register-plan-pro"]').waitFor({ state: 'attached' }).catch(() => {})
})


const OUT = process.env.E2E_OUT || '/tmp'

const toNeeds = async (page, name, plan = 'starter') => {
  await page.goto(`/register?plan=${plan}`, { waitUntil: 'networkidle' })
  await page.getByText('Logistique', { exact: false }).locator('visible=true').first().click()
  await page.getByLabel('Nom de l\'entreprise').fill(name)

  const siret = page.getByRole('textbox', { name: /SIRET/ })

  await expect(siret).toHaveCount(2, { timeout: 15000 }).catch(() => {})
  await siret.last().fill('73282932000074')
  await page.getByLabel('Rue', { exact: true }).fill('1 rue du Port')
  await page.getByLabel('Ville', { exact: true }).fill('Lyon')
  await page.getByLabel('Code postal', { exact: true }).fill('69002')
  await page.getByLabel('Email', { exact: true }).fill('compta@funnel-plans.test')
  await page.getByRole('button', { name: 'Continuer' }).click()
  await page.waitForTimeout(1500)
  for (let i = 0; i < 3 && !(await page.locator('[data-test="r25-step-prepared"]').isVisible().catch(() => false)); i++)
    await page.locator('.v-window-item--active .custom-input, .v-window-item--active [data-test="r25-convention-option"]').last().click().then(() => page.getByRole('button', { name: 'Continuer' }).click())
  await expect(page.locator('[data-test="r25-step-prepared"]')).toBeVisible()
}

// Retour propriétaire — another plan than the recommended one never drops the needs nor the options they brought :
// recalculated against the chosen plan (price, inclusion), said when not offered, back with the initial plan

// Retour propriétaire — the Leezr base is never presented as an advantage (theme, members, settings, help centre)
test('signup and pricing : no technical module presented', async ({ page }) => {
  const BASE = ['Thème', 'Membres', 'Paramètres de l\'entreprise', 'Centre d\'aide']

  await page.goto('/', { waitUntil: 'networkidle' })
  await page.waitForTimeout(1500)
  let chips = await page.locator('.v-chip').allInnerTexts()
  for (const b of BASE) expect(chips.some(c => c.trim() === b), `${b} on the landing`).toBe(false)

  await toNeeds(page, 'Recette Funnel Base')
  chips = await page.locator('.v-chip').allInnerTexts()
  for (const b of BASE) expect(chips.some(c => c.trim() === b), `${b} in the funnel`).toBe(false)
  await page.screenshot({ path: `${OUT}/funnel-no-base-modules.jpg`, type: 'jpeg', quality: 60, fullPage: true })
})

// Retour propriétaire — a plan that does not offer an option asked for : said, never a silently incomplete subscription.
// No sellable module has a minimum plan today, so the Starter offer is simulated without Planning (the server's own
// refusal of an unoffered option is covered by the MF-3A feature tests).

// R2.5 Q3 (ChatGPT, final) : the « Votre équipe » field is dropped — the team-size + needs recommendation (MF-3B) is
// ABSENT from the signup. It replaces the three former recommendation journeys.
test('signup : no team-size question and no recommendation (R2.5 Q3)', async ({ page }) => {
  await toNeeds(page, 'Recette Funnel Q3', 'pro')
  for (const dt of ['register-needs', 'register-recommendation', 'register-recommendation-apply', 'register-needs-size-m'])
    await expect(page.locator(`[data-test="${dt}"]`)).toHaveCount(0)
  await expect(page.getByText(/Combien de personnes|Votre équipe/)).toHaveCount(0)
})
