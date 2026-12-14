// Owner (DEV TV) : the device preview must compose like the screen — its layout order first, then the registry
// order, its hidden indicators removed (LiveCockpitDisplayLayout::displayed).
import test from 'node:test'
import assert from 'node:assert/strict'
import { arrange } from '../../resources/js/modules/platform-admin/live-cockpit/device-arrange.js'

const m = keys => keys.map(key => ({ key }))

test('no layout : the registry order the server returned, not ordered', () => {
  const r = arrange(m(['companies.active', 'companies.new_7d', 'billing.receivables']), { order: [], hidden: [] })
  assert.deepEqual(r.metrics.map(x => x.key), ['companies.active', 'companies.new_7d', 'billing.receivables'])
  assert.equal(r.ordered, false)
})

test('the screen layout first, the rest after, hidden ones removed', () => {
  const r = arrange(m(['companies.active', 'companies.new_7d', 'billing.receivables', 'billing.mrr_history']), { order: ['billing.receivables'], hidden: ['companies.new_7d'] })
  assert.deepEqual(r.metrics.map(x => x.key), ['billing.receivables', 'companies.active', 'billing.mrr_history'])
  assert.equal(r.ordered, true)
})
