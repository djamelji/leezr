import { expect, test } from '@playwright/test'
import { loginCompany } from './helpers.js'
import { CLONE_NOW, Journey, safe } from './me2-journeys-lib.js'

/*
 * M-E.2 journeys — employee self-service (salarie@leezr.test), desktop and mobile. Characterisation only on the
 * recipe clone (fictitious data): records screens, clicks, inputs, errors, 403, overflow and one screenshot per step.
 * Sanity assertion only (the session exists). Actions performed (clock-in, leave request, upload, profile save)
 * write to the disposable clone only.
 */
test.skip(!process.env.E2E_BASE_URL, 'recipe clone only')
test.use({ locale: 'fr-FR', timezoneId: 'Europe/Paris' })
test.setTimeout(240_000)

const EMAIL = 'salarie@leezr.test'
const PDF = '/private/tmp/claude-501/s/330569825461/scratchpad/me2/fake-id.pdf'
const VIEWPORTS = { desktop: { width: 1440, height: 900 }, mobile: { width: 390, height: 844 } }

async function openNav(page, j) {
  const burger = page.locator('#vertical-nav-toggle-btn')
  if (await burger.isVisible().catch(() => false)) await j.click(burger)
  // R2.2 LEEZR ONE : on a phone the navigation is the bottom bar (+ its « Plus » sheet when entries remain)
  const more = page.locator('[data-test="shell-bottom-more"]')
  if (await more.isVisible().catch(() => false)) await j.click(more)
}

