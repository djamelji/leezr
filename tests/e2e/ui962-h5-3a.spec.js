// ADR-962.44 (H5.3a-a) — billing screens show only the actions the server accepts (writes = manage_billing ; company
// subscription / payment methods / wallet = manage_companies). Display narrowed, no right widened, no amount touched.
// Profiles : view_billing only, view_billing + view_companies (temporary accounts on the clone, removed after), super admin.
import { execFileSync } from 'node:child_process'
import { expect, test } from '@playwright/test'
import { FIXTURE_PASSWORD, loginPlatform } from './helpers.js'

const DB = process.env.E2E_DB_DATABASE
const tinker = (php, extraEnv = {}) => execFileSync('php', ['artisan', 'tinker', `--execute=${php}`], { env: { ...process.env, DB_DATABASE: DB, ...extraEnv }, encoding: 'utf8' }).trim().split('\n').pop()

test.describe.configure({ mode: 'serial' })
test.skip(!DB, 'needs the clone database')

const PROFILES = { 'recette-h53-billing@leezr.test': ['view_billing'], 'recette-h53-billco@leezr.test': ['view_billing', 'view_companies'] }
const roleKey = email => `recette_h53_${email.split('@')[0].split('-').pop()}`

test.beforeAll(() => {
  for (const [email, perms] of Object.entries(PROFILES)) {
    tinker(`$r = \\App\\Platform\\Models\\PlatformRole::updateOrCreate(['key'=>'${roleKey(email)}'],['name'=>'Recette H5.3']); $r->permissions()->sync(\\App\\Platform\\Models\\PlatformPermission::whereIn('key',${JSON.stringify(perms).replace(/"/g, "'")})->pluck('id')); $u = \\App\\Platform\\Models\\PlatformUser::updateOrCreate(['email'=>'${email}'],['first_name'=>'Recette','last_name'=>'H53','password'=>\\Illuminate\\Support\\Facades\\Hash::make(getenv('RECIPE_PW'))]); $u->roles()->sync([$r->id]); echo 1;`, { RECIPE_PW: FIXTURE_PASSWORD })
  }
})
test.afterAll(() => {
  for (const email of Object.keys(PROFILES))
    tinker(`$u = \\App\\Platform\\Models\\PlatformUser::where('email','${email}')->first(); if ($u) { $u->roles()->detach(); $u->delete(); } $r = \\App\\Platform\\Models\\PlatformRole::where('key','${roleKey(email)}')->first(); if ($r) { $r->permissions()->detach(); $r->delete(); } echo 1;`)
  const left = tinker(`echo \\App\\Platform\\Models\\PlatformUser::where('email','like','recette-h53-%')->count() + \\App\\Platform\\Models\\PlatformRole::where('key','like','recette_h53_%')->count();`)
  expect(left).toBe('0')
})

const shot = (page, name) => page.screenshot({ path: `docs/bmad/ui962-h5/${name}.png`, fullPage: false })
// same-origin fetch from the SPA (Sanctum stateful session), exactly as the app calls the API
const status = (page, url) => page.evaluate(u => fetch(u, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'include' }).then(r => r.status), url)
const forbidden = page => {
  const hits = []
  page.on('response', r => { if (r.status() === 403 && r.url().includes('/api/platform/')) hits.push(r.url()) })

  return hits
}

test('view_billing only : reads billing, meets no refused action, never a 403', async ({ page }) => {
  test.setTimeout(150000)
  const hits = forbidden(page)
  await loginPlatform(page, 'recette-h53-billing@leezr.test', FIXTURE_PASSWORD)
  await page.goto('/platform/billing/overview', { waitUntil: 'load' })
  await expect(page.locator('[data-test="billing-header"]')).toBeVisible({ timeout: 20000 })
  for (const tab of ['subscriptions', 'dunning', 'recovery', 'forensics']) {
    await page.goto(`/platform/billing/${tab}`, { waitUntil: 'load' })
    await page.waitForLoadState('networkidle')
  }
  await expect(page.locator('[data-test="forensics-needs-companies"]')).toBeVisible()
  await shot(page, 'h53a-1-forensics-billing-only')
  await page.goto('/platform/billing/recovery', { waitUntil: 'load' })
  await page.waitForLoadState('networkidle')
  await expect(page.getByRole('button', { name: /rejouer|récupérer|replay|recover/i })).toHaveCount(0)
  expect(hits, hits.join('\n')).toEqual([])
})

