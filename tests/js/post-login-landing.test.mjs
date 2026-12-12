// ADR-966.26 — after signing in, a person lands where they may work, never on a refusal page.
// Run : node --test tests/js/
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { HOME, markRestored, refusalFor, takeRestored } from '../../resources/js/utils/postLoginLanding.js'

const store = () => { const m = new Map(); return { setItem: (k, v) => m.set(k, v), getItem: k => m.get(k) ?? null, removeItem: k => m.delete(k) } }
const denied = { name: 'company403' }

test('a restored destination refused to the person now signed in → the home, whatever the guard', () => {
  assert.deepEqual(refusalFor('/company/billing/closure', denied, '/company/billing/closure'), { path: HOME })
  assert.deepEqual(refusalFor('/company/x', { name: 'company-module-unavailable', query: { module: 'm' } }, '/company/x'), { path: HOME })
  assert.deepEqual(refusalFor('/company/x', { name: 'company403', query: { reason: 'pending' } }, '/company/x'), { path: HOME })
})

test('ordinary navigation to a forbidden page keeps its explicit refusal', () => {
  assert.deepEqual(refusalFor('/company/billing/closure', denied, null), denied)
  assert.deepEqual(refusalFor('/company/billing/closure', denied, '/company/other'), denied, 'another restored path')
})

test('never a loop : a refused home is never redirected to itself', () => {
  assert.deepEqual(refusalFor(HOME, denied, HOME), denied)
})

test('the restored path applies once (consumed by the first guarded navigation)', () => {
  const s = store()
  markRestored('/company/members', s)
  assert.equal(takeRestored(s), '/company/members')
  assert.equal(takeRestored(s), null)
})

test('storage unavailable : nothing breaks, the refusal page stays the fallback', () => {
  const broken = { setItem: () => { throw new Error('quota') }, getItem: () => { throw new Error('denied') }, removeItem: () => {} }
  markRestored('/x', broken)
  assert.equal(takeRestored(broken), null)
})
