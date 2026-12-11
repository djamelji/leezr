// ADR-962.47 (H5.3a-c) — billing values an operator reads (types, statuses, providers, jobs, intervals) : the
// translated label when it exists, otherwise readable words — never a raw technical key on screen. The original code
// stays available where diagnosis needs it (« Détails techniques »).
export const billingLabel = (t, te, kind, value) => {
  if (value === null || value === undefined || value === '')
    return '—'
  const key = `platformBilling.labels.${kind}.${String(value).replace(/[^a-z0-9]+/gi, '_')}`
  if (te(key))
    return t(key)
  const words = String(value).replace(/^billing[:_]/, '').replace(/[_:.-]+/g, ' ').trim()

  return words.charAt(0).toUpperCase() + words.slice(1)
}

// ADR-962.90 — THE commercial state of a subscription (backend projection Subscription::commercialState) : the same
// words and colors in every scope — an ended trial never reads « En essai » ; the technical status stays for diagnosis.
const COMMERCIAL_STATE_COLORS = {
  trial: 'info',
  trial_ending: 'warning',
  trial_ended_payment_due: 'error',
  payment_processing: 'info',
  active: 'success',
  ending: 'warning',
  payment_overdue: 'error',
  suspended: 'error',
  awaiting_approval: 'secondary',
  payment_pending: 'warning',
  ended: 'secondary',
}

export const commercialStateColor = state => COMMERCIAL_STATE_COLORS[state] || 'secondary'

export const commercialStateLabel = (t, te, state) => {
  if (!state)
    return '—'
  const key = `subscriptionState.${state}`

  return te(key) ? t(key) : state
}
