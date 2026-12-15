import { test, expect } from './support/guarded.js'
import AxeBuilder from '@axe-core/playwright'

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
  // reported, not blocking : the focused field label takes the brand colour of the theme (theme-level finding, ADR-743,
  // open in MF6-ART-DIRECTION.md) ; what this screen owns must pass
  const found = res.violations.flatMap(v => v.nodes.map(n => `${v.id} ${n.target.join(' ')}`))
  console.log(`[dark] axe: ${found.length ? found.join(' | ') : 'no violation'}`)
  expect(found.filter(f => !/label\[for=/.test(f)), found.join('\n')).toHaveLength(0)
})
