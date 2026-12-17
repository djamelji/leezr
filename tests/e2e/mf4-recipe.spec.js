import { expect } from '@playwright/test'
import { test } from './support/guarded.js'
import { loginPlatform } from './helpers.js'

/*
 * MF-4 — recipe of the trade studio on the marked clone : three fictitious trades created from Platform (no deploy),
 * the restaurant one declares its populations, activities and acts ; the studio overview and the catalogue card say
 * the same progress. Idempotent : a trade already created is reopened, not duplicated.
 *   E2E_BASE_URL=http://127.0.0.1:8983 E2E_DB_DATABASE=leezr_recipe_md1 E2E_OUT=<dir> E2E_TAG=after npx playwright test tests/e2e/mf4-recipe.spec.js
 */
test.skip(!process.env.E2E_BASE_URL, 'recipe clone only')
test.use({ locale: 'fr-FR' })
test.setTimeout(6 * 60 * 1000)

const OUT = process.env.E2E_OUT || '/tmp'
const TAG = process.env.E2E_TAG || 'after'

const TRADES = [
  { key: 'restauration_fiction', label: 'Restauration (fiction)', sector: 'Hôtellerie-restauration', description: 'Restaurants, brasseries et traiteurs.' },
  { key: 'beaute_fiction', label: 'Beauté (fiction)', sector: 'Coiffure et esthétique', description: 'Salons de coiffure et instituts de beauté.' },
  { key: 'commerce_fiction', label: 'Commerce (fiction)', sector: 'Commerce de détail', description: 'Magasins et boutiques de proximité.' },
]

const dt = id => `[data-test="${id}"]`

const shot = (page, name, fullPage = true) => page.screenshot({ path: `${OUT}/${TAG}-${name}.jpg`, type: 'jpeg', quality: 60, fullPage })

// the app's own theme switcher (the account preference re-applies the theme at load)
async function setTheme(page, name) {
  // R2.2 : the theme switcher sits in the top bar's tools menu (« Plus d'outils ») at every width
  if (!(await page.getByRole('button', { name: 'Thème d\'affichage' }).first().isVisible()))
    await page.locator('[data-test="navbar-more"]').first().click()
  await page.getByRole('button', { name: 'Thème d\'affichage' }).first().click()
  await page.getByRole('option', { name }).or(page.getByRole('listitem').filter({ hasText: new RegExp(`^${name}$`, 'i') })).first().click()
  if (await page.locator('[data-test="navbar-more"][aria-expanded="true"]').count())
    await page.keyboard.press('Escape')
  await page.waitForTimeout(700)
}

async function api(page, path) {
  return page.evaluate(async u => {
    const r = await fetch(u, { headers: { Accept: 'application/json' }, credentials: 'include' })

    return r.ok ? r.json() : null
  }, `/api/platform${path}`)
}

