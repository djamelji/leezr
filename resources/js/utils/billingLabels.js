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
