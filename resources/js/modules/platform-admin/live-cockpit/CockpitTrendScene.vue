<script setup>
/**
 * Mission 2 — immersive Command Center : the « Trends » scene. One REAL authorised series (unit `series`), drawn full
 * screen : a smooth curve (monotone, through the series' own points only), a gradient area, the last value, the
 * period, the quality (« estimated » is said), and a variation only when the comparison is real (cockpitTrend.js).
 * The curve draws itself when the scene appears (stroke-dashoffset on a normalised pathLength, compositor-friendly) —
 * only when animations are allowed and the user did not ask for reduced motion ; otherwise it is simply there.
 * Accessible : the figures exist as a visually hidden table (a chart drawn in SVG says nothing to assistive tech).
 */
import { LATE_START_MIN, areaPath, firstPositive, lastVariation, scalePoints, smoothPath } from './cockpitTrend'

const props = defineProps({
  metric: { type: Object, required: true }, // { key, unit: 'series', period, quality, value: { labels, series, currency } }
  animate: { type: Boolean, default: true },
})

const { t, te, locale } = useI18n()

// the SVG takes the plot's REAL pixel size : nothing is stretched, so the stroke keeps its width and the drawing
// (stroke-dashoffset over pathLength) runs exactly to the last point — `vector-effect: non-scaling-stroke` would break it
const plot = ref(null)
const size = ref({ w: 1000, h: 360 })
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
onBeforeUnmount(() => observer?.disconnect())

const W = computed(() => size.value.w)
const H = computed(() => size.value.h)

const values = computed(() => props.metric.value?.series || [])
const labels = computed(() => props.metric.value?.labels || [])
const currency = computed(() => props.metric.value?.currency || null)
const points = computed(() => scalePoints(values.value, W.value, H.value))
const line = computed(() => smoothPath(points.value))
const area = computed(() => areaPath(points.value, H.value))
const variation = computed(() => lastVariation(values.value))

const money = cents => currency.value
  ? new Intl.NumberFormat(locale.value, { style: 'currency', currency: currency.value }).format(cents / 100)
  : new Intl.NumberFormat(locale.value).format(cents)

const monthLabel = ym => {
  const [y, m] = String(ym).split('-').map(Number)

  return y && m ? new Intl.DateTimeFormat(locale.value, { month: 'short', year: '2-digit' }).format(new Date(y, m - 1, 1)) : String(ym)
}

const last = computed(() => values.value.length ? money(values.value[values.value.length - 1]) : '—')
const title = computed(() => t(`liveCockpit.metrics.${props.metric.key}.label`))
const period = computed(() => te(`liveCockpit.period.${props.metric.period}`) ? t(`liveCockpit.period.${props.metric.period}`) : '')

// three or four axis ticks, evenly spread over the REAL labels
const ticks = computed(() => {
  const n = labels.value.length
  if (n < 2)
    return []
  const idx = [...new Set([0, Math.round((n - 1) / 3), Math.round((2 * (n - 1)) / 3), n - 1])]

  return idx.map(i => ({ i, x: (i / (n - 1)) * 100, text: monthLabel(labels.value[i]) }))
})

// a late start is stated as what it is on THIS period (never « the first revenue ever ») — ChatGPT arbitration, option A
const lateStart = computed(() => {
  const i = firstPositive(values.value)

  if (i < LATE_START_MIN)
    return ''
  const [y, m] = String(labels.value[i]).split('-').map(Number)
  const month = y && m ? new Intl.DateTimeFormat(locale.value, { month: 'long', year: 'numeric' }).format(new Date(y, m - 1, 1)) : String(labels.value[i])

  return t('liveCockpit.command.firstPositive', { month })
})

const variationText = computed(() => variation.value === null ? '' : `${variation.value >= 0 ? '↗' : '↘'} ${new Intl.NumberFormat(locale.value, { maximumFractionDigits: 1, signDisplay: 'always' }).format(variation.value)} %`)
</script>

