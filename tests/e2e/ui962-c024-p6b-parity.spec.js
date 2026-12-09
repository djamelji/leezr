// ADR-962.24 (C-024 P6-B) — parity recipe before any removal of the old screens (cases of
// docs/bmad/ui-audit-962/10-parite-anciennes-fiches.md §6.3). Clone data ; the only writes : one draft contract
// created and abandoned, one document uploaded then deleted, on the disposable person (UI962_G3_PERSON).
import { expect, test } from '@playwright/test'
import { FIXTURE_PASSWORD, loginCompany } from './helpers.js'

const DISPOSABLE = process.env.UI962_G3_PERSON
const NO_ACCOUNT = process.env.UI962_TREAT || '7'
const USER_ONLY = process.env.UI962_USER_ONLY || '53' // an account without HR record
const MEMBERSHIP_WITH_HR = process.env.UI962_MEMBERSHIP_HR || '49' // salarie@ → employee 1237
const MEMBERSHIP_NO_HR = process.env.UI962_MEMBERSHIP_NO_HR || '48' // pay@ → user only

const watch403 = page => {
  const forbidden = []
  page.on('response', r => { if (r.status() === 403 || r.status() === 404 || r.status() === 405) forbidden.push(`${r.status()} ${r.url().replace(/^https?:\/\/[^/]+/, '')}`) })

  return forbidden
}

for (const device of ['desktop', 'mobile']) {
  // case 2 — directory reader only (members.view) : who is who, no Access section, no refused call
  test(`case 2 directory reader — ${device}`, async ({ page }) => {
    test.setTimeout(150000)
    if (device === 'mobile') await page.setViewportSize({ width: 390, height: 844 })
    const forbidden = watch403(page)
    await loginCompany(page, 'bob@leezr.test', FIXTURE_PASSWORD)
    const seen = {}
    for (const ref of [`user-${USER_ONLY}`, 'employee-1237']) {
      await page.goto(`/company/people/${ref}`, { waitUntil: 'load' })
      await page.waitForTimeout(3500)
      seen[ref] = {
        access_tab: await page.locator('.v-tab:has-text("Accès")').count(),
        email_shown: await page.getByText(/@leezr\.test/).count(),
        unavailable: await page.getByText('Fiche indisponible').count(),
      }
    }
    seen.forbidden = forbidden.filter(u => !u.includes('/company/people/'))
    console.log(`[p6b case2 ${device}]`, JSON.stringify(seen))
    expect(seen.forbidden).toEqual([])
    for (const ref of [`user-${USER_ONLY}`, 'employee-1237']) expect(seen[ref].email_shown).toBe(0)
  })

  // case 10 — old addresses without ?legacy=1 resolve to the person file, section kept
  test(`case 10 old addresses — ${device}`, async ({ page }) => {
    test.setTimeout(200000)
    if (device === 'mobile') await page.setViewportSize({ width: 390, height: 844 })
    await loginCompany(page, 'owner@leezr.test', FIXTURE_PASSWORD)
    const seen = {}
    for (const [from, want] of [
      [`/company/members/${MEMBERSHIP_WITH_HR}`, /\/company\/people\/(employee-1237|user-54)/],
      [`/company/members/${MEMBERSHIP_NO_HR}`, new RegExp(`/company/people/user-${USER_ONLY}`)],
      ...['overview', 'profile', 'contract', 'planning', 'time', 'leave', 'documents', 'history'].map(tab => [`/company/workforce/employees/${NO_ACCOUNT}?tab=${tab}`, new RegExp(`/company/people/employee-${NO_ACCOUNT}`)]),
    ]) {
      await page.goto(from, { waitUntil: 'load' })
      await page.waitForTimeout(2500)
      const path = new URL(page.url()).pathname
      seen[from] = path
      expect(path, from).toMatch(want)
    }
    console.log(`[p6b case10 ${device}]`, JSON.stringify(seen))
  })
}

