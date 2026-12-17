import { expect } from '@playwright/test'
import { test } from './support/guarded.js'
import { apiRequest, loginPlatform } from './helpers.js'
import { REF } from './recipe-refs.js'

/*
 * MF-5 — recipe of « Rôles du métier » on the marked clone (fictitious data only) : one list of roles, one sheet per
 * role, the proposed access confirmed explicitly, a common contract template shared by two trades without a copy,
 * the former addresses, two simultaneous sessions refreshed without reload, mobile and dark.
 *   E2E_BASE_URL=http://127.0.0.1:8983 E2E_DB_DATABASE=leezr_recipe_md1 E2E_OUT=<dir> npx playwright test tests/e2e/mf5-roles-recipe.spec.js
 */
test.skip(!process.env.E2E_BASE_URL, 'recipe clone only')
test.use({ locale: 'fr-FR' })
test.setTimeout(8 * 60 * 1000)

const OUT = process.env.E2E_OUT || '/tmp'
const dt = id => `[data-test="${id}"]`
const shot = (page, name, fullPage = true) => page.screenshot({ path: `${OUT}/mf5-${name}.jpg`, type: 'jpeg', quality: 60, fullPage })
const settle = page => page.waitForLoadState('networkidle').then(() => page.waitForTimeout(500))
const api = (page, method, path, body = null) => apiRequest(page, { method, path: `/api/platform${path}`, body })

async function openRoles(page, id) {
  await page.goto(`/platform/jobdomains/${id}/roles`, { waitUntil: 'networkidle' })
  await expect(page.locator(dt('jd-roles'))).toBeVisible({ timeout: 30000 })
  await settle(page)
}

async function theme(page, name) {
  // R2.2 : the theme switcher sits in the top bar's tools menu (« Plus d'outils ») at every width
  if (!(await page.getByRole('button', { name: 'Thème d\'affichage' }).first().isVisible()))
    await page.locator('[data-test="navbar-more"]').first().click()
  await page.getByRole('button', { name: 'Thème d\'affichage' }).first().click()
  await page.getByRole('option', { name }).or(page.getByRole('listitem').filter({ hasText: new RegExp(`^${name}$`, 'i') })).first().click()
  if (await page.locator('[data-test="navbar-more"][aria-expanded="true"]').count())
    await page.keyboard.press('Escape')
  await page.waitForTimeout(700)
}

