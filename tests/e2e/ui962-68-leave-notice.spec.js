// ADR-962.68 — the paid leave type policy : the Company's minimal notice to file a request (calendar days, 0 = none,
// said as a management preference) and « an ordinary paid leave needs no supporting document ».
import { expect, test } from '@playwright/test'
import { loginCompany } from './helpers.js'

const DB = process.env.E2E_DB_DATABASE

test.skip(!DB || !/^leezr_(audit|clone|recipe)/.test(DB), 'needs a marked recipe clone')

test('leave type drawer : notice to file and paid leave without document', async ({ page }) => {
  await loginCompany(page)
  await page.goto('/company/workforce/leave/config', { waitUntil: 'load' })
  await page.waitForLoadState('networkidle')
  await page.getByRole('row', { name: /Congés payés/ }).getByRole('button', { name: 'Modifier', exact: true }).click({ timeout: 15000 })
  const notice = page.locator('[data-test="absence-policy-min-notice"]')
  await expect(notice).toBeVisible({ timeout: 15000 })
  await expect(notice.locator('input')).toHaveValue('0')
  await expect(page.getByText('Préférence de gestion, pas un délai légal.', { exact: false })).toBeVisible()
  await expect(page.getByText('Un congé payé ordinaire ne demande pas de justificatif.', { exact: false })).toBeVisible()
  await notice.scrollIntoViewIfNeeded()
  await page.screenshot({ path: 'docs/bmad/ui962-h5/adr96268-leave-type.png', fullPage: false })
})
