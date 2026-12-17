// R2.4 LEEZR ONE — Catalogue + Mes modules. RED by design: `core/modules/moduleCatalog.js` does not exist yet.
// Contract: docs/bmad/product-completion/R2-leezr-one/R2.4/FRAMING.md §6. Run : node --test tests/js/
import { test } from 'node:test'
import assert from 'node:assert/strict'

const load = () => import('../../resources/js/core/modules/moduleCatalog.js')

const can = perms => p => perms.includes(p)
const OWNER = can(['modules.manage', 'billing.manage'])

// Rows shaped like `GET /modules` (ModuleCatalogReadModel) + the R2.4 additive fields (domain, list_price).
const row = (key, over = {}) => ({
  key, name: key, domain: 'hr', display_state: 'available', is_active: false, is_included: false, is_subscribed: false,
  purchasable: true, purchase_mode: 'self_serve', pricing_mode: 'flat', list_price: { amount_cents: 1900, currency: 'EUR', interval: 'month' },
  setup_status: null, activation_state: 'inactive', recommended_for_jobdomain: false, ...over,
})

test('availability: included / option / upgrade / quote, from display_state — never from is_entitled', async () => {
  const { availability } = await load()
  assert.equal(availability(row('a', { display_state: 'included', is_included: true })), 'included')
  assert.equal(availability(row('b')), 'option')
  assert.equal(availability(row('c', { display_state: 'locked_plan', upgrade_target_plan: 'business', purchasable: false })), 'upgrade')
  assert.equal(availability(row('d', { display_state: 'contact_sales', list_price: null })), 'quote')
  assert.equal(availability(row('e', { display_state: 'available', is_entitled: true, purchasable: false, list_price: null })), null)
})

test('priceLabel: only the server list_price, formatted in the server currency; never addon_pricing', async () => {
  const { priceLabel } = await load()
  const eur = priceLabel(row('a'), 'fr')
  assert.match(eur, /19,00/)
  assert.match(eur, /€/)
  assert.match(priceLabel(row('a', { list_price: { amount_cents: 1900, currency: 'GBP', interval: 'month' } }), 'en'), /£19\.00/)
  assert.equal(priceLabel(row('b', { list_price: null, addon_pricing: { pricing_model: 'flat', pricing_params: { price_monthly: 9 } } }), 'fr'), null)
})

test('priceLabel: per_seat or non purchasable never shows an amount and is never « 0 » / free', async () => {
  const { priceLabel } = await load()
  assert.equal(priceLabel(row('a', { pricing_mode: 'per_seat', list_price: null }), 'fr'), null)
  assert.equal(priceLabel(row('b', { purchasable: false, list_price: { amount_cents: 0, currency: 'EUR', interval: 'month' } }), 'fr'), null)
})

test('primaryAction: one action per state; non purchasable and upcoming have none', async () => {
  const { primaryAction } = await load()
  assert.deepEqual(primaryAction(row('a'), OWNER), { key: 'activate', disabled: false })
  assert.equal(primaryAction(row('b', { purchasable: false, display_state: 'locked_addon' }), OWNER), null)
  assert.equal(primaryAction(row('b2', { purchasable: false, commercial_status: 'preview' }), OWNER), null)
  // an entitled module (a right already held) is put in service without a sale
  assert.deepEqual(primaryAction(row('b3', { purchasable: false, list_price: null }), OWNER), { key: 'activate', disabled: false })
  assert.equal(primaryAction(row('c', { upcoming: true, list_price: null }), OWNER), null)
  assert.deepEqual(primaryAction(row('d', { is_active: true, activation_state: 'active', display_state: 'active' }), OWNER).key, 'open')
  assert.deepEqual(primaryAction(row('e', { is_active: true, display_state: 'active', setup_status: 'to_configure' }), OWNER).key, 'configure')
  assert.deepEqual(primaryAction(row('f', { display_state: 'locked_plan', purchasable: false, upgrade_target_plan: 'pro' }), OWNER).key, 'upgrade')
})

test('primaryAction: a paid activation needs modules.manage AND billing.manage (D-5)', async () => {
  const { primaryAction } = await load()
  const modulesOnly = primaryAction(row('a'), can(['modules.manage']))
  assert.equal(modulesOnly.key, 'activate')
  assert.equal(modulesOnly.disabled, true)
  assert.equal(modulesOnly.reason, 'billing_permission_required')
  const free = primaryAction(row('b', { display_state: 'included', is_included: true, list_price: null }), can(['modules.manage']))
  assert.deepEqual(free, { key: 'activate', disabled: false })
  const billingOnly = primaryAction(row('c'), can(['billing.manage']))
  assert.equal(billingOnly.disabled, true)
  assert.equal(billingOnly.reason, 'modules_permission_required')
  assert.equal(primaryAction(row('d'), can([])), null)
})

