// M-C.3 (2026-12-14) — Platform navigation : 5 groups, 10 entries for a super_admin (NavBuilder + manifests stay the
// source), one Live Cockpit entry, contract templates in Catalog › Métiers, the users of every company in Accès ›
// Personnes ; old addresses and bookmarks still land on the right page. Real browser, marked clone, temporary profiles.
import { execFileSync } from 'node:child_process'
import fs from 'node:fs'
import { expect, test } from '@playwright/test'
import { FIXTURE_PASSWORD, loginPlatform, watchNetwork } from './helpers.js'

const DB = process.env.E2E_DB_DATABASE
const OUT = 'docs/bmad/M-C-captures/after'
const tinker = (php, extraEnv = {}) => execFileSync('php', ['artisan', 'tinker', `--execute=${php}`], { env: { ...process.env, DB_DATABASE: DB, ...extraEnv }, encoding: 'utf8' }).trim().split('\n').pop()

test.describe.configure({ mode: 'serial' })
test.skip(!DB, 'needs the clone database')

const PROFILES = {
  'recette-mc3-super@leezr.test': { role: 'super_admin' },
  'recette-mc3-people@leezr.test': { role: 'recette_mc3_people', perms: ['view_company_users'] },
}
const phpList = a => JSON.stringify(a).replace(/"/g, '\'')

test.beforeAll(() => {
  fs.mkdirSync(OUT, { recursive: true })
  for (const [email, p] of Object.entries(PROFILES)) {
    const role = p.perms
      ? `$r = \\App\\Platform\\Models\\PlatformRole::updateOrCreate(['key'=>'${p.role}'],['name'=>'Recette M-C.3']); $r->permissions()->sync(\\App\\Platform\\Models\\PlatformPermission::whereIn('key',${phpList(p.perms)})->pluck('id'));`
      : `$r = \\App\\Platform\\Models\\PlatformRole::where('key','${p.role}')->firstOrFail();`
    tinker(`${role} $u = \\App\\Platform\\Models\\PlatformUser::updateOrCreate(['email'=>'${email}'],['first_name'=>'Recette','last_name'=>'MC3','password'=>\\Illuminate\\Support\\Facades\\Hash::make(getenv('RECIPE_PW'))]); $u->roles()->sync([$r->id]); echo 1;`, { RECIPE_PW: FIXTURE_PASSWORD })
  }
})
test.afterAll(() => {
  tinker(`\\App\\Platform\\Models\\PlatformUser::where('email','like','recette-mc3-%')->get()->each(function ($u) { $u->roles()->detach(); $u->delete(); }); \\App\\Platform\\Models\\PlatformRole::where('key','like','recette_mc3_%')->get()->each(function ($r) { $r->permissions()->detach(); $r->delete(); }); echo 1;`)
  expect(tinker(`echo \\App\\Platform\\Models\\PlatformUser::where('email','like','recette-mc3-%')->count() + \\App\\Platform\\Models\\PlatformRole::where('key','like','recette_mc3_%')->count();`)).toBe('0')
})

const settle = async page => { await page.waitForLoadState('networkidle'); await page.waitForTimeout(400) }
const nav = page => page.evaluate(async () => (await fetch('/api/platform/nav', { credentials: 'include', headers: { Accept: 'application/json' } })).json())
const groupsOf = n => (n.groups || n).filter(g => (g.items || []).length).map(g => ({ key: g.key, items: g.items.map(i => i.key) }))

test('super_admin : 5 groups, 10 entries, one Live Cockpit', async ({ page }) => {
  test.setTimeout(150000)
  await loginPlatform(page, 'recette-mc3-super@leezr.test', FIXTURE_PASSWORD)
  await settle(page)
  const groups = groupsOf(await nav(page))
  expect(groups.map(g => g.key)).toEqual(['cockpit', 'clients', 'finance', 'governance', 'system'])
  expect(groups.flatMap(g => g.items)).toHaveLength(10)
  expect(groups.flatMap(g => g.items).filter(k => /livecockpit/i.test(k))).toHaveLength(1)
  expect(groups.find(g => g.key === 'system').items).toEqual(['platform-access', 'operations', 'settings'])
  await page.screenshot({ path: `${OUT}/8-navigation.png`, fullPage: false })
})

test('contract templates in Catalog › Métiers ; the users of every company in Accès › Personnes', async ({ page }) => {
  test.setTimeout(150000)
  const net = watchNetwork(page)
  await loginPlatform(page, 'recette-mc3-super@leezr.test', FIXTURE_PASSWORD)
  await page.goto('/platform/catalog/contract-templates', { waitUntil: 'load' })
  await settle(page)
  await expect(page.getByText(/Modèles de contrat|Contract templates/).first()).toBeVisible()
  await page.screenshot({ path: `${OUT}/9-catalog-contract-templates.png`, fullPage: false })
  await page.goto('/platform/access/people', { waitUntil: 'load' })
  await settle(page)
  await expect(page).toHaveURL(/\/platform\/access\/people$/)
  await page.goto('/platform/companies', { waitUntil: 'load' })
  await settle(page)
  await expect(page.locator('[role="tab"]').filter({ hasText: /Membres|Members|Utilisateurs/ })).toHaveCount(0)
  net.assertClean('super_admin navigation')
})

test('old addresses and bookmarks', async ({ page }) => {
  test.setTimeout(150000)
  await loginPlatform(page, 'recette-mc3-super@leezr.test', FIXTURE_PASSWORD)
  for (const [from, to] of [
    ['/platform/contract-templates', /\/platform\/catalog\/contract-templates$/],
    ['/platform/companies?tab=members', /\/platform\/access\/people$/],
    ['/platform/billing/ledger', /\/platform\/companies$/],
    ['/platform/markets', /\/platform\/settings\/markets$/], // ADR-962.63 : Markets stay in Paramètres (owner's decision)
  ]) {
    await page.goto(from, { waitUntil: 'load' })
    await settle(page)
    await expect(page, from).toHaveURL(to)
  }
})

test('a reader of company users only : Accès › Personnes, nothing else, nothing refused', async ({ page }) => {
  test.setTimeout(150000)
  const net = watchNetwork(page)
  await loginPlatform(page, 'recette-mc3-people@leezr.test', FIXTURE_PASSWORD)
  await settle(page)
  expect(groupsOf(await nav(page)).flatMap(g => g.items)).toEqual(['platform-access'])
  await page.goto('/platform/access/users', { waitUntil: 'load' })
  await settle(page)
  await expect(page).toHaveURL(/\/platform\/access\/(people|users)/)
  await expect(page.locator('[role="tab"]').filter({ hasText: /Utilisateurs Platform|Platform users|Rôles|Roles/ })).toHaveCount(0)
  net.assertClean('company users reader')
})