test('view_billing + view_companies : company billing tab without write actions', async ({ page }) => {
  test.setTimeout(150000)
  const hits = forbidden(page)
  await loginPlatform(page, 'recette-h53-billco@leezr.test', FIXTURE_PASSWORD)
  await page.goto('/platform/companies/1/billing', { waitUntil: 'load' })
  await page.waitForLoadState('networkidle')
  await expect(page.getByText(/Moyens de paiement|Payment methods/).first()).toBeVisible({ timeout: 20000 })
  await expect(page.locator('[aria-label="Actions sur la facture"]:visible, [aria-label="Invoice actions"]:visible')).toHaveCount(0)
  await expect(page.getByRole('button', { name: /Ajouter une carte|Add card|Résilier|Cancel subscription|Ajuster|Adjust/ })).toHaveCount(0)
  await page.goto('/platform/billing/forensics', { waitUntil: 'load' })
  await page.waitForLoadState('networkidle')
  await expect(page.locator('[data-test="forensics-needs-companies"]')).toHaveCount(0) // the right is held : search offered
  await shot(page, 'h53a-2-company-billing-readonly')
  expect(hits, hits.join('\n')).toEqual([])
})

test('super admin : the actions are still there', async ({ page }) => {
  test.setTimeout(150000)
  await loginPlatform(page)
  await page.goto('/platform/billing/overview', { waitUntil: 'load' })
  await expect(page.getByTestId('billing-group-configuration')).toBeVisible({ timeout: 20000 })
  await page.goto('/platform/billing/recovery', { waitUntil: 'load' })
  await page.waitForLoadState('networkidle')
  await expect(page.getByRole('button', { name: /rejouer|replay/i }).first()).toBeVisible()
  await page.goto('/platform/companies/1/billing', { waitUntil: 'load' })
  await page.waitForLoadState('networkidle')
  await expect(page.getByRole('button', { name: /Ajouter|Add/ }).first()).toBeVisible({ timeout: 20000 })
})

test('view_billing only : direct API reads of manage_billing data refused, deep links show no forbidden screen', async ({ page }) => {
  test.setTimeout(150000)
  await loginPlatform(page, 'recette-h53-billing@leezr.test', FIXTURE_PASSWORD)
  await page.goto('/platform/billing/overview', { waitUntil: 'load' })
  for (const url of ['/api/platform/billing/dead-letters', '/api/platform/billing/coupons', '/api/platform/billing/billing-policy', '/api/platform/billing/payment-modules', '/api/platform/billing/audit-export?start_date=2026-01-01&end_date=2026-12-31'])
    expect(await status(page, url), url).toBe(403)
  expect(await status(page, '/api/platform/billing/invoices')).toBe(200)
  for (const path of ['/platform/billing/coupons', '/platform/billing/tariff-review', '/platform/billing/settings', '/platform/settings/billing']) {
    await page.goto(path, { waitUntil: 'load' })
    await page.waitForLoadState('networkidle')
    await expect(page.getByRole('button', { name: /nouveau coupon|créer|enregistrer|confirmer le prix|new coupon|save/i })).toHaveCount(0)
  }
  await shot(page, 'h53a-3-deep-link-settings-billing-only')
})

// ── ADR-962.45 (H5.3a-2) — five sections, waiting counts, list state kept across detail and refresh ──
const titles = async page => (await page.getByTestId('billing-groups').locator('[data-testid^="billing-group-"]:not([data-testid^="billing-group-count"])').allInnerTexts()).map(s => s.replace(/\s*\d+\s*$/, '').trim())

