// C3.1-UX (ADR-907) — the shared date field configuration : ISO data, readable localised display, keyboard entry,
// Monday first, bounds ; the payroll period proposal.
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { dateFieldConfig, isoDateBefore, nextMonthlyPeriod } from '../../resources/js/utils/dateFieldConfig.js'

test('data stays ISO while the display is readable and typable', () => {
  const c = dateFieldConfig({ lang: 'fr', l10n: { weekdays: { shorthand: ['dim.'] } } })
  assert.equal(c.dateFormat, 'Y-m-d')
  assert.equal(c.altInput, true)
  assert.equal(c.altFormat, 'd/m/Y')
  assert.equal(c.allowInput, true)
  assert.equal(c.locale.firstDayOfWeek, 1)
  assert.deepEqual(c.locale.weekdays, { shorthand: ['dim.'] })
  assert.equal(c.enableTime, false)
  assert.equal(c.monthSelectorType, 'static', 'no month dropdown : it crashes flatpickr in native mobile mode on a year change')
})

test('modes keep their ISO data format', () => {
  assert.equal(dateFieldConfig({ mode: 'datetime' }).dateFormat, 'Y-m-d H:i')
  assert.equal(dateFieldConfig({ mode: 'datetime' }).enableTime, true)
  assert.equal(dateFieldConfig({ mode: 'month' }).dateFormat, 'Y-m')
  assert.equal(dateFieldConfig({ mode: 'unknown' }).dateFormat, 'Y-m-d')
})

test('bounds and screen-specific options', () => {
  const c = dateFieldConfig({ min: '2026-12-01', max: '2026-12-31', extra: { inline: true } })
  assert.equal(c.minDate, '2026-12-01')
  assert.equal(c.maxDate, '2026-12-31')
  assert.equal(c.inline, true)
  assert.equal('minDate' in dateFieldConfig({}), false)
})

test('ISO comparison ignores a missing time part', () => {
  assert.equal(isoDateBefore('2026-11-30', '2026-12-01'), true)
  assert.equal(isoDateBefore('2026-12-01', '2026-12-01 08:00'), false)
  assert.equal(isoDateBefore('2026-12-01 07:00', '2026-12-01 08:00'), true)
  assert.equal(isoDateBefore('', '2026-12-01'), false)
})

test('payroll period proposal : the month after the last period, else the current month', () => {
  assert.deepEqual(nextMonthlyPeriod('2026-11-30'), { start: '2026-12-01', end: '2026-12-31' })
  assert.deepEqual(nextMonthlyPeriod('2026-12-31'), { start: '2027-01-01', end: '2027-01-31' })
  assert.deepEqual(nextMonthlyPeriod('2028-01-31'), { start: '2028-02-01', end: '2028-02-29' })
  assert.deepEqual(nextMonthlyPeriod('2026-11-15'), { start: '2026-11-16', end: '2026-11-30' })
  assert.deepEqual(nextMonthlyPeriod(null, new Date(2026, 10, 25)), { start: '2026-11-01', end: '2026-11-30' })
})
