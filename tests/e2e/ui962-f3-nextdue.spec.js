// ADR-962.50 (F3) — « Prochaine échéance » on Platform › Entreprise › Facturation, read on the Stripe TEST recipe clone
// (docs/bmad/billing-stripe-recipe-962/RECETTE.md) : a renewed company (card 4242, last payment succeeded), a company
// suspended after recovery, a company whose renewal is held for tariff review. Profiles (temporary, removed after) :
// view_billing + view_companies sees the card ; view_companies alone does not (financial details not widened).
import { execFileSync } from 'node:child_process'
import { expect, test } from '@playwright/test'
import { FIXTURE_PASSWORD, loginPlatform } from './helpers.js'

const DB = process.env.E2E_DB_DATABASE
const tinker = (php, extraEnv = {}) => execFileSync('php', ['artisan', 'tinker', `--execute=${php}`], { env: { ...process.env, DB_DATABASE: DB, ...extraEnv }, encoding: 'utf8' }).trim().split('\n').pop()

test.describe.configure({ mode: 'serial' })
test.skip(!DB, 'needs the clone database')

const PROFILES = { 'recette-f3-billco@leezr.test': ['view_billing', 'view_companies'], 'recette-f3-companies@leezr.test': ['view_companies'] }
const roleKey = email => `recette_f3_${email.split('@')[0].split('-').pop()}`
const COMPANY = { renewed: Number(process.env.F3_RENEWED || 107), suspended: Number(process.env.F3_SUSPENDED || 106), held: Number(process.env.F3_HELD || 1) }

test.beforeAll(() => {
  for (const [email, perms] of Object.entries(PROFILES)) {
    tinker(`$r = \\App\\Platform\\Models\\PlatformRole::updateOrCreate(['key'=>'${roleKey(email)}'],['name'=>'Recette F3']); $r->permissions()->sync(\\App\\Platform\\Models\\PlatformPermission::whereIn('key',${JSON.stringify(perms).replace(/"/g, "'")})->pluck('id')); $u = \\App\\Platform\\Models\\PlatformUser::updateOrCreate(['email'=>'${email}'],['first_name'=>'Recette','last_name'=>'F3','password'=>\\Illuminate\\Support\\Facades\\Hash::make(getenv('RECIPE_PW'))]); $u->roles()->sync([$r->id]); echo 1;`, { RECIPE_PW: FIXTURE_PASSWORD })
  }
})
test.afterAll(() => {
  for (const email of Object.keys(PROFILES))
    tinker(`$u = \\App\\Platform\\Models\\PlatformUser::where('email','${email}')->first(); if ($u) { $u->roles()->detach(); $u->delete(); } $r = \\App\\Platform\\Models\\PlatformRole::where('key','${roleKey(email)}')->first(); if ($r) { $r->permissions()->detach(); $r->delete(); } echo 1;`)
  const left = tinker(`echo \\App\\Platform\\Models\\PlatformUser::where('email','like','recette-f3-%')->count() + \\App\\Platform\\Models\\PlatformRole::where('key','like','recette_f3_%')->count();`)
  expect(left).toBe('0')
})

const shot = (page, name) => page.screenshot({ path: `docs/bmad/billing-stripe-recipe-962/${name}.png`, fullPage: false })
const RAW = /\b(retry_planned|no_payment_method|history_mismatch|no_billing_history|unpaid_after_recovery|confirm_price|automatic_retry|trial_conversion|nextDue\.)\b/

const openCard = async (page, id) => {
  await page.goto(`/platform/companies/${id}/billing`, { waitUntil: 'load' })
  await page.waitForLoadState('networkidle')
  const card = page.locator('[data-test="company-next-due"]')
  await expect(card).toBeVisible({ timeout: 20000 })
  await card.scrollIntoViewIfNeeded()

  return card
}

test('billing reader : renewed, suspended and held companies each say what happens next', async ({ page }) => {
  test.setTimeout(180000)
  await loginPlatform(page, 'recette-f3-billco@leezr.test', FIXTURE_PASSWORD)

  let card = await openCard(page, COMPANY.renewed)
  await expect(card.locator('[data-test="company-next-due-state"]')).toHaveText(/Aucun blocage|No blocking/)
  await expect(card.locator('[data-test="company-next-due-amount"]')).toContainText(/29,00|29\.00/)
  await expect(card.locator('[data-test="company-next-due-settlement"]')).toContainText('4242')
  await expect(card.locator('[data-test="company-next-due-last"]')).toContainText(/pi_/)
  await expect(card.locator('[data-test="company-next-due-last"]')).toContainText(/Réussi|Succeeded/)
  expect(await card.innerText()).not.toMatch(RAW)
  await shot(page, 'f3-1-renewed')

  card = await openCard(page, COMPANY.suspended)
  await expect(card.locator('[data-test="company-next-due-state"]')).toHaveText(/Suspendu|Suspended/)
  await expect(card.locator('[data-test="company-next-due-reason"]')).toContainText(/recouvrement|Recovery/)
  await expect(card.locator('[data-test="company-next-due-last"]')).toContainText(/Refusé|Refused/)
  expect(await card.innerText()).not.toMatch(RAW)
  await shot(page, 'f3-2-suspended')

  card = await openCard(page, COMPANY.held)
  await expect(card.locator('[data-test="company-next-due-state"]')).toHaveText(/Bloqué|Blocked/)
  await expect(card.locator('[data-test="company-next-due-reason"]')).toContainText(/revue tarifaire|tariff review/)
  await expect(card.locator('[data-test="company-next-due-action"]')).toContainText(/Confirmer le prix|Confirm the price/)
  expect(await card.innerText()).not.toMatch(RAW)
  await shot(page, 'f3-3-held')
})

test('companies reader without billing right : no next-due card, its data is never requested', async ({ page }) => {
  test.setTimeout(150000)
  const refused = []
  page.on('response', r => { if (r.url().includes('/next-due')) refused.push(r.status()) })
  await loginPlatform(page, 'recette-f3-companies@leezr.test', FIXTURE_PASSWORD)
  await page.goto(`/platform/companies/${COMPANY.renewed}/billing`, { waitUntil: 'load' })
  await page.waitForLoadState('networkidle')
  await expect(page.locator('[data-test="company-next-due"]')).toHaveCount(0)
  expect(refused, 'M-C.1 : the card is not mounted, so its data is never requested (zero 403)').toEqual([])
})
