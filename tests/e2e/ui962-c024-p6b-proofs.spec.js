// ADR-962.25 (C-024 P6-B) — the 7 proofs of real effect asked before any removal of the old screens :
// AM-11 versions, AM-15 suggestions, AM-19 AI status, AE-07 HR alerts, AE-19 activation, AE-21 work terms, AE-31 signatures.
// Clone only. Writes on the disposable person (UI962_G3_PERSON) ; the only seeded values (AI suggestions, a status,
// an establishment left to confirm) are written in the clone database to reach a state the UI must then act on.
import { execFileSync } from 'node:child_process'
import { expect, test } from '@playwright/test'
import { FIXTURE_PASSWORD, apiRequest, loginCompany } from './helpers.js'

const DB = process.env.E2E_DB_DATABASE
const DISPOSABLE = process.env.UI962_G3_PERSON
const SIGNED_EMPLOYEE = process.env.UI962_SIGNED_EMPLOYEE || '1' // has completed signatures on the clone
const tinker = php => execFileSync('php', ['artisan', 'tinker', `--execute=${php}`], { env: { ...process.env, DB_DATABASE: DB }, encoding: 'utf8' }).trim().split('\n').pop()

test.describe.configure({ mode: 'serial' })
test.skip(!DISPOSABLE || !DB, 'needs the clone database and a disposable person')

// the disposable person's pieces left by an earlier run are removed (clone only) : each run starts from no piece
const clearPieces = async page => {
  const list = await apiRequest(page, { path: `/api/company/people/employee-${DISPOSABLE}/documents` })
  const out = []
  for (const d of (list.json?.documents || []).filter(d => d.upload)) out.push((await apiRequest(page, { method: 'DELETE', path: `/api/company/people/employee-${DISPOSABLE}/documents/${d.code}` })).status)

  return out
}

const docOf = code => `\\App\\Core\\Documents\\MemberDocument::where('document_subject_type','employee')->where('document_subject_id',${DISPOSABLE})->where('document_type_id', \\App\\Core\\Documents\\DocumentType::where('code','${code}')->value('id'))`

async function upload(page, code, marker) {
  // the row's main button, or « Remplacer le fichier » in its menu once the piece is waiting for review
  await page.locator(`[data-test="document-upload-${code}"]:visible, [data-test="document-more-${code}"]:visible`).first().waitFor({ timeout: 30000 })
  const direct = page.locator(`[data-test="document-upload-${code}"]:visible`)
  let chooser
  if (await direct.count()) [chooser] = await Promise.all([page.waitForEvent('filechooser'), direct.click()])
  else {
    await page.locator(`[data-test="document-more-${code}"]:visible`).first().click()
    ;[chooser] = await Promise.all([page.waitForEvent('filechooser'), page.locator('.v-overlay--active .v-list-item:has-text("Remplacer le fichier")').first().click()])
  }
  await chooser.setFiles({ name: `${marker}.pdf`, mimeType: 'application/pdf', buffer: Buffer.from(`%PDF-1.4\n${marker}-${Date.now()}\n%%EOF`) })
  await page.waitForTimeout(1200)
  const done = page.waitForResponse(r => r.request().method() === 'POST' && r.url().endsWith(`/documents/${code}`), { timeout: 90000 })
  await page.locator('.v-overlay--active button:has-text("Téléverser")').last().click()

  return (await done).status()
}

async function openViewer(page, code) {
  await page.locator(`[data-test="document-more-${code}"]:visible`).first().click()
  await page.locator('.v-overlay--active .v-list-item:has-text("Aperçu du document")').first().click()
  await page.waitForTimeout(2500)
}

