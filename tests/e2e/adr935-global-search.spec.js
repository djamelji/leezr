// ADR-935 — Company global search, real screens on a MARKED clone (never leezr.test, never DEV/PROD).
//   E2E_BASE_URL=http://127.0.0.1:8935 E2E_DB_DATABASE=leezr_recipe935 AUDIT_PASSWORD_FILE=<secret> \
//   npx playwright test tests/e2e/adr935-global-search.spec.js
// Profiles of the clone : owner (2 companies), RH without payroll, driver, finance without HR (role of the clone).
import { execFileSync } from 'node:child_process'
import fs from 'node:fs'
import { expect, test } from '@playwright/test'
import { FIXTURE_PASSWORD, loginCompany } from './helpers.js'

const OUT = 'docs/bmad/global-search-935'
const DB = process.env.E2E_DB_DATABASE
fs.mkdirSync(OUT, { recursive: true })
test.describe.configure({ mode: 'serial' })
test.setTimeout(180_000)

const input = page => page.locator('.app-bar-search-input input')
const results = page => page.locator('[data-test^="global-search-result-"]')

async function openSearch(page) {
  await page.keyboard.press(process.platform === 'darwin' ? 'Meta+k' : 'Control+k')
  await expect(input(page)).toBeVisible()
}

/** types, waits for the server rows (debounced) and returns the visible result titles by group */
async function search(page, q) {
  await input(page).fill('')
  const resp = q.trim().length >= 2 ? page.waitForResponse(r => r.url().includes('/api/company/search?') && r.request().method() === 'GET', { timeout: 15000 }).catch(() => null) : null
  await input(page).fill(q)
  const r = resp ? await resp : null
  await expect(page.locator('[data-test="global-search-loading"]')).toHaveCount(0)
  await page.waitForTimeout(150)

  return { titles: await results(page).locator('.v-list-item-title').allInnerTexts(), body: r ? await r.text() : '' }
}

async function openResult(page, text) {
  const before = page.url()
  await results(page).filter({ hasText: text }).first().click()
  await expect(input(page)).toBeHidden()
  await page.waitForURL(u => u.href !== before, { timeout: 15000 }).catch(() => {})
  await page.waitForLoadState('networkidle')
  expect(page.url()).not.toMatch(/\/(403|module-unavailable)/)
}

const tinker = php => execFileSync('php', ['artisan', 'tinker', `--execute=${php}`], { env: { ...process.env, DB_DATABASE: DB }, encoding: 'utf8' })

test('owner — pages, synonyms, typos, people, shipments, invoices, keyboard, empty state', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 })
  await loginCompany(page, 'owner@leezr.test', FIXTURE_PASSWORD)
  await openSearch(page)
  await expect(page.locator('[data-test="global-search-suggestions"]')).toBeVisible()
  await page.screenshot({ path: `${OUT}/desktop-suggestions.png` })

  // synonym : « salarié » finds the people directory, opened from the keyboard
  let r = await search(page, 'salarie')
  expect(r.titles.join('|')).toMatch(/Collaborateurs|Personnes|Équipe/)
  await page.screenshot({ path: `${OUT}/desktop-synonym-salarie.png` })
  expect(r.titles[0]).toMatch(/Collaborateurs|Personnes/) // best match first
  await input(page).press('Enter') // Enter = first result
  await page.waitForURL(/\/company\/people/, { timeout: 15000 })
  expect(page.url()).toMatch(/\/company\/people/)

  // a person (accent-insensitive), opens their real file
  await openSearch(page)
  r = await search(page, 'lea garnier')
  expect(r.titles).toContain('Léa Garnier')
  await page.screenshot({ path: `${OUT}/desktop-person.png` })
  await openResult(page, 'Léa Garnier')
  expect(page.url()).toMatch(/\/company\/people\/employee-\d+/)
  await expect(page.getByText('Léa Garnier').first()).toBeVisible()

  // typo
  await openSearch(page)
  r = await search(page, 'expediton')
  expect(r.titles.join('|')).toMatch(/Expéditions/)

  // shipments (collective scope) and invoices, real screens
  r = await search(page, 'SHP-DEMO')
  expect(r.titles.filter(t => t.startsWith('SHP-DEMO')).length).toBeGreaterThanOrEqual(3)
  await openResult(page, 'SHP-DEMO-0001')
  expect(page.url()).toMatch(/\/company\/shipments\/\d+/)
  await expect(page.getByText('SHP-DEMO-0001').first()).toBeVisible()
  await openSearch(page)
  r = await search(page, 'INV-2026')
  expect(r.titles.some(t => t.startsWith('INV-2026'))).toBeTruthy()
  await page.screenshot({ path: `${OUT}/desktop-invoices.png` })
  await openResult(page, 'INV-2026')
  expect(page.url()).toMatch(/\/company\/billing\/invoices\/\d+/)

  // action : opens the form, never performs the operation
  await openSearch(page)
  r = await search(page, 'ajouter')
  expect(r.titles.join('|')).toMatch(/Ajouter/)
  await page.screenshot({ path: `${OUT}/desktop-actions.png` })

  // empty state with suggestions
  r = await search(page, 'xqzwv')
  expect(r.titles).toEqual([])
  await expect(page.locator('[data-test="global-search-empty"]')).toBeVisible()
  await page.screenshot({ path: `${OUT}/desktop-empty.png` })
})

