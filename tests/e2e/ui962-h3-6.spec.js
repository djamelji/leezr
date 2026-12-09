// ADR-962.31 (H3.6 : C-058, E-004) — referrals : the programme configured from Réglages (not a tab next to the
// applications) ; « Mes parrainages » : error state, withdrawal asked first with its consequences, phone dialogs.
// Clone only : the programme is configured for company 1 (one open position), restored after ; the referrals created
// by the recipe are removed after.
import { execFileSync } from 'node:child_process'
import { expect, test } from '@playwright/test'
import { FIXTURE_PASSWORD, loginCompany } from './helpers.js'

const DB = process.env.E2E_DB_DATABASE
const tinker = php => execFileSync('php', ['artisan', 'tinker', `--execute=${php}`], { env: { ...process.env, DB_DATABASE: DB }, encoding: 'utf8' }).trim().split('\n').pop()

test.describe.configure({ mode: 'serial' })
test.skip(!DB, 'needs the clone database')

let baseline = 0
let defaults = null
test.beforeAll(() => {
  // the referral module is offered on quote only : on the clone it is granted for the recipe through the jobdomain
  // proposal, activated by the normal engine, then everything is put back (module off, proposal list restored)
  defaults = tinker(`$j = \\App\\Core\\Jobdomains\\Jobdomain::where('key','logistique')->first(); $was = $j->default_modules; $j->update(['default_modules' => array_values(array_unique(array_merge($was, ['workforce_referral'])))]); $r = \\App\\Core\\Modules\\ModuleActivationEngine::enable(\\App\\Core\\Models\\Company::find(1), 'workforce_referral'); echo json_encode($was);`)
  baseline = Number(tinker(`echo \\App\\Modules\\Workforce\\Referral\\Models\\Referral::withoutGlobalScopes()->max('id') ?? 0;`))
  tinker(`\\App\\Modules\\Workforce\\Referral\\Models\\ReferralSettings::withoutGlobalScopes()->updateOrCreate(['company_id'=>1],['mode'=>'both','job_role_ids'=>[\\App\\Core\\Workforce\\JobRole::withoutGlobalScopes()->where('company_id',1)->orderBy('id')->value('id')],'notify_reviewers'=>false,'retention_days'=>180,'link_days'=>30]); echo 1;`)
})
test.afterAll(() => {
  if (defaults) tinker(`\\App\\Core\\Modules\\ModuleActivationEngine::disable(\\App\\Core\\Models\\Company::find(1), 'workforce_referral'); \\App\\Core\\Modules\\CompanyModule::where('company_id',1)->where('module_key','workforce_referral')->delete(); \\App\\Core\\Jobdomains\\Jobdomain::where('key','logistique')->update(['default_modules' => json_encode(json_decode('${defaults}', true))]); echo 1;`)
  tinker(`\\App\\Modules\\Workforce\\Referral\\Models\\Referral::withoutGlobalScopes()->where('id','>',${baseline})->delete(); \\App\\Modules\\Workforce\\Referral\\Models\\ReferralSettings::withoutGlobalScopes()->where('company_id',1)->delete(); echo 1;`)
})

const asUser = async (page, who) => {
  await page.context().clearCookies()
  await loginCompany(page, `${who}@leezr.test`, FIXTURE_PASSWORD)
}

for (const device of ['desktop', 'mobile']) {
  test(`C-058 applications without a settings tab ; the programme from Réglages — ${device}`, async ({ page }) => {
    test.setTimeout(150000)
    if (device === 'mobile') await page.setViewportSize({ width: 390, height: 844 })
    await asUser(page, 'owner')
    await page.goto('/company/workforce/referrals', { waitUntil: 'load' })
    await page.waitForTimeout(2500)
    const seen = { tabs: await page.locator('.v-tab').count(), configure: await page.locator('[data-test="referrals-tab-settings"]').count() }
    await page.goto('/company/settings', { waitUntil: 'load' })
    const entry = page.locator('[data-test="settings-entry-settings-referrals"]')
    await entry.waitFor({ timeout: 30000 })
    await entry.click()
    await page.waitForURL(/\/company\/workforce\/referrals\/settings/, { timeout: 30000 })
    await page.waitForTimeout(2500)
    seen.settings_title = await page.getByText('Réglages du parrainage').count()
    seen.back_to_applications = await page.locator('[data-test="referrals-open-applications"]').count()
    await page.screenshot({ path: `docs/bmad/ui962-h3/h3-6-referral-settings-${device}.png` })
    console.log(`[h3.6 referrals ${device}]`, JSON.stringify(seen))
    expect(seen.tabs).toBe(0)
    expect(seen.configure).toBe(1)
    expect(seen.settings_title).toBeGreaterThan(0)
    expect(seen.back_to_applications).toBe(1)
  })
}

