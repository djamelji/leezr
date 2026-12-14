// M-D.3 (TRM-0) recipe — in a transport company, who drives what is confirmed by the company on the person's contract
// (recipe clone only, fictitious people). A title only proposes ; messagerie / parcel delivery and the vehicle (van up to
// 3.5 t / heavier) are chosen ; the answers are said not to decide the applicable regulation ; confirmed = audited.
import { expect, test } from '@playwright/test'
import { loginCompany } from './helpers.js'

const DB = process.env.E2E_DB_DATABASE
const EMPLOYEE = process.env.E2E_MD3_EMPLOYEE

test.skip(!DB || !/^leezr_(audit|clone|recipe)/.test(DB) || !EMPLOYEE, 'needs a marked recipe clone and a driver (E2E_MD3_EMPLOYEE)')

const SHOTS = 'docs/bmad/final-recipe'

test('M-D.3 TRM-0 : the company confirms a last-mile van driver, nothing is deduced from the title alone', async ({ page }) => {
  test.setTimeout(150000)
  await loginCompany(page, 'owner@leezr.test')
  await page.goto(`/company/people/employee-${EMPLOYEE}?tab=contract`, { waitUntil: 'load' })
  await page.waitForLoadState('networkidle')
  const panel = page.locator('[data-test="rc-population"]')
  await panel.scrollIntoViewIfNeeded()
  await expect(panel.locator('[data-test="rc-pop-transport-hint"]')).toContainText('ne déterminent pas à elles seules')
  await expect(panel.locator('[data-test="rc-pop-staff_group"]')).toContainText('À confirmer')
  await expect(panel.locator('[data-test="rc-pop-vehicle_class"]'), 'the vehicle is asked of a driver only').toHaveCount(0)
  await page.screenshot({ path: `${SHOTS}/md3-trm0-population-to-confirm.png` })

  const pick = async (key, title) => {
    await panel.locator(`[data-test="rc-pop-select-${key}"]`).click()
    await page.locator('.v-overlay--active .v-list-item').filter({ hasText: title }).first().click()
  }

  const confirm = async () => {
    const saved = page.waitForResponse(r => /\/confirm-terms$/.test(r.url()) && r.request().method() === 'POST')

    await panel.locator('[data-test="rc-pop-confirm"]').click()

    const res = await saved

    expect(res.status(), await res.text()).toBe(200)
    await page.waitForLoadState('networkidle')
    await page.waitForTimeout(500)
  }

  // 1. the company says the person drives : the driving activity and the vehicle are then asked
  await pick('staff_group', 'Roulant')
  await confirm()
  await expect(panel.locator('[data-test="rc-pop-vehicle_class"]')).toContainText('À confirmer')
  await expect(panel.locator('[data-test="rc-pop-driving_job"]')).toContainText('À confirmer')

  // 2. a last-mile van driver
  await pick('driving_job', 'Messagerie')
  await pick('vehicle_class', 'Véhicule léger')
  await confirm()

  for (const key of ['staff_group', 'driving_job', 'vehicle_class'])
    await expect(panel.locator(`[data-test="rc-pop-${key}"]`)).toContainText('Confirmé')
  await expect(panel.locator('[data-test="rc-pop-vehicle_class"]')).toContainText('Véhicule léger (3,5 t maximum)')
  await expect(panel.locator('[data-test="rc-pop-driving_job"]')).toContainText('Messagerie / livraison de colis')
  await panel.scrollIntoViewIfNeeded()
  await page.waitForTimeout(300)
  await page.screenshot({ path: `${SHOTS}/md3-trm0-population-confirmed.png` })
})
