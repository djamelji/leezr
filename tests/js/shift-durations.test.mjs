// ADR-893.1 — shift durations are real elapsed time in the shift's zone, whatever the browser's zone (run with TZ=UTC,
// TZ=Europe/Paris and TZ=America/New_York : `node --test tests/js/`).
import test from 'node:test'
import assert from 'node:assert/strict'
import { shiftElapsedMinutes, shiftMins, shiftCrossesClockChange, wallToInstant, wallSpan } from '../../resources/js/modules/company/workforce/planningVisuals.js'

const s = (start, end, timezone, brk = 0) => ({ start_at: start, end_at: end, timezone, template_snapshot: { break_duration_minutes: brk } })

test('ordinary night : 8 h in every zone', () => {
  for (const tz of ['Europe/Paris', 'UTC', 'America/New_York', null]) {
    assert.equal(shiftElapsedMinutes(s('2026-11-23T22:00:00', '2026-11-24T06:00:00', tz)), 480, String(tz))
    assert.equal(shiftCrossesClockChange(s('2026-11-23T22:00:00', '2026-11-24T06:00:00', tz)), false)
  }
})

test('Paris : spring forward 7 h, fall back 9 h ; break deducted', () => {
  assert.equal(shiftElapsedMinutes(s('2026-03-28T22:00:00', '2026-03-29T06:00:00', 'Europe/Paris')), 420)
  assert.equal(shiftElapsedMinutes(s('2026-10-24T22:00:00', '2026-10-25T06:00:00', 'Europe/Paris')), 540)
  assert.equal(shiftMins(s('2026-10-24T22:00:00', '2026-10-25T06:00:00', 'Europe/Paris', 30)), 510)
  assert.equal(shiftCrossesClockChange(s('2026-03-28T22:00:00', '2026-03-29T06:00:00', 'Europe/Paris')), true)
})

test('New York changes on other dates ; UTC never changes', () => {
  assert.equal(shiftElapsedMinutes(s('2026-03-07T22:00:00', '2026-03-08T06:00:00', 'America/New_York')), 420)
  assert.equal(shiftElapsedMinutes(s('2026-10-31T22:00:00', '2026-11-01T06:00:00', 'America/New_York')), 540)
  assert.equal(shiftElapsedMinutes(s('2026-03-28T22:00:00', '2026-03-29T06:00:00', 'America/New_York')), 480)
  assert.equal(shiftElapsedMinutes(s('2026-03-28T22:00:00', '2026-03-29T06:00:00', 'UTC')), 480)
})

test('server stamps (« Z ») are read as wall clock ; server elapsed wins', () => {
  assert.equal(shiftElapsedMinutes(s('2026-03-28T22:00:00.000000Z', '2026-03-29T06:00:00.000000Z', 'Europe/Paris')), 420)
  assert.equal(shiftElapsedMinutes({ ...s('2026-03-28T22:00:00', '2026-03-29T06:00:00', 'Europe/Paris'), elapsed_minutes: 420 }), 420)
  assert.equal(wallToInstant('2026-11-23T08:00:00', 'Europe/Paris'), Date.UTC(2026, 10, 23, 7, 0))
})

test('end at or before start = next day', () => {
  assert.deepEqual(wallSpan('2026-12-31', '22:00', '06:00'), { start_at: '2026-12-31T22:00:00', end_at: '2027-01-01T06:00:00' })
  assert.deepEqual(wallSpan('2026-11-23', '08:00', '12:00'), { start_at: '2026-11-23T08:00:00', end_at: '2026-11-23T12:00:00' })
})