for (const device of ['desktop', 'mobile']) {
  test(`E-004 recommend, then withdraw : asked first, consequences said — ${device}`, async ({ page }) => {
    test.setTimeout(180000)
    if (device === 'mobile') await page.setViewportSize({ width: 390, height: 844 })
    await asUser(page, 'owner')
    await page.goto('/company/my-referrals', { waitUntil: 'load' })
    const recommend = page.locator('[data-test^="referral-recommend-"]').first()
    await recommend.waitFor({ timeout: 30000 })
    await recommend.click()
    await page.locator('[data-test="recommend-first-name"] input').fill(`Proche ${device}`)
    await page.locator('[data-test="recommend-email"] input').fill(`proche-${device}@example.test`)
    await page.locator('[data-test="recommend-confirm"]').click()
    await page.waitForTimeout(2000)
    const seen = { dialog_fullscreen: await page.locator('.v-dialog--fullscreen:visible').count() }
    await page.keyboard.press('Escape')
    await page.goto('/company/my-referrals', { waitUntil: 'load' })
    const withdraw = page.locator('[data-test^="referral-withdraw-"]').filter({ hasNot: page.locator('[data-test="referral-withdraw-dialog"]') }).first()
    await withdraw.waitFor({ timeout: 30000 })
    await withdraw.click()
    const dialog = page.locator('[data-test="referral-withdraw-dialog"]')
    await dialog.waitFor({ timeout: 10000 })
    const text = await dialog.innerText()
    seen.says = { link: /cessera de fonctionner/.test(text), data: /effacées/.test(text), reward: /récompense/.test(text), final: /définitif/.test(text) }
    await page.waitForTimeout(600) // dialog transition
    await page.screenshot({ path: `docs/bmad/ui962-h3/h3-6-withdraw-${device}.png` })
    const before = Number(tinker(`echo \\App\\Modules\\Workforce\\Referral\\Models\\Referral::withoutGlobalScopes()->where('id','>',${baseline})->where('status','withdrawn')->count();`))
    await page.locator('[data-test="referral-withdraw-confirm"]').click()
    await page.waitForTimeout(2500)
    seen.withdrawn = Number(tinker(`echo \\App\\Modules\\Workforce\\Referral\\Models\\Referral::withoutGlobalScopes()->where('id','>',${baseline})->where('status','withdrawn')->count();`)) - before
    console.log(`[h3.6 withdraw ${device}]`, JSON.stringify(seen))
    if (device === 'mobile') expect(seen.dialog_fullscreen).toBeGreaterThan(0)
    expect(seen.says).toEqual({ link: true, data: true, reward: true, final: true })
    expect(seen.withdrawn).toBe(1)
  })
}

test('E-004 a load failure is said, not a blank page ; the employee without the right is refused', async ({ page }) => {
  test.setTimeout(150000)
  await asUser(page, 'owner')
  await page.route('**/api/workforce/referrals/mine**', route => route.fulfill({ status: 500, body: '{}' }))
  await page.goto('/company/my-referrals', { waitUntil: 'load' })
  await page.locator('[data-test="my-referrals-error"]').waitFor({ timeout: 30000 })
  await page.unroute('**/api/workforce/referrals/mine**')
  await page.getByRole('button', { name: /Réessayer|Retry/ }).click()
  await page.locator('[data-test^="referral-opportunity-"]').first().waitFor({ timeout: 30000 })
  await asUser(page, 'salarie')
  await page.goto('/company/my-referrals', { waitUntil: 'load' })
  await page.waitForTimeout(2500)
  const path = new URL(page.url()).pathname
  console.log('[h3.6 limited]', JSON.stringify({ path }))
  expect(path).not.toBe('/company/my-referrals')
})
