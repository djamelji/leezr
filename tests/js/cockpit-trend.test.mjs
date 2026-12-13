// Mission 2 — immersive Command Center : trend curve and celebration queue (real data only, bounded, no duplicate).
import test from 'node:test'
import assert from 'node:assert/strict'
import { areaPath, drawable, lastVariation, scaleMetric, scalePoints, smoothPath } from '../../resources/js/modules/platform-admin/live-cockpit/cockpitTrend.js'
import { createCelebrationQueue } from '../../resources/js/modules/platform-admin/live-cockpit/celebrationQueue.js'

test('a variation only from a real, consistent comparison', () => {
  assert.equal(lastVariation([100, 125]), 25)
  assert.equal(lastVariation([0, 0, 10800]), null) // 0 → x : no meaningful percentage
  assert.equal(lastVariation([500]), null)
  assert.equal(Math.round(lastVariation([200, 150])), -25)
})

test('the curve goes through every real point and never overshoots', () => {
  const values = [0, 0, 50, 50, 100]
  const pts = scalePoints(values, 1000, 400)
  assert.equal(pts.length, values.length) // monthly stays monthly : no invented point
  const d = smoothPath(pts)
  for (const [x, y] of pts)
    assert.ok(d.includes(`${Math.round(x * 100) / 100},${Math.round(y * 100) / 100}`))
  const ys = [...d.matchAll(/[ ,](-?\d+(?:\.\d+)?)(?= |$)/g)].map(m => Number(m[1]))
  assert.ok(Math.min(...ys) >= Math.min(...pts.map(p => p[1])) - 0.01) // flat parts stay flat (monotone)
  assert.match(areaPath(pts, 400), /Z$/)
})

test('only single-currency series of two points or more are drawn', () => {
  assert.equal(drawable({ unit: 'series', value: { series: [1, 2], currency: 'EUR' } }), true)
  assert.equal(drawable({ unit: 'series', value: { series: [1] } }), false)
  assert.equal(drawable({ unit: 'money', value: 3 }), false)
})

test('celebrations : no duplicate, bursts grouped, currencies never mixed, bounded', () => {
  const q = createCelebrationQueue(2)
  assert.equal(q.push({ id: 'a', type: 'company.created' }), true)
  assert.equal(q.push({ id: 'a', type: 'company.created' }), false)
  q.push({ id: 'b', type: 'company.created' })
  q.push({ id: 'p1', type: 'payment.succeeded', payload: { amount_cents: 1000, currency: 'EUR' } })
  q.push({ id: 'p2', type: 'payment.succeeded', payload: { amount_cents: 2490, currency: 'EUR' } })
  q.push({ id: 'p3', type: 'payment.succeeded', payload: { amount_cents: 500, currency: 'USD' } }) // own scene ; the oldest waiting is dropped
  assert.equal(q.size, 2)
  const eur = q.next()
  assert.deepEqual([eur.type, eur.count, eur.amount], ['payment.succeeded', 2, { cents: 3490, currency: 'EUR' }])
  assert.deepEqual(q.next().amount, { cents: 500, currency: 'USD' })
  assert.equal(q.next(), null)
})

test('the entry count-up settles exactly on the real value, each currency on its own', () => {
  const m = { key: 'billing.collected_month', unit: 'money', value: null, by_currency: { EUR: 3480, USD: 999 } }
  assert.equal(scaleMetric(m, 1), m) // the real object, untouched
  assert.deepEqual(scaleMetric(m, 0.5).by_currency, { EUR: 1740, USD: 500 })
  assert.deepEqual(scaleMetric(m, 0).by_currency, { EUR: 0, USD: 0 })
  assert.equal(scaleMetric({ value: 7 }, 0.5).value, 4) // a count stays an integer
  assert.equal(scaleMetric({ value: 2.5 }, 0.5).value, 1.25)
  assert.equal(scaleMetric({ value: null }, 0.3).value, null) // nothing invented
})

test('a burst of celebrations : grouped, bounded, never a duplicate, never two currencies summed', () => {
  const q = createCelebrationQueue(2)
  const pay = (id, cents, currency = 'EUR') => ({ id, type: 'payment.succeeded', payload: { amount_cents: cents, currency } })
  assert.equal(q.push(pay('a', 1000)), true)
  assert.equal(q.push(pay('a', 1000)), false) // same fact twice (socket + feed) : once
  q.push(pay('b', 500))
  q.push(pay('c', 700, 'USD'))
  assert.equal(q.size, 2)
  const eur = q.next()
  assert.deepEqual([eur.count, eur.amount], [2, { cents: 1500, currency: 'EUR' }])
  assert.deepEqual(q.next().amount, { cents: 700, currency: 'USD' })
  assert.equal(q.next(), null)
  for (const id of ['d', 'e', 'f'])
    q.push({ id, type: `t.${id}` })
  assert.equal(q.size, 2) // bounded : the oldest waiting scene is dropped
  assert.equal(q.next().type, 't.e')
})

