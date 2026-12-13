// @ts-check
// P3 — module lifecycle, end to end on a marked clone (ADR-831) : the company deactivates a module, keeps reading its
// history read-only (banner, no write control, writes refused by the API), is never offered an extract the exposure
// policy refuses ; the Platform schedules a change for a date and cancels it. Nothing billed, nothing deleted.
import { expect, test } from '@playwright/test'
import { FIXTURE_PASSWORD, loginCompany, loginPlatform, setPickerDate } from './helpers.js'
import { recipeEval } from './recipe.js'

const OWNER = 'owner59@leezr.test'
const PLATFORM = 'p3.e2e@platform.test'

test.describe.configure({ mode: 'serial' })

test.beforeAll(() => {
  // the campaign's own secret on the clone's accounts (never a hard-coded value)
  const pw = JSON.stringify(FIXTURE_PASSWORD)

  const out = recipeEval(`
    $u = App\\Core\\Models\\User::where('email', '${OWNER}')->firstOrFail(); $u->password = ${pw}; $u->save();
    $p = App\\Platform\\Models\\PlatformUser::firstOrCreate(['email' => '${PLATFORM}'], ['first_name' => 'P3', 'last_name' => 'E2E', 'password' => ${pw}]);
    $p->password = ${pw}; $p->save();
    $p->roles()->syncWithoutDetaching([App\\Platform\\Models\\PlatformRole::where('key', 'super_admin')->value('id')]);
    echo json_encode(['runs' => DB::table('workforce_payroll_runs')->where('company_id', 1)->count(),
      'payroll' => (bool) DB::table('company_modules')->where('company_id', 1)->where('module_key', 'workforce_payroll')->value('is_enabled_for_company')]);
  `)

  const state = JSON.parse(out)

  expect(state.runs).toBeGreaterThan(0)
  process.env.P3_RUNS = String(state.runs)
  process.env.P3_PAYROLL = String(state.payroll)
})

const companyApi = async (page, method, path, body) => page.evaluate(async ({ method, path, body }) => {
  const xsrf = decodeURIComponent((document.cookie.match(/XSRF-TOKEN=([^;]+)/) || [])[1] || '')

  const r = await fetch(`/api${path}`, {
    method,
    credentials: 'include',
    headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': xsrf, 'X-Company-Id': '1' },
    body: body ? JSON.stringify(body) : undefined,
  })

  return { status: r.status, state: r.headers.get('X-Leezr-Module-State') }
}, { method, path, body })

