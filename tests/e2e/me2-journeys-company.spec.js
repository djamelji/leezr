import { expect, test } from '@playwright/test'
import { loginCompany } from './helpers.js'
import { CLONE_NOW, Journey, safe } from './me2-journeys-lib.js'

/*
 * M-E.2 journeys — company administration (owner, then key journeys with manager / rh-nopay / consultation).
 * Characterisation only on the recipe clone (fictitious data). Records screens, clicks, inputs, errors, 403,
 * overflow, one screenshot per step. Never confirms a paid activation. Sanity assertion only.
 */
test.skip(!process.env.E2E_BASE_URL, 'recipe clone only')
test.use({ locale: 'fr-FR', timezoneId: 'Europe/Paris' })
test.setTimeout(300_000)

const PROFILE = process.env.ME2_PROFILE || 'owner@leezr.test'
const SUFFIX = String(Date.now()).slice(-6)
const drawer = (page, text) => page.locator('.v-navigation-drawer--active, .v-overlay--active').filter({ hasText: text }).last()

// The sidebar groups entries (« Équipe », « Planning & temps ») : open the group when the entry is hidden.
async function navTo(page, j, href, group) {
  const link = page.locator(`a[href="${href}"]`).first()
  if (!(await link.isVisible().catch(() => false)) && group) await j.click(page.locator('.nav-group-label').filter({ hasText: group }).first())
  await j.click(link)
}

async function post(page, j, label, action) {
  const [resp] = await Promise.all([
    page.waitForResponse(r => ['POST', 'PUT', 'PATCH'].includes(r.request().method()) && r.url().includes('/api/') && !r.url().includes('/live/'), { timeout: 15000 }).catch(() => null),
    action(),
  ])
  const out = resp ? `${resp.request().method()} ${new URL(resp.url()).pathname} ${resp.status()}` : 'no write request'
  j.note({ label, write: out, body: resp && resp.status() >= 400 ? (await resp.text().catch(() => '')).slice(0, 400) : undefined })
  return resp
}

