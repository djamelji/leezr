import { test, expect } from './support/guarded.js'
import AxeBuilder from '@axe-core/playwright'
import { FIXTURE_PASSWORD, loginPlatform } from './helpers.js'

/*
 * MF-6 — /register as the entry into Leezr : captures (before / after) of the real signup path, desktop and phone, on
 * the marked recipe clone only. Nothing is submitted : the path stops at the account step.
 *   E2E_BASE_URL=http://127.0.0.1:8983 E2E_DB_DATABASE=leezr_recipe_md1 E2E_OUT=<dir> E2E_TAG=before npx playwright test tests/e2e/mf6-register-captures.spec.js
 */
test.skip(!process.env.E2E_BASE_URL, 'recipe clone only')
test.use({ locale: 'fr-FR' })
test.setTimeout(4 * 60 * 1000)

const OUT = process.env.E2E_OUT || '/tmp'
const TAG = process.env.E2E_TAG || 'before'

for (const [label, width, height] of [['desktop', 1440, 900], ['mobile', 390, 844]]) {
  test(`register path — ${label}`, async ({ page }) => {
    const errors = []
    page.on('pageerror', e => errors.push(e.message))
    await page.setViewportSize({ width, height })
    const shot = async (name, fullPage = false) => {
      await page.waitForTimeout(700)
      await page.screenshot({ path: `${OUT}/${TAG}-reg-${label}-${name}.jpg`, type: 'jpeg', quality: 70, fullPage })
    }

    await page.goto('/register', { waitUntil: 'networkidle' })
    await shot('1-arrival')
    await page.getByText('Logistique', { exact: false }).first().click()
    await page.getByLabel('Nom de l\'entreprise').fill('Transports Morel')
    const siret = page.getByRole('textbox', { name: /SIRET/ })
    await siret.first().fill('73282932000074')
    await shot('2-company')
    await page.getByLabel('Rue', { exact: true }).fill('12 quai Rambaud')
    await page.getByLabel('Ville', { exact: true }).fill('Lyon')
    await page.getByLabel('Code postal', { exact: true }).fill('69002')
    await page.getByLabel('Email', { exact: true }).fill('compta@recipe.test')
    await shot('3-company-filled', true)
    await page.getByRole('button', { name: 'Suivant' }).click()
    await page.waitForTimeout(1500)
    for (let i = 0; i < 3 && !(await page.getByText(/^Pro$/).first().isVisible().catch(() => false)); i++)
      await page.locator('.v-window-item--active .custom-input').last().click().then(() => page.getByRole('button', { name: 'Suivant' }).click())
    await shot('4-prepared')
    await shot('4-prepared-full', true)
    await page.getByText(/^Pro$/).first().click()
    await page.getByRole('button', { name: 'Suivant' }).click()
    await expect(page.getByLabel('Prénom')).toBeVisible()
    await page.getByLabel('Prénom').fill('Claire')
    await shot('5-account')
    expect(errors, errors.join(' | ')).toHaveLength(0)
  })
}

// accessibility (WCAG 2.1 AA, axe) of the entry screen, filled in, desktop and phone (light theme, blocking)
for (const [label, width, height] of [['desktop', 1440, 900], ['mobile', 390, 844]]) {
  test(`register a11y — ${label}`, async ({ page }) => {
    await page.setViewportSize({ width, height })
    await page.goto('/register', { waitUntil: 'networkidle' })
    await page.getByLabel('Nom de l\'entreprise').fill('Transports Morel')
    await page.getByRole('textbox', { name: /SIRET/ }).first().fill('73282932000074')
    await page.waitForTimeout(800)
    const res = await new AxeBuilder({ page }).include('.lzr-register').withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze()
    const found = res.violations.map(v => `${v.id} (${v.nodes.length}) ${v.nodes.slice(0, 2).map(n => n.target.join(' ')).join(' | ')}`)
    expect(found, found.join('\n')).toHaveLength(0)
  })
}

// dark theme (the owner's preference on DEV) : the same entry screen, captured and audited
test('register dark — desktop', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 })
  await page.goto('/register', { waitUntil: 'networkidle' })
  await page.evaluate(() => document.querySelectorAll('.v-theme--light').forEach(el => { el.classList.remove('v-theme--light'); el.classList.add('v-theme--dark') }))
  await page.getByLabel('Nom de l\'entreprise').fill('Transports Morel')
  await page.waitForTimeout(800)
  await page.screenshot({ path: `${OUT}/${TAG}-reg-desktop-dark.jpg`, type: 'jpeg', quality: 70 })
  const res = await new AxeBuilder({ page }).include('.lzr-register').withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze()
  // MF-6 theme : the dark primary is generated readable on dark surfaces (ADR-743 fixed at the theme's source)
  const found = res.violations.flatMap(v => v.nodes.map(n => `${v.id} ${n.target.join(' ')}`))
  expect(found, found.join('\n')).toHaveLength(0)
})

