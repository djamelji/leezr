// R2.5 LEEZR ONE — Parcours d'inscription. RED by design: `core/registration/registrationFlow.js` does not exist yet.
// Contract: docs/bmad/product-completion/R2-leezr-one/R2.5/FRAMING.md §6. Run : node --test tests/js/
import { test } from 'node:test'
import assert from 'node:assert/strict'

const load = () => import('../../resources/js/core/registration/registrationFlow.js')

// Shapes of `POST /register/lookup` and `POST /register/preview` (RegistrationPreview).
const lookup = (over = {}) => ({
  registry: 'found', identity: { siret: '00000000000000', name: 'Société Fictive', city: 'Ville' }, activity_code: '49.41A',
  candidates: [{ id: 16, name: 'Transports routiers', idcc: '0016' }], suggested: 16, needs_choice: false, establishments: [], ...over,
})
const preview = (over = {}) => ({
  convention: { id: 16, name: 'Transports routiers', idcc: '0016' }, scope: { selected: null, required: false, options: [] },
  functions: [{ title: 'Conducteur', coefficient: '150M' }], leave_types: [{ label: 'Congés payés', days: 25 }],
  work: { weekly_hours_max: { value: 48, from: 'convention', flagged: true, verified: false } }, contracts: ['CDI'], to_verify: 1, ...over,
})

test('flowSteps: 4 base steps; convention inserted only when a choice is needed; scope only when required', async () => {
  const { flowSteps } = await load()
  assert.deepEqual(flowSteps({ lookup: lookup(), scopeProbe: null }), ['company', 'prepared', 'account', 'summary'])
  assert.deepEqual(flowSteps({ lookup: lookup({ needs_choice: true, suggested: null }), scopeProbe: null }), ['company', 'convention', 'prepared', 'account', 'summary'])
  const probe = { scope: { required: true, options: [{ slug: 'a', label: 'A' }] } }
  assert.deepEqual(flowSteps({ lookup: lookup(), scopeProbe: probe, conventionId: 16 }), ['company', 'scope', 'prepared', 'account', 'summary'])
  assert.deepEqual(flowSteps({ lookup: null, scopeProbe: null }), ['company', 'prepared', 'account', 'summary'])
})

test('stepLabel: « Étape n sur N » follows the dynamic count', async () => {
  const { stepLabel } = await load()
  const t = (k, p) => `${k}:${p.n}/${p.total}`
  assert.equal(stepLabel(t, 1, ['company', 'convention', 'prepared', 'account', 'summary']), 'register.dossier.stepOf:2/5')
})

test('railFacts: the JobDomain is the user choice, never replaced by the lookup; convention status found/to_choose/confirmed', async () => {
  const { railFacts } = await load()
  const base = { jobdomain: 'logistique', lookup: lookup(), conventionConfirmed: false }
  const f = railFacts({ ...base, lookup: lookup({ jobdomain_hint: 'restauration' }) })
  assert.equal(f.jobdomain.value, 'logistique')
  assert.equal(f.jobdomain.origin, 'user')
  assert.equal(f.siret.status, 'found')
  assert.equal(f.convention.status, 'to_confirm')
  assert.equal(railFacts({ ...base, lookup: lookup({ needs_choice: true, suggested: null, candidates: [{ id: 1 }, { id: 2 }] }) }).convention.status, 'to_choose')
  assert.equal(railFacts({ ...base, conventionConfirmed: true }).convention.status, 'confirmed')
  assert.equal(railFacts({ ...base, lookup: lookup({ registry: 'unavailable', identity: null }) }).siret.status, 'unavailable')
})

test('conventionOptions: nothing preselected, « none » option last, best-match tag only from declared establishments', async () => {
  const { conventionOptions } = await load()
  const opts = conventionOptions(lookup({ needs_choice: true, suggested: null, candidates: [{ id: 16, name: 'A' }, { id: 573, name: 'B' }], establishments: ['A'] }))
  assert.equal(opts.at(-1).value, 'none')
  assert.equal(opts.filter(o => o.checked).length, 0)
  assert.deepEqual(opts.filter(o => o.bestMatch).map(o => o.value), ['16'])
})

test('preparedRows: 4 rows from the preview arrays; « à vérifier » count = preview.to_verify; no invented total', async () => {
  const { preparedRows } = await load()
  const r = preparedRows(preview())
  assert.deepEqual(r.rows.map(x => x.key), ['functions', 'leave_types', 'work', 'contracts'])
  assert.equal(r.rows.find(x => x.key === 'work').status, 'to_verify')
  assert.equal(r.rows.find(x => x.key === 'functions').status, 'ready')
  assert.equal(r.toVerify, 1)
  assert.equal(preparedRows(preview({ functions: [], leave_types: [], contracts: [], work: {}, to_verify: 0 })).rows.length, 0)
})

test('amountLabel: server amount in server currency via Intl; null / missing never shown as 0 or free', async () => {
  const { amountLabel } = await load()
  assert.match(amountLabel({ amount_cents: 7900, currency: 'EUR' }, 'fr'), /79,00\s?€/)
  assert.match(amountLabel({ amount_cents: 7900, currency: 'GBP' }, 'en'), /£79\.00/)
  assert.equal(amountLabel(null, 'fr'), null)
  assert.equal(amountLabel({ amount_cents: null, currency: 'EUR' }, 'fr'), null)
})

test('passwordChecks: mirrors PasswordPolicy (8, mixed case, digit, symbol); leak check never green client-side', async () => {
  const { passwordChecks } = await load()
  const weak = passwordChecks('abc')
  assert.deepEqual(Object.keys(weak).sort(), ['digit', 'leak', 'length', 'mixedCase', 'symbol'])
  assert.equal(weak.length, false)
  const strong = passwordChecks('Abcdef1!')
  assert.equal(strong.length && strong.mixedCase && strong.digit && strong.symbol, true)
  assert.equal(strong.leak, 'server')
})

test('previewFailureMode (Q7 final): blocking when a convention is at stake, informative otherwise, null when nothing failed', async () => {
  const { previewFailureMode } = await load()
  assert.equal(previewFailureMode({ failed: false, conventionId: 16 }), null)
  assert.equal(previewFailureMode({ failed: true, conventionId: 16 }), 'blocking')
  assert.equal(previewFailureMode({ failed: true, conventionId: null }), 'informative')
})
