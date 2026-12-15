import { test } from './support/guarded.js'
import { loginCompany, loginPlatform } from './helpers.js'

/*
 * MF-4 — captures (before / after) of the JobDomain surfaces, on the marked recipe clone only.
 *   E2E_BASE_URL=http://127.0.0.1:8983 E2E_DB_DATABASE=leezr_recipe_md1 E2E_OUT=<dir> E2E_TAG=before npx playwright test tests/e2e/mf4-captures.spec.js
 */
test.skip(!process.env.E2E_BASE_URL, 'recipe clone only')
test.use({ locale: 'fr-FR' })
test.setTimeout(6 * 60 * 1000)

const OUT = process.env.E2E_OUT || '/tmp'
const TAG = process.env.E2E_TAG || 'before'

async function capture(page, name, path, width = 1440) {
  await page.setViewportSize({ width, height: 900 })
  await page.goto(path, { waitUntil: 'networkidle' }).catch(() => {})
  await page.waitForTimeout(1500)
  await page.screenshot({ path: `${OUT}/${TAG}-${name}.jpg`, type: 'jpeg', quality: 55, fullPage: true })
}

test('platform jobdomains', async ({ page }) => {
  await loginPlatform(page)
  await capture(page, 'pl-jd-index', '/platform/catalog/jobdomains')
  for (const space of ['overview', 'identity', 'modules', 'population', 'functions', 'contracts', 'rules', 'file'])
    await capture(page, `pl-jd-1-${space}`, `/platform/jobdomains/1/${space}`)
  await capture(page, 'pl-jd-2-overview', '/platform/jobdomains/2/overview')
  await capture(page, 'pl-jd-index-mobile', '/platform/catalog/jobdomains', 390)
  await capture(page, 'pl-jd-1-mobile', '/platform/jobdomains/1/overview', 390)
})

test('company trade', async ({ page }) => {
  await loginCompany(page)
  for (const [n, p] of [['co-settings', '/company/settings'], ['co-modules', '/company/modules']])
    await capture(page, n, p)
})

