// Company billing — adding the FIRST payment method : clicking « Ajouter un moyen de paiement » on a company with no
// method opens the type picker (was : the empty state vanished and the picker opened in a grid that was not rendered).
// The saved-cards list is answered empty by the browser (no data changed) ; nothing is submitted to Stripe.
import { expect, test } from '@playwright/test'
import { loginCompany } from './helpers.js'

test('first payment method : the picker shows instead of a blank panel', async ({ page }) => {
  await page.route('**/api/billing/saved-cards', route => route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ cards: [] }) }))
  await page.route('**/api/billing/overview', async route => {
    const res = await route.fetch()
    const json = await res.json()
    await route.fulfill({ response: res, json: { ...json, can_register_payment_method: true } })
  })
  await loginCompany(page, 'owner@leezr.test')
  await page.goto('/company/billing/payment-methods', { waitUntil: 'networkidle' })
  const add = page.getByRole('button', { name: 'Ajouter un moyen de paiement' })
  await expect(add).toBeVisible({ timeout: 15000 })
  await add.click()
  await expect(page.getByText('Choisissez le type de moyen de paiement'), 'the type picker is on screen').toBeVisible()
  await expect(page.getByRole('button', { name: 'Carte', exact: true })).toBeVisible()
})
