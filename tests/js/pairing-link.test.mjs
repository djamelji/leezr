// M-A (2026-12-14) — a device's pairing code never travels where a log can keep it: fragment only, session storage
// across a login, never in a query string. Run : node --test tests/js/
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { PAIR_PATH, codeFromRoute, pairingHref, pairingTarget, rememberPairingCode, safeFrom, takePairingReturn } from '../../resources/js/modules/platform-admin/devices/pairingLink.js'

const store = () => { const m = new Map(); return { setItem: (k, v) => m.set(k, v), getItem: k => m.get(k) ?? null, removeItem: k => m.delete(k), size: () => m.size } }

test('the canonical address carries the code in the fragment only — no path segment, no query', () => {
  assert.deepEqual(pairingTarget('ABCD-EFGH'), { path: PAIR_PATH, query: {}, hash: '#ABCD-EFGH' })
  assert.equal(pairingHref('ABCD-EFGH'), '/platform/live-cockpit/devices/pair#ABCD-EFGH')
  assert.deepEqual(pairingTarget('<script>'), { path: PAIR_PATH, query: {}, hash: '' }, 'an invalid code is dropped, never echoed')
  assert.deepEqual(pairingTarget(undefined), { path: PAIR_PATH, query: {}, hash: '' })
})

test('the page reads the fragment first, then an older path segment; anything malformed reads as no code', () => {
  assert.equal(codeFromRoute({ hash: '#ABCD-EFGH', params: {} }), 'ABCD-EFGH')
  assert.equal(codeFromRoute({ hash: '', params: { code: 'WXYZ-1234' } }), 'WXYZ-1234')
  assert.equal(codeFromRoute({ hash: '#ABCD-EFGH', params: { code: 'WXYZ-1234' } }), 'ABCD-EFGH')
  assert.equal(codeFromRoute({ hash: '#%E0%A4%A', params: {} }), '', 'a broken escape never throws')
  assert.equal(codeFromRoute({ hash: '#' + 'A'.repeat(21), params: {} }), '')
  assert.equal(codeFromRoute({}), '')
})

test('signed out: the code waits in session storage and the login brings the operator back to it, once', () => {
  const s = store()
  rememberPairingCode('ABCD-EFGH', s)
  assert.equal(takePairingReturn(s), '/platform/live-cockpit/devices/pair#ABCD-EFGH')
  assert.equal(takePairingReturn(s), null, 'consumed')
  rememberPairingCode('', s)
  rememberPairingCode('javascript:alert(1)', s)
  assert.equal(s.size(), 0, 'nothing invalid is stored')
  assert.equal(takePairingReturn(s), null)
})

test('a refusal page never records a code as « from »', () => {
  assert.equal(safeFrom({ path: '/platform/live-cockpit/devices/pair/ABCD-EFGH', fullPath: '/platform/live-cockpit/devices/pair/ABCD-EFGH' }), PAIR_PATH)
  assert.equal(safeFrom({ path: PAIR_PATH, fullPath: `${PAIR_PATH}#ABCD-EFGH` }), PAIR_PATH)
  assert.equal(safeFrom({ path: '/platform/companies', fullPath: '/platform/companies?q=x' }), '/platform/companies?q=x')
})