// case 3 — an account without HR record : identity, role, documents, credentials reachable
test('case 3 account without HR record', async ({ page }) => {
  test.setTimeout(150000)
  const forbidden = watch403(page)
  await loginCompany(page, 'owner@leezr.test', FIXTURE_PASSWORD)
  await page.goto(`/company/people/user-${USER_ONLY}`, { waitUntil: 'load' })
  await page.locator('[data-test="person-actions-menu"]').waitFor({ timeout: 30000 })
  await page.waitForTimeout(2000)
  const seen = { tabs: (await page.locator('.v-tab').allInnerTexts()).map(s => s.trim()) }
  await page.locator('[data-test="person-actions-menu"]').click()
  seen.menu = (await page.locator('[data-test^="person-action-"]').evaluateAll(els => els.map(e => e.dataset.test.replace('person-action-', ''))))
  await page.keyboard.press('Escape')
  await page.goto(`/company/people/user-${USER_ONLY}/access`, { waitUntil: 'load' })
  await page.waitForTimeout(3000)
  seen.access = {
    role: await page.getByText('Rôle attribué').count(),
    reset: await page.getByText(/réinitialisation/i).count(),
    suspend: await page.locator('[data-test="person-suspend"]').count(),
  }
  await page.goto(`/company/people/user-${USER_ONLY}/documents`, { waitUntil: 'load' })
  await page.waitForTimeout(3000)
  seen.documents_rows = await page.locator('[data-test^="document-upload-"], [data-test^="document-approve-"]').count()
  seen.forbidden = forbidden.filter(u => !u.includes('/company/people/'))
  console.log('[p6b case3]', JSON.stringify(seen))
  expect(seen.access.role).toBeGreaterThan(0)
  expect(seen.documents_rows).toBeGreaterThan(0)
  expect(seen.forbidden).toEqual([])
})

// case 6 — onboarding steps on the disposable person (no account, no contract) : each « Faire » leads somewhere
test('case 6 onboarding steps', async ({ page }) => {
  test.skip(!DISPOSABLE, 'needs a disposable person')
  test.setTimeout(200000)
  const forbidden = watch403(page)
  await loginCompany(page, 'owner@leezr.test', FIXTURE_PASSWORD)
  await page.goto(`/company/people/employee-${DISPOSABLE}`, { waitUntil: 'load' })
  await page.waitForTimeout(3500)
  const seen = { steps: await page.locator('[data-test^="onboarding-do-"]').evaluateAll(els => els.map(e => e.dataset.test.replace('onboarding-do-', ''))) }
  console.log('[p6b case6 steps]', JSON.stringify(seen.steps))
  for (const step of seen.steps) {
    await page.goto(`/company/people/employee-${DISPOSABLE}`, { waitUntil: 'load' })
    await page.locator(`[data-test="onboarding-do-${step}"]`).click({ timeout: 20000 })
    await page.waitForTimeout(2000)
    seen[step] = { path: new URL(page.url()).pathname.replace(`/company/people/employee-${DISPOSABLE}`, '') || '/', overlay: await page.locator('.v-overlay--active').count() }
  }
  seen.forbidden = forbidden.filter(u => !u.includes('/company/people/'))
  console.log('[p6b case6]', JSON.stringify(seen))
  expect(seen.steps.length).toBeGreaterThan(0)
  expect(seen.forbidden).toEqual([])
})

