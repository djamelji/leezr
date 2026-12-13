/**
 * Mission 2 — immersive Command Center : the « Trends » scene draws REAL authorised series only (unit `series` :
 * `{ labels, series, currency }`, one currency, as served by the registry). Nothing is invented :
 *  - points are the series' own points (a monthly series stays monthly, never interpolated into days) ;
 *  - a variation is shown only when the comparison is real and consistent : two consecutive points of the same series,
 *    the previous one strictly positive (0 → x has no meaningful percentage).
 * Pure functions (tested in tests/js/cockpit-trend.test.mjs).
 */

/** Points scaled into a w × h box (y grows downwards), with a top margin so the curve never touches the frame. */
export function scalePoints(values, w, h, pad = 0.12) {
  const n = values.length
  if (!n)
    return []
  const max = Math.max(...values, 0)
  const min = Math.min(...values, 0)
  const span = max - min || 1

  return values.map((v, i) => [
    n === 1 ? w / 2 : (i / (n - 1)) * w,
    h - ((v - min) / span) * h * (1 - pad),
  ])
}

/**
 * Smooth path through the points : monotone cubic (Fritsch–Carlson), so the curve never overshoots the data
 * (no fake peak or dip between two months).
 */
export function smoothPath(points) {
  const n = points.length
  if (!n)
    return ''
  if (n === 1)
    return `M${points[0][0]},${points[0][1]}`
  const dx = []
  const slope = []
  for (let i = 0; i < n - 1; i++) {
    dx.push(points[i + 1][0] - points[i][0])
    slope.push((points[i + 1][1] - points[i][1]) / (dx[i] || 1))
  }
  const m = [slope[0]]
  for (let i = 1; i < n - 1; i++)
    m.push(slope[i - 1] * slope[i] <= 0 ? 0 : (slope[i - 1] + slope[i]) / 2)
  m.push(slope[n - 2])
  for (let i = 0; i < n - 1; i++) {
    if (slope[i] === 0) {
      m[i] = 0
      m[i + 1] = 0
      continue
    }
    const a = m[i] / slope[i]
    const b = m[i + 1] / slope[i]
    const s = a * a + b * b
    if (s > 9) {
      const k = 3 / Math.sqrt(s)

      m[i] = k * a * slope[i]
      m[i + 1] = k * b * slope[i]
    }
  }
  const f = x => Math.round(x * 100) / 100
  let d = `M${f(points[0][0])},${f(points[0][1])}`
  for (let i = 0; i < n - 1; i++) {
    const [x0, y0] = points[i]
    const [x1, y1] = points[i + 1]
    const h = dx[i] / 3

    d += ` C${f(x0 + h)},${f(y0 + m[i] * h)} ${f(x1 - h)},${f(y1 - m[i + 1] * h)} ${f(x1)},${f(y1)}`
  }

  return d
}

/** The closed area under the curve, down to the bottom of the box. */
export function areaPath(points, h) {
  if (points.length < 2)
    return ''

  return `${smoothPath(points)} L${points[points.length - 1][0]},${h} L${points[0][0]},${h} Z`
}

/** Variation between the last two points, in %, or null when no real, consistent comparison exists. */
export function lastVariation(values) {
  if (!Array.isArray(values) || values.length < 2)
    return null
  const prev = values[values.length - 2]
  const last = values[values.length - 1]
  if (typeof prev !== 'number' || typeof last !== 'number' || !(prev > 0))
    return null

  return ((last - prev) / prev) * 100
}

/** A series metric that can be drawn : a single currency (never mixed), at least two points. */
export function drawable(metric) {
  const v = metric?.value

  return metric?.unit === 'series' && Array.isArray(v?.series) && v.series.length >= 2 && v.series.every(x => typeof x === 'number')
    && (!v.currency || typeof v.currency === 'string')
}

/**
 * The scene entry count-up : a metric value object with its numbers taken to `k` (0..1) of their real value — integers
 * stay integers, every currency is scaled on its own (never mixed). At k >= 1 the REAL object is returned untouched :
 * the figure the screen settles on is always exactly the API value.
 */
export function scaleMetric(m, k) {
  if (!m || k >= 1)
    return m
  const f = Math.max(0, k)
  const scale = n => (typeof n === 'number' ? (Number.isInteger(n) ? Math.round(n * f) : n * f) : n)
  const out = { ...m }
  if (typeof m.value === 'number')
    out.value = scale(m.value)
  if (m.by_currency && typeof m.by_currency === 'object')
    // eslint-disable-next-line camelcase -- the API's field
    out.by_currency = Object.fromEntries(Object.entries(m.by_currency).map(([c, n]) => [c, scale(n)]))

  return out
}

/** Index of the first value > 0 ; -1 when none (a zero is a real value, distinct from an unavailable one). */
export function firstPositive(values) {
  return Array.isArray(values) ? values.findIndex(v => typeof v === 'number' && v > 0) : -1
}

/**
 * A series worth a scene : any usable series — an all-zero one included (a company without revenue sees its curve at
 * zero ; zero is a value). Only an unavailable or malformed series leaves the automatic rotation (never zero ≠ unknown).
 */
export function exploitable(metric) {
  return drawable(metric)
}

/** A late start (three zero months or more before the first positive one) is said, factually — never as « the first revenue ever ». */
export const LATE_START_MIN = 3

/**
 * Owner arbitration (multi-currency, option A) : a money figure or a money series in SEVERAL currencies becomes one
 * indicator PER currency — its own figure, its own graph and scale — never a sum, never a conversion. `selected`
 * (ISO 4217, from the profile ; empty = all) keeps only those currencies. One currency : the metric as it is.
 * Each part keeps the original `key` in `baseKey` (its label, its permission) and says its `currency`.
 */
export function splitCurrencies(list, selected = []) {
  const wanted = c => !selected?.length || selected.includes(c)
  const out = []

  for (const m of list || []) {
    const money = m?.unit === 'money' && m.by_currency && typeof m.by_currency === 'object' ? Object.keys(m.by_currency) : null
    const series = m?.unit === 'series' && m.value?.by_currency && typeof m.value.by_currency === 'object' ? Object.keys(m.value.by_currency) : null
    const currencies = money || series

    if (!currencies || (currencies.length <= 1 && !selected?.length)) {
      out.push(m)
      continue
    }
    for (const c of currencies.filter(wanted)) {
      const part = { ...m, key: `${m.key}@${c}`, baseKey: m.key, currency: c }

      if (money)
        part.by_currency = { [c]: m.by_currency[c] } // eslint-disable-line camelcase
      else {
        const { by_currency: all, ...common } = m.value // eslint-disable-line camelcase

        part.value = { ...common, ...all[c] }
      }
      out.push(part)
    }
  }

  return out
}
