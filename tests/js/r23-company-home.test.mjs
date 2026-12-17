// R2.3 LEEZR ONE — Company home (cockpit). RED by design: `core/home/companyHome.js` does not exist yet.
// Contract: docs/bmad/product-completion/R2-leezr-one/R2.3/FRAMING.md §6. Run : node --test tests/js/
import { test } from 'node:test'
import assert from 'node:assert/strict'

const load = () => import('../../resources/js/core/home/companyHome.js')

const all = { workforce: true, logistics_shipments: true, workforce_planning: true }
const can = perms => p => perms.includes(p)

test('dayCells: up to 4 cells, decided without network from modules + permissions', async () => {
  const { dayCells } = await load()
  const owner = dayCells({ modules: all, can: can(['workforce.view', 'shipments.view', 'workforce.planning_view']), coverageScoped: true })
  assert.deepEqual(owner.map(c => c.key), ['active', 'shipments', 'todo', 'coverage'])
})

test('dayCells: a disabled module or a missing permission removes the cell (never a 0)', async () => {
  const { dayCells } = await load()
  const cells = dayCells({ modules: { workforce: true }, can: can(['workforce.view']), coverageScoped: true })
  assert.deepEqual(cells.map(c => c.key), ['active', 'todo'])
})

test('dayCells: a plain member gets no cell, so no day band', async () => {
  const { dayCells } = await load()
  assert.deepEqual(dayCells({ modules: all, can: can([]), coverageScoped: true }), [])
})

test('dayCells: coverage is hidden while the read model is not scoped to the reader (G4)', async () => {
  const { dayCells } = await load()
  const cells = dayCells({ modules: all, can: can(['workforce.view', 'workforce.planning_view']), coverageScoped: false })
  assert.ok(!cells.some(c => c.key === 'coverage'))
})

test('priorityRows: at most 4 rows, urgences → décisions → échéances → paramétrage, one action each', async () => {
  const { priorityRows } = await load()
  const rows = priorityRows({
    priorities: [
      { key: 'setup_x', count: 1, severity: 'info', to: { name: 'a' }, space: 'settings' },
      { key: 'onboarding_incomplete', count: 1, severity: 'warning', to: { name: 'b' }, space: 'team' },
      { key: 'punch_anomalies', count: 2, severity: 'error', to: { name: 'c' }, space: 'time' },
    ],
    decisions: { items: [
      { type: 'leave', id: 1, employee: { id: 1, name: 'Inès Caron' }, since: '2026-12-16' },
      { type: 'leave', id: 2, employee: { id: 2, name: 'Malik Diallo' }, since: '2026-12-16' },
    ] },
  })
  assert.ok(rows.length <= 4)
  assert.equal(rows[0].key, 'punch_anomalies')
  assert.equal(rows[1].type, 'leave')
  assert.equal(rows[1].count, 2)
  assert.deepEqual(rows[1].names, ['Inès Caron', 'Malik Diallo'])
  for (const r of rows)
    assert.ok(r.to, `row ${r.key ?? r.type} has one action`)
})

test('todoCount: one shared counting rule (decisions + priorities, onboarding not counted twice)', async () => {
  const { todoCount } = await load()
  assert.deepEqual(todoCount({ decisionsTotal: 2, priorities: [{ key: 'x', count: 1, severity: 'error' }] }), { total: 3, urgent: 1 })
})

test('liveLabel: « En direct » only when the live client status is live', async () => {
  const { liveLabel } = await load()
  assert.equal(liveLabel({ status: 'live' }).key, 'home.cockpit.live')
  assert.equal(liveLabel({ status: 'degraded', at: '09:42' }).key, 'home.cockpit.updatedAt')
  assert.equal(liveLabel({ status: 'syncing' }).key, 'home.cockpit.updatedAt')
  assert.equal(liveLabel({ status: 'offline' }).key, 'home.cockpit.offline')
})

test('showOffer: never without billing.manage, never without a real member limit', async () => {
  const { showOffer } = await load()
  assert.equal(showOffer({ can: can([]), memberQuota: { current: 42, limit: 45 } }), false)
  assert.equal(showOffer({ can: can(['billing.manage']), memberQuota: { current: 42, limit: null } }), false)
  assert.equal(showOffer({ can: can(['billing.manage']), memberQuota: { current: 42, limit: 45 } }), true)
})

test('timelineMilestones: derived from the cockpit payload today[] (no extra request)', async () => {
  const { timelineMilestones } = await load()
  const today = [
    { start: '06:00', end: '14:00', state: 'started', presence: 'present' },
    { start: '06:00', end: '14:00', state: 'late', presence: 'absent' },
    { start: '14:00', end: '22:00', state: 'planned', presence: null },
  ]
  const m = timelineMilestones({ today, nowWall: '10:15' })
  const start = m.find(x => x.kind === 'start' && x.at === '06:00')
  assert.deepEqual({ expected: start.expected, present: start.present, late: start.late }, { expected: 2, present: 1, late: 1 })
  assert.ok(m.some(x => x.kind === 'now' && x.at === '10:15'))
  assert.ok(m.some(x => x.kind === 'handover' && x.at === '14:00'))
})

// Q1 (DECISIONS.md) — the payroll role : no empty card. A block without an accessible source is not rendered ; a block
// with one keeps its real empty state.
const payrollModules = { workforce: true, workforce_leave: true, workforce_planning: true, workforce_payroll: true, logistics_shipments: true }
const PAYROLL = ['workforce.payroll_prepare', 'workforce.payroll_validate', 'workforce.payroll_export', 'workforce.compensation_read']

test('Q1 payroll only (bundle) : no workforce / planning / shipments cell, the decisions source keeps « À traiter » and the priorities', async () => {
  const { dayCells, hasPrioritySource } = await load()
  assert.deepEqual(dayCells({ modules: payrollModules, can: can(PAYROLL) }).map(c => c.key), ['todo'])
  assert.equal(hasPrioritySource({ modules: payrollModules, can: can(PAYROLL) }), true)
})

test('Q1 payroll preparer (no validation right) : no source at all → no day band, no priorities block', async () => {
  const { dayCells, hasPrioritySource } = await load()
  const prep = can(['workforce.payroll_prepare', 'workforce.payroll_export', 'workforce.compensation_read'])
  assert.deepEqual(dayCells({ modules: payrollModules, can: prep }), [])
  assert.equal(hasPrioritySource({ modules: payrollModules, can: prep }), false)
})

test('Q1 a permission whose module is inactive opens no source ; a Core source needs no module', async () => {
  const { hasPrioritySource } = await load()
  assert.equal(hasPrioritySource({ modules: { ...payrollModules, workforce_payroll: false }, can: can(PAYROLL) }), false)
  assert.equal(hasPrioritySource({ modules: {}, can: can(['roles.manage']) }), true)
  assert.equal(hasPrioritySource({ modules: payrollModules, can: can(['billing.manage']) }), false)
})
