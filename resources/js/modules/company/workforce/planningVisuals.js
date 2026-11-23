// ADR-891 (Lot 1) — pure rendering helpers of the Planning (formats and colours), shared by the planning page and its
// sub-components instead of being redefined in each file. No store, no request, no business rule.

// Wall-clock HH:MM of an ISO / SQL datetime, without any time-zone conversion (stored wall time).
export function timeOfDay(dt) {
  if (!dt) return ''
  const m = String(dt).match(/[T ](\d{2}):(\d{2})/)

  return m ? `${m[1]}:${m[2]}` : ''
}

// ADR-893 — a shift's start/end as a browser Date carrying the WALL clock (offset / « Z » ignored) : for day labels and
// « is it upcoming » checks. Never `new Date(shift.start_at)` : the stored wall time would be shifted by the browser zone.
export function wallDate(dt) {
  if (!dt) return null
  const m = String(dt).match(/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})/)

  return m ? new Date(+m[1], +m[2] - 1, +m[3], +m[4], +m[5]) : new Date(dt)
}

// ADR-893 — wall-clock start / end of a shift from a day and two « HH:MM » : an end at or before the start is the NEXT day
// (a 22:00 → 06:00 night). Pure strings, no time-zone conversion (the shift's zone travels in its own `timezone` field).
export function wallSpan(date, start, end) {
  const s = String(start || '').slice(0, 5)
  const e = String(end || '').slice(0, 5)
  let endDate = date
  if (s && e && e <= s) {
    const d = new Date(`${date}T12:00:00`)
    d.setDate(d.getDate() + 1)
    endDate = `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
  }

  return { start_at: `${date}T${s}:00`, end_at: `${endDate}T${e}:00` }
}

export function formatShiftRange(shift) {
  if (!shift) return ''

  return `${timeOfDay(shift.start_at)}–${timeOfDay(shift.end_at)}`
}

// Net minutes of a shift (break of its template deducted).
export function shiftMins(shift) {
  return Math.max(0, (new Date(shift.end_at) - new Date(shift.start_at)) / 60000 - (shift.template_snapshot?.break_duration_minutes || 0))
}

/**
 * Colour of a shift block (CSS colour, used through `--sc`) : the colour of its template or category — a BUSINESS
 * colour chosen and stored by the company — otherwise the semantic colour of its publication state from the theme
 * (published = success, cancelled = error, draft = secondary), readable in light and dark.
 */
export function shiftColor(shift) {
  return shift?.template_snapshot?.color || shift?.template_color
    || (shift?.status === 'published' ? 'rgb(var(--v-theme-success))' : shift?.status === 'cancelled' ? 'rgb(var(--v-theme-error))' : 'rgb(var(--v-theme-secondary))')
}

// A service / position gets a SEMANTIC tone of the theme (stable per id), never a computed hue.
export const TONES = ['primary', 'info', 'success', 'warning', 'secondary', 'error']
export const toneOf = id => (id ? TONES[Number(id) % TONES.length] : 'secondary')

export const employeeInitials = shift => (shift?.employee?.first_name?.[0] || '') + (shift?.employee?.last_name?.[0] || '')
export const employeeName = shift => `${shift?.employee?.first_name ?? ''} ${shift?.employee?.last_name ?? ''}`.trim()