// case 7 — a draft contract saved, then abandoned with a reason
test('case 7 draft contract abandoned', async ({ page }) => {
  test.skip(!DISPOSABLE, 'needs a disposable person')
  test.setTimeout(200000)
  const forbidden = watch403(page)
  await loginCompany(page, 'owner@leezr.test', FIXTURE_PASSWORD)
  // start from the real state : a draft left by an earlier run is abandoned as is, else one is saved first
  await page.goto(`/company/people/employee-${DISPOSABLE}/contract`, { waitUntil: 'load' })
  await page.waitForTimeout(3500)
  if (!(await page.locator('[data-test="contract-cancel"]:visible, [data-test="contract-cancel-current"]:visible').count())) {
    await page.goto(`/company/people/employee-${DISPOSABLE}?do=add-contract`, { waitUntil: 'load' })
    const draft = page.locator('[data-test="contract-submit-draft"]:visible')
    await draft.waitFor({ timeout: 30000 })
    await draft.click()
    await page.waitForTimeout(3000)
  }
  const seen = {}
  const cancel = page.locator('[data-test="contract-cancel"]:visible, [data-test="contract-cancel-current"]:visible').first()
  seen.draft_created = await cancel.count()
  console.log('[p6b case7 draft]', seen.draft_created)
  if (seen.draft_created) {
    await cancel.click()
    await page.locator('[data-test="contract-cancel-reason"] textarea:visible, [data-test="contract-cancel-reason"] input:visible').first().fill('Recette parité : brouillon abandonné')
    await page.locator('[data-test="contract-cancel-confirm"]:visible').click()
    await page.waitForTimeout(3000)
    seen.draft_abandoned = (await page.locator('[data-test="contract-cancel"]:visible, [data-test="contract-cancel-current"]:visible').count()) === 0
  }
  seen.forbidden = forbidden.filter(u => !u.includes('/company/people/'))
  console.log('[p6b case7]', JSON.stringify(seen))
  expect(seen.draft_created).toBeGreaterThan(0)
  expect(seen.draft_abandoned).toBe(true)
  expect(seen.forbidden).toEqual([])
})

// case 1 — a document deposited in the file, then deleted from the file (G-1)
test('case 1 document deleted from the file', async ({ page }) => {
  test.skip(!DISPOSABLE, 'needs a disposable person')
  test.setTimeout(200000)
  const forbidden = watch403(page)
  await loginCompany(page, 'owner@leezr.test', FIXTURE_PASSWORD)
  await page.goto(`/company/people/employee-${DISPOSABLE}/documents`, { waitUntil: 'load' })
  const upload = page.locator('[data-test="document-upload-medical_certificate"]:visible, [data-test^="document-upload-"]:visible').first()
  await upload.waitFor({ timeout: 30000 })
  const code = await upload.evaluate(e => e.dataset.test.replace('document-upload-', ''))
  const [chooser] = await Promise.all([page.waitForEvent('filechooser'), upload.click()])
  await chooser.setFiles({ name: 'parity.pdf', mimeType: 'application/pdf', buffer: Buffer.from('%PDF-1.4\nPARITY\n%%EOF') })
  await page.waitForTimeout(1500)
  const confirmUpload = page.locator('.v-overlay--active button:has-text("Téléverser"), .v-overlay--active button:has-text("Envoyer"), .v-overlay--active button:has-text("Déposer")').last()
  if (await confirmUpload.count()) await confirmUpload.click()
  await page.waitForTimeout(3000)
  const seen = { code }
  const row = page.locator(`tr:has([data-test="document-state-${code}"]):visible`).first()
  const menu = row.locator('button').last()
  await menu.click()
  await page.waitForTimeout(800)
  seen.menu = (await page.locator('.v-overlay--active .v-list-item').allInnerTexts()).map(s => s.trim())
  const del = page.locator('.v-overlay--active .v-list-item:has-text("Supprimer")').first()
  if (await del.count()) {
    const deleted = page.waitForResponse(r => r.request().method() === 'DELETE' && r.url().includes(`/documents/${code}`), { timeout: 20000 }).catch(() => null)
    await del.click()
    await page.waitForTimeout(800)
    const ok = page.locator('.v-overlay--active button:has-text("Supprimer"), .v-overlay--active button:has-text("Confirmer"), .v-overlay--active button:has-text("Oui")').last()
    if (await ok.count()) await ok.click()
    seen.delete_status = (await deleted)?.status() ?? null
  }
  seen.forbidden = forbidden.filter(u => !u.includes('/company/people/') || u.includes('/documents'))
  console.log('[p6b case1]', JSON.stringify(seen))
  expect(seen.delete_status).toBe(200)
  expect(seen.forbidden).toEqual([])
})

