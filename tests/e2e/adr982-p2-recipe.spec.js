// @ts-check
// ADR-982 (P2) — company data extraction, browser recipe on a MARKED recipe clone (R0 reference environment : scripts/recipe/reference-env.sh),
// fictitious company « Transports Fictifs 59 » only (its id resolved by name : recipe-refs.js). It replays on the new interfaces the journeys of the audit842 M8 recipes whose steps drove
// the removed Billing / lifecycle cards : identity refused then confirmed, real archive opened, request cooldown, expiry,
// Platform withdrawal, member custom request, suspended company, exceptional procedure (two operators, designated
// recipient). Fixture : scripts/adr982-p2-fixture.php (age | expire <id> | suspend | activate) — nothing is deleted.
// Run : E2E_BASE_URL=http://127.0.0.1:<port> E2E_DB_DATABASE=<clone> P2_PASSWORD_FILE=… P2_OWNER_PASSWORD_FILE=… P2_RECIPIENT_PASSWORD_FILE=…
//       (the recette server started with COMPANY_EXCEPTIONAL_EXPORT_ENABLED=true and a synchronous queue)
import { execFileSync } from 'node:child_process'
import fs from 'node:fs'
import os from 'node:os'
import path from 'node:path'
import { expect, test } from '@playwright/test'
import { loginCompany, loginPlatform } from './helpers'
import { REF } from './recipe-refs.js'

const FILES = ['P2_PASSWORD_FILE', 'P2_OWNER_PASSWORD_FILE', 'P2_RECIPIENT_PASSWORD_FILE']

test.skip(FILES.some(f => !process.env[f]), 'ADR-982 P2 recipe only (P2_PASSWORD_FILE, P2_OWNER_PASSWORD_FILE, P2_RECIPIENT_PASSWORD_FILE)')

const read = f => (process.env[f] ? fs.readFileSync(process.env[f], 'utf8').trim() : '')
const PASSWORD = read('P2_PASSWORD_FILE') // the P2 fictitious accounts (Company and Platform)
const OWNER_PASSWORD = read('P2_OWNER_PASSWORD_FILE')
const RECIPIENT_PASSWORD = read('P2_RECIPIENT_PASSWORD_FILE')
const OWNER = 'owner59@leezr.test'
const MEMBER = 'p2.demandeur@recette.test'
const RECIPIENT = 'recipient59@leezr.test'
const OUT = process.env.E2E_OUT ? `${process.env.E2E_OUT}/adr982` : path.join(os.tmpdir(), 'adr982-p2-recipe')
const fixture = (...args) => execFileSync('php', ['scripts/adr982-p2-fixture.php', ...args]).toString()
const shot = async (page, name) => { await page.waitForTimeout(400); await page.screenshot({ path: `${OUT}/${name}.jpg`, type: 'jpeg', quality: 60, fullPage: true }) }

function watch(page, allowed = []) {
  const problems = []

  page.on('pageerror', e => problems.push(`js ${e.message}`))
  page.on('response', r => {
    const u = r.url().replace(/^https?:\/\/[^/]+/, '').replace(/\?.*/, '')
    if (r.status() >= 400 && u.startsWith('/api/') && !u.includes('/realtime/') && !allowed.some(a => `${r.status()} ${u}`.match(a)))
      problems.push(`${r.status()} ${r.request().method()} ${u}`)
  })

  return problems
}

const openData = async page => {
  await page.goto('/company/data', { waitUntil: 'networkidle' })
  await expect(page.locator('[data-test="company-data-table"]')).toBeVisible()
}

const newestId = async page => {
  const ids = await page.evaluate(async c => (await (await fetch('/api/company/data-extracts', { headers: { 'Accept': 'application/json', 'X-Company-Id': c } })).json()).data.map(e => e.id), String(REF.company.p59))

  return ids[0]
}

