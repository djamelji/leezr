import { test } from './support/guarded.js'
import { loginCompany, loginPlatform } from './helpers.js'

/*
 * MF-3B — captures (before / after) of the commercial surfaces, on the marked recipe clone only.
 *   E2E_BASE_URL=http://127.0.0.1:8983 E2E_DB_DATABASE=leezr_recipe_md1 E2E_OUT=<dir> E2E_TAG=before npx playwright test tests/e2e/mf3b-captures.spec.js
 */
test.skip(!process.env.E2E_BASE_URL, 'recipe clone only')
test.use({ locale: 'fr-FR' })
test.setTimeout(6 * 60 * 1000)

const OUT = process.env.E2E_OUT || '/tmp'
const TAG = process.env.E2E_TAG || 'before'

async function capture(page, name, path, width = 1440) {
  await page.setViewportSize({ width, height: 900 })
  await page.goto(path, { waitUntil: 'networkidle' }).catch(() => {})
  await page.waitForTimeout(1500)
  // reveal-on-scroll sections : scroll through the page once so the capture shows what a visitor sees
  await page.evaluate(async () => { for (let y = 0; y < document.body.scrollHeight; y += 400) { window.scrollTo(0, y); await new Promise(r => setTimeout(r, 60)) } window.scrollTo(0, 0) })
  await page.waitForTimeout(800)
  await page.screenshot({ path: `${OUT}/${TAG}-${name}.jpg`, type: 'jpeg', quality: 55, fullPage: true })
}

test('public', async ({ page }) => {
  await capture(page, 'pu-landing', '/')
  await capture(page, 'pu-landing-mobile', '/', 390)
  await capture(page, 'pu-register', '/register')
  await capture(page, 'pu-register-mobile', '/register', 390)
})

test('company', async ({ page }) => {
  await loginCompany(page)
  for (const [n, p] of [['co-modules', '/company/modules'], ['co-module-detail', '/company/modules/workforce_planning'],
    ['co-billing-plan', '/company/billing/plan'], ['co-billing-invoices', '/company/billing/invoices'],
    ['co-billing-payment-methods', '/company/billing/payment-methods'], ['co-billing-activity', '/company/billing/activity'],
    ['co-billing-closure', '/company/billing/closure']])
    await capture(page, n, p)
  await capture(page, 'co-modules-mobile', '/company/modules', 390)
  await capture(page, 'co-billing-plan-mobile', '/company/billing/plan', 390)
})

test('platform', async ({ page }) => {
  await loginPlatform(page)
  for (const [n, p] of [['pl-catalog-modules', '/platform/catalog/modules'], ['pl-catalog-plans', '/platform/catalog/plans'],
    ['pl-plan', '/platform/plans/pro'], ['pl-module-commercial', '/platform/modules/workforce_planning/commercial'],
    ['pl-billing-overview', '/platform/billing/overview'], ['pl-billing-subscriptions', '/platform/billing/subscriptions'],
    ['pl-billing-invoices', '/platform/billing/invoices'], ['pl-billing-payments', '/platform/billing/payments'],
    ['pl-billing-coupons', '/platform/billing/coupons'], ['pl-billing-control', '/platform/billing/reconciliation'], ['pl-billing-forensics', '/platform/billing/forensics'], ['pl-billing-scheduled', '/platform/billing/scheduled-debits'], ['pl-billing-approvals', '/platform/billing/approvals'], ['pl-billing-dunning', '/platform/billing/dunning'], ['pl-billing-recovery', '/platform/billing/recovery'], ['pl-billing-credit-notes', '/platform/billing/credit-notes'], ['pl-billing-wallets', '/platform/billing/wallets'], ['pl-invoice-detail', '/platform/billing/invoices/120'], ['pl-company-billing', '/platform/companies/1/billing'],
    ['pl-company-modules', '/platform/companies/1/modules']])
    await capture(page, n, p)
})

// MF-DS — the design-system templates on a phone (rail → strip, stakes strip, list)
test('platform mobile', async ({ page }) => {
  await loginPlatform(page)
  await capture(page, 'm-billing-dunning', '/platform/billing/dunning', 390)
})

// MF-DS — the invoice record is where the invoice is managed : primary action for its state, the others in the menu,
// the shared dialogs (opened, never submitted here)
test('platform invoice record actions', async ({ page }) => {
  await loginPlatform(page)
  await page.setViewportSize({ width: 1440, height: 900 })
  await page.goto('/platform/billing/invoices/120', { waitUntil: 'networkidle' })
  await page.getByTestId('invoice-record-actions').waitFor()
  await page.screenshot({ path: `${OUT}/${TAG}-rec-1-header.jpg`, type: 'jpeg', quality: 60 })
  await page.getByTestId('invoice-record-menu').click()
  await page.getByTestId('invoice-action-creditNote').waitFor()
  await page.waitForTimeout(600)
  await page.screenshot({ path: `${OUT}/${TAG}-rec-2-menu.jpg`, type: 'jpeg', quality: 60 })
  await page.getByTestId('invoice-action-creditNote').click()
  await page.getByRole('dialog').waitFor()
  await page.waitForTimeout(600)
  await page.screenshot({ path: `${OUT}/${TAG}-rec-3-credit-note.jpg`, type: 'jpeg', quality: 60 })
  // a paid invoice : « Rembourser » is its primary action ; the refund dialog shows what can still be given back
  await page.goto('/platform/billing/invoices/119', { waitUntil: 'networkidle' })
  await page.getByTestId('invoice-action-refund').click()
  await page.getByRole('dialog').waitFor()
  await page.waitForTimeout(1200)
  await page.screenshot({ path: `${OUT}/${TAG}-rec-4-refund.jpg`, type: 'jpeg', quality: 60 })
})

// MF-DS — dark mode, switched with the app's own theme switcher on each page (the account preference re-applies the
// theme at load), set back to light at the end
test('platform dark', async ({ page }) => {
  await loginPlatform(page)
  await page.setViewportSize({ width: 1440, height: 900 })
  const setTheme = async name => {
    if (!(await page.getByRole('button', { name: 'Thème d\'affichage' }).first().isVisible())) // R2.2 : tools menu
      await page.locator('[data-test="navbar-more"]').first().click()
    await page.getByRole('button', { name: 'Thème d\'affichage' }).first().click()
    await page.getByRole('option', { name }).or(page.getByRole('listitem').filter({ hasText: new RegExp(`^${name}$`, 'i') })).first().click()
    if (await page.locator('[data-test="navbar-more"][aria-expanded="true"]').count())
      await page.keyboard.press('Escape')
    await page.waitForTimeout(700)
  }
  for (const [n, p] of [['dk-billing-dunning', '/platform/billing/dunning'], ['dk-billing-scheduled', '/platform/billing/scheduled-debits'], ['dk-invoice-detail', '/platform/billing/invoices/120'], ['dk-billing-recovery', '/platform/billing/recovery'], ['dk-billing-overview', '/platform/billing/overview']]) {
    await page.goto(p, { waitUntil: 'networkidle' })
    await setTheme('dark')
    await page.screenshot({ path: `${OUT}/${TAG}-${n}.jpg`, type: 'jpeg', quality: 60 })
  }
  await setTheme('light')
})
