// ADR-967.12 (LC-4) — night range in its own time zone, defaults filled for an older server.
import test from 'node:test'
import assert from 'node:assert/strict'
import { isNight, withDefaults } from '../../resources/js/modules/platform-admin/live-cockpit/cockpitSettings.js'

const at = iso => new Date(iso).getTime()
const night = { enabled: true, start: '22:00', end: '07:00', timezone: 'Europe/Paris' }

test('a range crossing midnight, in the screen time zone (not the browser one)', () => {
  assert.equal(isNight(night, at('2026-12-13T21:30:00Z')), true) // 22:30 Paris
  assert.equal(isNight(night, at('2026-12-13T05:59:00Z')), true) // 06:59 Paris
  assert.equal(isNight(night, at('2026-12-13T06:00:00Z')), false) // 07:00 Paris : the end is excluded
  assert.equal(isNight(night, at('2026-12-13T12:00:00Z')), false)
  assert.equal(isNight({ ...night, timezone: 'America/Toronto' }, at('2026-12-13T21:30:00Z')), false) // 16:30 Toronto
})

test('a day range, disabled, empty or unknown zone', () => {
  assert.equal(isNight({ ...night, start: '12:00', end: '14:00' }, at('2026-12-13T12:30:00Z')), true) // 13:30 Paris
  assert.equal(isNight({ ...night, enabled: false }, at('2026-12-13T21:30:00Z')), false)
  assert.equal(isNight({ ...night, start: '22:00', end: '22:00' }, at('2026-12-13T21:30:00Z')), false)
  assert.equal(isNight({ ...night, timezone: 'Nowhere/Land' }, at('2026-12-13T21:30:00Z')), false)
})

test('defaults : sounds off, wake lock on, rotation 20 s ; given values kept', () => {
  const s = withDefaults({ rotation: { seconds: 45 } })
  assert.equal(s.sounds.enabled, false)
  assert.equal(s.wake_lock.enabled, true)
  assert.deepEqual(s.rotation, { enabled: true, seconds: 45 })
  assert.deepEqual(withDefaults(null).views.order, ['overview', 'trends', 'commercial', 'finance', 'activity', 'systems'])
})