// request through the dialog ; the identity is confirmed when the server asks for it
async function request(page, password, modules = null) {
  await page.locator('[data-test="company-data-request"]').click()
  if (modules) {
    await page.locator('[data-test="company-data-mode-custom"]').click()
    for (const m of modules) await page.locator(`[data-test="company-data-module-${m}"] input`).check()
  }
  await page.locator('[data-test="company-data-request-next"]').click()
  await page.locator('[data-test="company-data-request-confirm"]').click()

  const secret = page.locator('[data-test="company-data-step-up-secret"] input')

  if (await secret.waitFor({ state: 'visible', timeout: 5000 }).then(() => true, () => false)) {
    await secret.fill(password)
    await page.locator('[data-test="company-data-step-up-confirm"]').click()
  }
}

test.beforeAll(() => { fs.mkdirSync(OUT, { recursive: true }); fixture('activate'); fixture('age') })
test.afterAll(() => { fixture('activate') }) // the company is never left suspended, even after a failure

test('Owner : identity, real archive, cooldown, expiry, Platform withdrawal ; closure links to Company data', async ({ page, browser }) => {
  test.setTimeout(6 * 60 * 1000)
  page.setDefaultTimeout(20000)
  fixture('age')

  const problems = watch(page, [/^422 \/api\/company\/data-exports\/step-up$/, /^42[29] \/api\/company\/data-extracts$/, /^403 \/api\/company\/data-extracts$/, /^4\d\d \/api\/company\/data-exports\/\d+\/download-ticket$/])

  await loginCompany(page, OWNER, OWNER_PASSWORD)

  // the closure tab keeps its subscription content and only links to Company data
  await page.goto('/company/billing/closure', { waitUntil: 'networkidle' })
  await expect(page.locator('[data-test="company-closure"]')).toBeVisible()
  await expect(page.locator('[data-test="closure-export-request"]')).toHaveCount(0)
  await page.locator('[data-test="closure-export-data-link"]').click()
  await expect(page).toHaveURL(/\/company\/data/)
  await shot(page, 'A1-company-data')

  // identity : a wrong password is refused, the right one records the request
  await page.locator('[data-test="company-data-request"]').click()
  await page.locator('[data-test="company-data-request-next"]').click()
  await page.locator('[data-test="company-data-request-confirm"]').click()

  const secret = page.locator('[data-test="company-data-step-up-secret"] input')

  await secret.fill('mauvais-mot-de-passe')
  await page.locator('[data-test="company-data-step-up-confirm"]').click()
  await expect(page.locator('.v-overlay--active .v-messages__message')).not.toHaveText('')
  await secret.fill(OWNER_PASSWORD)
  await page.locator('[data-test="company-data-step-up-confirm"]').click()
  await expect(page.locator('[data-test="company-data-message"]')).toContainText('enregistrée')

  const id = await newestId(page)

  await openData(page)
  await expect(page.locator(`[data-test="company-data-download-${id}"]`)).toBeVisible()
  await shot(page, 'A2-archive-ready')

  // real download, real archive
  const [dl] = await Promise.all([page.waitForEvent('download'), page.locator(`[data-test="company-data-download-${id}"]`).click()])
  const zip = path.join(OUT, 'archive.zip')

  fs.copyFileSync(await dl.path(), zip)

  const list = execFileSync('unzip', ['-Z1', zip]).toString().trim().split('\n')
  const entry = f => execFileSync('unzip', ['-p', zip, f]).toString('utf8')

  for (const f of ['manifest.json', 'company.json', 'members.csv'])
    expect(list, f).toContain(f)
  expect(JSON.parse(entry('manifest.json')).company.id).toBe(REF.company.p59)
  expect(list.filter(f => !f.endsWith('/')).map(entry).join('\n')).not.toMatch(/\$2y\$|remember_token|two_factor_secret/)

  // one request per window : refused with its reason
  await page.locator('[data-test="company-data-request"]').click()
  await page.locator('[data-test="company-data-request-next"]').click()
  await page.locator('[data-test="company-data-request-confirm"]').click()
  await expect(page.locator('[data-test="company-data-request-error"]')).toContainText('minutes')
  await page.keyboard.press('Escape')

  // expiry : the download is refused, the row says so
  fixture('expire', String(id))
  await openData(page)
  await expect(page.locator(`[data-test="company-data-download-${id}"]`)).toHaveCount(0)
  await expect(page.locator('[data-test="company-data-table"] tbody tr').first()).toContainText('Expirée')

  // a second archive, withdrawn from Platform (Extractions tab) ; Platform never downloads
  fixture('age')
  await request(page, OWNER_PASSWORD)
  await expect(page.locator('[data-test="company-data-message"]')).toContainText('enregistrée')

  const second = await newestId(page)
  const ctx = await browser.newContext()
  const op = await ctx.newPage()

  op.setDefaultTimeout(20000)

  const opProblems = watch(op)

  await loginPlatform(op, 'p2b.gestion@platform.test', PASSWORD)
  await op.goto(`/platform/companies/${REF.company.p59}/extractions`, { waitUntil: 'networkidle' })
  await op.locator('[data-test="platform-extracts-table"] tbody tr').first().click()
  await expect(op.locator('[data-test="platform-extracts-detail"]')).toBeVisible()
  await expect(op.locator('[data-test="platform-extracts-detail"]')).not.toContainText('Télécharger')
  await op.screenshot({ path: `${OUT}/B1-platform-detail.jpg`, type: 'jpeg', quality: 60 })
  await op.locator('[data-test="platform-extracts-revoke"]').click()
  await op.locator('[data-test="platform-extracts-confirm"]').click()
  await expect(op.locator('[data-test="platform-extracts-message"]')).toBeVisible()
  expect(opProblems).toEqual([])
  await ctx.close()

  await openData(page)
  await expect(page.locator(`[data-test="company-data-download-${second}"]`)).toHaveCount(0)
  await expect(page.locator('[data-test="company-data-table"] tbody tr').first()).toContainText('Retirée')
  await shot(page, 'A3-withdrawn')
  expect(problems).toEqual([])
})

