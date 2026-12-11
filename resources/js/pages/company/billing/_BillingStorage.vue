<script setup>
// ADR-963 addendum 3 — "Stockage inclus" of the subscription : the canonical commercial counter only (quota, use,
// remaining, overage, categories). No path, no technical file, no infrastructure detail is ever shown to the Company.
import { useByteFormat } from '@/composables/useByteFormat'

const props = defineProps({
  storage: { type: Object, default: () => ({}) },
})

const { t, te } = useI18n()
const { formatBytes, formatPercent } = useByteFormat()

const state = computed(() => props.storage.state ?? 'empty')
const unlimited = computed(() => state.value === 'unlimited')
const color = computed(() => ({ over: 'error', full: 'error', near: 'warning' })[state.value] ?? 'primary')
const categories = computed(() => props.storage.categories ?? [])
const categoryLabel = key => te(`companyStorage.categories.${key}`) ? t(`companyStorage.categories.${key}`) : t('companyStorage.categories.other')

const alert = computed(() => {
  if (state.value === 'near')
    return { type: 'warning', text: t('companyStorage.near') }
  if (state.value === 'full')
    return { type: 'error', text: t('companyStorage.full') }
  if (state.value === 'over')
    return { type: 'error', text: t('companyStorage.over', { over: formatBytes(props.storage.over_bytes) }) }

  return null
})
</script>

<template>
  <div data-test="company-storage-included">
    <div class="d-flex justify-space-between text-body-2 mb-1">
      <span id="company-storage-label">{{ t('companyStorage.title') }}</span>
      <span>
        {{ formatBytes(storage.used_bytes) }}
        /
        {{ unlimited ? t('companyPlan.unlimited') : formatBytes(storage.limit_bytes) }}
      </span>
    </div>
    <VProgressLinear
      v-if="!unlimited"
      :model-value="Math.min(100, storage.percentage ?? 0)"
      :color="color"
      rounded
      height="6"
      aria-labelledby="company-storage-label"
      :aria-valuetext="t('companyStorage.percentUsed', { percent: formatPercent(storage.percentage) })"
    />
    <div class="d-flex justify-space-between text-caption text-medium-emphasis mt-1">
      <span v-if="state === 'empty'">{{ t('companyStorage.empty') }}</span>
      <span v-else-if="!unlimited">{{ t('companyStorage.percentUsed', { percent: formatPercent(storage.percentage) }) }}</span>
      <span v-else />
      <span v-if="!unlimited && state !== 'over'">{{ t('companyStorage.remaining', { size: formatBytes(storage.remaining_bytes) }) }}</span>
    </div>

    <VAlert
      v-if="alert"
      data-test="company-storage-alert"
      :type="alert.type"
      variant="tonal"
      density="compact"
      class="mt-3 text-body-2"
    >
      {{ alert.text }}
    </VAlert>

    <div
      v-if="categories.length"
      class="mt-3"
    >
      <div class="text-caption text-medium-emphasis mb-1">
        {{ t('companyStorage.breakdown') }}
      </div>
      <div
        v-for="c in categories"
        :key="c.key"
        class="d-flex justify-space-between text-body-2"
      >
        <span>{{ categoryLabel(c.key) }}</span>
        <span>{{ formatBytes(c.bytes) }}</span>
      </div>
    </div>
  </div>
</template>
