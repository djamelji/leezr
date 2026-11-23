// ADR-893 (Lot 3) — the planning as a French manager sees it (browser in Europe/Paris) : the week columns are the real
// local days (they were shifted by one day east of UTC), the figures filter the rows, grouping by site / post, the day
// timeline, a NIGHT shift created from an empty cell (22:00 → 06:00, end on the next day), the phone day strip.
// Runs only against a marked clone (playwright.config.js / ADR-831).
import { test, expect } from '@playwright/test'
import { loginCompany } from './helpers.js'

test.use({ ignoreHTTPSErrors: true, timezoneId: 'Europe/Paris', locale: 'fr-FR' })

const localIso = d => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`

async function openWeek(page) {
  await page.goto('/company/workforce/planning', { waitUntil: 'networkidle' })
  await page.locator('[data-test="plan-view-planning"]').click()
  await page.locator('.plan-emp-row').first().waitFor()
}

test('semaine : jours locaux, chiffres qui filtrent, regroupements', async ({ page }) => {
  test.setTimeout(120000)
  await loginCompany(page)
  await page.setViewportSize({ width: 1440, height: 1000 })
  await openWeek(page)

  // the column of today is today's LOCAL date (never the UTC day)
  const heads = await page.locator('[data-test^="day-head-"]').evaluateAll(n => n.map(x => x.dataset.test.slice(9)))
  expect(heads).toHaveLength(7)
  expect(heads).toContain(localIso(new Date()))
  for (const iso of heads) {
    const day = Number(iso.slice(8))
    await expect(page.locator(`[data-test="day-head-${iso}"] .planning-day-head__date`)).toHaveText(String(day))
  }

  // « Tous » = every row of the perimeter ; « Sans créneau » narrows ; back to all
  const all = await page.locator('.plan-emp-row').count()
  await page.locator('[data-test="plan-fig-unscheduled"]').click()
  expect(await page.locator('.plan-emp-row').count()).toBeLessThanOrEqual(all)
  await page.locator('[data-test="plan-fig-all"]').click()
  await expect(page.locator('.plan-emp-row')).toHaveCount(all)

  for (const g of ['site', 'post', 'team']) {
    await page.locator('[data-test="plan-group-by"]').click()
    await page.locator(`[data-test="group-${g}"]`).click()
    await expect(page.locator('.plan-emp-row')).toHaveCount(all)
  }
})

test('créneau de nuit depuis une cellule vide (fin le lendemain), puis frise du jour', async ({ page }) => {
  test.setTimeout(150000)
  await loginCompany(page)
  await page.setViewportSize({ width: 1440, height: 1000 })
  await openWeek(page)
  // a fresh week far ahead, so the recipe never collides with earlier runs
  for (let i = 0; i < 6; i++) await page.locator('[data-test="week-next"]').click()
  await page.waitForTimeout(1200)

  // a truly EMPTY cell (no shift, no absence) of a person with an active contract — the spec can be replayed
  const free = page.locator('.plan-emp-row:not(:has([data-test="plan-no-contract"])) td[data-droppable="1"]:not(:has(.plan-shift)):not(:has(.wk-absence))')
  const cell = free.nth(Number(process.env.E2E_FREE_CELL || 0) + Math.floor(Date.now() / 1000) % 20)
  const date = await cell.getAttribute('data-date')
  const emp = await cell.getAttribute('data-emp') // the cell is no longer « free » once filled : pin it
  await cell.click()
  // the quick template picker opens first when templates exist ; « advanced » leads to the full form
  await page.locator('[data-test="quickpick-advanced"]').click({ timeout: 5000 }).catch(() => {})
  await page.locator('[data-test="shift-start"] input').waitFor({ state: 'visible' })
  await page.locator('[data-test="shift-start"] input').fill('22:00')
  await page.locator('[data-test="shift-end"] input').fill('06:00')
  const created = page.waitForResponse(r => r.url().endsWith('/planning/shifts') && r.request().method() === 'POST')
  await page.locator('[data-test="shift-submit"]').click()
  const res = await created
  expect(res.status()).toBe(201)
  const body = JSON.parse(res.request().postData())
  expect(body.start_at).toBe(`${date}T22:00:00`)
  expect(body.end_at > `${date}T23:59:59`).toBeTruthy() // the end is on the NEXT day

  const block = page.locator(`td[data-emp="${emp}"][data-date="${date}"] .plan-shift`).first()
  await expect(block.locator('.plan-shift__time')).toContainText('22:00–06:00')
  await expect(block.locator('.plan-shift__night')).toHaveCount(1)

  // the same shift on the day timeline
  await page.locator('[data-test="plan-view-calendar"]').click()
  await expect(page.locator('[data-test="day-timeline"]')).toBeVisible()
})

test('téléphone : bande des 7 jours et journée en liste', async ({ page }) => {
  test.setTimeout(120000)
  await loginCompany(page)
  await page.setViewportSize({ width: 390, height: 844 })
  await page.goto('/company/workforce/planning', { waitUntil: 'networkidle' })
  await page.locator('[data-test="plan-view-planning"]').click()
  const days = page.locator('[data-test^="mobile-day-2"]')
  await expect(days).toHaveCount(7)
  await expect(page.locator(`[data-test="mobile-day-${localIso(new Date())}"]`)).toHaveAttribute('aria-selected', 'true')
  await days.nth(0).click()
  await expect(days.nth(0)).toHaveAttribute('aria-selected', 'true')
  await expect(page.locator('[data-test="mobile-day-figures"]')).toBeVisible()
})