test('trades created from Platform, restaurant capabilities declared', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 })
  await loginPlatform(page)
  await page.goto('/platform/catalog/jobdomains', { waitUntil: 'networkidle' })

  for (const trade of TRADES) {
    const existing = (await api(page, '/jobdomains'))?.jobdomains?.find(j => j.key === trade.key)
    if (existing) continue
    await page.goto('/platform/catalog/jobdomains', { waitUntil: 'networkidle' })
    await page.locator(dt('jd-create')).click()
    await page.locator(dt('jd-create-label')).locator('input').fill(trade.label)
    await page.locator(dt('jd-create-sector')).locator('input').fill(trade.sector)
    await page.locator(dt('jd-create-description')).locator('textarea').first().fill(trade.description)
    await expect(page.locator(dt('jd-create-key')).locator('input')).toHaveValue(trade.key)
    if (trade.key === 'restauration_fiction') await shot(page, 'create-dialog', false)
    await page.locator(dt('jd-create-submit')).click()
    await page.waitForURL(/\/platform\/jobdomains\/\d+\/overview/)
    await expect(page.locator(dt('jd-steps'))).toBeVisible()
  }

  const all = (await api(page, '/jobdomains')).jobdomains
  const resto = all.find(j => j.key === 'restauration_fiction')

  // a freshly created trade : identity complete, specific populations optional, functions to do
  await page.goto(`/platform/jobdomains/${resto.id}/overview`, { waitUntil: 'networkidle' })
  await expect(page.locator(dt('jd-step-identity'))).toHaveAttribute('data-state', 'done')
  await expect(page.locator(dt('jd-step-functions'))).toHaveAttribute('data-state', 'todo')

  // declare the restaurant's capabilities in « Activités et populations » (once)
  await page.goto(`/platform/jobdomains/${resto.id}/population`, { waitUntil: 'networkidle' })
  await expect(page.locator(dt('jd-population'))).toBeVisible()
  if (await page.locator(dt('jd-dimensions-empty')).isVisible()) {
    await page.locator(dt('jd-dimension-add')).click()
    await page.locator(dt('jd-dimension-label')).locator('input').fill('Zone de service')
    await page.locator(dt('jd-dimension-value-0')).locator('input').fill('Salle')
    await page.locator(dt('jd-dimension-value-1')).locator('input').fill('Cuisine')
    await shot(page, 'population-dialog', false)
    await page.locator(dt('jd-dimension-apply')).click()
    await page.locator(dt('jd-activity-input')).locator('input').fill('Service en salle')
    await page.locator(dt('jd-activity-add')).click()
    await page.locator(dt('jd-activity-input')).locator('input').fill('Préparation en cuisine')
    await page.locator(dt('jd-activity-add')).click()
    await page.locator(dt('jd-act-add')).click()
    await page.locator(dt('jd-act-0')).getByLabel('Acte').fill('Prestation traiteur')
    await page.locator(dt('jd-act-0')).getByLabel('Unité').fill('prestation')
    await page.locator(dt('jd-population-save')).click()
    await expect(page.locator(dt('jd-population-origin'))).toHaveText(/Ajusté pour ce métier/)
  }
  await expect(page.locator(dt('jd-dimension-zone_de_service'))).toBeVisible()
  await shot(page, 'population')

  const caps = await api(page, `/jobdomains/${resto.id}/capabilities`)

  expect(caps.capabilities.population.dimensions.map(d => d.key)).toContain('zone_de_service')
  expect(caps.capabilities.act_presets.map(a => a.key)).toContain('prestation_traiteur')

  // the overview counts it ; the catalogue card says the same progress
  await page.goto(`/platform/jobdomains/${resto.id}/overview`, { waitUntil: 'networkidle' })
  await expect(page.locator(dt('jd-step-population'))).toHaveAttribute('data-state', 'done')

  const progress = await api(page, `/jobdomains/${resto.id}/studio`)

  await shot(page, 'overview-restaurant')
  await page.goto('/platform/catalog/jobdomains', { waitUntil: 'networkidle' })
  await expect(page.locator(dt('jd-card-readiness-restauration_fiction'))).toContainText(`${progress.done}/${progress.total}`)
  for (const t of TRADES) await expect(page.locator(dt(`jd-card-${t.key}`))).toBeVisible()
  await shot(page, 'index')

  // logistics unchanged : its transport populations come from its own declaration
  const logi = all.find(j => j.key === 'logistique')
  const lcaps = await api(page, `/jobdomains/${logi.id}/capabilities`)

  expect(lcaps.capabilities.population.dimensions.map(d => d.key)).toEqual(['staff_group', 'driving_job', 'vehicle_class'])
  await page.goto(`/platform/jobdomains/${logi.id}/overview`, { waitUntil: 'networkidle' })
  await shot(page, 'overview-logistique')
  await page.goto(`/platform/jobdomains/${logi.id}/population`, { waitUntil: 'networkidle' })
  await shot(page, 'population-logistique')

  // mobile and dark
  await page.setViewportSize({ width: 390, height: 844 })
  await page.goto(`/platform/jobdomains/${resto.id}/overview`, { waitUntil: 'networkidle' })
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1)).toBe(true)
  await shot(page, 'overview-mobile')
  await page.setViewportSize({ width: 1440, height: 900 })
  await setTheme(page, 'dark')
  await shot(page, 'overview-dark')
  await page.goto(`/platform/jobdomains/${resto.id}/population`, { waitUntil: 'networkidle' })
  await shot(page, 'population-dark')
  await setTheme(page, 'light')
})