test('two companies — the second company never returns the first one\'s data', async ({ page }) => {
  await loginCompany(page, 'owner@leezr.test', FIXTURE_PASSWORD)
  const other = await page.evaluate(() => {
    const auth = document.querySelector('#app').__vue_app__.config.globalProperties.$pinia._s.get('auth')

    return auth.companies.find(c => Number(c.id) !== Number(auth.currentCompanyId))?.id
  })
  expect(other).toBeTruthy()
  await page.evaluate(id => document.querySelector('#app').__vue_app__.config.globalProperties.$pinia._s.get('auth').switchCompany(id), other)
  await page.goto('/home')
  await page.waitForLoadState('networkidle')
  await openSearch(page)
  for (const q of ['Garnier', 'SHP-DEMO']) {
    const r = await search(page, q)
    expect(r.body).not.toContain('Garnier')
    expect(r.body).not.toContain('SHP-DEMO')
  }
  // module-gated : every entry belongs to a module active for THIS company
  const check = await page.evaluate(async () => {
    const app = document.querySelector('#app').__vue_app__.config.globalProperties
    const modules = app.$pinia._s.get('module')
    const res = await fetch('/api/company/search/entries', { headers: { Accept: 'application/json', 'X-Company-Id': String(app.$pinia._s.get('auth').currentCompanyId) }, credentials: 'include' }).then(x => x.json())

    return res.entries.filter(e => e.module && !modules.isActive(e.module)).map(e => e.key)
  })
  expect(check).toEqual([])
  await page.evaluate(() => {
    const auth = document.querySelector('#app').__vue_app__.config.globalProperties.$pinia._s.get('auth')
    const first = auth.companies.map(c => Number(c.id)).sort((a, b) => a - b)[0]

    return auth.switchCompany(first)
  })
})

test('RH without payroll — HR results, no payroll nor billing, every page result opens without 403', async ({ page }) => {
  await loginCompany(page, 'rh-nopay@leezr.test', FIXTURE_PASSWORD)
  await openSearch(page)
  let r = await search(page, 'paie')
  expect(r.titles.join('|')).not.toMatch(/Préparation de la paie|DSN/)
  r = await search(page, 'facture')
  expect(r.titles.join('|')).not.toMatch(/Abonnement|Factures de l/)
  expect(r.body).not.toMatch(/INV-/)
  // the people found are EXACTLY those of the user's own directory (HR perimeter, ADR-767) — never more
  for (const q of ['garnier', 'lucas', 'thomas']) {
    r = await search(page, q)
    const dir = await page.evaluate(async term => {
      const app = document.querySelector('#app').__vue_app__.config.globalProperties
      const res = await fetch(`/api/company/people?search=${term}&per_page=5`, { headers: { Accept: 'application/json', 'X-Company-Id': String(app.$pinia._s.get('auth').currentCompanyId) }, credentials: 'include' }).then(x => x.json())

      return res.data.map(p => p.name)
    }, q)
    const people = JSON.parse(r.body || '{"groups":[]}').groups.find(g => g.key === 'people')?.rows.map(x => x.title) || []
    expect(people.sort()).toEqual(dir.sort())
  }
  r = await search(page, 'contrat')
  expect(r.titles.join('|')).toMatch(/Contrats/)
  await page.screenshot({ path: `${OUT}/desktop-rh-contrat.png` })
  // every navigation result of a broad query opens a real screen (no avoidable 403)
  const labels = (await search(page, 'e')).titles // < 2 chars : pages/actions only
  const pages = (await search(page, 'conge')).titles.concat((await search(page, 'planning')).titles)
  for (const label of [...new Set(pages)].slice(0, 6)) {
    await openSearch(page).catch(() => {})
    await search(page, label)
    await openResult(page, label)
  }
  expect(labels).toBeDefined()
})