test('domainFacets: counts per closed domain, computed on the same filtered list', async () => {
  const { domainFacets } = await load()
  const rows = [row('a'), row('b'), row('c', { domain: 'logistics' }), row('d', { domain: 'unknown_x' })]
  assert.deepEqual(domainFacets(rows), [{ key: 'hr', count: 2 }, { key: 'logistics', count: 1 }])
})

test('sortModules: price ascending on server price, rows without price last; name; recommended first', async () => {
  const { sortModules } = await load()
  const rows = [
    row('z', { list_price: { amount_cents: 2900, currency: 'EUR', interval: 'month' } }),
    row('seat', { pricing_mode: 'per_seat', list_price: null }),
    row('a', { list_price: { amount_cents: 900, currency: 'EUR', interval: 'month' } }),
    row('m', { recommended_for_jobdomain: true }),
  ]
  assert.deepEqual(sortModules(rows, 'price').map(r => r.key), ['a', 'm', 'z', 'seat'])
  assert.deepEqual(sortModules(rows, 'name').map(r => r.key), ['a', 'm', 'seat', 'z'])
  assert.equal(sortModules(rows, 'recommended')[0].key, 'm')
})

test('paginate: 6 by 6, « n sur total », no « more » at the end', async () => {
  const { paginate } = await load()
  const rows = Array.from({ length: 14 }, (_, i) => row(`m${i}`))
  assert.deepEqual(paginate(rows, 1), { visible: rows.slice(0, 6), shown: 6, total: 14, more: true })
  assert.equal(paginate(rows, 3).more, false)
  assert.equal(paginate(rows, 3).shown, 14)
})

test('mineCounters: the four dimensions sum to the row count (one projection)', async () => {
  const { mineCounters } = await load()
  const rows = [
    row('a', { is_active: true, display_state: 'active', activation_state: 'active' }),
    row('b', { is_active: true, display_state: 'active', setup_status: 'to_configure' }),
    row('c', { display_state: 'market_not_ready' }),
    row('d', { is_subscribed: true }),
  ]
  const c = mineCounters(rows)
  assert.deepEqual(c, { in_service: 1, to_configure: 1, unavailable: 1, not_activated: 1, total: 4 })
  assert.equal(c.in_service + c.to_configure + c.unavailable + c.not_activated, c.total)
})

test('navIndicator: dot only with modules.manage and a module to configure, with accessible text (D-3)', async () => {
  const { navIndicator } = await load()
  const rows = [row('a', { is_active: true, setup_status: 'to_configure' })]
  assert.deepEqual(navIndicator(rows, can(['modules.manage'])), { count: 1, labelKey: 'modules.nav.to_configure' })
  assert.equal(navIndicator(rows, can(['billing.manage'])), null)
  assert.equal(navIndicator([row('b')], can(['modules.manage'])), null)
})

test('recommendation (Q5) : a real, activatable module whose requirements run — never arbitrary', async () => {
  const { recommendation } = await load()
  const base = [row('workforce', { is_active: true, display_state: 'active' }), row('docs', { is_active: true, display_state: 'active' })]
  assert.equal(recommendation([...base, row('lonely')], OWNER), null, 'no trade relevance, no dependency : no banner')
  const r = recommendation([...base, row('contract', { requires: ['workforce', 'docs'] }), row('leave', { requires: ['workforce'] })], OWNER)
  assert.equal(r.module.key, 'contract', 'the strongest real tie')
  assert.deepEqual(r.hub.slice(0, 2).map(m => m.key), ['workforce', 'docs'])
  assert.equal(recommendation([...base, row('blocked', { requires: ['missing'] })], OWNER), null, 'a requirement not in service')
  assert.equal(recommendation([...base, row('x', { requires: ['workforce'] })], can([])), null, 'no right, no banner')
  assert.equal(recommendation([...base, row('t', { recommended_for_jobdomain: true })], OWNER).module.key, 't')
})

test('feeds (Q6) : only the active modules that require this one', async () => {
  const { feeds } = await load()
  const mods = [row('docs'), row('contract', { is_active: true, requires: ['docs'] }), row('sig', { requires: ['docs'] }), row('other', { is_active: true })]
  assert.deepEqual(feeds(mods[0], mods).map(m => m.key), ['contract'])
})