test('super admin : five sections, « À traiter » counts the waiting items, approvals pre-filtered', async ({ page }) => {
  test.setTimeout(150000)
  await loginPlatform(page)
  await page.goto('/platform/billing/overview', { waitUntil: 'load' })
  await expect(page.getByTestId('billing-groups')).toBeVisible({ timeout: 20000 })
  expect(await titles(page)).toEqual(["Vue d'ensemble", 'À traiter', 'Opérations', 'Contrôle', 'Configuration'])
  const r = await page.evaluate(() => fetch('/api/platform/billing/recovery-status', { headers: { Accept: 'application/json' } }).then(x => x.json()))
  const waiting = (r.overdue_invoices || 0) + (r.dead_letters || 0) + (r.stuck_checkouts || 0) + (r.overdue_confirmations || 0) + (r.pending_approvals || 0)
  if (waiting > 0)
    await expect(page.getByTestId('billing-group-count-to_handle')).toHaveText(String(waiting))
  else
    await expect(page.getByTestId('billing-group-count-to_handle')).toHaveCount(0)
  await page.getByTestId('billing-group-to_handle').click()
  await page.waitForURL(/\/platform\/billing\/dunning/)
  await expect(page.getByTestId('billing-pages').getByRole('link')).toHaveCount(3) // relances, reprise, approbations (MF-3B A : tariff review is a view of Approbations)
  await page.getByTestId('billing-page-approvals').click()
  await page.waitForURL(/\/platform\/billing\/approvals/)
  await page.waitForLoadState('networkidle')
  const rows = page.locator('.v-window-item--active tbody tr')
  if (r.pending_approvals > 0)
    await expect(rows).toHaveCount(r.pending_approvals)
  await shot(page, 'h53a-4-a-traiter-approbations')
  await page.reload({ waitUntil: 'load' }) // a refresh keeps the section and the page
  await expect(page.getByTestId('billing-group-to_handle')).toHaveClass(/lz-section-rail__heading--active/, { timeout: 20000 })
  await expect(page.getByTestId('billing-page-approvals')).toHaveAttribute('aria-current', 'page')
})

test('super admin : invoice list state survives opening an invoice, going back and refreshing ; detail keeps the menu', async ({ page }) => {
  test.setTimeout(150000)
  await loginPlatform(page)
  await page.goto('/platform/billing/invoices?status=open', { waitUntil: 'load' })
  await page.waitForLoadState('networkidle')
  const link = page.locator('a[href^="/platform/billing/invoices/"]').first()
  await expect(link).toBeVisible({ timeout: 20000 })
  await link.click()
  await page.waitForURL(/\/platform\/billing\/invoices\/\d+/)
  await expect(page.locator('a.router-link-active, .nav-link .router-link-active, .active').filter({ hasText: 'Facturation' }).first()).toBeVisible()
  await page.getByRole('button', { name: 'Retour aux factures' }).first().click()
  await page.waitForURL(/\/platform\/billing\/invoices\?status=open/)
  await page.reload({ waitUntil: 'load' })
  await page.waitForLoadState('networkidle')
  expect(new URL(page.url()).searchParams.get('status')).toBe('open')
  await expect(page.locator('.v-window-item--active').getByText('Ouverte').first()).toBeVisible()
  await page.goto('/platform/billing/invoices/999999999', { waitUntil: 'load' }) // opened directly : back goes to the list
  await page.getByRole('button', { name: 'Retour aux factures' }).first().click()
  await page.waitForURL(/\/platform\/billing\/invoices$/)
})