<template>
  <article
    class="cc-trend"
    :class="{ 'cc-trend--draw': animate }"
    data-test="cockpit-trend"
    :data-metric="metric.key"
    :aria-label="title"
  >
    <header class="cc-trend-head">
      <div>
        <span class="cc-trend-label">{{ title }}</span>
        <span class="cc-trend-value">{{ last }}</span>
      </div>
      <div class="cc-trend-meta">
        <span
          v-if="variationText"
          class="cc-trend-variation"
          :class="variation >= 0 ? 'is-up' : 'is-down'"
          data-test="cockpit-trend-variation"
        >{{ variationText }} <small>{{ t('liveCockpit.command.vsPrevious') }}</small></span>
        <span
          v-if="lateStart"
          class="cc-trend-period"
          data-test="cockpit-trend-late-start"
        >{{ lateStart }}</span>
        <span class="cc-trend-period">{{ period }}<template v-if="metric.quality === 'estimated'"> · {{ t('liveCockpit.quality.estimated') }}</template></span>
      </div>
    </header>

    <div class="cc-trend-chart">
      <div
        ref="plot"
        class="cc-trend-plot"
      >
        <svg
          :viewBox="`0 0 ${W} ${H}`"
          aria-hidden="true"
          focusable="false"
        >
          <defs>
            <linearGradient
              :id="`cc-area-${metric.key}`"
              x1="0"
              y1="0"
              x2="0"
              y2="1"
            >
              <stop
                offset="0%"
                stop-color="rgb(var(--v-theme-primary))"
                stop-opacity="0.45"
              />
              <stop
                offset="100%"
                stop-color="rgb(var(--v-theme-primary))"
                stop-opacity="0"
              />
            </linearGradient>
          </defs>
          <line
            v-for="g in [0.25, 0.5, 0.75]"
            :key="g"
            x1="0"
            :x2="W"
            :y1="H * g"
            :y2="H * g"
            class="cc-trend-grid"
          />
          <path
            :d="area"
            :fill="`url(#cc-area-${metric.key})`"
            class="cc-trend-area"
          />
          <path
            :d="line"
            pathLength="1"
            class="cc-trend-line"
          />
        </svg>
        <!-- the last point : HTML, so it stays round whatever the stretch of the curve -->
        <span
          v-if="points.length"
          class="cc-trend-dot"
          aria-hidden="true"
          :style="{ insetInlineStart: `${(points[points.length - 1][0] / W) * 100}%`, insetBlockStart: `${(points[points.length - 1][1] / H) * 100}%` }"
        />
      </div>
      <div class="cc-trend-axis">
        <span
          v-for="tk in ticks"
          :key="tk.i"
          :style="{ insetInlineStart: `${tk.x}%` }"
        >{{ tk.text }}</span>
      </div>
    </div>

    <table class="d-sr-only">
      <caption>{{ title }} — {{ period }}</caption>
      <tbody>
        <tr
          v-for="(v, i) in values"
          :key="i"
        >
          <th scope="row">
            {{ monthLabel(labels[i]) }}
          </th>
          <td>{{ money(v) }}</td>
        </tr>
      </tbody>
    </table>
  </article>
</template>

<style scoped>
.cc-trend {
  display: flex;
  flex: 1;
  flex-direction: column;
  min-block-size: 0;
  container-type: size;
  gap: clamp(0.75rem, 3cqb, 2rem);
}

.cc-trend-head {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-end;
  justify-content: space-between;
  gap: 1rem 2rem;
}

.cc-trend-head > div:first-child {
  display: flex;
  flex-direction: column;
  gap: 0.4rem;
}

.cc-trend-label {
  color: var(--cc-muted);
  font-size: clamp(0.8rem, 1.1cqi, 1.1rem);
  letter-spacing: 0.2em;
  text-transform: uppercase;
}

