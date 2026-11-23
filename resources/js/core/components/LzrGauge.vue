<script setup>
// Leezr Premium — jauge radiale avec seuils sémantiques (Phase 0, ADR-741 ; fiabilisée ADR-745).
import { computed, onMounted, onBeforeUnmount, ref } from 'vue'
import { useTheme } from 'vuetify'
import VueApexCharts from 'vue3-apexcharts'

const props = defineProps({
  value: { type: Number, default: 0 },        // 0..100
  label: { type: String, default: '' },
  height: { type: [Number, String], default: 200 },
  // seuils : en dessous de `danger` => error, en dessous de `warn` => warning, sinon success
  danger: { type: Number, default: 50 },
  warn: { type: Number, default: 80 },
  invert: { type: Boolean, default: false },   // true : un score BAS est mauvais (taux de conformité)
})

// Rendu stable en cellule de grille (ADR-745) : monter quand la largeur est mesurable,
// piloter par prop réactif, pas d'animation (évite le clignotement blanc au resize/capture).
const hostRef = ref(null)
const measuredW = ref(0)
let ro = null
const ready = computed(() => measuredW.value > 0)
// ADR-813 — a width/height change remounts the gauge (vue3-apexcharts 1.5.3 destroys without recreating).
onMounted(() => {
  if (!hostRef.value) return
  ro = new ResizeObserver(entries => {
    const w = Math.round(entries[0]?.contentRect?.width || 0)
    if (w) measuredW.value = w
  })
  ro.observe(hostRef.value)
})
onBeforeUnmount(() => { if (ro) ro.disconnect() })

const vuetifyTheme = useTheme()
const tc = computed(() => vuetifyTheme.current.value.colors)

const severity = computed(() => {
  const v = props.value
  if (props.invert) {
    if (v < props.danger) return 'error'
    if (v < props.warn) return 'warning'

    return 'success'
  }
  if (v > props.warn) return 'error'
  if (v > props.danger) return 'warning'

  return 'success'
})

const color = computed(() => tc.value[severity.value])

const options = computed(() => ({
  chart: { sparkline: { enabled: true }, fontFamily: 'inherit', animations: { enabled: false }, redrawOnParentResize: false, redrawOnWindowResize: false }, // ADR-889 : remounted on measured width (key), never redrawn on a collapsed parent
  colors: [color.value],
  plotOptions: {
    radialBar: {
      hollow: { size: '62%' },
      track: { background: `rgba(${['error', 'warning', 'success'].includes(severity.value) ? '0,0,0' : '0,0,0'},0.08)`, strokeWidth: '100%' },
      dataLabels: {
        name: { show: !!props.label, fontSize: '13px', offsetY: 22, color: tc.value['on-surface'] },
        value: { fontSize: '28px', fontWeight: 600, offsetY: -14, color: color.value, formatter: v => `${Math.round(v)}%` },
      },
    },
  },
  stroke: { lineCap: 'round' },
  labels: props.label ? [props.label] : [],
}))

const series = computed(() => [Math.max(0, Math.min(100, props.value))])
</script>

<template>
  <div ref="hostRef" class="lzr-gauge-host" :style="{ inlineSize: '100%', blockSize: typeof height === 'number' ? height + 'px' : height }">
    <VueApexCharts v-if="ready" :key="`${measuredW}-${height}`" type="radialBar" :width="measuredW" :height="height" :options="options" :series="series" />
  </div>
</template>
