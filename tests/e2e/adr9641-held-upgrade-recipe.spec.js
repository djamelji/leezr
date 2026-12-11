import { execFileSync } from 'node:child_process'
import fs from 'node:fs'
import { expect, test } from '@playwright/test'
// eslint-disable-next-line import/extensions -- Playwright runs these files as native ESM
import { loginCompany } from './helpers.js'

// ADR-964.1 (D) — REAL Stripe TEST recipe (browser) : a scheduled upgrade Pro → Business whose supplement cannot be
// deferred is HELD at renewal (the current offer renews) ; the company pays the supplement from Billing (prorata of the
// effective period, card, Stripe iframe) → Business, one proration invoice ; or cancels it. MARKED clone only.
const CTL = process.env.E2E_LOT6B_CTL
const OWNER = 'recette-stockage-5bis@recipe.test'
const secret = f => fs.readFileSync(f, 'utf8').trim()
const ctl = (...args) => JSON.parse(execFileSync('php', [CTL, ...args], {
  env: { ...process.env, DB_CONNECTION: 'mysql', DB_DATABASE: process.env.E2E_DB_DATABASE }, encoding: 'utf8',
}).trim().split('\n').pop())

const DONE = /Paiement confirmé : vous êtes passé à l'offre/
const frameInput = (page, name) => page.frameLocator('[data-test="plan-change-settle-dialog"] iframe[name^="__privateStripeFrame"]').first().locator(`input[name="${name}"]`)

test.beforeEach(async ({ page }) => {
  test.setTimeout(4 * 60 * 1000)
  page.setup = ctl('setup-held')
  expect(page.setup.intent_status).toBe('awaiting_payment')
  expect(page.setup.plan).toBe('pro')
  await loginCompany(page, OWNER, secret(process.env.E2E_OWNER_PW_FILE))
})

test('D navigateur : upgrade retenu au renouvellement → supplément payé par carte → Business, une facture de prorata', async ({ page }) => {
  await page.goto('/company/billing/plan')
  const banner = page.locator('[data-test="awaiting-change"]')

  await expect(banner).toBeVisible({ timeout: 30000 })
  await expect(banner).toContainText('Business')

  const accepted = page.waitForResponse(r => r.url().includes('/billing/plan-change/settle') && r.request().method() === 'POST')

  await page.locator('[data-test="awaiting-change-pay"]').click()
  const id = (await (await accepted).json()).intent.id

  await expect(page.locator('[data-test="plan-change-settle-pay"]')).toBeVisible({ timeout: 20000 })
  await frameInput(page, 'cardnumber').fill('4242 4242 4242 4242')
  await frameInput(page, 'exp-date').fill('12 / 34')
  await frameInput(page, 'cvc').fill('123')
  await page.locator('[data-test="plan-change-settle-pay"]').click()
  await expect(page.locator('[data-test="plan-change-settle-status"]')).toContainText(DONE, { timeout: 60000 })
  await page.waitForTimeout(5000)

  const s = ctl('chg-state', String(id), page.setup.marker)
  const h = ctl('held-state', String(page.setup.intent))

  console.log(`[d-held] ${JSON.stringify(s)} ${JSON.stringify(h)}`)
  expect(s.intent.status).toBe('fulfilled')
  expect(s.company_plan).toBe('business')
  expect(s.invoice.status).toBe('paid')
  expect(s.invoice.amount).toBe(s.stripe.amount_received)
  expect(s.stripe.livemode).toBe(false)
  expect(s.payments).toHaveLength(1)
  expect(s.proration_invoices).toBe(1)
  expect(h.intent.status).toBe('settled')
  await page.reload()
  await expect(page.locator('[data-test="awaiting-change"]')).toHaveCount(0)
})

test('D navigateur : la Company annule la demande retenue → offre actuelle conservée', async ({ page }) => {
  await page.goto('/company/billing/plan')
  await expect(page.locator('[data-test="awaiting-change"]')).toBeVisible({ timeout: 30000 })
  await page.locator('[data-test="awaiting-change-cancel"]').click()
  await expect(page.locator('[data-test="awaiting-change"]')).toHaveCount(0, { timeout: 20000 })

  const h = ctl('held-state', String(page.setup.intent))

  expect(h.intent.status).toBe('cancelled')
  expect(h.plan).toBe('pro')
})
