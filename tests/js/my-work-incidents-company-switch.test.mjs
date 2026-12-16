// EMP-FIX-01 (round 4, L4) — « Mes incidents » keeps its lists in the component : a company switch made in another tab
// (broadcast, no reload) must never leave company A's list under company B. The component's own code (read from the SFC
// and run against stubs) clears on a company change, reloads for the new company, and drops an answer that arrives for
// the company left. The page is also remounted by the layout gate during the reboot (checked on the shell sources).
// Run : node --test tests/js/
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'

const src = p => readFileSync(new URL(`../../${p}`, import.meta.url), 'utf8')
const between = (s, a, b) => s.slice(s.indexOf(a), b ? s.indexOf(b, s.indexOf(a)) : undefined)

const SFC = src('resources/js/pages/company/workforce/_MyWorkIncidents.vue')

/** Runs the component's switch logic (verbatim from the SFC) with stubbed Vue / store / API. */
function mount() {
  const block = between(SFC, 'const auth = useAuthStore()', '\nconst mine =')

  assert.ok(block.includes('function clear()') && block.includes('async function load()') && block.includes('watch('), 'logic found')

  const ref = v => ({ value: v })
  const state = { incidents: ref([]), facts: ref([]), convocations: ref([]), sanctions: ref([]), readOnly: ref(false), failed: ref(false), loaded: ref(false), open: ref(false), current: ref(null) }
  const auth = { currentCompanyId: '1' }
  const pending = []
  const $api = url => new Promise((resolve, reject) => pending.push({ url, company: auth.currentCompanyId, resolve, reject }))
  let mounted = null
  let watcher = null
  const onMounted = fn => { mounted = fn }
  const watch = (getter, cb) => { watcher = { getter, cb, last: getter() } }
  const names = Object.keys(state)

  // eslint-disable-next-line no-new-func
  new Function('useAuthStore', '$api', 'onMounted', 'watch', ...names, block)(() => auth, $api, onMounted, watch, ...names.map(n => state[n]))

  const switchTo = id => {
    auth.currentCompanyId = id

    const now = watcher.getter()
    const before = watcher.last

    watcher.last = now
    watcher.cb(now, before)
  }

  const tick = () => new Promise(resolve => setTimeout(resolve, 0))

  return { state, auth, pending, mount: () => mounted(), switchTo, tick }
}

const answer = name => ({ incidents: [{ id: 1, title: name }], facts: [], convocations: [], sanctions: [], read_only: false }) // eslint-disable-line camelcase -- the server field

test('a switch clears company A at once and shows company B once loaded', async () => {
  const c = mount()

  c.mount()
  c.pending.shift().resolve(answer('A'))
  await c.tick()
  assert.deepEqual(c.state.incidents.value.map(i => i.title), ['A'])
  assert.equal(c.state.loaded.value, true)

  c.state.open.value = true // a drawer open on one of A's incidents
  c.switchTo('2')
  assert.deepEqual(c.state.incidents.value, [], 'A cleared before anything comes back')
  assert.equal(c.state.loaded.value, false)
  assert.equal(c.state.open.value, false, 'no drawer left open on an A item')
  assert.equal(c.pending.length, 1, 'reloaded for the new company')
  assert.equal(c.pending[0].company, '2')
  c.pending.shift().resolve(answer('B'))
  await c.tick()
  assert.deepEqual(c.state.incidents.value.map(i => i.title), ['B'])
})

test('an answer for the company left (arriving after the switch) is dropped, success or failure', async () => {
  const c = mount()

  c.mount()

  const forA = c.pending.shift()

  c.switchTo('2')

  const forB = c.pending.shift()

  forA.resolve(answer('A'))
  await c.tick()
  assert.deepEqual(c.state.incidents.value, [], 'late A answer not shown under B')
  assert.equal(c.state.loaded.value, false)
  forB.resolve(answer('B'))
  await c.tick()
  assert.deepEqual(c.state.incidents.value.map(i => i.title), ['B'])

  c.switchTo('3')

  const forC = c.pending.shift()

  c.switchTo('2')

  const forB2 = c.pending.shift()

  forC.reject(new Error('403'))
  await c.tick()
  assert.equal(c.state.failed.value, false, 'a late failure for the company left does not show the error state')
  forB2.resolve(answer('B2'))
  await c.tick()
  assert.deepEqual(c.state.incidents.value.map(i => i.title), ['B2'])
})

test('no company (logged out) : cleared, nothing requested', () => {
  const c = mount()

  c.mount()
  c.pending.shift()
  c.switchTo(null)
  assert.equal(c.pending.length, 0)
  assert.deepEqual(c.state.incidents.value, [])
})

test('shell : a broadcast switch reboots with force, and the layout gate unmounts the page while booting', () => {
  const runtime = src('resources/js/core/runtime/runtime.js')
  const sw = between(runtime, 'async switchCompany(companyId) {', 'whenAuthResolved() {')

  assert.ok(sw.indexOf('resetTenantScoped()') < sw.indexOf("bootMachine.prepareBoot('company', true)"))
  assert.match(between(runtime, "case 'company-switch':", "case 'cache-invalidate':"), /this\.switchCompany\(payload\.companyId\)/)
  assert.match(between(src('resources/js/core/runtime/bootMachine.js'), 'prepareBoot(scope, force = false) {', 'commit() {'), /_state\.value = BootState\.BOOTING/)
  assert.match(src('resources/js/layouts/components/AppShellGate.vue'), /<div v-if="bootMachine\.isReady\.value">\s*<slot \/>/)
  assert.match(between(src('resources/js/layouts/default.vue'), '<AppShellGate>', '</AppShellGate>'), /<RouterView/)
})