test('MF-5 : one list of roles, one sheet, explicit links, shared common contract, live refresh', async ({ page, browser }) => {
  const bad = []
  page.on('console', m => { if (m.type() === 'error' && !/favicon|realtime|EventSource|stream/i.test(m.text())) bad.push(m.text()) })
  await page.setViewportSize({ width: 1440, height: 900 })
  await loginPlatform(page)
  const LOG = REF.jobdomain.logistique // R0 : the logistics trade by its key, never by an id

  // the former addresses lead to the single section
  for (const old of ['functions', 'contracts']) {
    await page.goto(`/platform/jobdomains/${LOG}/${old}`, { waitUntil: 'networkidle' })
    await expect(page.locator(dt('jd-roles'))).toBeVisible({ timeout: 30000 })
  }
  await expect(page.locator(dt('jd-space-functions'))).toHaveCount(0)
  await expect(page.locator(dt('jd-space-contracts'))).toHaveCount(0)

  await openRoles(page, LOG)
  await expect(page.locator(dt('jd-role-chauffeur_livreur'))).toBeVisible()
  await expect(page.locator(dt('jd-role-owner'))).toBeVisible()
  await shot(page, 'roles-list')

  // a role sheet : nature, access, job sheet, contracts
  await page.locator(dt('jd-role-chauffeur_livreur')).click()
  await expect(page.locator(dt('jd-role-sheet'))).toBeVisible()
  await expect(page.locator(dt('jd-role-function'))).toBeVisible()
  await expect(page.locator(dt('jd-role-contracts'))).toBeVisible()
  await settle(page)
  await shot(page, 'role-sheet', false)
  await page.keyboard.press('Escape')

  // an administrative role : no job sheet, no contract asked
  await page.locator(dt('jd-role-owner')).click()
  await expect(page.locator(dt('jd-role-sheet'))).toBeVisible()
  await expect(page.locator(dt('jd-role-contracts'))).toHaveCount(0)
  await expect(page.locator(dt('jd-role-function'))).toHaveCount(0)
  await shot(page, 'role-sheet-administrative', false)
  await page.keyboard.press('Escape')

  // the proposed access (same name) is used only once confirmed
  await page.locator(dt('jd-role-ops_manager')).click()
  const confirm = page.locator(dt('jd-role-access-confirm'))
  if (await confirm.count()) {
    await shot(page, 'role-access-proposed', false)
    await confirm.click()
    await expect(confirm).toHaveCount(0, { timeout: 15000 })
  }
  const roles = (await api(page, 'GET', `/jobdomains/${LOG}/roles`)).json.roles
  expect(roles.find(r => r.key === 'ops_manager').access_link).toBe('confirmed')
  await page.keyboard.press('Escape')

  // the access rights editor opens in place (no second list of roles in the page)
  await page.locator(dt('jd-roles-access')).click()
  await expect(page.locator(dt('jd-tab-rbac'))).toBeVisible({ timeout: 30000 })
  await settle(page)
  await shot(page, 'access-editor', false)
  await page.keyboard.press('Escape')

  // a common template serves the role, without a copy
  const common = (await api(page, 'GET', `/jobdomains/${LOG}/contract-library`)).json.templates.find(x => !x.jobdomain_key)
  expect(common, 'a common contract template on the clone').toBeTruthy()
  const already = roles.find(r => r.key === 'preparateur_commandes').contracts.some(c => c.id === common.id)
  await page.locator(dt('jd-role-preparateur_commandes')).click()
  if (!already) {
    await page.locator(dt('jd-role-contract-reuse')).click()
    await page.getByRole('option').filter({ hasText: common.name }).first().click()
    await page.locator(dt('jd-role-contract-attach')).click()
  }
  await expect(page.locator(dt(`jd-role-contract-open-${common.id}`))).toBeVisible({ timeout: 15000 })
  await settle(page)
  await shot(page, 'role-common-contract', false)
  await page.keyboard.press('Escape')

  // a second trade (fiction) : a job role, then the same common template — the library shows the shared use
  const resto = (await api(page, 'GET', '/jobdomains')).json.jobdomains.find(j => j.key === 'restauration_fiction')
  expect(resto).toBeTruthy()
  let rr = (await api(page, 'GET', `/jobdomains/${resto.id}/roles`)).json.roles
  if (!rr.find(r => r.label === 'Serveur (fiction)')) {
    await openRoles(page, resto.id)
    await page.locator(dt('jd-role-add')).click()
    await page.locator(`${dt('jd-role-new-label')} input`).fill('Serveur (fiction)')
    await page.locator(dt('jd-role-new-submit')).click()
    await expect(page.locator(dt('jd-roles'))).toContainText('Serveur (fiction)', { timeout: 15000 })
    rr = (await api(page, 'GET', `/jobdomains/${resto.id}/roles`)).json.roles
  }
  const serveur = rr.find(r => r.label === 'Serveur (fiction)')
  expect(serveur.kind).toBe('professional')
  if (!serveur.contracts.some(c => c.id === common.id))
    expect((await api(page, 'POST', `/jobdomains/${resto.id}/roles/${serveur.id}/contracts`, { template_id: common.id })).status).toBe(200)
  await openRoles(page, LOG)
  const row = page.locator(dt(`contract-tpl-${common.id}`))
  await expect(row).toContainText('autre(s) métier(s)', { timeout: 15000 })
  await row.scrollIntoViewIfNeeded()
  await shot(page, 'library', false)

  // two simultaneous sessions : a change in one appears in the other without reload
  const ctx2 = await browser.newContext({ locale: 'fr-FR', viewport: { width: 1280, height: 860 } })
  const other = await ctx2.newPage()
  await loginPlatform(other)
  await openRoles(other, LOG)
  const label = `Coordinateur fiction ${Date.now() % 100000}`
  await expect(other.locator(dt('jd-roles'))).not.toContainText(label)
  const created = await api(page, 'POST', `/jobdomains/${LOG}/roles`, { label, kind: 'administrative', access_role_key: 'manager' })
  expect(created.status).toBe(201)
  await expect(other.locator(dt('jd-roles'))).toContainText(label, { timeout: 40000 })
  await shot(other, 'realtime-other-session', false)
  // tidy the clone : the probe role goes away, and from the other session too
  const probe = (await api(page, 'GET', `/jobdomains/${LOG}/roles`)).json.roles.find(r => r.label === label)
  expect((await api(page, 'DELETE', `/jobdomains/${LOG}/roles/${probe.id}`)).status).toBe(200)
  await expect(other.locator(dt('jd-roles'))).not.toContainText(label, { timeout: 40000 })
  await ctx2.close()

  // the former catalogue : every model still findable, each leads to the studio managing it
  await page.goto('/platform/catalog/contract-templates', { waitUntil: 'networkidle' })
  await expect(page.locator(dt('contract-tpl-moved'))).toBeVisible({ timeout: 30000 })
  await expect(page.locator(dt(`contract-tpl-${common.id}`))).toBeVisible()
  await shot(page, 'catalog-index')

  // mobile and dark
  await page.setViewportSize({ width: 390, height: 844 })
  await openRoles(page, LOG)
  await shot(page, 'roles-mobile')
  await page.locator(dt('jd-role-chauffeur_livreur')).click()
  await expect(page.locator(dt('jd-role-sheet'))).toBeVisible()
  await settle(page)
  await shot(page, 'role-sheet-mobile', false)
  await page.keyboard.press('Escape')
  await page.setViewportSize({ width: 1440, height: 900 })
  await theme(page, 'dark')
  await settle(page)
  await shot(page, 'roles-dark')
  await theme(page, 'light')

  expect(bad).toEqual([])
})
