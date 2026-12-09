// ADR-892 — ONE description of an item of the requests inbox (`GET /workforce/requests`), shared by « Demandes &
// validations », the HR cockpit work centre and the home entry band: same wording, icon and tone everywhere.
import { displayLocale } from '@/utils/datetime'

export const REQUEST_ICON = { presence_incident: 'tabler-user-exclamation', time_correction: 'tabler-clock-edit', document: 'tabler-file-search', expense: 'tabler-receipt', day_declaration: 'tabler-calendar-check', leave: 'tabler-beach', timesheet: 'tabler-clock-check', shift_swap: 'tabler-arrows-exchange', amendment: 'tabler-file-plus', access: 'tabler-shield-check', absence_justification: 'tabler-file-certificate', absence_authorization: 'tabler-calendar-question', absence_policy: 'tabler-file-certificate', convention_change: 'tabler-scale', convention_incompatible: 'tabler-alert-triangle', payroll_hours_to_decide: 'tabler-receipt-off' }
export const REQUEST_TONE = { presence_incident: 'error', time_correction: 'error', document: 'info', expense: 'warning', day_declaration: 'success', leave: 'secondary', timesheet: 'info', shift_swap: 'primary', amendment: 'warning', access: 'warning', absence_justification: 'info', absence_authorization: 'warning', absence_policy: 'warning', convention_change: 'warning', convention_incompatible: 'error', payroll_hours_to_decide: 'error' }

export function describeRequest(i, t, locale) {
  const loc = displayLocale(typeof locale === 'string' ? locale : locale?.value)
  const fmt = d => (d ? new Date(d).toLocaleDateString(loc, { day: 'numeric', month: 'short' }) : '')
  const s = i.summary || {}
  if (i.type === 'leave') { // ADR-953.4 — type, days, balance and who else is off : enough to decide on the row
    const parts = [s.leave_type ? t('requests.leaveTyped', { type: s.leave_type, from: fmt(s.start), to: fmt(s.end) }) : t('requests.leave', { from: fmt(s.start), to: fmt(s.end) })]
    if (s.days != null) parts.push(t('requests.leaveDays', { n: s.days }))
    if (s.none_acquired) parts.push(t('requests.leaveNoneAcquired'))
    else if (s.available != null) parts.push(t(s.short ? 'requests.leaveShort' : 'requests.leaveBalance', { n: s.available }))
    if (s.others_off) parts.push(t('requests.leaveOthersOff', { n: s.others_off }, s.others_off))

    return parts.join(' · ')
  }
  if (i.type === 'timesheet') { // ADR-953.4 — hours worked against planned, overtime, anomalies
    const h = m => { const a = Math.abs(m); const v = `${Math.floor(a / 60)} h ${String(a % 60).padStart(2, '0')}` 

      return m < 0 ? `−${v}` : v }

    const parts = [t('requests.timesheet', { from: fmt(s.start), to: fmt(s.end) })]
    if (s.worked_minutes != null) parts.push(s.planned_minutes ? t('requests.timesheetHours', { worked: h(s.worked_minutes), planned: h(s.planned_minutes) }) : h(s.worked_minutes))
    if (s.planned_minutes && s.worked_minutes != null && s.worked_minutes !== s.planned_minutes) parts.push(t('requests.timesheetGap', { gap: (s.worked_minutes > s.planned_minutes ? '+' : '') + h(s.worked_minutes - s.planned_minutes) }))
    if (s.anomalies) parts.push(t('requests.timesheetAnomalies', { n: s.anomalies }, s.anomalies))

    return parts.join(' · ')
  }
  if (i.type === 'shift_swap') return t(s.kind === 'give' ? 'requests.give' : 'requests.swap', { with: s.with, day: fmt(s.date), from: s.start, to: s.end })

  // ADR-904 — a presence incident : nature, day, planned times (wall clock of the workplace, as served)
  if (i.type === 'presence_incident') return t('requests.presenceIncident', { kind: t(`presence.type.${s.kind}`), date: fmt(`${s.date}T12:00:00`), start: s.start || '', end: s.end || '' })
    + (s.justified ? ` · ${t('requests.presenceJustified')}` : '')
  if (i.type === 'time_correction') return t('requests.timeCorrection', { date: fmt(s.since) })
  if (i.type === 'document') return t('requests.document', { count: s.count || 0 })
  if (i.type === 'expense') return `${t('requests.expense', { amount: new Intl.NumberFormat(loc, { style: 'currency', currency: s.currency || 'EUR' }).format(s.amount), category: t(`expenses.categories.${s.category}`), date: fmt(s.date) })} · ${t(s.receipt ? 'expenses.withReceipt' : 'expenses.withoutReceipt')}` // ADR-898
  if (i.type === 'day_declaration') return t('requestsDay.day', { kind: t(`myTime.kinds.${s.kind}`), date: fmt(s.date) })
  if (i.type === 'access') return t('requests.access', { role: s.role || '' }) // ADR-912 (U1)
  if (i.type === 'absence_justification') return t('requests.absenceJustification', { count: s.count || 0 }) // ADR-962.27 (C-059)
  if (i.type === 'absence_authorization') return t('requests.absenceAuthorization', { count: s.count || 0 })
  if (i.type === 'absence_policy' && s.count) return t('requests.absencePolicies', { count: s.count, types: (s.types || []).join(', ') }) // ADR-959 : one setup step
  if (i.type === 'absence_policy') return t('requests.absencePolicy', { type: s.leave_type || '' }) // ADR-914 A (FA-32)
  if (i.type === 'convention_change') return t('requests.conventionChange', { date: s.effective_from || '' }) // ADR-916
  if (i.type === 'convention_incompatible') return t('requests.conventionIncompatible', { date: s.effective_from || '' }) // ADR-921
  if (i.type === 'payroll_hours_to_decide') return t('requests.payrollHoursToDecide', { period: s.period || '', n: s.people || 0 }) // ADR-926
  if (i.type === 'amendment') return t('requests.amendment', { kind: t(`amendments.types.${s.kind}`), date: fmt(s.effective_date) })

  return ''
}