test.describe(`company journeys ${PROFILE}`, () => {
  test.beforeEach(async ({ page }) => {
    await page.clock.setFixedTime(CLONE_NOW)
    await page.setViewportSize({ width: 1440, height: 900 })
    await loginCompany(page, PROFILE)
  })

  test('C1+C2 create a person and invite', async ({ page }) => {
    const j = new Journey(page, 'C1-create-person', PROFILE)
    await safe(j, 'nav-people', async () => {
      await navTo(page, j, '/company/people', 'Équipe')
      await j.step('people-list')
    })
    await safe(j, 'add', async () => {
      await j.click(page.locator('[data-test="people-add"]'))
      await j.step('add-clicked')
      const quick = page.locator('[data-test="people-add-quick"]')
      if (await quick.isVisible().catch(() => false)) { j.note('owner gets a 2-choice menu (hire wizard vs quick add)'); await j.click(quick) }
      await j.step('add-drawer')
      await j.dump('add-drawer')
      await j.fill(page.locator('[data-test="person-add-first-name"] input'), 'Inès')
      await j.fill(page.locator('[data-test="person-add-last-name"] input'), `Fictive${SUFFIX}`)
      const yes = page.locator('[data-test="person-add-access-yes"]')
      if (await yes.isVisible().catch(() => false)) await j.click(yes)
      const email = page.locator('[data-test="person-add-email"] input')
      if (await email.isVisible().catch(() => false)) await j.fill(email, `ines.fictive${SUFFIX}@example.test`)
      const role = page.locator('[data-test="person-add-role"]')
      const roleEmpty = (await role.innerText().catch(() => '')).trim() === '' || !(await role.locator('.v-select__selection').count())
      j.note({ label: 'role-preselected', preselected: !roleEmpty })
      if (roleEmpty) { await j.click(role); const items = await page.locator('.v-overlay--active .v-list-item').allInnerTexts(); j.note({ label: 'role-options', items }); await j.click(page.locator('.v-overlay--active .v-list-item').filter({ hasText: /Salari/ }).first()) }
      await j.step('add-filled')
      await j.dump('add-filled')
      await post(page, j, 'submit', () => j.click(page.locator('[data-test="person-add-submit"]')))
      await j.step('after-submit')
      await j.dump('after-submit')
    })
    j.finish()
  })

  test('C3 contract from the person file', async ({ page }) => {
    const j = new Journey(page, 'C3-contract', PROFILE)
    await safe(j, 'contracts-list', async () => {
      await navTo(page, j, '/company/workforce/contracts', 'Équipe')
      await j.step('contracts-list')
      j.note({ label: 'contracts-list-has-create', create: await page.getByRole('button', { name: /Nouveau contrat|Ajouter un contrat|Créer/ }).first().isVisible().catch(() => false) })
    })
    await safe(j, 'open-person', async () => {
      await navTo(page, j, '/company/people', 'Équipe')
      const search = page.getByPlaceholder('Rechercher une personne').first()
      await j.fill(search, 'Inès Fictive'); await j.settle(1500)
      await j.click(page.getByText(/Inès Fictive/).first())
      await j.step('person-click')
      await j.dump('person-click')
      if (!/\/company\/people\/./.test(page.url())) {
        const open = page.getByRole('link', { name: /fiche/i }).or(page.getByRole('button', { name: /fiche/i })).first()
        if (await open.isVisible().catch(() => false)) { await j.click(open); await j.step('person-file') }
      }
    })
    await safe(j, 'contract-form', async () => {
      await page.keyboard.press('Escape')
      await j.click(page.getByText('Documents & contrats', { exact: true }).first())
      await j.step('docs-contracts-tab')
      await j.click(page.getByRole('button', { name: 'Ajouter un contrat' }).first())
      await j.step('contract-form')
      await j.dump('contract-form')
      const d = drawer(page, 'contrat')
      const fields = await d.locator('.v-input').evaluateAll(els => els.filter(e => e.getClientRects().length).map(e => `${(e.querySelector('label')?.innerText || '').trim()}${e.querySelector('input,textarea')?.value ? '=' + e.querySelector('input,textarea').value : ''}`))
      j.note({ label: 'contract-fields', fields })
      const submit = d.getByRole('button', { name: /Créer|Enregistrer|Ajouter/ }).last()
      j.note({ label: 'contract-submit-enabled', enabled: await submit.isEnabled().catch(() => 'n/a') })
      if (await submit.isEnabled().catch(() => false)) {
        await post(page, j, 'create-contract', () => j.click(submit))
        await j.step('contract-created')
        await j.dump('contract-created')
      }
    })
    j.finish()
  })

  // C3b — the owner records the employee's contract (the employee's leave request needs one, see E4)
  test('C3b contract for the self-service employee', async ({ page }) => {
    const j = new Journey(page, 'C3b-contract-salarie', PROFILE)
    await safe(j, 'contract', async () => {
      await page.goto('/company/people/employee-1237/documents', { waitUntil: 'networkidle' })
      await j.step('person-docs')
      const add = page.getByRole('button', { name: 'Ajouter un contrat' }).first()
      j.note({ label: 'add-contract-visible', visible: await add.isVisible().catch(() => false) })
      if (!(await add.isVisible().catch(() => false))) return
      await j.click(add)
      await j.step('contract-form')
      const d = drawer(page, 'contrat')
      await post(page, j, 'create-contract', () => j.click(d.getByRole('button', { name: 'Créer et activer' })))
      await j.step('contract-created')
    })
    j.finish()
  })

  test('C4 position + role', async ({ page }) => {
    const j = new Journey(page, 'C4-position', PROFILE)
    await safe(j, 'position', async () => {
      await page.goto('/company/workforce/organization/positions', { waitUntil: 'networkidle' })
      await j.step('positions')
      await j.click(page.getByRole('button', { name: 'Ajouter un poste' }).first())
      await j.step('position-dialog')
      const d = drawer(page, 'Intitulé du poste')
      await j.fill(d.getByLabel('Intitulé du poste'), `Préparateur ${SUFFIX}`)
      await j.click(d.locator('.v-select, .v-autocomplete').first())
      await j.click(page.locator('.v-overlay--active .v-list-item').first())
      await page.keyboard.press('Tab')
      await j.step('position-filled')
      await post(page, j, 'create-position', () => j.click(d.getByRole('button', { name: 'Créer' })))
      await j.step('position-created')
      await j.dump('position-created')
    })
    j.finish()
    const r = new Journey(page, 'C4b-role', PROFILE)
    await safe(r, 'role', async () => {
      await page.goto('/company/settings', { waitUntil: 'networkidle' })
      await r.step('settings')
      await r.click(page.getByText(/^Accès & sécurité/).first())
      await r.step('settings-access')
      await r.dump('settings-access')
      await page.goto('/company/roles', { waitUntil: 'networkidle' })
      await r.click(page.getByText('Par rôle (avancé)').first())
      await r.step('roles-advanced')
      await r.click(page.getByRole('button', { name: 'Ajouter un rôle' }).first())
      await r.step('role-form')
      const d = drawer(page, 'Nom du rôle')
      await r.fill(d.getByLabel('Nom du rôle'), `Chef de quai ${SUFFIX}`)
      await r.step('role-filled')
      await r.dump('role-filled')
      const save = d.getByRole('button', { name: /Créer|Enregistrer|Ajouter/ }).last()
      r.note({ label: 'role-save-enabled', enabled: await save.isEnabled().catch(() => 'n/a') })
      if (await save.isEnabled().catch(() => false)) { await post(page, r, 'create-role', () => r.click(save)); await r.step('role-created') }
    })
    r.finish()
  })

  test('C5 plan a shift', async ({ page }) => {
    const j = new Journey(page, 'C5-planning', PROFILE)
    await safe(j, 'planning', async () => {
      await navTo(page, j, '/company/workforce/planning', 'Planning & temps')
      await page.waitForTimeout(5000)
      await j.step('planning')
      await j.dump('planning')
    })
    j.finish()
  })

  test('C6 approve a leave', async ({ page }) => {
    const j = new Journey(page, 'C6-leave-approve', PROFILE)
    await safe(j, 'approve', async () => {
      await navTo(page, j, '/company/workforce/leave', 'Planning & temps')
      await j.step('leave-list')
      await j.click(page.getByRole('button', { name: 'Approuver' }).first())
      await j.step('approve-clicked')
      await j.dump('approve-clicked')
      const confirm = page.locator('.v-overlay--active').getByRole('button', { name: /Approuver|Confirmer/ }).last()
      if (await confirm.isVisible().catch(() => false)) {
        await post(page, j, 'approve', () => j.click(confirm))
        await j.step('approved')
        await j.dump('approved')
      }
    })
    j.finish()
  })

  test('C7 payroll period', async ({ page }) => {
    const j = new Journey(page, 'C7-payroll', PROFILE)
    await safe(j, 'payroll', async () => {
      await j.click(page.locator('a[href="/company/workforce/payroll"]').first())
      await j.step('payroll-list')
      await j.click(page.getByText(/01 nov\. 2026/).first())
      await j.step('period')
      await j.dump('period')
    })
    j.finish()
  })

  test('C8 document request', async ({ page }) => {
    const j = new Journey(page, 'C8-doc-request', PROFILE)
    await safe(j, 'request', async () => {
      await j.click(page.locator('a[href="/company/documents/todo"]').first())
      await j.step('documents')
      await j.click(page.getByRole('button', { name: 'Nouveau' }).first())
      await j.step('new-menu')
      await j.dump('new-menu')
      await j.click(page.locator('.v-overlay--active .v-list-item').filter({ hasText: /Demander/ }).first())
      await j.step('request-form')
      await j.dump('request-form')
    })
    j.finish()
  })

  test('C9 modules + C10 billing (read only)', async ({ page }) => {
    const j = new Journey(page, 'C9-modules', PROFILE)
    await safe(j, 'modules', async () => {
      await j.click(page.locator('a[href="/company/settings"]').first())
      await j.step('settings')
      await j.dump('settings')
      await page.goto('/company/modules', { waitUntil: 'networkidle' })
      await j.step('modules')
      const pay = page.locator('a[href="/company/modules/workforce_payroll"]').first()
      await j.click(pay)
      await j.step('payroll-module')
      await j.dump('payroll-module')
      const option = page.getByRole('button', { name: /Options|Hors offre/ }).first()
      await page.goto('/company/modules', { waitUntil: 'networkidle' })
      const off = page.getByText(/^Hors offre/).first()
      if (await off.isVisible().catch(() => false)) { await j.click(off); await j.step('modules-offer'); await j.dump('modules-offer') }
      void option
    })
    j.finish()
    const b = new Journey(page, 'C10-billing', PROFILE)
    await safe(b, 'billing', async () => {
      await page.goto('/company/settings', { waitUntil: 'networkidle' })
      const link = page.locator('a[href^="/company/billing"]').first()
      if (await link.isVisible().catch(() => false)) await b.click(link)
      else { b.note('no billing link in settings'); await page.goto('/company/billing/plan', { waitUntil: 'networkidle' }) }
      await b.step('billing')
      for (const tab of ['Factures et paiements', 'Moyens de paiement', 'Données et fin de contrat']) {
        await b.click(page.getByText(tab, { exact: true }).first())
        await b.step(`billing-${tab}`)
      }
      await b.dump('billing-last')
    })
    b.finish()
    expect(page.url()).not.toMatch(/login$/)
  })
})