test('a zero is a value : a series with one positive month and an all-zero series are both scenes ; unavailable is not', async () => {
  const { exploitable, firstPositive } = await import('../../resources/js/modules/platform-admin/live-cockpit/cockpitTrend.js')
  const series = s => ({ unit: 'series', value: { labels: s.map((_, i) => `2026-${String(i + 1).padStart(2, '0')}`), series: s, currency: 'EUR' } })
  assert.equal(firstPositive([0, 0, 0, 10800]), 3)
  assert.equal(exploitable(series([0, 0, 0, 10800])), true)
  assert.equal(exploitable(series([0, 0, 0, 0])), true) // a company without revenue : its curve at zero
  assert.equal(firstPositive([0, 0, 0, 0]), -1) // … and no « first positive value » said
  assert.equal(exploitable({ unit: 'series', value: { labels: ['a', 'b'], series: [0, null] } }), false) // a gap is not a zero
  assert.equal(exploitable({ unit: 'series', value: null }), false) // unavailable ≠ zero
})

test('a permission withdrawn : the waiting scenes it concerns are purged, the others stay', () => {
  const q = createCelebrationQueue()
  q.push({ id: 'p1', type: 'payment.succeeded', metrics: ['billing.collected_month'], payload: { amount_cents: 2000, currency: 'EUR' } })
  q.push({ id: 'c1', type: 'company.created', metrics: ['companies.active'] })
  q.push({ id: 'p2', type: 'payment.succeeded', metrics: ['billing.collected_month'], payload: { amount_cents: 500, currency: 'EUR' } })
  const shown = new Set(['companies.active'])
  assert.equal(q.retain(s => s.metrics.some(k => shown.has(k))), 1) // the grouped payment scene (2 facts) goes
  assert.equal(q.size, 1)
  assert.equal(q.next().type, 'company.created')
  assert.equal(q.next(), null)
})

test('celebration details (opt-in) : a single fact carries them, a grouped scene names nobody, forgetDetails strips them', () => {
  const q = createCelebrationQueue()

  q.push({ id: 'c1', type: 'company.created', metrics: ['companies.total'], details: { company: 'Nova Services', plan: 'Business' } })
  q.push({ id: 'p1', type: 'payment.succeeded', metrics: ['billing.collected_month'], payload: { amount_cents: 4900, currency: 'EUR' }, details: { plan: 'Business', interval: 'monthly' } })
  q.push({ id: 'p2', type: 'payment.succeeded', metrics: ['billing.collected_month'], payload: { amount_cents: 100, currency: 'EUR' }, details: { plan: 'Pro' } })
  assert.equal(q.forgetDetails(), 1) // the client scene ; the grouped payments already named nobody

  const client = q.next()
  const payments = q.next()

  assert.equal(client.details, undefined)
  assert.equal(payments.count, 2)
  assert.equal(payments.details, undefined)

  const q2 = createCelebrationQueue()

  q2.push({ id: 'c2', type: 'company.created', details: { company: 'Nova Services' } })
  assert.deepEqual(q2.next().details, { company: 'Nova Services' })
})

test('multi-currency (option A) : one figure and one graph per currency, never summed, the profile selection kept', async () => {
  const { splitCurrencies } = await import('../../resources/js/modules/platform-admin/live-cockpit/cockpitTrend.js')
  const mrr = { key: 'billing.mrr', unit: 'money', by_currency: { EUR: 875000, USD: 120000 }, value: null }
  const one = { key: 'billing.arr', unit: 'money', by_currency: { EUR: 100 }, value: null }
  const count = { key: 'companies.active', unit: 'count', value: 12 }
  const daily = { key: 'billing.collected_daily_30d', unit: 'series', value: { labels: ['a', 'b'], partial_last: true, by_currency: { EUR: { series: [1, 2], currency: 'EUR', total: 3 }, USD: { series: [5, 0], currency: 'USD', total: 5 } } } }

  const all = splitCurrencies([mrr, one, count, daily])

  assert.deepEqual(all.map(m => m.key), ['billing.mrr@EUR', 'billing.mrr@USD', 'billing.arr', 'companies.active', 'billing.collected_daily_30d@EUR', 'billing.collected_daily_30d@USD'])
  assert.deepEqual(all[1].by_currency, { USD: 120000 }) // its own amount only
  assert.equal(all[1].baseKey, 'billing.mrr')
  assert.equal(all[1].currency, 'USD')
  assert.equal(all[2], one) // one currency : untouched
  assert.deepEqual(all[5].value, { labels: ['a', 'b'], partial_last: true, series: [5, 0], currency: 'USD', total: 5 }) // its own series
  assert.equal(all[5].value.by_currency, undefined)

  // the profile's selection : only those currencies (a figure in another currency is not shown at all)
  const usd = splitCurrencies([mrr, one, count, daily], ['USD'])

  assert.deepEqual(usd.map(m => m.key), ['billing.mrr@USD', 'companies.active', 'billing.collected_daily_30d@USD'])
})
