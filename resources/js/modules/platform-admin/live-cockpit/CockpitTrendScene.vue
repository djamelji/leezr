<script setup>
/**
 * Mission 2 — scene 02 « Croissance des revenus », reproduced from the owner's mock-up (reference-maquette, graph()) :
 * muted label, the big amount rising (from 85 % of it, 1.1 s, cubic ease-out) with its variation in green, a thick
 * violet curve over a violet gradient, four dotted lines, a glowing end dot, the axis in the status style.
 * The mock-up's SVG (viewBox 340 × 140) is scaled to its width : strokes, dots and dashes scale with it (k = W / 340).
 * Only a REAL authorised series (unit `series`) : the points are the series' own (never invented nor interpolated), the
 * variation is shown only when the comparison is real (cockpitTrend.js). The drawing is done at the plot's real pixel
 * size ; its draw-in is the mock-up's lcDraw over pathLength 700.
 * Accessible : the figures exist as a visually hidden table.
 */
import { LATE_START_MIN, areaPath, firstPositive, lastVariation, smoothPath } from './cockpitTrend'

const props = defineProps({
  metric: { type: Object, required: true }, // { key, unit: 'series', period, quality, value: { labels, series, currency } }
  animate: { type: Boolean, default: true },
})

const { t, te, locale } = useI18n()

const plot = ref(null)
const size = ref({ w: 340, h: 140 })
let observer = null

watch(plot, el => {
  observer?.disconnect()
  if (!el)
    return
  observer = new ResizeObserver(([entry]) => {
    const { width, height } = entry.contentRect
    if (width > 0 && height > 0)
      size.value = { w: Math.round(width), h: Math.round(height) }
  })
  observer.observe(el)
})

const W = computed(() => size.value.w)
const H = computed(() => size.value.h)
const k = computed(() => W.value / 340)
const raw = computed(() => props.metric.value?.series || [])

// a daily cash series with its window total (billing.collected_daily_30d) is drawn as the mock-up's growth curve : the
// running total over the 30 days (each point = cash received since day 1), its last point = the window's total
const cumulative = computed(() => typeof props.metric.value?.total === 'number')

const values = computed(() => {
  if (!cumulative.value)
    return raw.value
  let run = 0

  return raw.value.map(v => (run += v))
})

const labels = computed(() => props.metric.value?.labels || [])
const currency = computed(() => props.metric.value?.currency || null)
const daily = computed(() => /^\d{4}-\d{2}-\d{2}$/.test(String(labels.value[0] || '')))

// the mock-up's geometry : the curve runs from x 0 to 336 (of 340), between y 6 (top) and 119 (bottom) of 140
const points = computed(() => {
  const v = values.value
  const n = v.length
  if (!n)
    return []
  const max = Math.max(...v, 0)
  const min = Math.min(...v, 0)
  const span = max - min || 1
  const top = (6 / 140) * H.value
  const bottom = (119 / 140) * H.value
  const right = (336 / 340) * W.value

  return v.map((x, i) => [n === 1 ? right : (i / (n - 1)) * right, bottom - ((x - min) / span) * (bottom - top)])
})

const line = computed(() => smoothPath(points.value))
const area = computed(() => areaPath(points.value, H.value))
const end = computed(() => points.value[points.value.length - 1] || null)
const guides = computed(() => [20, 55, 90, 125].map(y => (y / 140) * H.value))

const variation = computed(() => cumulative.value
  ? (typeof props.metric.value?.variation === 'number' ? props.metric.value.variation : null) // vs the 30 days before (server)
  : lastVariation(values.value))

const money = cents => currency.value
  ? new Intl.NumberFormat(locale.value, { style: 'currency', currency: currency.value, minimumFractionDigits: cents % 100 === 0 ? 0 : 2 }).format(cents / 100)
  : new Intl.NumberFormat(locale.value).format(cents)

const pointLabel = l => {
  const [y, m, d] = String(l).split('-').map(Number)
  if (y && m && d)
    return new Intl.DateTimeFormat(locale.value, { day: 'numeric', month: 'short' }).format(new Date(y, m - 1, d))

  return y && m ? new Intl.DateTimeFormat(locale.value, { month: 'short', year: '2-digit' }).format(new Date(y, m - 1, 1)) : String(l)
}

// the amount rises to its real value on entry (the mock-up's count(), 85 % → 100 %, 1.1 s, cubic ease-out)
const lastValue = computed(() => values.value.length ? values.value[values.value.length - 1] : null)
const rise = ref(1)
let frame = null

onMounted(() => {
  if (!props.animate || window.matchMedia?.('(prefers-reduced-motion: reduce)').matches)
    return
  const t0 = performance.now()

  const step = now => {
    const p = Math.min(1, (now - t0) / 1100)

    rise.value = p >= 1 ? 1 : 0.85 + 0.15 * (1 - (1 - p) ** 3)
    frame = p < 1 ? requestAnimationFrame(step) : null
  }

  rise.value = 0.85
  frame = requestAnimationFrame(step)
})
onBeforeUnmount(() => {
  observer?.disconnect()
  if (frame !== null)
    cancelAnimationFrame(frame)
})

