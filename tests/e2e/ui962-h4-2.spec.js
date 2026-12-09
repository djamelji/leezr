// ADR-962 H4.2 (C-031, C-032, C-033 + the driver's « Mes livraisons ») — the operational journey from both sides :
// the manager creates, plans, assigns and dispatches ; the driver, on a phone, finds the delivery, confirms it and
// may undo within the window. Clone only : the shipment created by the recipe is deleted after.
import { execFileSync } from 'node:child_process'
import { expect, test } from '@playwright/test'
import { FIXTURE_PASSWORD, loginCompany } from './helpers.js'

const DB = process.env.E2E_DB_DATABASE
const tinker = php => execFileSync('php', ['artisan', 'tinker', `--execute=${php}`], { env: { ...process.env, DB_DATABASE: DB }, encoding: 'utf8' }).trim().split('\n').pop()

test.describe.configure({ mode: 'serial' })
test.skip(!DB, 'needs the clone database')

const RUN = Date.now().toString(36)
let shipmentId = null
let baseline = 0
test.beforeAll(() => { baseline = Number(tinker(`echo \\App\\Core\\Models\\Shipment::withoutGlobalScopes()->max('id') ?? 0;`)) })
test.afterAll(() => {
  tinker(`\\Illuminate\\Support\\Facades\\DB::table('shipments')->where('id','>',${baseline})->where('company_id',1)->where('destination_address','like','%H4-2 ${RUN}%')->delete(); echo 1;`)
})

const asUser = async (page, who) => {
  await page.context().clearCookies()
  await loginCompany(page, `${who}@leezr.test`, FIXTURE_PASSWORD)
}

const shot = (page, name) => page.screenshot({ path: `docs/bmad/ui962-h4/h42-${name}.png`, fullPage: true })
const noSideScroll = page => page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1)

test('manager — create, plan, assign, dispatch (desktop)', async ({ page }) => {
  test.setTimeout(180000)
  await asUser(page, 'owner')
  await page.goto('/company/shipments', { waitUntil: 'load' })
  await expect(page.locator('[data-test="shipments-table"]')).toBeVisible({ timeout: 20000 })
  await shot(page, '01-list-desktop')

  await page.goto('/company/shipments/create', { waitUntil: 'load' })
  await expect(page.locator('[data-test="shipment-create-header"]')).toContainText('Nouvelle expédition', { timeout: 20000 })
  const inputs = page.locator('form input')

  await inputs.nth(0).fill('Entrepôt Nord, 12 rue des Docks, Lille')
  await inputs.nth(1).fill(`Client H4-2 ${RUN}, 3 place du Marché, Arras`)
  // the driver chosen while creating (same assignment endpoint and right as on the shipment page)
  await page.locator('[data-test="shipment-create-driver"]').click()
  await page.locator('.v-overlay--active .v-list-item').filter({ hasText: 'Bob' }).first().click()
  await shot(page, '02-create-desktop')
  await page.locator('[data-test="shipment-create-submit"]').click()
  await page.waitForURL(/\/company\/shipments\/\d+$/, { timeout: 20000 })
  shipmentId = Number(page.url().split('/').pop())
  await expect(page.locator('[data-test="shipment-header"]')).toBeVisible()
  await page.waitForTimeout(800)
  await shot(page, '03-detail-draft')

  await expect(page.locator('[data-test="shipment-driver"]')).toContainText('Bob Dupont')
  expect(tinker(`echo \\App\\Core\\Models\\Shipment::withoutGlobalScopes()->find(${shipmentId})->assigned_to_user_id;`)).toBe('3')
  await page.locator('[data-test="shipment-to-planned"]').click()
  await page.waitForTimeout(1200)
  await shot(page, '04-detail-planned-assigned')
  await page.locator('[data-test="shipment-to-in_transit"]').click()
  await page.waitForTimeout(1200)
  await shot(page, '05-detail-in-transit')
  expect(tinker(`echo \\App\\Core\\Models\\Shipment::withoutGlobalScopes()->find(${shipmentId})->status;`)).toBe('in_transit')
})

test('driver on a phone — finds the delivery, confirms it, may undo', async ({ page }) => {
  test.setTimeout(180000)
  await page.setViewportSize({ width: 390, height: 844 })
  await asUser(page, 'bob')
  await page.goto('/company/my-deliveries', { waitUntil: 'load' })
  // « À faire » (the default view) keeps the delivery under way, first
  await expect(page.locator('[data-test^="delivery-card-"]').first()).toHaveAttribute('data-test', `delivery-card-${shipmentId}`, { timeout: 20000 })
  expect(await noSideScroll(page)).toBe(true)
  await shot(page, '06-driver-list')
  await page.goto(`/company/my-deliveries/${shipmentId}`, { waitUntil: 'load' })
  await page.waitForTimeout(1500)
  expect(await noSideScroll(page)).toBe(true)
  await shot(page, '07-driver-detail-in-transit')
  await page.locator(`[data-test="delivery-to-delivered"]`).click()
  await page.waitForTimeout(800)
  await shot(page, '08-driver-confirm')
  const confirm = page.locator('[data-test="confirm-delivered"]')

  if (await confirm.count()) await confirm.click()
  await page.waitForTimeout(1500)
  await shot(page, '09-driver-delivered-undo')
  expect(tinker(`echo \\App\\Core\\Models\\Shipment::withoutGlobalScopes()->find(${shipmentId})->status;`)).toBe('delivered')
  await expect(page.locator('[data-test="undo-delivered"]')).toBeVisible()
})

test('manager on a phone — list and the delivered shipment', async ({ page }) => {
  test.setTimeout(120000)
  await page.setViewportSize({ width: 390, height: 844 })
  await asUser(page, 'owner')
  await page.goto('/company/shipments', { waitUntil: 'load' })
  await expect(page.locator('[data-test="shipments-list-mobile"]')).toBeVisible({ timeout: 20000 })
  expect(await noSideScroll(page)).toBe(true)
  await shot(page, '10-list-mobile')
  await page.goto(`/company/shipments/${shipmentId}`, { waitUntil: 'load' })
  await page.waitForTimeout(1500)
  expect(await noSideScroll(page)).toBe(true)
  await shot(page, '11-detail-mobile-delivered')
  await page.goto('/company/shipments/create', { waitUntil: 'load' })
  await expect(page.locator('[data-test="shipment-create-submit"]')).toBeVisible({ timeout: 20000 })
  expect(await noSideScroll(page)).toBe(true)
  for (const b of await page.locator('form .v-btn').all()) {
    const box = await b.boundingBox()

    expect(box.x >= 0 && box.x + box.width <= 390, 'form buttons in the screen').toBe(true)
  }
  await shot(page, '12-create-mobile')
})
