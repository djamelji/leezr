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

// ADR-893.1 — real time of a shift. A shift is stored in WALL-CLOCK time of its zone (`shift.timezone`) : its elapsed
// duration is the difference of the two INSTANTS, not of the two wall times (22:00 → 06:00 lasts 7 h the night clocks go
// forward and 9 h the night they go back, in Paris as in New York). Independent of the browser's own zone.
const wallParts = dt => {
  const m = String(dt || '').match(/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})/)

  return m ? m.slice(1).map(Number) : null
}
const offsetAt = (utcMs, tz) => {
  const p = Object.fromEntries(new Intl.DateTimeFormat('en-US', { timeZone: tz, hourCycle: 'h23', year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit' })
    .formatToParts(new Date(utcMs)).map(x => [x.type, x.value]))

  return (Date.UTC(+p.year, +p.month - 1, +p.day, +p.hour % 24, +p.minute) - utcMs) / 60000
}

/** Instant (epoch ms) of a wall-clock value in a zone ; without a zone, the wall value is read as UTC. */
export function wallToInstant(dt, tz) {
  const w = wallParts(dt)
  if (!w) return null
  const asUtc = Date.UTC(w[0], w[1] - 1, w[2], w[3], w[4])
  if (!tz) return asUtc
  try {
    const first = offsetAt(asUtc, tz)
    const second = offsetAt(asUtc - first * 60000, tz)

    return asUtc - second * 60000
  }
  catch { return asUtc }
}

/** Real elapsed minutes between start and end (server value when provided). */
export function shiftElapsedMinutes(shift) {
  if (Number.isFinite(shift?.elapsed_minutes)) return shift.elapsed_minutes
  const a = wallToInstant(shift?.start_at, shift?.timezone)
  const b = wallToInstant(shift?.end_at, shift?.timezone)

  return (a === null || b === null) ? 0 : Math.max(0, Math.round((b - a) / 60000))
}

/** Wall-clock span in minutes (what the two times read). */
export function shiftWallMinutes(shift) {
  const a = wallToInstant(shift?.start_at, null)
  const b = wallToInstant(shift?.end_at, null)

  return (a === null || b === null) ? 0 : Math.max(0, Math.round((b - a) / 60000))
}

/** True the night a clock change happens inside the shift (elapsed ≠ wall span). */
export const shiftCrossesClockChange = shift => shiftElapsedMinutes(shift) !== shiftWallMinutes(shift)

// Work minutes of a shift = real elapsed time minus the break of its template (the server's plannedWorkMinutes()).
export function shiftMins(shift) {
  return Math.max(0, shiftElapsedMinutes(shift) - (shift?.template_snapshot?.break_duration_minutes || 0))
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
