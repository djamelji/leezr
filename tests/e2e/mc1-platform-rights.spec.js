// M-C.1 (2026-12-14) — Platform rights, per profile, in a real browser on a marked clone. For each profile: every menu
// entry it is given and every Company record tab it may open load WITHOUT any refused request (ADR-418, zero 403 on
// normal paths) and without JS error; a page it may not open, typed directly, lands on the 403 page without asking
// the server for its data; a revoked right takes effect on the next sign-in. Temporary profiles, removed after.
import { execFileSync } from 'node:child_process'
import { expect, test } from '@playwright/test'
import { FIXTURE_PASSWORD, loginPlatform, watchNetwork } from './helpers.js'

const DB = process.env.E2E_DB_DATABASE
const tinker = (php, extraEnv = {}) => execFileSync('php', ['artisan', 'tinker', `--execute=${php}`], { env: { ...process.env, DB_DATABASE: DB, ...extraEnv }, encoding: 'utf8' }).trim().split('\n').pop()

test.describe.configure({ mode: 'serial' })
test.skip(!DB, 'needs the clone database')

const COMPANY_TABS = ['overview', 'onboarding', 'configuration', 'billing', 'modules', 'members', 'extractions', 'activity']
const PROFILES = {
  'recette-mc1-super@leezr.test': { role: 'super_admin' },
  'recette-mc1-companies@leezr.test': { role: 'recette_mc1_companies', perms: ['view_companies'] },
  'recette-mc1-finance@leezr.test': { role: 'recette_mc1_finance', perms: ['view_companies', 'view_billing', 'manage_billing'] },
  'recette-mc1-support@leezr.test': { role: 'recette_mc1_support', perms: ['manage_support', 'assign_support'] },
  'recette-mc1-admin@leezr.test': { role: 'admin' }, // the seeded administrator role: partial rights (no exceptional export, no devices…)
}
const phpList = a => JSON.stringify(a).replace(/"/g, '\'')

test.beforeAll(() => {
  for (const [email, p] of Object.entries(PROFILES)) {
    const role = p.perms
      ? `$r = \\App\\Platform\\Models\\PlatformRole::updateOrCreate(['key'=>'${p.role}'],['name'=>'Recette M-C.1']); $r->permissions()->sync(\\App\\Platform\\Models\\PlatformPermission::whereIn('key',${phpList(p.perms)})->pluck('id'));`
      : `$r = \\App\\Platform\\Models\\PlatformRole::where('key','${p.role}')->firstOrFail();`
    tinker(`${role} $u = \\App\\Platform\\Models\\PlatformUser::updateOrCreate(['email'=>'${email}'],['first_name'=>'Recette','last_name'=>'MC1','password'=>\\Illuminate\\Support\\Facades\\Hash::make(getenv('RECIPE_PW'))]); $u->roles()->sync([$r->id]); echo 1;`, { RECIPE_PW: FIXTURE_PASSWORD })
  }
})
test.afterAll(() => {
  tinker(`\\App\\Platform\\Models\\PlatformUser::where('email','like','recette-mc1-%')->get()->each(function ($u) { $u->roles()->detach(); $u->delete(); }); \\App\\Platform\\Models\\PlatformRole::where('key','like','recette_mc1_%')->get()->each(function ($r) { $r->permissions()->detach(); $r->delete(); }); echo 1;`)
  const left = tinker(`echo \\App\\Platform\\Models\\PlatformUser::where('email','like','recette-mc1-%')->count() + \\App\\Platform\\Models\\PlatformRole::where('key','like','recette_mc1_%')->count();`)
  expect(left).toBe('0')
})

const companyId = () => Number(tinker('echo \\App\\Core\\Models\\Company::query()->orderBy(\'id\')->value(\'id\');'))

const settle = async page => {
  await page.waitForLoadState('networkidle')
  await page.waitForTimeout(400)
}

/** Walks the profile's menu, then the record tabs it can see: no refusal, no JS error. Returns what it visited. */
const walk = async (page, email, label) => {
  const net = watchNetwork(page)
  await loginPlatform(page, email, FIXTURE_PASSWORD)
  await settle(page)
  const menu = [...new Set(await page.locator('.layout-vertical-nav a[href^="/platform"]').evaluateAll(as => as.map(a => a.getAttribute('href'))))]
  expect(menu.length, `${label} : a menu`).toBeGreaterThan(0)
  for (const href of menu) {
    await page.goto(href, { waitUntil: 'load' })
    await settle(page)
    await expect(page, `${label} : ${href} is not refused`).not.toHaveURL(/\/platform\/(403|forbidden)/)
  }
  const tabs = []
  if (menu.some(h => h.startsWith('/platform/companies'))) {
    const id = companyId()
    await page.goto(`/platform/companies/${id}`, { waitUntil: 'load' })
    await settle(page)
    const shown = await page.locator('[role="tab"]').evaluateAll(ts => ts.map(t => (t.getAttribute('value') || t.getAttribute('data-test') || t.textContent || '').trim()))
    for (const tab of COMPANY_TABS) {
      await page.goto(`/platform/companies/${id}/${tab}`, { waitUntil: 'load' })
      await settle(page)
      if (new URL(page.url()).pathname.endsWith(`/${tab}`)) tabs.push(tab)
    }
    expect(shown.length, `${label} : record tabs`).toBeGreaterThan(0)
  }
  net.assertClean(label)

  return { menu, tabs }
}

for (const [email, label] of Object.keys(PROFILES).map(e => [e, e.split('@')[0].replace('recette-mc1-', '')])) {
  test(`${label} : menu and Company record load without any refused request`, async ({ page }) => {
    test.setTimeout(300000)
    const seen = await walk(page, email, label)
    test.info().annotations.push({ type: 'visited', description: `${seen.menu.length} menu entries · tabs ${seen.tabs.join(',')}` })
    if (label === 'support') expect(seen.menu.some(h => h.startsWith('/platform/companies'))).toBe(false)
    if (label === 'companies') expect(seen.tabs).not.toContain('configuration')
  })
}

test('a page outside the profile, typed directly, shows the 403 page without requesting its data', async ({ page }) => {
  test.setTimeout(120000)
  const asked = []
  page.on('response', r => { if (/\/api\/platform\/(billing\/invoices|access|roles)/.test(new URL(r.url()).pathname)) asked.push(`${r.status()} ${new URL(r.url()).pathname}`) })
  await loginPlatform(page, 'recette-mc1-companies@leezr.test', FIXTURE_PASSWORD)
  for (const path of ['/platform/billing/invoices', '/platform/access/roles']) {
    await page.goto(path, { waitUntil: 'load' })
    await settle(page)
    await expect(page, path).toHaveURL(/\/platform\/403|reason=/)
  }
  expect(asked).toEqual([])
})

test('a revoked right takes effect on the next sign-in', async ({ browser }) => {
  test.setTimeout(150000)
  const email = 'recette-mc1-finance@leezr.test'
  tinker(`\\App\\Platform\\Models\\PlatformRole::where('key','recette_mc1_finance')->first()->permissions()->sync(\\App\\Platform\\Models\\PlatformPermission::whereIn('key',['view_companies'])->pluck('id')); echo 1;`)
  const ctx = await browser.newContext()
  const page = await ctx.newPage()
  const net = watchNetwork(page)
  await loginPlatform(page, email, FIXTURE_PASSWORD)
  await page.goto(`/platform/companies/${companyId()}/billing`, { waitUntil: 'load' })
  await settle(page)
  await expect(page.locator('[data-test="company-next-due"]')).toHaveCount(0)
  expect(net.paths('/api/platform/billing/companies')).toEqual([])
  net.assertClean('finance revoked')
  await ctx.close()
})