for (const [vp, size] of Object.entries(VIEWPORTS)) {
  const mobile = vp === 'mobile'
  test.describe(`employee ${vp}`, () => {
    test.beforeEach(async ({ page }) => {
      await page.clock.setFixedTime(CLONE_NOW)
      await page.setViewportSize(size)
    })

    test(`E1 landing + E2 planning (${vp})`, async ({ page }) => {
      const j = new Journey(page, 'E1-landing', EMAIL, vp)
      await loginCompany(page, EMAIL)
      j.inputs += 2; j.clicks += 1 // e-mail, password, submit
      await j.step('landing')
      await j.dump('landing')
      if (mobile) {
        await openNav(page, j)
        await j.step('mobile-nav-open')
        await j.dump('mobile-nav-open')
        await page.keyboard.press('Escape')
      }
      j.finish()
      const p = new Journey(page, 'E2-planning', EMAIL, vp)
      await page.goto('/home', { waitUntil: 'networkidle' })
      await safe(p, 'see-my-planning', async () => {
        await p.click(page.getByText('Voir mon planning').first())
        await p.step('after-voir-mon-planning')
        const planning = page.getByRole('button', { name: /^Planning$/ }).first()
        if (await planning.isVisible().catch(() => false)) { await p.click(planning); await p.step('planning-shortcut'); await p.dump('planning-shortcut') }
      })
      // the employee's own nav entry « Temps & pointages »
      await safe(p, 'nav-time', async () => {
        await openNav(page, p)
        await p.click(page.locator('a[href="/company/workforce/time"]:visible').first())
        await p.step('time-page')
        await p.dump('time-page')
      })
      await safe(p, 'time-add-entry', async () => {
        const add = page.getByRole('button', { name: /Ajouter un pointage/i }).first()
        if (!(await add.isVisible().catch(() => false))) { p.note('no « Ajouter un pointage » button for the employee'); return }
        await p.click(add)
        await p.step('time-add-dialog')
        const emp = page.locator('.v-overlay--active').getByLabel('Employé').first()
        if (await emp.isVisible().catch(() => false)) {
          await p.click(emp)
          const opts = await page.locator('.v-overlay--active .v-list-item').allInnerTexts()
          p.note({ label: 'employee-options-in-add-entry', options: opts.slice(0, 30) })
          await p.step('time-add-employee-options')
        }
      })
      p.finish()
      expect(page.url()).not.toMatch(/login$/)
    })

    test(`E3 clock in/out (${vp})`, async ({ page }) => {
      await loginCompany(page, EMAIL)
      const j = new Journey(page, 'E3-clock', EMAIL, vp)
      await j.step('home')
      const start = page.getByRole('button', { name: /Commencer la journée|Recommencer une période/ }).first()
      await safe(j, 'start-day', async () => {
        await j.click(start)
        await j.step('after-start')
      })
      await safe(j, 'pause', async () => {
        await j.click(page.getByRole('button', { name: /Début pause/ }).first())
        await j.step('after-pause')
        await j.click(page.getByRole('button', { name: /Fin pause|Reprendre/ }).first())
        await j.step('after-resume')
      })
      await safe(j, 'end-day', async () => {
        await j.click(page.getByRole('button', { name: /Terminer la période/ }).first())
        await j.step('after-end')
        await j.dump('after-end')
      })
      // the app-bar time clock
      await safe(j, 'appbar-clock', async () => {
        await j.click(page.getByRole('button', { name: /Pointeuse/ }).first())
        await j.step('appbar-clock-open')
        await j.dump('appbar-clock-open')
      })
      j.finish()
    })

    test(`E4 leave request + E5 justify (${vp})`, async ({ page }) => {
      await loginCompany(page, EMAIL)
      const j = new Journey(page, 'E4-leave', EMAIL, vp)
      await j.step('home')
      await safe(j, 'request-leave', async () => {
        await j.click(page.getByText('Demander un congé').first())
        await j.step('leave-landing')
        const open = page.locator('.v-overlay--active').filter({ hasText: 'Envoyer la demande' })
        j.note({ label: 'deep-link-opened-form', opened: await open.isVisible().catch(() => false) })
        if (!(await open.isVisible().catch(() => false))) await j.click(page.locator('[data-test="me-request-leave"]').first())
        await j.step('leave-form')
        const dlg = page.locator('.v-navigation-drawer, .v-overlay--active').filter({ hasText: 'Envoyer la demande' }).last()
        j.note({ label: 'balance-warning-before-dates', shown: await dlg.getByText(/Solde insuffisant/).isVisible().catch(() => false) })
        await j.click(dlg.locator('.v-select').first())
        const types = await page.locator('.v-overlay--active .v-list-item').allInnerTexts()
        j.note({ label: 'leave-types', types })
        await j.step('leave-types')
        await page.keyboard.press('Escape')
        const dates = dlg.locator('input[type=date]')
        j.note({ label: 'date-inputs', n: await dates.count() })
        await j.fill(dates.nth(0), '2027-02-15')
        await j.fill(dates.nth(1), '2027-02-16')
        await j.settle()
        await j.step('leave-filled')
        await j.dump('leave-filled')
        const send = dlg.getByRole('button', { name: 'Envoyer la demande' })
        j.note({ label: 'send-enabled', enabled: await send.isEnabled() })
        if (await send.isEnabled()) {
          const [resp] = await Promise.all([
            page.waitForResponse(r => r.request().method() === 'POST', { timeout: 15000 }).catch(() => null),
            j.click(send),
          ])
          j.note({ label: 'leave-post', resp: resp ? `${resp.request().method()} ${new URL(resp.url()).pathname} ${resp.status()}` : 'none', body: resp ? (await resp.text().catch(() => '')).slice(0, 300) : '' })
          await j.step('leave-sent')
          await j.dump('leave-sent')
        }
      })
      j.finish()
      // E5 — justify an absence: the « Justifier » action only exists on a presence incident (MyPresenceIncidents)
      const k = new Journey(page, 'E5-justify', EMAIL, vp)
      await page.goto('/company/my-space/today', { waitUntil: 'networkidle' })
      await k.settle()
      const justify = page.getByRole('button', { name: /Justifier/ }).first()
      k.note({ label: 'justify-visible', visible: await justify.isVisible().catch(() => false) })
      await k.step('today-incidents')
      if (await justify.isVisible().catch(() => false)) { await k.click(justify); await k.step('justify-dialog'); await k.dump('justify-dialog') }
      k.finish()
    })

    test(`E6 documents + E7 signatures (${vp})`, async ({ page }) => {
      await loginCompany(page, EMAIL)
      const j = new Journey(page, 'E6-documents', EMAIL, vp)
      await safe(j, 'open-to-provide', async () => {
        await j.click(page.getByText('À fournir').first())
        await j.step('to-provide')
      })
      await safe(j, 'upload', async () => {
        const [chooser] = await Promise.all([
          page.waitForEvent('filechooser', { timeout: 8000 }),
          j.click(page.getByRole('button', { name: 'Téléverser' }).first()),
        ])
        const [resp] = await Promise.all([
          page.waitForResponse(r => r.request().method() === 'POST', { timeout: 15000 }).catch(() => null),
          chooser.setFiles(PDF),
        ])
        j.inputs++
        await j.settle()
        await j.step('upload-confirm')
        const [resp2] = await Promise.all([
          page.waitForResponse(r => r.request().method() === 'POST', { timeout: 20000 }).catch(() => null),
          j.click(page.locator('.v-overlay--active').getByRole('button', { name: 'Téléverser' }).last()),
        ])
        j.note({ label: 'upload-confirm-post', resp: resp2 ? `${resp2.request().method()} ${new URL(resp2.url()).pathname} ${resp2.status()}` : 'none' })
        j.note({ label: 'upload-post', resp: resp ? `${resp.request().method()} ${new URL(resp.url()).pathname} ${resp.status()}` : 'none' })
        await j.settle(1500)
        await j.step('after-upload')
        await j.dump('after-upload')
      })
      await safe(j, 'received', async () => { await j.click(page.getByText('Reçus', { exact: true }).first()); await j.step('received') })
      await safe(j, 'payslips', async () => { await j.click(page.getByText('Bulletins', { exact: true }).first()); await j.step('payslips') })
      await safe(j, 'signatures', async () => { await j.click(page.getByText('Signatures', { exact: true }).first()); await j.step('signatures'); await j.dump('signatures') })
      j.finish()
    })

    test(`E8 notifications + E9 profile (${vp})`, async ({ page }) => {
      await loginCompany(page, EMAIL)
      const j = new Journey(page, 'E8-notifications', EMAIL, vp)
      await safe(j, 'bell', async () => {
        await j.click(page.getByRole('button', { name: 'Notifications' }).first())
        await j.step('bell-open')
        await j.click(page.getByText('Voir toutes les notifications').first())
        await j.step('notification-center')
      })
      j.finish()
      const p = new Journey(page, 'E9-profile', EMAIL, vp)
      await safe(p, 'account', async () => {
        await p.click(page.locator('.v-app-bar .v-avatar, header .v-avatar').last())
        await p.click(page.getByText('Mon compte').first())
        await p.step('account')
        const fields = await page.evaluate(() => [...document.querySelectorAll('.v-input')].filter(e => e.getClientRects().length).map(e => {
          const lab = (e.querySelector('label')?.innerText || '').trim()
          const inp = e.querySelector('input, textarea')
          return `${lab}${inp && (inp.disabled || inp.readOnly) ? ' [ro]' : ''}${e.classList.contains('v-input--disabled') ? ' [disabled]' : ''}`
        }))
        p.note({ label: 'account-fields', fields })
        const editable = {}
        for (const l of ['Prénom', 'Nom', 'E-mail', 'Téléphone', 'Intitulé de poste', "Date d'embauche", 'Statut', 'Type de contrat', 'IBAN', 'N° de sécurité sociale (NIR)', 'N° de permis'])
          editable[l] = await page.getByLabel(l, { exact: false }).first().isEditable({ timeout: 1500 }).catch(e => `n/a`)
        p.note({ label: 'account-fields-editable', editable })
        page.on('request', rq => { if (rq.method() === 'PUT' && rq.url().includes('/api/profile')) p.note({ label: 'put-body-keys', body: rq.postData()?.slice(0, 1500) }) })
        const phone = page.getByLabel('Téléphone').first()
        await p.fill(phone, '0612345678')
        const [resp] = await Promise.all([
          page.waitForResponse(r => ['PUT', 'PATCH', 'POST'].includes(r.request().method()), { timeout: 15000 }).catch(() => null),
          p.click(page.getByRole('button', { name: 'Enregistrer les modifications' }).first()),
        ])
        p.note({ label: 'save', resp: resp ? `${resp.request().method()} ${new URL(resp.url()).pathname} ${resp.status()}` : 'none', body: resp && resp.status() >= 400 ? (await resp.text().catch(() => '')).slice(0, 400) : '' })
        await p.step('after-save')
        await p.dump('after-save')
      })
      p.finish()
    })
  })
}

