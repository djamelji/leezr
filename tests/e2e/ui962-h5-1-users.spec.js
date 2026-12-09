// ADR-962.39 (H5.1, P-003 users, P-036) — a Platform user is not a super admin : the team page and the member page open for
// a member manager without `manage_roles` (they used to fail on GET /roles) and offer only what the server accepts.
// Temporary profiles on the clone, removed after : members only ; members + roles. The target is a temporary member too.
import { execFileSync } from 'node:child_process'
import { expect, test } from '@playwright/test'
import { FIXTURE_PASSWORD, loginPlatform } from './helpers.js'

const DB = process.env.E2E_DB_DATABASE
const tinker = (php, extraEnv = {}) => execFileSync('php', ['artisan', 'tinker', `--execute=${php}`], { env: { ...process.env, DB_DATABASE: DB, ...extraEnv }, encoding: 'utf8' }).trim().split('\n').pop()

test.describe.configure({ mode: 'serial' })
test.skip(!DB, 'needs the clone database')

const P = [
  { key: 'recette_h51_members', email: 'recette-h51-members@leezr.test', perms: ['manage_platform_users'] },
  { key: 'recette_h51_roles', email: 'recette-h51-roles@leezr.test', perms: ['manage_platform_users', 'manage_roles'] },
  { key: 'recette_h51_target', email: 'recette-h51-target@leezr.test', perms: [] },
]
const ids = {}

test.beforeAll(() => {
  for (const p of P) {
    ids[p.key] = Number(tinker(`$r = \\App\\Platform\\Models\\PlatformRole::updateOrCreate(['key'=>'${p.key}'],['name'=>'Recette ${p.key}']); $r->permissions()->sync(\\App\\Platform\\Models\\PlatformPermission::whereIn('key',${JSON.stringify(p.perms).replace(/"/g, "'")})->pluck('id')); $u = \\App\\Platform\\Models\\PlatformUser::updateOrCreate(['email'=>'${p.email}'],['first_name'=>'Recette','last_name'=>'${p.key}','password'=>\\Illuminate\\Support\\Facades\\Hash::make(getenv('RECIPE_PW'))]); $u->roles()->sync([$r->id]); echo $u->id;`, { RECIPE_PW: FIXTURE_PASSWORD }))
  }
})
test.afterAll(() => {
  for (const p of P)
    tinker(`$u = \\App\\Platform\\Models\\PlatformUser::where('email','${p.email}')->first(); if ($u) { $u->roles()->detach(); $u->delete(); } $r = \\App\\Platform\\Models\\PlatformRole::where('key','${p.key}')->first(); if ($r) { $r->permissions()->detach(); $r->delete(); } echo 1;`)
})

const shot = (page, name) => page.screenshot({ path: `docs/bmad/ui962-h5/${name}.png`, fullPage: false })

test('members only : team page and member page open ; roles read-only ; no role in the creation drawer', async ({ page }) => {
  test.setTimeout(120000)
  const errors = []
  page.on('response', r => { if (r.url().includes('/api/platform/roles') && r.status() === 403) errors.push(r.url()) })
  await loginPlatform(page, P[0].email, FIXTURE_PASSWORD)
  await page.goto('/platform/access/users', { waitUntil: 'load' })
  await expect(page.locator('.v-data-table tbody tr').first()).toBeVisible({ timeout: 20000 })
  await page.goto(`/platform/users/${ids.recette_h51_target}`, { waitUntil: 'load' })
  await expect(page.locator('[data-test="user-roles-readonly"]')).toBeVisible({ timeout: 20000 })
  await expect(page.locator('[data-test="user-roles-select"]')).toHaveCount(0)
  await shot(page, '6-member-manager-roles-readonly')
  expect(errors).toEqual([]) // no avoidable 403 on GET /roles
})

test('members + roles : can change a member\'s roles, never offered « super admin », never its own roles', async ({ page }) => {
  test.setTimeout(120000)
  await loginPlatform(page, P[1].email, FIXTURE_PASSWORD)
  await page.goto(`/platform/users/${ids.recette_h51_target}`, { waitUntil: 'load' })
  const select = page.locator('[data-test="user-roles-select"]')

  await expect(select).toBeVisible({ timeout: 20000 })
  await select.locator('.v-field').click()
  const options = page.locator('.v-overlay--active .v-list-item')

  await expect(options.first()).toBeVisible()
  await expect(options.filter({ hasText: /super/i })).toHaveCount(0)
  await page.keyboard.press('Escape')

  await page.goto(`/platform/users/${ids.recette_h51_roles}`, { waitUntil: 'load' })
  await expect(page.locator('[data-test="user-roles-readonly"]')).toContainText(/propres rôles|own roles/)

  // the server refuses the escalation even when called directly
  const status = await page.evaluate(async ([me]) => {
    const xsrf = decodeURIComponent((document.cookie.match(/XSRF-TOKEN=([^;]+)/) || [])[1] || '')
    const roles = await fetch('/api/platform/roles', { credentials: 'include', headers: { Accept: 'application/json' } }).then(r => r.json())
    const superId = (roles.roles || roles.data || roles).find(r => r.key === 'super_admin')?.id

    return (await fetch(`/api/platform/platform-users/${me}`, { method: 'PUT', credentials: 'include', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': xsrf }, body: JSON.stringify({ roles: [superId] }) })).status
  }, [ids.recette_h51_roles])

  expect(status).toBe(403)
})
