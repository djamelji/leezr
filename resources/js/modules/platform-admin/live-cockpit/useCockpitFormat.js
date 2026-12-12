/**
 * ADR-967.6 / 967.8 — one way to present a cockpit metric value, shared by Platform › Indicators and the paired screens
 * (and LC-3 later) : Intl in the interface locale, money per currency (never summed), « Not measured » for an
 * unavailable metric (never 0), « Calculation error » when nothing valid exists.
 */
export function useCockpitFormat() {
  const { t, locale } = useI18n()

  const nf = computed(() => new Intl.NumberFormat(locale.value))
  const pct = computed(() => new Intl.NumberFormat(locale.value, { style: 'percent', maximumFractionDigits: 1 }))
  const rtf = computed(() => new Intl.RelativeTimeFormat(locale.value, { numeric: 'auto' }))
  const money = (cents, currency) => new Intl.NumberFormat(locale.value, { style: 'currency', currency }).format(cents / 100)

  /** @param unit metric unit ; @param v the value object from the API (or null while loading) */
  const formatValue = (unit, v, loading = false) => {
    if (!v)
      return loading ? '…' : '—'
    if (v.error && v.value === null && v.by_currency === null)
      return t('liveCockpit.value.error')
    if (v.quality === 'unavailable')
      return t('liveCockpit.value.unavailable')
    if (unit === 'money') {
      const entries = Object.entries(v.by_currency || {})

      return entries.length ? entries.map(([c, n]) => money(n, c)).join(' · ') : t('liveCockpit.value.noAmount')
    }
    if (unit === 'state')
      return t(`liveCockpit.state.${v.value}`)
    if (unit === 'ratio')
      return v.value === null ? '—' : pct.value.format(v.value)
    if (unit === 'breakdown') {
      const entries = Object.entries(v.value || {})

      return entries.length ? entries.map(([k, n]) => `${t(`liveCockpit.companyStatus.${k}`, k)} ${nf.value.format(n)}`).join(' · ') : nf.value.format(0)
    }
    if (unit === 'series') {
      const s = v.value?.series || []

      return t('liveCockpit.value.series', { n: s.length, last: s.length && v.value.currency ? money(s[s.length - 1], v.value.currency) : '—' })
    }

    return v.value === null ? '—' : nf.value.format(v.value)
  }

  const ago = (iso, now) => {
    if (!iso)
      return '—'
    const s = Math.round((new Date(iso).getTime() - now) / 1000)

    return Math.abs(s) < 60 ? rtf.value.format(s, 'second') : rtf.value.format(Math.round(s / 60), 'minute')
  }

  const qualityTone = q => ({ canonical: 'success', estimated: 'warning', unavailable: 'info' }[q] || 'info')
  const freshnessTone = v => (v?.error ? 'error' : v?.freshness === 'stale' ? 'warning' : 'success')
  const freshnessText = v => (v?.error ? t('liveCockpit.freshness.error') : v?.freshness === 'stale' ? t('liveCockpit.freshness.stale') : t('liveCockpit.freshness.fresh'))

  return { formatValue, ago, qualityTone, freshnessTone, freshnessText, money, nf }
}