test('AM-11 versions, AM-15 suggestions, AM-19 AI status — documents of the file', async ({ page }) => {
  test.setTimeout(300000)
  await loginCompany(page, 'owner@leezr.test', FIXTURE_PASSWORD)
  await page.goto(`/company/people/employee-${DISPOSABLE}/documents`, { waitUntil: 'load' })
  if ((await clearPieces(page)).length) await page.reload({ waitUntil: 'load' })
  await page.locator('[data-test^="document-upload-"]:visible').first().waitFor({ timeout: 30000 })
  const code = (await page.locator('[data-test="document-upload-id_card"]:visible').count()) ? 'id_card'
    : await page.locator('[data-test^="document-upload-"]:visible').first().evaluate(e => e.dataset.test.replace('document-upload-', ''))
  const seen = { code }

  // AM-11 : two different files → the first one becomes a version, listed and downloadable from the viewer
  seen.upload = [await upload(page, code, 'v1'), await upload(page, code, 'v2')]
  await page.waitForTimeout(2000)
  seen.versions_db = Number(tinker(`echo \\App\\Core\\Documents\\DocumentVersion::where('member_document_id', ${docOf(code)}->value('id'))->count();`))
  await openViewer(page, code)
  seen.history_title = await page.getByText('Historique des versions').count()
  // the archived version is downloaded through the API client (a plain link had no company context : 400)
  const got = page.waitForResponse(r => /\/versions\/\d+\/download/.test(r.url()), { timeout: 20000 })
  await page.locator('[data-test="version-download"]:visible').first().click()
  seen.version_download = (await got).status()
  await page.reload({ waitUntil: 'load' })
  // the row's « Télécharger » too
  await page.locator(`[data-test="document-more-${code}"]:visible`).first().waitFor({ timeout: 30000 })
  await page.locator(`[data-test="document-more-${code}"]:visible`).first().click()
  const main = page.waitForResponse(r => r.url().endsWith(`/documents/${code}/download`), { timeout: 20000 })
  await page.locator(`[data-test="document-download-${code}"]:visible`).click()
  seen.main_download = (await main).status()
  await page.keyboard.press('Escape')

  // AM-15 : a structured suggestion seeded in the clone, applied from the viewer ; the value lands in the HR file
  const street = `${Math.floor(Math.random() * 90) + 10} rue de la Recette, 75011 Paris`
  tinker(`${docOf(code)}->update(['ai_status'=>'completed','ai_suggestions'=>[['field'=>'address','value'=>'${street}','confidence'=>0.93],['field'=>'document_number','value'=>'X123','confidence'=>0.9]]]); echo 1;`)
  await page.reload({ waitUntil: 'load' })
  await page.locator(`[data-test="document-more-${code}"]:visible`).first().waitFor({ timeout: 30000 })
  await openViewer(page, code)
  seen.suggestions_shown = await page.locator('[data-test="viewer-ai-suggestions"]:visible').count()
  const applied = page.waitForResponse(r => r.url().includes('/apply-suggestions'), { timeout: 20000 })
  await page.locator('[data-test="viewer-ai-suggestions"] button:has-text("Tout appliquer")').click()
  const res = await applied
  seen.apply = { status: res.status(), applied: ((await res.json()).applied || []).map(a => a.field) }
  seen.address_written = tinker(`echo json_encode(\\Illuminate\\Support\\Facades\\DB::table('field_values')->where('model_type','employee')->where('model_id',${DISPOSABLE})->where('field_definition_id', \\App\\Core\\Fields\\FieldDefinition::where('code','address')->value('id'))->value('value'));`) === JSON.stringify(JSON.stringify(street))
  await page.keyboard.press('Escape')

  // AM-19 : a failed analysis is shown with « Relancer l'analyse », which really restarts it
  tinker(`${docOf(code)}->update(['ai_status'=>'failed']); echo 1;`)
  await page.reload({ waitUntil: 'load' })
  await page.locator(`[data-test="document-more-${code}"]:visible`).first().waitFor({ timeout: 30000 })
  await openViewer(page, code)
  seen.retry_shown = await page.locator('[data-test="viewer-retry-ai"]:visible').count()
  const retried = page.waitForResponse(r => r.url().includes('/retry-ai'), { timeout: 90000 })
  await page.locator('[data-test="viewer-retry-ai"]:visible').click()
  seen.retry_status = (await retried).status()
  seen.ai_status_after = tinker(`echo ${docOf(code)}->value('ai_status');`)

  seen.cleanup = await clearPieces(page)
  console.log('[p6b proofs documents]', JSON.stringify(seen))
  expect(seen.upload).toEqual([200, 200])
  expect(seen.versions_db).toBeGreaterThan(0)
  expect(seen.history_title).toBeGreaterThan(0)
  expect(seen.version_download).toBe(200)
  expect(seen.main_download).toBe(200)
  expect(seen.suggestions_shown).toBe(1)
  expect(seen.apply).toEqual({ status: 200, applied: ['address'] })
  expect(seen.address_written).toBe(true)
  expect(seen.retry_shown).toBe(1)
  expect(seen.retry_status).toBe(200)
  expect(seen.ai_status_after).not.toBe('failed')
})

