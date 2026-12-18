import { test } from 'node:test'
import assert from 'node:assert/strict'
import { needsHoursDecision, unresolvedRunAnomalies } from '../../resources/js/modules/company/workforce/payrollReadiness.js'

test('a decision only covers its exact number of minutes', () => {
  const line = { hours_not_valued: { minutes: 27, decision: { minutes: 651 } } }

  assert.equal(needsHoursDecision(line), true)
  assert.equal(needsHoursDecision({ hours_not_valued: { minutes: 27, previous_minutes: 651, decision: null } }), true)
  assert.equal(needsHoursDecision({ hours_not_valued: { minutes: 27, decision: { minutes: 27 } } }), false)
  assert.equal(needsHoursDecision({ state: 'missing' }), false)
})

test('12 period issues including 10 justified exclusions leave two people to prepare', () => {
  const issues = Array.from({ length: 12 }, (_, index) => ({ employee_id: String(index + 1), type: index === 11 ? 'part_time_hours_beyond_contract' : 'missing_timesheet' }))
  const population = issues.map((issue, index) => ({ employee_id: Number(issue.employee_id), state: index < 10 ? 'excluded' : 'missing' }))

  assert.deepEqual(unresolvedRunAnomalies(issues, population), issues.slice(10))
  assert.equal(issues.length, 12)
  population[0].state = 'pending_exclusion'
  assert.deepEqual(unresolvedRunAnomalies(issues, population), [issues[0], ...issues.slice(10)])
  assert.deepEqual(unresolvedRunAnomalies([{ type: 'period' }], population), [{ type: 'period' }])
  assert.deepEqual(unresolvedRunAnomalies(issues, null), [])
})