// case 8 — a manager declares an absence from the file (leave approval right, team perimeter) ; nothing is sent
for (const device of ['desktop', 'mobile']) {
  test(`case 8 declare an absence from the file — manager — ${device}`, async ({ page }) => {
    test.setTimeout(150000)
    if (device === 'mobile') await page.setViewportSize({ width: 390, height: 844 })
    const forbidden = watch403(page)
    await loginCompany(page, 'manager@leezr.test', FIXTURE_PASSWORD)
    await page.goto(`/company/people/employee-${NO_ACCOUNT}/time`, { waitUntil: 'load' })
    const declare = page.locator('[data-test="person-declare-absence"]:visible')
    await declare.waitFor({ timeout: 30000 })
    await declare.click()
    await page.waitForTimeout(1500)
    const seen = { dialog: await page.locator('.v-overlay--active .v-card').count(), forbidden: forbidden.filter(u => !u.includes('/company/people/')) }
    console.log(`[p6b case8 ${device}]`, JSON.stringify(seen))
    expect(seen.dialog).toBeGreaterThan(0)
    expect(seen.forbidden).toEqual([])
  })
}

// review — an old address never opens more than the file itself : another company, or a person outside the perimeter
test('old addresses refused across companies and outside the perimeter', async ({ page }) => {
  test.setTimeout(150000)
  const OTHER_EMPLOYEE = process.env.UI962_OTHER_EMPLOYEE || '13' // company 5
  const OTHER_MEMBERSHIP = process.env.UI962_OTHER_MEMBERSHIP || '2' // company 2
  const OUTSIDE_TEAM = process.env.UI962_OUTSIDE_TEAM || '2' // not in the manager's team
  const seen = {}
  const data = []
  page.on('response', async r => {
    if (!/\/api\/company\/people\/(employee|user)-/.test(r.url()) || r.request().method() !== 'GET' || /\/(documents|workday|leave|time)/.test(r.url())) return
    data.push({ url: r.url().replace(/^https?:\/\/[^/]+/, ''), status: r.status() })
  })
  await loginCompany(page, 'owner@leezr.test', FIXTURE_PASSWORD)
  for (const from of [`/company/workforce/employees/${OTHER_EMPLOYEE}?tab=contract`, `/company/members/${OTHER_MEMBERSHIP}`]) {
    await page.goto(from, { waitUntil: 'load' })
    await page.waitForTimeout(3500)
    seen[from] = { path: new URL(page.url()).pathname, unavailable: await page.getByText('Fiche indisponible').count(), contract_shown: await page.locator('[data-test="contract-add"]').count() }
  }
  await page.context().clearCookies()
  await loginCompany(page, 'manager@leezr.test', FIXTURE_PASSWORD)
  const from = `/company/workforce/employees/${OUTSIDE_TEAM}?tab=contract`
  await page.goto(from, { waitUntil: 'load' })
  await page.waitForTimeout(3500)
  seen[`manager ${from}`] = { path: new URL(page.url()).pathname, unavailable: await page.getByText('Fiche indisponible').count(), contract_shown: await page.locator('[data-test="contract-add"]').count() }
  seen.person_reads = data
  console.log('[p6b refusals]', JSON.stringify(seen))
  for (const k of Object.keys(seen).filter(k => k !== 'person_reads')) expect(seen[k].contract_shown, k).toBe(0)
  // the person read of a foreign / out-of-perimeter person is never served
  expect(data.filter(d => d.status === 200 && (d.url.includes(`employee-${OTHER_EMPLOYEE}`) || d.url.includes(`employee-${OUTSIDE_TEAM}`)))).toEqual([])
})