test('AE-07 alert, AE-19 activation, AE-21 work terms — contract of the file', async ({ page }) => {
  test.setTimeout(300000)
  await loginCompany(page, 'owner@leezr.test', FIXTURE_PASSWORD)
  const seen = {}
  const contracts = () => tinker(`echo json_encode(\\App\\Core\\Workforce\\EmploymentContract::withoutGlobalScopes()->where('employee_id',${DISPOSABLE})->whereNotIn('status',['cancelled'])->get(['id','status','is_current','establishment_id']));`)
  seen.before = JSON.parse(contracts())

  if (!seen.before.some(c => ['draft', 'active'].includes(c.status))) {
    await page.goto(`/company/people/employee-${DISPOSABLE}?do=add-contract`, { waitUntil: 'load' })
    const draft = page.locator('[data-test="contract-submit-draft"]:visible')
    await draft.waitFor({ timeout: 30000 })
    await draft.click()
    await page.waitForTimeout(3000)
  }

  // AE-07 : the real alert of the overview (a draft to activate) — informative, it has no action in either file
  await page.goto(`/company/people/employee-${DISPOSABLE}`, { waitUntil: 'load' })
  await page.waitForTimeout(3500)
  seen.alert_draft = await page.getByText('Un contrat en brouillon est à activer.').count()

  // AE-19 : activation of the draft from the file
  await page.goto(`/company/people/employee-${DISPOSABLE}/contract`, { waitUntil: 'load' })
  const activate = page.locator('[data-test="contract-activate-current"]:visible, [data-test="contract-activate"]:visible').first()
  if (await activate.count() || await activate.waitFor({ timeout: 20000 }).then(() => true).catch(() => false)) {
    const done = page.waitForResponse(r => r.url().includes('/activate') && r.request().method() === 'POST', { timeout: 30000 })
    await activate.click()
    seen.activate_status = (await done).status()
  }
  seen.after_activation = JSON.parse(contracts())
  await page.goto(`/company/people/employee-${DISPOSABLE}`, { waitUntil: 'load' })
  await page.waitForTimeout(3500)
  seen.alert_after = await page.getByText('Un contrat en brouillon est à activer.').count() + await page.getByText('Aucun contrat actif pour ce collaborateur.').count()

  // AE-21 : an establishment left to confirm (seeded : several establishments, none on the contract) → confirmed from the file
  const active = seen.after_activation.find(c => c.status === 'active')
  if (active) {
    tinker(`\\App\\Core\\Workforce\\EmploymentContract::withoutGlobalScopes()->whereKey(${active.id})->update(['establishment_id'=>null]); echo 1;`)
    await page.goto(`/company/people/employee-${DISPOSABLE}/contract`, { waitUntil: 'load' })
    const confirm = page.locator('[data-test="rc-confirm-establishment"]:visible')
    seen.confirm_shown = await confirm.waitFor({ timeout: 30000 }).then(() => 1).catch(() => 0)
    if (seen.confirm_shown) {
      const done = page.waitForResponse(r => r.url().includes('/confirm-terms'), { timeout: 30000 })
      await confirm.click()
      seen.confirm_status = (await done).status()
      await page.reload({ waitUntil: 'load' })
      await page.waitForTimeout(4000)
      seen.confirm_gone = (await page.locator('[data-test="rc-confirm-establishment"]:visible').count()) === 0
      seen.establishment_after = Number(tinker(`echo \\App\\Core\\Workforce\\EmploymentContract::withoutGlobalScopes()->whereKey(${active.id})->value('establishment_id');`))
    }
  }
  // hygiene (clone only) : the disposable person goes back to « no contract », so the parity recipe (case 7) can run again
  if (active) tinker(`\\App\\Core\\Workforce\\EmploymentContract::withoutGlobalScopes()->whereKey(${active.id})->update(['status'=>'cancelled','is_current'=>false]); echo 1;`)
  console.log('[p6b proofs contract]', JSON.stringify(seen))
  expect(seen.alert_draft).toBeGreaterThan(0)
  expect(seen.activate_status).toBe(200)
  expect(seen.after_activation.some(c => c.status === 'active' && c.is_current)).toBe(true)
  expect(seen.alert_after).toBe(0)
  expect(seen.confirm_status).toBe(200)
  expect(seen.confirm_gone).toBe(true)
  expect(seen.establishment_after).toBeGreaterThan(0)
})

for (const device of ['desktop', 'mobile']) {
  test(`AE-31 signatures listed and signed document downloaded — ${device}`, async ({ page }) => {
    test.setTimeout(150000)
    if (device === 'mobile') await page.setViewportSize({ width: 390, height: 844 })
    await loginCompany(page, 'owner@leezr.test', FIXTURE_PASSWORD)
    await page.goto(`/company/people/employee-${SIGNED_EMPLOYEE}/documents`, { waitUntil: 'load' })
    const chip = page.locator('[data-test="person-doc-filter-signatures"]:visible')
    await chip.waitFor({ timeout: 30000 })
    await chip.click()
    await page.waitForTimeout(2500)
    const btn = page.locator('button[title="Télécharger le document signé"]:visible, [aria-label="Télécharger le document signé"]:visible').first()
    const seen = { rows_signed: await page.getByText(/signé le/).count(), button: await btn.count() }
    if (seen.button) {
      const done = page.waitForResponse(r => /\/signature\/\d+\/download/.test(r.url()), { timeout: 30000 })
      await btn.click()
      const res = await done
      seen.download = { status: res.status(), type: res.headers()['content-type'] }
    }
    console.log(`[p6b proofs signatures ${device}]`, JSON.stringify(seen))
    expect(seen.rows_signed).toBeGreaterThan(0)
    expect(seen.download?.status).toBe(200)
  })
}