test('Member : custom archive limited to their rights ; suspended company : owner only', async ({ page, browser }) => {
  test.setTimeout(4 * 60 * 1000)
  page.setDefaultTimeout(20000)
  fixture('age')

  const problems = watch(page, [/^422 \/api\/company\/data-exports\/step-up$/, /^403 \/api\/company\/data-extracts$/]) // 403 : step_up_required, before the identity is confirmed

  await loginCompany(page, MEMBER, PASSWORD)
  await openData(page)
  await page.locator('[data-test="company-data-request"]').click()
  await page.locator('[data-test="company-data-mode-custom"]').click()
  await expect(page.locator('[data-test="company-data-module-core.members"] input')).toBeDisabled() // not opened by their rights
  await page.keyboard.press('Escape')
  await request(page, PASSWORD, ['core.roles'])
  await expect(page.locator('[data-test="company-data-message"]')).toContainText('enregistrée')

  const mine = await newestId(page)

  await page.locator('[data-test="company-data-table"] tbody tr', { has: page.locator(`[data-test="company-data-download-${mine}"]`) }).getByRole('button', { name: /Détails/ }).click()
  await expect(page.locator('[data-test="company-data-detail"]')).toContainText('Personnalisée : Rôles')
  await expect(page.locator('[data-test="company-data-detail"]')).toContainText('Demande d\'un membre')
  await shot(page, 'C1-member-custom')
  expect(problems).toEqual([])

  // suspended : the member may no longer request, the owner still can
  fixture('suspend')
  try {
    await openData(page)
    await expect(page.locator('[data-test="company-data-request"]')).toHaveCount(0)

    const ctx = await browser.newContext()
    const owner = await ctx.newPage()

    owner.setDefaultTimeout(20000)
    await loginCompany(owner, OWNER, OWNER_PASSWORD)
    await owner.goto('/company/data', { waitUntil: 'networkidle' })
    await expect(owner.locator('[data-test="company-data-request"]')).toBeVisible()
    await owner.screenshot({ path: `${OUT}/C2-suspended-owner.jpg`, type: 'jpeg', quality: 60 })
    await ctx.close()
  }
  finally { fixture('activate') }
})

