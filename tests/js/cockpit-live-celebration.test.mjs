// ADR-967.10 (LC-2/LC-3) — a celebration is only for what just happened, received in steady state : a fact recovered
// by a resynchronisation (screen visible again, network back, from an offline state, a backlog) is listed, never
// celebrated, however recent ; no duplicate, no replay of an already celebrated fact.
import { test } from 'node:test'
import assert from 'node:assert/strict'

const store = new Map()
globalThis.localStorage = { getItem: k => store.get(k) ?? null, setItem: (k, v) => store.set(k, String(v)) }
globalThis.document = { visibilityState: 'visible', addEventListener() {}, removeEventListener() {}, createElement: () => ({}) }

const { useCockpitLive } = await import('../../resources/js/modules/platform-admin/live-cockpit/useCockpitLive.js')

let seq = 0
const fact = (over = {}) => ({ id: `e${++seq}`, seq, type: 'payment.succeeded', priority: 'celebration', occurred_at: new Date().toISOString(), payload: {}, ...over })

function screen() {
  const pages = []
  const received = []
  let failing = false

  const live = useCockpitLive({
    storageKey: `k${Math.random()}`,
    feed: async () => {
      if (failing)
        throw new Error('network')
      const p = pages.shift() || { events: [], has_more: false }

      return { status: 200, data: { cursor: 'c', transport: 'polling', poll_interval_ms: 600000, ...p } }
    },
    authorize: async () => null,
    onFacts: (list, meta) => received.push(...list.map(e => ({ ...e, replayed: meta.replayed }))),
    onMetricsChanged() {},
  })

  return { live, pages, received, fail: v => { failing = v } }
}

test('a fact received in steady state and just happened is celebrated, once', async () => {
  const s = screen()
  await s.live.start()
  const f = fact()
  s.pages.push({ events: [f] })
  await s.live.pull()
  s.pages.push({ events: [f] }) // the same fact again (reconciliation) : not a new fact
  await s.live.pull()
  assert.equal(s.received.length, 1)
  assert.equal(s.received[0].celebrate, true)
  s.live.stop()
})

test('a fact recovered when the screen becomes visible / the network is back is never celebrated, even if recent', async () => {
  const s = screen()
  await s.live.start()
  s.pages.push({ events: [fact()] })
  await s.live.pull(true)
  assert.equal(s.received[0].celebrate, false)
  assert.equal(s.received[0].replayed, true)
  s.live.stop()
})

test('a fact read right after an offline state is a catch-up : not celebrated', async () => {
  const s = screen()
  await s.live.start()
  s.fail(true)
  await s.live.pull()
  assert.equal(s.live.state.status, 'offline')
  s.fail(false)
  s.pages.push({ events: [fact()] })
  await s.live.pull()
  assert.equal(s.received[0].celebrate, false)
  s.live.stop()
})

test('a backlog over several pages is a catch-up : nothing celebrated', async () => {
  const s = screen()
  await s.live.start()
  s.pages.push({ events: [fact()], has_more: true }, { events: [fact()] })
  await s.live.pull()
  assert.equal(s.received.length, 2)
  assert.ok(s.received.every(e => e.celebrate === false))
  s.live.stop()
})

test('an old fact is never celebrated, and only celebration facts are', async () => {
  const s = screen()
  await s.live.start()
  s.pages.push({ events: [fact({ occurred_at: new Date(Date.now() - 60000).toISOString() }), fact({ priority: 'info', type: 'invoice.issued' })] })
  await s.live.pull()
  assert.ok(s.received.every(e => e.celebrate === false))
  s.live.stop()
})

test('in polling a fact read one interval late is still celebrated, but the grace is bounded', async () => {
  const s = screen()
  await s.live.start()
  s.pages.push({ events: [fact({ occurred_at: new Date(Date.now() - 25000).toISOString() }), fact({ occurred_at: new Date(Date.now() - 50000).toISOString() })] })
  await s.live.pull()
  assert.deepEqual(s.received.map(e => e.celebrate), [true, false])
  s.live.stop()
})
