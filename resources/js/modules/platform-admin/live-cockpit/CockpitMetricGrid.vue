<script setup>
/**
 * ADR-967.8 (LC-1.2) — the granted metrics of a screen, as a responsive grid of AppKpiTile (the project's KPI tile,
 * size-aware, ADR-855/856) : label, value (Intl, money per currency), quality and freshness in words. Reused by LC-3.
 * Values are never invented : not measured → « — » with the reason ; calculation error → the tile's error state ;
 * `stale` (connection lost) keeps the last authorised values but says they are no longer refreshed.
 * Modern Web Guidance : card (one article per value, content order), css-layout (auto-fill grid, no media queries).
 */
import AppKpiTile from '@/components/app/AppKpiTile.vue'
import { useCockpitFormat } from './useCockpitFormat'

const props = defineProps({
  metrics: { type: Array, required: true }, // value objects of /cockpit/metrics (key, unit, quality, freshness, …)
  loading: { type: Boolean, default: false },
  stale: { type: Boolean, default: false },
})

const { t, te } = useI18n()
const { formatValue, freshnessText } = useCockpitFormat()

const ICONS = { commercial: 'tabler-building-store', finance: 'tabler-currency-euro', activity: 'tabler-users', technical: 'tabler-server' }

const tiles = computed(() => props.metrics.map(m => {
  const unavailable = m.quality === 'unavailable'
  const broken = m.error && m.value === null && m.by_currency === null

  return {
    key: m.key,
    label: t(`liveCockpit.metrics.${m.key}.label`),
    icon: ICONS[m.family] || 'tabler-chart-line',
    value: unavailable || broken ? null : formatValue(m.unit, m),
    error: broken,
    emptyHint: unavailable && m.reason && te(`liveCockpit.reasons.${m.reason}`) ? t(`liveCockpit.reasons.${m.reason}`) : t('liveCockpit.value.unavailable'),
    context: unavailable ? '' : [t(`liveCockpit.quality.${m.quality}`), props.stale ? t('devices.display.notRefreshed') : freshnessText(m)].join(' · '),
  }
}))
</script>

<template>
  <div
    class="cockpit-grid"
    :class="{ 'cockpit-grid--stale': stale }"
    data-test="cockpit-grid"
  >
    <article
      v-for="tile in tiles"
      :key="tile.key"
      :data-test="`cockpit-tile-${tile.key}`"
      :aria-label="tile.label"
    >
      <AppKpiTile
        :label="tile.label"
        :icon="tile.icon"
        :value="tile.value"
        :error="tile.error"
        :empty-hint="tile.emptyHint"
        :context="tile.context"
        :loading="loading"
      />
    </article>
  </div>
</template>

<style scoped>
.cockpit-grid {
  display: grid;
  gap: 1.25rem;
  grid-template-columns: repeat(auto-fill, minmax(min(100%, 20rem), 1fr));
}

.cockpit-grid > article {
  min-block-size: 9rem;
}

.cockpit-grid--stale > article {
  opacity: 0.7;
}
</style>