test('view_billing only : no « Configuration » section', async ({ page }) => {
  test.setTimeout(120000)
  await loginPlatform(page, 'recette-h53-billing@leezr.test', FIXTURE_PASSWORD)
  await page.goto('/platform/billing/overview', { waitUntil: 'load' })
  await expect(page.getByTestId('billing-groups')).toBeVisible({ timeout: 20000 })
  expect(await titles(page)).toEqual(["Vue d'ensemble", 'À traiter', 'Opérations', 'Contrôle'])
  await page.getByTestId('billing-group-to_handle').click()
  await expect(page.getByTestId('billing-pages').getByRole('link')).toHaveCount(3) // relances, reprise, approbations
})

// ── ADR-962.46 (H5.3a-3) — billing settings inside Facturation › Configuration ; old address redirected ──
test('super admin : billing rules in Configuration, old settings address redirected, Paramètres no longer lists billing', async ({ page }) => {
  test.setTimeout(150000)
  const hits = forbidden(page)
  await loginPlatform(page)
  await page.goto('/platform/settings/billing', { waitUntil: 'load' })
  await page.waitForURL(/\/platform\/billing\/settings/)
  await page.waitForLoadState('networkidle')
  await expect(page.locator('[data-test="settings-payment-modules"]')).toBeVisible({ timeout: 20000 })
  await shot(page, 'h53a-5-configuration')
  // ADR-962.57 — owner's decision : « Paramètres » button top right ; Configuration opens the Coupons directly
  await page.goto('/platform/billing/overview', { waitUntil: 'load' })
  await page.getByTestId('billing-settings-button').click()
  await page.waitForURL(/\/platform\/billing\/settings/)
  await page.getByTestId('billing-group-configuration').click()
  await page.waitForURL(/\/platform\/billing\/coupons/)
  await expect(page.getByTestId('billing-pages')).toHaveCount(0)
  await page.waitForLoadState('networkidle')
  await shot(page, 'h53b-parametres-coupons')
  await page.goto('/platform/settings/general', { waitUntil: 'load' })
  await page.waitForLoadState('networkidle')
  await expect(page.locator('[data-test="settings-group-billing"]')).toHaveCount(0)
  await expect(page.getByRole('tab', { name: /^Facturation$/ })).toHaveCount(0)
  expect(hits, hits.join('\n')).toEqual([])
})

// ── ADR-962.47 (H5.3a-c) — no raw technical value on the billing pages ; counts say what they count ──
test('super admin : every billing page reads in words (no raw key, code or interval), approvals without the repeated banner', async ({ page }) => {
  test.setTimeout(240000)
  const hits = forbidden(page)
  await loginPlatform(page)
  const RAW = /platformBilling\.|billing:[a-z]|\b(invoice_issued|payment_received|refund_issued|wallet_transaction|credit_note|status_mismatch|missing_local_payment|missing_stripe_payment|monthly|yearly|unknown)\b/
  const tabs = ['overview', 'dunning', 'recovery', 'approvals', 'tariff-review', 'invoices', 'payments', 'subscriptions', 'scheduled-debits', 'credit-notes', 'wallets', 'reconciliation', 'ledger', 'forensics', 'governance', 'settings', 'coupons']
  const found = []
  for (const tab of tabs) {
    await page.goto(`/platform/billing/${tab}`, { waitUntil: 'load' })
    await page.waitForLoadState('networkidle')
    const text = await page.locator('.layout-page-content, main').first().innerText()
    const m = text.match(new RegExp(`.{0,40}(${RAW.source}).{0,40}`))
    if (m)
      found.push(`${tab}: ${m[0]}`)
  }
  expect(found, found.join('\n')).toEqual([])
  await page.goto('/platform/billing/approvals', { waitUntil: 'load' })
  await page.waitForLoadState('networkidle')
  await expect(page.locator('.v-window-item--active .v-alert')).toHaveCount(0)
  const chip = page.getByTestId('billing-page-count-recovery')
  if (await chip.count())
    await expect(chip).toHaveAttribute('title', /incident/)
  await page.goto('/platform/billing/recovery', { waitUntil: 'load' })
  await page.waitForLoadState('networkidle')
  await shot(page, 'h53a-6-recovery-words')
  expect(hits, hits.join('\n')).toEqual([])
})