test('permission removed during the session — gone at the next opening', async ({ page }) => {
  const role = "App\\Company\\RBAC\\CompanyRole::where('company_id',1)->where('key','recette-rh-nopay')->first()"
  const guard = "if (DB::table('_recipe_clone_identity')->value('database_name')!==DB::connection()->getDatabaseName()) { throw new Exception('not a clone'); }"
  await loginCompany(page, 'rh-nopay@leezr.test', FIXTURE_PASSWORD)
  await openSearch(page)
  expect((await search(page, 'registre contrats')).titles.join('|')).toMatch(/Contrats/)
  await page.keyboard.press('Escape')
  tinker(`${guard} $r=${role}; $r->permissions()->detach(App\\Company\\RBAC\\CompanyPermission::where('key','workforce.contracts')->value('id')); echo 'removed';`)
  try {
    await openSearch(page)
    const r = await search(page, 'contrat')
    expect(r.titles.join('|')).not.toMatch(/Registre des contrats|^Contrats$/)
    expect(r.body).not.toContain('"contracts"')
  }
  finally {
    tinker(`${guard} $r=${role}; $r->permissions()->syncWithoutDetaching([App\\Company\\RBAC\\CompanyPermission::where('key','workforce.contracts')->value('id')]); echo 'restored';`)
  }
})

test('driver — only own deliveries, nothing confidential (mobile)', async ({ page }) => {
  await page.setViewportSize({ width: 390, height: 844 })
  await loginCompany(page, 'bob@leezr.test', FIXTURE_PASSWORD)
  await page.locator('[data-test="global-search-trigger"]').click()
  await expect(input(page)).toBeVisible()
  await page.screenshot({ path: `${OUT}/mobile-suggestions.png` })
  let r = await search(page, 'SHP')
  expect(r.titles.filter(t => t.startsWith('SHP')).sort()).toEqual(['SHP-DEMO-0002', 'SHP-DEMO-0003'])
  expect(r.body).not.toMatch(/SHP-DEMO-0001|SHP-DEMO-0004|SHP-2026/)
  await page.screenshot({ path: `${OUT}/mobile-driver-deliveries.png` })
  await openResult(page, 'SHP-DEMO-0002')
  expect(page.url()).toMatch(/\/company\/my-deliveries\/\d+/)
  await page.locator('[data-test="global-search-trigger"]').click()
  r = await search(page, 'garnier')
  expect(r.titles).toEqual([])
  expect(r.body).not.toContain('Garnier')
  r = await search(page, 'planning')
  expect(r.body).not.toContain('Garnier')
  await page.screenshot({ path: `${OUT}/mobile-driver-no-hr.png` })
})

test('finance without HR — invoices, no employee data', async ({ page }) => {
  await loginCompany(page, 'consultation@leezr.test', FIXTURE_PASSWORD)
  await openSearch(page)
  let r = await search(page, 'facture')
  expect(r.titles.join('|')).toMatch(/Factures de l|Abonnement/)
  r = await search(page, 'garnier')
  expect(r.titles).toEqual([])
  expect(r.body).not.toContain('Garnier')
  r = await search(page, 'salarie')
  expect(r.titles.join('|')).not.toMatch(/Préparation de la paie|Contrats/)
  await page.screenshot({ path: `${OUT}/desktop-finance.png` })
})