const amount = computed(() => lastValue.value === null ? '—' : money(rise.value < 1 ? Math.round((lastValue.value * rise.value) / 100) * 100 : lastValue.value))

const title = computed(() => {
  const base = props.metric.baseKey || props.metric.key
  const key = `liveCockpit.metrics.${base}.scene`
  const name = te(key) ? t(key) : t(`liveCockpit.metrics.${base}.label`)

  // one graph per currency (owner, multi-currency option A) : its currency said in its title
  return props.metric.currency ? `${name} · ${props.metric.currency}` : name
})

// the axis : the series' own first point, thirds and last ; « today » / « this month » for the last
const ticks = computed(() => {
  const n = labels.value.length
  if (n < 2)
    return []
  const idx = [...new Set([0, Math.round((n - 1) / 3), Math.round((2 * (n - 1)) / 3), n - 1])]

  return idx.map(i => ({
    i,
    text: i === n - 1
      ? t(daily.value ? 'liveCockpit.command.axis.today' : 'liveCockpit.command.axis.thisMonth')
      : daily.value ? t('liveCockpit.command.axis.daysAgo', { n: n - 1 - i }) : pointLabel(labels.value[i]),
  }))
})

// a late start is stated as what it is on THIS period (never « the first revenue ever ») — ChatGPT arbitration, option A
const lateStart = computed(() => {
  if (cumulative.value)
    return ''
  const i = firstPositive(values.value)
  if (i < LATE_START_MIN)
    return ''

  return t('liveCockpit.command.firstPositive', { month: pointLabel(labels.value[i]) })
})

const variationText = computed(() => variation.value === null ? '' : `${variation.value >= 0 ? '↗' : '↘'} ${new Intl.NumberFormat(locale.value, { maximumFractionDigits: 1 }).format(Math.abs(variation.value))} %`)
const gid = `cc-grad-${Math.random().toString(36).slice(2, 8)}`
</script>

<template>
  <article
    class="scene graph"
    data-test="cockpit-trend"
    :data-metric="metric.key"
    :aria-label="title"
  >
    <div class="muted">
      {{ title }}<template v-if="metric.quality === 'estimated'">
        · {{ t('liveCockpit.quality.estimated') }}
      </template>
    </div>
    <div class="num">
      <span data-test="cockpit-value">{{ amount }}</span> <span
        v-if="variationText"
        class="small"
        :class="variation >= 0 ? 'green' : 'red'"
        style="letter-spacing: 0;"
        data-test="cockpit-trend-variation"
      >{{ variationText }}</span><span
        v-else-if="lateStart"
        class="small muted"
        style="letter-spacing: 0;"
        data-test="cockpit-trend-late-start"
      >{{ lateStart }}</span>
    </div>
    <div
      ref="plot"
      class="plot"
    >
      <svg
        :viewBox="`0 0 ${W} ${H}`"
        aria-hidden="true"
        focusable="false"
      >
        <defs>
          <linearGradient
            :id="gid"
            x1="0"
            x2="0"
            y1="0"
            y2="1"
          >
            <stop
              offset="0%"
              stop-color="#8171ef"
              stop-opacity=".5"
            />
            <stop
              offset="100%"
              stop-color="#8171ef"
              stop-opacity="0"
            />
          </linearGradient>
        </defs>
        <path
          v-for="y in guides"
          :key="y"
          :d="`M0 ${y}H${W}`"
          stroke="#252d41"
          :stroke-width="k"
          :stroke-dasharray="`${3 * k} ${4 * k}`"
        />
        <path
          :d="area"
          :fill="`url(#${gid})`"
          class="draw-area"
        />
        <path
          :d="line"
          fill="none"
          stroke="#ad96ff"
          :stroke-width="3 * k"
          pathLength="700"
          stroke-dasharray="700"
          class="draw-line"
        />
        <circle
          v-if="end"
          :cx="end[0]"
          :cy="end[1]"
          :r="4 * k"
          fill="#bfaaff"
          class="draw-end"
        />
      </svg>
    </div>
    <div
      class="status"
      style="text-transform: uppercase;"
    >
      <span
        v-for="tk in ticks"
        :key="tk.i"
      >{{ tk.text }}</span>
    </div>

    <table class="sr-only">
      <caption>{{ title }}</caption>
      <tbody>
        <tr
          v-for="(v, i) in values"
          :key="i"
        >
          <th scope="row">
            {{ pointLabel(labels[i]) }}
          </th>
          <td>{{ money(raw[i]) }}</td>
        </tr>
      </tbody>
    </table>
  </article>
</template>