// E9b — probe: does the self-service profile accept a change of an HR field (hire date) that the form shows as
// editable? Replays the form's own PUT with the app's headers. Records the answer only.
test('E9b profile HR-field lock probe (desktop)', async ({ page }) => {
  await page.clock.setFixedTime(CLONE_NOW)
  await loginCompany(page, EMAIL)
  const j = new Journey(page, 'E9b-hr-field-probe', EMAIL, 'desktop')
  let headers = null
  page.on('request', rq => { if (!headers && rq.url().includes('/api/profile') && rq.method() === 'GET') headers = rq.headers() })
  await page.goto('/account-settings/account', { waitUntil: 'networkidle' })
  await j.settle()
  const result = await page.evaluate(async h => {
    const hdr = { 'Content-Type': 'application/json', Accept: 'application/json', 'X-Company-Id': h['x-company-id'], 'X-XSRF-TOKEN': decodeURIComponent((document.cookie.match(/XSRF-TOKEN=([^;]+)/) || [])[1] || '') }
    const before = await (await fetch('/api/profile', { headers: hdr, credentials: 'include' })).json()
    const defs = before.dynamic_fields || []
    const def = c => defs.find(d => d.code === c) || {}
    const opt = c => { const o = def(c).options || def(c).config?.options || []; const f = o[0]; return f && typeof f === 'object' ? (f.value ?? f.code ?? f.key) : f }
    const df = 1
    const body = { first_name: 'Sam', last_name: 'Salarie', dynamic_fields: { license_number: 'FICT-123', license_category: opt('license_category'), license_expiry: '2028-01-01', vehicle_type: opt('vehicle_type'), hire_date: '2020-01-01', employee_status: 'active' } }
    const r = await fetch('/api/profile', { method: 'PUT', headers: hdr, credentials: 'include', body: JSON.stringify(body) })
    const after = await (await fetch('/api/profile', { headers: hdr, credentials: 'include' })).json()
    const pick = o => JSON.stringify((o.dynamic_fields || []).filter(d => ['hire_date', 'employee_status', 'contract_type', 'vehicle_type'].includes(d.code)))
    return { status: r.status, body: (await r.text()).slice(0, 800), before: pick(before), after: pick(after), sent: body.dynamic_fields, lock: before.profile_lock }
  }, headers || {})
  j.note({ label: 'probe', result })
  await j.step('probe-done')
  j.finish()
})

// E2b — the employee's « Temps & pointages » list versus their own clock entries (records the list calls only)
test('E2b time list probe (desktop)', async ({ page }) => {
  await page.clock.setFixedTime(CLONE_NOW)
  await loginCompany(page, EMAIL)
  const j = new Journey(page, 'E2b-time-list', EMAIL, 'desktop')
  const calls = []
  page.on('response', async r => {
    const u = new URL(r.url())
    if (r.request().method() === 'GET' && /time|entries|attendance|presence/i.test(u.pathname)) calls.push(`${u.pathname}${u.search} ${r.status()} ${(await r.text().catch(() => '')).slice(0, 160)}`)
  })
  await j.click(page.locator('a[href="/company/workforce/time"]').first())
  await j.settle(1500)
  await j.step('time-list')
  j.note({ label: 'calls', calls })
  j.note({ label: 'empty-state', text: await page.getByText(/Aucun pointage/).first().isVisible().catch(() => false) })
  j.finish()
})
