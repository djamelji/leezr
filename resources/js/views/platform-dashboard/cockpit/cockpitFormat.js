// Leezr 5.0 cockpit (ADR-855) — shared formatting for the Platform cockpit widgets (amounts are in cents).
export function money(cents, currency = 'EUR', digits = 0) {
  if (cents === null || cents === undefined || Number.isNaN(Number(cents))) return '—'
  if (!currency || currency === 'MULTI') return (Number(cents) / 100).toFixed(digits)

  return new Intl.NumberFormat('fr-FR', { style: 'currency', currency, maximumFractionDigits: digits, minimumFractionDigits: digits }).format(Number(cents) / 100)
}

export function pctChange(now, prev) {
  if (prev === null || prev === undefined || Number(prev) === 0) return null

  return Math.round(((Number(now) - Number(prev)) / Number(prev)) * 1000) / 10
}

/**
 * The Platform's relative date (« il y a 5 min », « dans 34 jours », « il y a 2 ans »), past AND future, in the
 * interface language. Units grow with the distance : seconds < 1 min ≤ minutes < 1 h ≤ hours < 1 day ≤ days < 30 days
 * ≤ months < 365 days ≤ years. `locale` is a language tag or a ready Intl.RelativeTimeFormat ; `now` is injectable for
 * tests and the recipe clock.
 */
export function relativeTime(iso, locale = 'fr', now = Date.now()) {
  if (!iso) return ''
  const t = new Date(iso).getTime()
  if (Number.isNaN(t)) return ''
  const s = Math.round((now - t) / 1000)
  const a = Math.abs(s)
  const rtf = typeof locale?.format === 'function' ? locale : new Intl.RelativeTimeFormat(locale || 'fr', { numeric: 'auto' })
  if (a < 60) return rtf.format(-s, 'second')
  if (a < 3600) return rtf.format(-Math.round(s / 60), 'minute')
  if (a < 86400) return rtf.format(-Math.round(s / 3600), 'hour')
  if (a < 30 * 86400) return rtf.format(-Math.round(s / 86400), 'day')
  if (a < 365 * 86400) return rtf.format(-Math.round(s / (30 * 86400)), 'month')

  return rtf.format(-Math.round(s / (365 * 86400)), 'year')
}

/** Apex colours from the Vuetify theme only (never hard-coded per widget). */
export function chartTheme(theme) {
  const v = theme.current.value
  const dark = v.dark

  return {
    dark,
    colors: v.colors,
    grid: dark ? 'rgba(255,255,255,.08)' : 'rgba(47,43,61,.08)',
    label: dark ? '#a3a6c4' : '#8c8798',
    strong: dark ? '#e6e8f5' : '#2f2b3d',
    muted: dark ? '#4a4f6e' : '#d6d9e6',
  }
}
