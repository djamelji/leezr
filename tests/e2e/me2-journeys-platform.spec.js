import { expect, test } from '@playwright/test'
import { loginPlatform } from './helpers.js'
import { CLONE_NOW, Journey, safe } from './me2-journeys-lib.js'

/*
 * M-E.2 journeys — platform operators (admin, finance-reader, support-only). Characterisation only on the
 * recipe clone: navigation and reading only (no write). Sanity assertion only.
 */
test.skip(!process.env.E2E_BASE_URL, 'recipe clone only')
test.use({ locale: 'fr-FR', timezoneId: 'Europe/Paris' })
test.setTimeout(300_000)

const OPERATORS = ['admin@leezr.com', 'finance-reader@leezr.com', 'support-only@leezr.com']

async function viaNav(page, j, href) {
  const link = page.locator(`a[href="${href}"]`).first()
  if (await link.isVisible().catch(() => false)) { await j.click(link); return true }
  j.note(`no visible nav entry ${href}; direct address used`)
  await page.goto(href, { waitUntil: 'networkidle' })
  return false
}

for (const email of OPERATORS) {
  test(`platform journeys ${email}`, async ({ page }) => {
    await page.clock.setFixedTime(CLONE_NOW)
    await page.setViewportSize({ width: 1440, height: 900 })
    await loginPlatform(page, email)

    const a = new Journey(page, 'P1-company-360', email)
    await safe(a, 'company-360', async () => {
      await viaNav(page, a, '/platform/companies')
      await a.step('companies')
      const search = page.getByPlaceholder(/Rechercher/).last()
      if (await search.isVisible().catch(() => false)) { await a.fill(search, 'Logistics'); await a.settle(1500) }
      const row = page.getByText('Leezr Logistics').first()
      if (await row.isVisible().catch(() => false)) await a.click(row)
      else await page.goto('/platform/companies/1', { waitUntil: 'networkidle' })
      await a.step('company-360')
      await a.dump('company-360')
      const tabs = await page.locator('.v-main [role=tab], .v-main .v-tab').allInnerTexts().catch(() => [])
      a.note({ label: 'tabs', tabs })
      for (const t of tabs.slice(1, 6)) {
        await a.click(page.locator('.v-main [role=tab], .v-main .v-tab').filter({ hasText: t.trim() }).first()).catch(() => {})
        await a.step(`tab-${t.trim().slice(0, 20)}`)
      }
    })
    a.finish()

    const m = new Journey(page, 'P2-plans-modules', email)
    await safe(m, 'catalog', async () => {
      await page.goto('/platform/dashboard/overview', { waitUntil: 'networkidle' })
      await viaNav(page, m, '/platform/catalog/modules')
      await m.step('catalog-modules')
      await m.dump('catalog-modules')
      const plans = page.getByText(/^Offres|^Plans|^Formules/).first()
      if (await plans.isVisible().catch(() => false)) { await m.click(plans); await m.step('plans'); await m.dump('plans') }
    })
    m.finish()

    const b = new Journey(page, 'P3-billing', email)
    await safe(b, 'billing', async () => {
      await page.goto('/platform/dashboard/overview', { waitUntil: 'networkidle' })
      await viaNav(page, b, '/platform/billing/overview')
      await b.step('billing-overview')
      await b.dump('billing-overview')
      const inv = page.getByText(/^Factures$/).first()
      if (await inv.isVisible().catch(() => false)) { await b.click(inv); await b.step('billing-invoices') }
    })
    b.finish()

    const s = new Journey(page, 'P4-support', email)
    await safe(s, 'support', async () => {
      await page.goto('/platform/dashboard/overview', { waitUntil: 'networkidle' })
      await viaNav(page, s, '/platform/communications/support')
      await s.step('support-inbox')
      await s.dump('support-inbox')
      await viaNav(page, s, '/platform/messaging/inbox')
      await s.step('messaging-inbox')
    })
    s.finish()
    expect(page.url()).not.toMatch(/login$/)
  })
}
