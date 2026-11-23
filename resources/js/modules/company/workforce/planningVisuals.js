// ADR-891 (Lot 1) — pure rendering helpers of the Planning (formats and colours), shared by the planning page and its
// sub-components instead of being redefined in each file. No store, no request, no business rule.

// Wall-clock HH:MM of an ISO / SQL datetime, without any time-zone conversion (stored wall time).
export function timeOfDay(dt) {
  if (!dt) return ''
  const m = String(dt).match(/[T ](\d{2}):(\d{2})/)

  return m ? `${m[1]}:${m[2]}` : ''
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
