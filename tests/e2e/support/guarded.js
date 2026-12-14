import { test as base, expect } from '@playwright/test'

/*
 * MF-1 — shared guard for browser recipes. Import `test` and `expect` from here instead of '@playwright/test' and
 * every test of the spec fails when the page throws an uncaught JavaScript exception (M-E J-01 : a ReferenceError
 * left Planning blank for every profile and no test saw it).
 *
 * Fetch rejections the API layer surfaces as `[GET] …` / `[POST] …` are not JavaScript defects: an expected refusal
 * or a shared-throttle 429 must not be mistaken for a crash. They are recorded separately (`guard.fetchFailures`).
 *
 * `expectRendered(page, path)` asserts a page actually rendered for the signed-in profile: still on the path asked
 * for (or the given landing), not the refusal / not-found / module-unavailable page, and with real content.
 * Limit, measured : once `page.clock.install()` runs, an exception thrown inside a timer callback (setTimeout,
 * setInterval) never reaches `pageerror` — the fake clock swallows it; microtask and synchronous exceptions are still
 * reported. A recipe that must catch every exception does not install the clock (smoke-critical-recipe.spec.js).
 *
 * `expectRefused(page, path)` asserts the explicit refusal page — permissions stay checked, not only rendering.
 */
const FETCH_REJECTION = /^\[(?:GET|POST|PUT|PATCH|DELETE)\]/

export const test = base.extend({
  guard: [async ({ page }, use, testInfo) => {
    const guard = { errors: [], fetchFailures: [], allow: [] }

    page.on('pageerror', e => {
      if (FETCH_REJECTION.test(e.message))
        guard.fetchFailures.push(e.message.slice(0, 200))
      else if (!guard.allow.some(re => re.test(e.message)))
        guard.errors.push(`${new URL(page.url()).pathname}: ${e.message.slice(0, 300)}`)
    })
    await use(guard)
    if (guard.fetchFailures.length)
      testInfo.annotations.push({ type: 'fetch-failures', description: guard.fetchFailures.join(' | ') })
    expect(guard.errors, 'uncaught JavaScript exceptions').toEqual([])
  }, { auto: true }],
})

export { expect }

async function goto(page, path) {
  await page.goto(path, { waitUntil: 'networkidle' })
  await page.waitForLoadState('networkidle')
}

async function mainText(page) {
  return (await page.evaluate(() => (document.querySelector('.layout-page-content') || document.querySelector('main') || document.querySelector('#app') || document.body)?.innerText || '')).trim()
}

export async function expectRendered(page, path, { landing, minChars = 40 } = {}) {
  await goto(page, path)

  const landed = new URL(page.url()).pathname

  expect(landed, `${path} must not end on a refusal or not-found page`).not.toMatch(/\/(403|404|module-unavailable)$/)
  expect(landed, `${path} landing`).toBe(landing ?? path)
  await expect(page.getByText('Page introuvable'), `${path} must not be an in-layout not-found page`).toHaveCount(0)
  await expect(page.locator('.layout-page-content, main, #app').first(), `${path} renders its layout`).toBeVisible()
  await expect.poll(async () => (await mainText(page)).length, { message: `${path} must not be blank`, timeout: 10_000 }).toBeGreaterThanOrEqual(minChars)
}

export async function expectRefused(page, path) {
  await goto(page, path)
  expect(new URL(page.url()).pathname, `${path} must be refused to this profile`).toMatch(/\/403$/)
}
