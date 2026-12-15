import { expect } from '@playwright/test'
import { test } from './support/guarded.js'
import { loginCompany } from './helpers.js'

// Leezr 2027 — prioritised table columns (useTableColumns) on the People directory : no squeezed column, no short value
// over several lines, secondary columns given up by the table's own width with their content folded under the name.
test.describe.configure({ timeout: 180000 })

const OUT = process.env.E2E_OUT || '/tmp'

test('people table keeps its key columns readable at every width', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 })
  await loginCompany(page)
  for (const width of [1440, 1024, 768]) {
    await page.setViewportSize({ width, height: 900 })
    await page.goto('/company/people', { waitUntil: 'load' })
    await page.waitForTimeout(2500)
    if (!await page.locator('[data-test="people-table"]').count()) { // below md the directory is a list, not a table
      await page.screenshot({ path: `${OUT}/theme-after-${width}-people-table.jpg`, type: 'jpeg', quality: 55 })
      continue
    }
    await expect(page.locator('[data-test="people-table"] tbody tr').first()).toBeVisible({ timeout: 20000 })

    // a secondary cell keeps its caption on one line (never a date broken over several lines)
    const tall = await page.evaluate(() => [...document.querySelectorAll('[data-test="people-table"] tbody td')]
      .filter(td => getComputedStyle(td).display !== 'none' && !td.classList.contains('lz-col--primary'))
      .filter(td => td.querySelector('.text-caption') && td.querySelector('.text-caption').getBoundingClientRect().height > 24).length)

    expect(tall, `wrapped secondary cells at ${width}px`).toBe(0)

    // the table fits its width : no column pushed out of sight
    const overflow = await page.evaluate(() => { const w = document.querySelector('[data-test="people-table"] .v-table__wrapper'); return w.scrollWidth - w.clientWidth })

    const cols = await page.evaluate(() => [...document.querySelectorAll('[data-test="people-table"] thead th')].map(th => `${th.textContent.trim() || '·'}:${Math.round(th.getBoundingClientRect().width)}`).join(' '))

    expect(overflow, `horizontal overflow at ${width}px (${cols})`).toBeLessThanOrEqual(1)
    await page.screenshot({ path: `${OUT}/theme-after-${width}-people-table.jpg`, type: 'jpeg', quality: 55 })
  }
})
