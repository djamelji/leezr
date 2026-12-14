import { expect, test } from '@playwright/test'
import { loginCompany } from './helpers.js'

/*
 * M-E.2 — characterisation only (read-only audit, recipe clone). Records what a partial-rights profile meets on
 * the surfaces the inventory flagged; asserts nothing about what SHOULD happen. Run:
 *   E2E_BASE_URL=http://127.0.0.1:8983 npx playwright test tests/e2e/me2-access-characterization.spec.js --reporter=line
 */
test.skip(!process.env.E2E_BASE_URL, 'recipe clone only')
test.use({ locale: 'fr-FR' })

const OUT = process.env.E2E_OUT || '/private/tmp/claude-501/s/330569825461/scratchpad/me2'

async function visit(page, path) {
  const denied = []
  const onResp = r => { if (r.url().includes('/api/') && [401, 403].includes(r.status())) denied.push(`${r.status()} ${new URL(r.url()).pathname}`) }

  page.on('response', onResp)
  await page.goto(path, { waitUntil: 'networkidle' })
  await page.waitForTimeout(1200)
  page.off('response', onResp)

  const url = new URL(page.url()).pathname

  return { path, url, forbidden: /\/403$/.test(url) || await page.getByText(/accès refusé|non autorisé|403/i).first().isVisible().catch(() => false), denied }
}

test('manager (workforce.view without members.view) and the historic member address', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 })
  await loginCompany(page, 'manager@leezr.test')

  const results = []
  for (const path of ['/company/people', '/company/members/3', '/company/members/1', '/company/people/m-3'])
    results.push(await visit(page, path))
  await page.screenshot({ path: `${OUT}/manager-last.jpg`, type: 'jpeg', quality: 60 })
  console.log('ME2-ACCESS', JSON.stringify(results))
  expect(results[0].forbidden).toBe(false) // sanity: the profile does reach the people list
})