.cc-trend-value {
  font-size: clamp(2.5rem, 7cqi, 6.5rem);
  font-weight: 700;
  letter-spacing: -0.02em;
  line-height: 1;
  text-shadow: 0 0 2.5rem rgba(var(--v-theme-primary), 0.35);
}

.cc-trend-meta {
  display: flex;
  flex-direction: column;
  align-items: flex-end;
  gap: 0.35rem;
}

.cc-trend-variation {
  font-size: clamp(1.1rem, 2cqi, 1.8rem);
  font-weight: 600;
}

.cc-trend-variation small {
  color: var(--cc-muted);
  font-size: 0.55em;
  font-weight: 400;
}

.cc-trend-variation.is-up { color: var(--cc-green); }
.cc-trend-variation.is-down { color: rgb(var(--v-theme-warning)); }

.cc-trend-period {
  color: var(--cc-muted);
  font-size: clamp(0.8rem, 1.1cqi, 1.05rem);
  letter-spacing: 0.08em;
}

.cc-trend-chart {
  position: relative;
  flex: 1;
  min-block-size: 10rem;
}

.cc-trend-plot {
  position: absolute;
  inset: 0.75rem 1rem 2rem 0; /* room for the glowing last point */
}

.cc-trend-plot svg {
  overflow: visible;
  block-size: 100%;
  inline-size: 100%;
}

.cc-trend-grid {
  stroke: rgba(255, 255, 255, 0.07);
  stroke-dasharray: 6 8;
  stroke-width: 1;
}

.cc-trend-line {
  fill: none;
  filter: drop-shadow(0 0 10px rgba(var(--v-theme-primary), 0.7));
  stroke: rgb(var(--v-theme-primary));
  stroke-linecap: round;
  stroke-width: 4;
}

.cc-trend-dot {
  position: absolute;
  border: 4px solid rgb(var(--v-theme-primary));
  border-radius: 50%;
  background: #fff;
  block-size: 1.1rem;
  box-shadow: 0 0 1.25rem rgba(var(--v-theme-primary), 0.8);
  inline-size: 1.1rem;
  translate: -50% -50%;
}

.cc-trend-axis {
  position: absolute;
  block-size: 1.5rem;
  color: var(--cc-muted);
  font-size: clamp(0.75rem, 1cqi, 0.95rem);
  inset-block-end: 0;
  inset-inline: 0 1rem;
  letter-spacing: 0.1em;
  text-transform: uppercase;
}

.cc-trend-axis span {
  position: absolute;
  white-space: nowrap;
  translate: -50% 0;
}

.cc-trend-axis span:first-child { translate: 0 0; }
.cc-trend-axis span:last-child { translate: -100% 0; }

/* a short scene (phone in landscape) : the figure and the notes shrink, the curve keeps the room */
@container (block-size < 340px) {
  .cc-trend-value { font-size: clamp(1.75rem, 9cqb, 2.75rem); }
  .cc-trend-label,
  .cc-trend-period { font-size: 0.75rem; }
  .cc-trend-chart { min-block-size: 7rem; }
}

/* the curve draws itself, then the area and the last point appear — only when motion is welcome */
@media (prefers-reduced-motion: no-preference) {
  .cc-trend--draw .cc-trend-line {
    animation: cc-draw 2.2s cubic-bezier(0.65, 0, 0.35, 1) both;
    stroke-dasharray: 1;
  }

  .cc-trend--draw .cc-trend-area {
    animation: cc-fade 1.2s 1.2s ease-out both;
  }

  .cc-trend--draw .cc-trend-dot {
    animation: cc-pop 0.5s 2.1s ease-out both;
  }
}

@keyframes cc-draw {
  from { stroke-dashoffset: 1; }
  to { stroke-dashoffset: 0; }
}

@keyframes cc-fade {
  from { opacity: 0; }
}

@keyframes cc-pop {
  from { opacity: 0; scale: 0.2; }
}
</style>