// Platform › Paramètres › Thème : the light / dark colours, simple then advanced, with their WCAG checks
test('theme settings — light and dark colours', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 1000 })
  await loginPlatform(page, 'admin@leezr.com', FIXTURE_PASSWORD)
  await page.goto('/platform/settings/theme', { waitUntil: 'networkidle' })
  const section = page.locator('[data-test="theme-palettes"]')
  await expect(section).toBeVisible()
  // light : every text contrast passes ; the inherited status colours (success, info, warning) stay below 3 : 1 on white
  // and are SAID (changing them app-wide is a visual decision left to the owner) ; dark : everything passes
  await expect(page.locator('[data-test="theme-palettes-checks"]')).toContainText('3 contraste(s) insuffisant(s)')
  await section.scrollIntoViewIfNeeded()
  await page.screenshot({ path: `${OUT}/${TAG}-theme-settings-light.jpg`, type: 'jpeg', quality: 70 })
  // the accessible status colours (proposal) : previewed live, every check passes — not saved (owner's validation)
  await page.locator('[data-test="theme-palettes-status"] input').check()
  await expect(page.locator('[data-test="theme-palettes-checks"]')).toContainText('Contrastes WCAG AA respectés')
  await page.screenshot({ path: `${OUT}/${TAG}-theme-settings-light-accessible-status.jpg`, type: 'jpeg', quality: 70 })
  await page.locator('[data-test="theme-palettes-status"] input').uncheck()
  await page.locator('[data-test="theme-palettes-mode"]').getByRole('button', { name: 'Sombre' }).click()
  await expect(page.locator('[data-test="theme-palettes-checks"]')).toContainText('Contrastes WCAG AA respectés')
  await page.locator('[data-test="theme-palettes-advanced"]').locator('input').check()
  await expect(page.locator('[data-test="theme-palettes-contrast"]')).toBeAttached()
  await page.screenshot({ path: `${OUT}/${TAG}-theme-settings-dark-advanced.jpg`, type: 'jpeg', quality: 70 })
  const res = await new AxeBuilder({ page }).include('[data-test="theme-palettes"]').withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze()
  const found = res.violations.flatMap(v => v.nodes.map(n => `${v.id} ${n.target.join(' ')}`))
  expect(found, found.join('\n')).toHaveLength(0)
})

// the logos : one for light backgrounds, one for dark ; each screen takes the one of its real background
test('theme logos — light and dark backgrounds, in context and on /register', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 1000 })
  await loginPlatform(page, 'admin@leezr.com', FIXTURE_PASSWORD)
  await page.goto('/platform/settings/theme', { waitUntil: 'networkidle' })

  // two fictitious logos drawn in the browser (dark ink for light backgrounds, white ink for dark ones)
  const draw = ink => page.evaluate(color => {
    const c = document.createElement('canvas')
    c.width = 480; c.height = 120
    const x = c.getContext('2d')
    x.fillStyle = color; x.font = 'bold 84px sans-serif'; x.textBaseline = 'middle'
    x.fillText('Morel', 10, 62)

    return c.toDataURL('image/png').split(',')[1]
  }, ink)
  for (const [variant, ink] of [['light', '#1B1830'], ['dark', '#FFFFFF']]) {
    const buffer = Buffer.from(await draw(ink), 'base64')
    await page.locator(`[data-test="theme-logo-${variant}-file"]`).setInputFiles({ name: `morel-${variant}.png`, mimeType: 'image/png', buffer })
    await expect(page.locator(`[data-test="theme-logo-${variant}"] img`)).toBeVisible()
  }
  const section = page.locator('[data-test="theme-logos"]')
  await section.scrollIntoViewIfNeeded()
  await expect(page.locator('[data-test="theme-logos-contexts"] img')).toHaveCount(4)
  await section.screenshot({ path: `${OUT}/${TAG}-theme-logos.jpg`, type: 'jpeg', quality: 75 })
  await page.waitForTimeout(600)
  const res = await new AxeBuilder({ page }).include('[data-test="theme-logos"]').withTags(['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa']).analyze()
  const found = res.violations.flatMap(v => v.nodes.map(n => `${v.id} ${n.target.join(' ')} ${n.failureSummary?.split('\n')[1] ?? ''}`))
  expect(found, found.join('\n')).toHaveLength(0)

  // /register : the desk (contrasted panel) wears the logo for dark backgrounds
  const visitor = await page.context().browser().newPage({ viewport: { width: 1440, height: 900 }, locale: 'fr-FR' })
  await visitor.goto('/register', { waitUntil: 'networkidle' })
  await expect(visitor.locator('.lzr-dossier .brand-logo__img')).toHaveAttribute('src', /logo-dark-/)
  await visitor.screenshot({ path: `${OUT}/${TAG}-reg-desktop-logo.jpg`, type: 'jpeg', quality: 70 })
  await visitor.close()

  // back to the Leezr wordmark (the clone keeps its defaults)
  for (const variant of ['light', 'dark']) {
    await page.locator(`[data-test="theme-logo-${variant}"]`).getByRole('button', { name: 'Revenir au logo par défaut' }).click()
    await expect(page.locator(`[data-test="theme-logo-${variant}"] img`)).toHaveCount(0)
  }
})
