// ADR-962.27 (H3.3 : C-059, C-051, C-038, C-063) — one « À traiter » queue fed by the existing providers, absence files
// included ; the absence configuration out of the daily tabs ; no integration health in the HR cockpit.
// Clone only : one absence file is put in the « document sent / authorization to review » states, then restored.
import { execFileSync } from 'node:child_process'
import { expect, test } from '@playwright/test'
import { FIXTURE_PASSWORD, loginCompany } from './helpers.js'

const DB = process.env.E2E_DB_DATABASE
const tinker = php => execFileSync('php', ['artisan', 'tinker', `--execute=${php}`], { env: { ...process.env, DB_DATABASE: DB }, encoding: 'utf8' }).trim().split('\n').pop()

test.describe.configure({ mode: 'serial' })
test.skip(!DB, 'needs the clone database')

let seeded = null
test.beforeAll(() => {
  // an approved absence of someone in the owner's company (not the owner) : document sent, authorization to review
  seeded = JSON.parse(tinker(`$l = \\App\\Core\\Workforce\\LeaveRequest::withoutGlobalScopes()->where('company_id',1)->where('status','approved')->whereHas('employee', fn($q) => $q->whereNull('user_id')->orWhereHas('user', fn($u) => $u->where('email','!=','owner@leezr.test')))->orderBy('id')->first(); $was = ['id'=>$l->id,'j'=>$l->justification_status,'a'=>$l->authorization_status]; \\App\\Core\\Workforce\\LeaveRequest::withoutGlobalScopes()->whereKey($l->id)->update(['justification_status'=>'submitted','authorization_status'=>'to_review']); echo json_encode($was);`))
})
test.afterAll(() => {
  if (seeded) tinker(`\\App\\Core\\Workforce\\LeaveRequest::withoutGlobalScopes()->whereKey(${seeded.id})->update(['justification_status'=>${seeded.j ? `'${seeded.j}'` : 'null'},'authorization_status'=>${seeded.a ? `'${seeded.a}'` : 'null'}]); echo 1;`)
})

for (const device of ['desktop', 'mobile']) {
  test(`C-059 absence files in the single queue, opened on their state — ${device}`, async ({ page }) => {
    test.setTimeout(150000)
    if (device === 'mobile') await page.setViewportSize({ width: 390, height: 844 })
    await loginCompany(page, 'owner@leezr.test', FIXTURE_PASSWORD)
    await page.goto('/company/workforce/requests', { waitUntil: 'load' })
    const chip = page.getByText("Justificatifs d'absence à examiner").first()
    await chip.waitFor({ timeout: 30000 })
    const seen = { auth_chip: await page.getByText("Autorisations d'absence à décider").count() }
    await chip.click()
    await page.waitForTimeout(800)
    const row = page.getByText(/justificatif\(s\) d'absence remis à examiner/).first()
    seen.row = await row.count()
    await page.locator('button:visible, a:visible').filter({ hasText: 'Ouvrir' }).first().click()
    await page.waitForURL(/\/company\/workforce\/leave\/files\?state=to_review/, { timeout: 30000 })
    await page.waitForTimeout(2500)
    seen.url = new URL(page.url()).pathname + new URL(page.url()).search
    seen.queue_rows = await page.locator('[data-test^="absence-queue-row"], .v-list-item:visible, tbody tr:visible').count()
    console.log(`[h3.3 queue ${device}]`, JSON.stringify(seen))
    expect(seen.auth_chip).toBeGreaterThan(0)
    expect(seen.row).toBeGreaterThan(0)
    expect(seen.queue_rows).toBeGreaterThan(0)
  })
}

test('C-059 the payroll validator and HR reach the queue (no dead end from the home)', async ({ page }) => {
  test.setTimeout(150000)
  const seen = {}
  for (const email of ['pay@leezr.test', 'rh-nopay@leezr.test']) {
    await page.context().clearCookies()
    await loginCompany(page, email, FIXTURE_PASSWORD)
    await page.goto('/company/workforce/requests', { waitUntil: 'load' })
    await page.waitForTimeout(3000)
    seen[email.split('@')[0]] = { path: new URL(page.url()).pathname, forbidden: await page.getByText(/Accès refusé|403/).count() }
  }
  console.log('[h3.3 access]', JSON.stringify(seen))
  for (const v of Object.values(seen)) {
    expect(v.path).toBe('/company/workforce/requests')
    expect(v.forbidden).toBe(0)
  }
})

for (const device of ['desktop', 'mobile']) {
  test(`C-051 configuration out of the daily tabs, still opened from Réglages ; C-038 no integration health — ${device}`, async ({ page }) => {
    test.setTimeout(150000)
    if (device === 'mobile') await page.setViewportSize({ width: 390, height: 844 })
    await loginCompany(page, 'owner@leezr.test', FIXTURE_PASSWORD)
    await page.goto('/company/workforce/leave/requests', { waitUntil: 'load' })
    await page.waitForTimeout(3500)
    const tabsText = (await page.locator('.v-tabs:visible, [data-test^="asn-"]:visible').allInnerTexts()).join(' ')
    const seen = { config_in_daily_tabs: /Configuration|Types d.absence|Réglages/i.test(tabsText) || await page.locator('[data-test="asn-mtab-config"]:visible, [data-test="asn-tab-config"]:visible').count() > 0 }
    await page.goto('/company/workforce/leave/config', { waitUntil: 'load' })
    await page.waitForTimeout(3500)
    seen.config_opened = await page.locator('[data-test="asn-mtab-config"]:visible, [data-test="asn-tab-config"]:visible').count() + await page.getByText(/Types d.absence/).count()
    await page.goto('/company/workforce/cockpit', { waitUntil: 'load' })
    await page.waitForTimeout(4000)
    seen.cockpit_integrations = await page.locator('[data-test="cockpit-integrations"]').count()
    console.log(`[h3.3 config+cockpit ${device}]`, JSON.stringify(seen))
    expect(seen.config_in_daily_tabs).toBe(false)
    expect(seen.config_opened).toBeGreaterThan(0)
    expect(seen.cockpit_integrations).toBe(0)
  })
}
