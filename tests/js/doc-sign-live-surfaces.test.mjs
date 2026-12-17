// DOC-SIGN-01 — a signature request cancelled (or signed, expired…) elsewhere must refresh every OPEN screen that shows it :
// each surface subscribes to the `signature.*` live events emitted by the server (WorkforceLive::signatureChanged).
// Run : node --test tests/js/
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'

const read = p => readFileSync(new URL(`../../resources/js/${p}`, import.meta.url), 'utf8')

const SURFACES = {
  'employee record — documents': 'pages/company/workforce/employees/_EmployeeDocumentsSection.vue',
  'employee record — signatures': 'pages/company/workforce/employees/_EmployeeSignaturesSection.vue',
  'documents registry (generated)': 'pages/company/workforce/documents/_HrDocumentsView.vue',
  'documents — signatures view': 'pages/company/workforce/signature/_SignaturesView.vue',
  'signature drawer': 'pages/company/workforce/signature/_SignatureDetailDrawer.vue',
  'employee space — my signatures': 'views/pages/my-space/MySignatures.vue',
  'home — priorities (pending signatures)': 'components/dashboard/HomePrioritiesSection.vue',
  'documents — to handle': 'pages/company/documents/_DocumentsTodo.vue',
}

for (const [label, path] of Object.entries(SURFACES)) {
  test(`${label} refreshes on signature.* live events`, () => {
    const src = read(path)
    assert.match(src, /import \{ useLiveRefresh \} from '@\/core\/live\/useLiveRefresh'/)
    assert.match(src, /useLiveRefresh\(\[[^\]]*'signature\.'[^\]]*\]/, `${path} must listen to 'signature.'`)
  })
}

test('the personal space store (home counter, « Mes documents » badge) refreshes on signature.* once loaded', () => {
  const src = read('modules/company/me/personal-space.store.js')
  assert.match(src, /live\.on\('signature\.', refreshSoon\)/)
  assert.match(src, /if \(!data\.value\) return/)
})

test('the live client routes signature.cancelled to a "signature." subscriber', async () => {
  const client = read('core/live/liveClient.js')
  // same prefix rule as emit() : exact, « prefix. », or startsWith(prefix)
  assert.match(client, /evt\.type\.startsWith\(prefix\)/)
  assert.ok('signature.cancelled'.startsWith('signature.'))
})

test('the drawer never announces a provider cancellation it did not get : the notice is the server state', () => {
  const src = read('pages/company/workforce/signature/_SignatureDetailDrawer.vue')
  assert.match(src, /providerNotice = computed\(\(\) => \(\['pending', 'failed', 'confirmed'\]\.includes\(req\.value\?\.provider_cancellation\)/)
  assert.match(src, /providerNotice === 'confirmed' \? 'success'/)
  for (const lang of ['fr', 'en']) {
    const pc = JSON.parse(read(`plugins/i18n/locales/${lang}.json`)).signature.providerCancellation
    for (const k of ['pending', 'failed', 'confirmed', 'retry']) assert.ok(pc[k], `${lang}: signature.providerCancellation.${k}`)
  }
})
