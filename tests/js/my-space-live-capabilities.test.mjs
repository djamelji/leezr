// EMP-FIX-01 (review) — « Mon espace » capabilities follow a module / role / plan change made in ANOTHER session without a
// reload : the Incidents section (and the Planning / Leave sections reading the same store) appears or leaves live.
// Run : node --test tests/js/
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { TOPIC_HANDLERS } from '../../resources/js/core/realtime/topicHandlers.js'
import { refreshTenantScoped, registerTenantScoped } from '../../resources/js/core/runtime/tenantScoped.js'

const src = p => readFileSync(new URL(`../../${p}`, import.meta.url), 'utf8')

test('modules / rbac / plan / jobdomain changes invalidate the personal space', () => {
  for (const topic of ['modules.changed', 'rbac.changed', 'plan.changed', 'jobdomain.changed'])
    assert.ok(TOPIC_HANDLERS[topic].invalidates.includes('me:space'), `${topic} → me:space`)
})

test('the runtime refreshes the personal states on me:space AND on the polling profile (no SSE)', () => {
  const runtime = src('resources/js/core/runtime/runtime.js')
  const inval = runtime.slice(runtime.indexOf('_handleRealtimeInvalidation(keys) {'))
  assert.match(inval, /keys\.includes\('me:space'\)\) \{\s*refreshTenantScoped\(\)/)
  const poll = runtime.slice(runtime.indexOf('_refreshNavAndAuth() {'), runtime.indexOf('_refreshPlatformNav() {'))
  assert.match(poll, /refreshTenantScoped\(\)/)
})

test('refreshTenantScoped calls every refresh, tolerates entries without one and a throwing one', () => {
  const calls = []
  registerTenantScoped('t-a', { reset() {}, refresh: () => calls.push('a') })
  registerTenantScoped('t-b', { reset() {} })
  registerTenantScoped('t-c', { reset() {}, refresh: () => { throw new Error('x') } })
  registerTenantScoped('t-d', { reset() {}, refresh: () => calls.push('d') })
  refreshTenantScoped()
  assert.deepEqual(calls, ['a', 'd'])
})

test('the personal space store refreshes only what it holds, silently, keeping the last answer on failure', () => {
  const store = src('resources/js/modules/company/me/personal-space.store.js')
  const fn = store.slice(store.indexOf('function refresh()'), store.indexOf('function reset()'))
  assert.match(fn, /if \(!data\.value \|\| pending/)
  assert.match(fn, /_silent403: true/)
  assert.match(fn, /\.catch\(\(\) => data\.value\)/)
  assert.match(store, /registerTenantScoped\('personal-space', \{ reset, reload: \(\) => load\(true\), refresh \}\)/)
})
