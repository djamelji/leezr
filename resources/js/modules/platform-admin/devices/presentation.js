// ADR-967.5 (DM-3) — colours shared by the Devices screens (presence is computed by the server).
export const presenceColor = presence => ({ online: 'success', unstable: 'warning', offline: 'error' }[presence] || 'secondary')
export const statusColor = status => ({ active: 'success', suspended: 'warning', revoked: 'error', pending: 'info' }[status] || 'secondary')

// server refusal codes → translation keys (devices.errors.*) ; anything else is a generic failure
const KNOWN = ['second_factor_required', 'too_many_attempts', 'code_mismatch', 'unknown_or_expired_code', 'refused']
export const errorKey = e => {
  const code = e?.data?.error

  return `devices.errors.${KNOWN.includes(code) ? code : 'generic'}`
}