test('company : deactivate now, then read the history read-only', async ({ page }) => {
  expect(process.env.P3_PAYROLL, 'payroll starts in service on the clone').toBe('true')

  const refused = []

  page.on('response', r => { if (r.url().includes('/api/') && r.status() >= 400) refused.push(`${r.status()} ${r.request().method()} ${new URL(r.url()).pathname}`) })
  await loginCompany(page, OWNER)
  await page.goto('/company/modules', { waitUntil: 'networkidle' })

  const card = page.locator('.v-card', { hasText: 'Préparation de la paie' }).filter({ hasText: 'Périodes' }).first()

  await card.getByRole('button', { name: /Plus d'actions/ }).click()
  await page.getByRole('listitem').filter({ hasText: 'Désactiver' }).click()

  const dialog = page.getByRole('dialog')

  await expect(dialog).toContainText('Ses données sont conservées')
  await expect(dialog).toContainText("Prise d'effet")
  await expect(dialog.getByLabel('Maintenant')).toBeChecked()
  await dialog.getByRole('button', { name: 'Désactiver' }).click()
  await expect(page.getByText('désactivé avec succès')).toBeVisible()

  // archived card : history kept, read access offered, no extract the exposure policy refuses (payroll is locked)
  await expect(card).toContainText('historique conservé')
  await expect(card.getByRole('link', { name: "Consulter l'historique" })).toBeVisible()
  await expect(card.getByText('Extraire les données')).toHaveCount(0)

  // not back in the operational navigation
  await expect(page.locator('nav, .layout-vertical-nav').getByText('Préparation de la paie')).toHaveCount(0)

  await card.getByRole('link', { name: "Consulter l'historique" }).click()
  await page.waitForURL(/\/company\/workforce\/payroll/)
  await expect(page.getByText("Fonctionnalité désactivée — consultation de l'historique")).toBeVisible()
  await expect(page.getByRole('button', { name: 'Nouvelle période' })).toBeHidden()
  await expect(page.getByText('Prochaine action', { exact: false })).toHaveCount(0)
  await expect(page.locator('tbody tr')).toHaveCount(Number(process.env.P3_RUNS))

  await page.locator('tbody tr').first().locator('a, button').last().click()
  await page.waitForURL(/\/company\/workforce\/payroll\/\d+/)
  await expect(page.getByText("Fonctionnalité désactivée — consultation de l'historique")).toBeVisible()
  for (const action of ['Calculer', 'Valider', 'Rouvrir', 'Exporter', 'Supprimer'])
    await expect(page.getByRole('button', { name: new RegExp(`^${action}`) })).toHaveCount(0)

  // the API is the real boundary : reads carry the archived marker, a write is refused
  const id = page.url().match(/payroll\/(\d+)/)[1]
  const read = await companyApi(page, 'GET', `/workforce/payroll/${id}`)
  const write = await companyApi(page, 'POST', `/workforce/payroll/${id}/reopen`, { reason: 'E2E P3 : refus attendu' })

  expect(read).toEqual({ status: 200, state: 'archived' })
  expect(write.status).toBe(403)
  expect(refused.filter(r => !r.includes('/reopen')), 'no refused call while reading the history').toEqual([])

  const left = JSON.parse(recipeEval(`echo json_encode(['runs' => DB::table('workforce_payroll_runs')->where('company_id', 1)->count(),
    'intents' => DB::table('module_lifecycle_intents')->count()]);`))

  expect(left).toEqual({ runs: Number(process.env.P3_RUNS), intents: 0 })
})

test('platform : schedule a change for a date, then cancel it', async ({ page }) => {
  await loginPlatform(page, PLATFORM)
  await page.goto('/platform/companies/1/modules', { waitUntil: 'networkidle' })

  const row = page.locator('[data-test="module-row-logistics_shipments"]')
  const payroll = page.locator('[data-test="module-row-workforce_payroll"]')

  await expect(payroll).toContainText('historique conservé')
  await expect(row.locator('input[type="checkbox"]')).toBeChecked() // the Platform's decision : activated
  await row.locator('[data-test="module-switch"] input').click()

  const dialog = page.getByRole('dialog')

  await expect(dialog).toContainText('Aucune donnée')
  await dialog.getByLabel('À une date choisie').check()

  const when = new Date(Date.now() + 7 * 864e5).toISOString().slice(0, 10)

  await setPickerDate(page, 'module-when-date-input', when)

  // the dependents the engine counts are announced (activated, even not in service) and confirmed together
  await expect(dialog).toContainText('Suivi en temps réel')
  await expect(dialog.getByRole('button', { name: 'Désactiver' })).toBeDisabled()
  await dialog.getByLabel('Je confirme la désactivation de ces fonctionnalités').check()
  await dialog.getByRole('button', { name: 'Désactiver' }).click()

  await expect(row.getByRole('button', { name: 'Annuler la programmation' })).toBeVisible()
  expect(JSON.parse(recipeEval("echo json_encode(DB::table('module_lifecycle_intents')->where('status', 'scheduled')->distinct()->pluck('action'));"))).toEqual(['deactivate'])

  await row.getByRole('button', { name: 'Annuler la programmation' }).click()
  await expect(row.getByRole('button', { name: 'Annuler la programmation' })).toHaveCount(0)
  await expect(row.locator('input[type="checkbox"]')).toBeChecked()
  expect(recipeEval("echo DB::table('module_lifecycle_intents')->where('status', 'scheduled')->count();")).toBe('0')
  expect(recipeEval("echo DB::table('invoices')->where('company_id', 1)->where('created_at', '>=', today())->count();")).toBe('0')
})