test('Exceptional procedure : one operator prepares, another approves, the recipient alone receives', async ({ browser }) => {
  test.setTimeout(5 * 60 * 1000)
  fixture('age')

  const ctxA = await browser.newContext()
  const a = await ctxA.newPage()

  a.setDefaultTimeout(20000)
  await loginPlatform(a, 'p2b.except1@platform.test', PASSWORD)
  await a.goto(`/platform/companies/${REF.company.p59}/extractions`, { waitUntil: 'networkidle' })
  await a.locator('[data-test="platform-extracts-exceptional"]').click()
  await a.locator('[data-test="platform-extracts-exceptional-recipient"]').click()
  await a.locator('.v-overlay--active .v-list-item', { hasText: RECIPIENT }).click()
  await a.locator('[data-test="platform-extracts-exceptional-justification"] textarea').fill('Recette ADR-982 : propriétaire fictif indisponible, demande écrite de la direction fictive reçue et vérifiée.')
  await a.locator('[data-test="platform-extracts-exceptional-authority"] textarea').fill('Recette : pouvoir du demandeur fictif vérifié sur pièce fictive.')
  await a.locator('[data-test="platform-extracts-exceptional-submit"]').click()
  await expect(a.locator('[data-test="platform-extracts-message"]')).toBeVisible()
  await expect(a.locator('[data-test="platform-extracts-table"] tbody tr').first()).toContainText('En attente')
  await a.locator('[data-test="platform-extracts-table"] tbody tr').first().click()
  await expect(a.locator('[data-test="platform-extracts-detail"]')).toContainText('un autre opérateur doit l')
  await expect(a.locator('[data-test="platform-extracts-approve"]')).toHaveCount(0)
  await a.screenshot({ path: `${OUT}/D1-prepared.jpg`, type: 'jpeg', quality: 60 })
  await ctxA.close()

  const ctxB = await browser.newContext()
  const b = await ctxB.newPage()

  b.setDefaultTimeout(20000)
  await loginPlatform(b, 'p2b.except2@platform.test', PASSWORD)
  await b.goto(`/platform/companies/${REF.company.p59}/extractions`, { waitUntil: 'networkidle' })
  await b.locator('[data-test="platform-extracts-table"] tbody tr').first().click()
  await b.locator('[data-test="platform-extracts-approve"]').click()
  await b.locator('[data-test="platform-extracts-confirm"]').click()
  await expect(b.locator('[data-test="platform-extracts-message"]')).toBeVisible()
  await ctxB.close()

  // the designated recipient : the menu offers the page, the archive is theirs ; the owner supervises, never downloads
  const ctxR = await browser.newContext()
  const r = await ctxR.newPage()

  r.setDefaultTimeout(20000)
  await loginCompany(r, RECIPIENT, RECIPIENT_PASSWORD)
  await r.goto('/company/settings', { waitUntil: 'networkidle' })
  await expect(r.getByText('Données de l\'entreprise').first()).toBeVisible()
  await r.goto('/company/data', { waitUntil: 'networkidle' })

  const id = await newestId(r)

  await expect(r.locator(`[data-test="company-data-download-${id}"]`)).toBeVisible()
  await r.screenshot({ path: `${OUT}/D2-recipient.jpg`, type: 'jpeg', quality: 60 })
  await ctxR.close()

  const ctxO = await browser.newContext()
  const o = await ctxO.newPage()

  o.setDefaultTimeout(20000)
  await loginCompany(o, OWNER, OWNER_PASSWORD)
  await openData(o)
  await expect(o.locator(`[data-test="company-data-download-${id}"]`)).toHaveCount(0)
  await ctxO.close()
})
