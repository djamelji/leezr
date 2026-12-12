<script setup>
/**
 * ADR-967.6 (LC-1) — Platform › Live Cockpit › Indicators : the catalog of measures, with their values for the rights
 * of the operator. Composed per ADR-782 : AppPageHeader, AppStatStrip (selectable : a cell filters by quality),
 * AppStatusText ; filters row + VDataTable (client side : the catalog is small and complete) with expandable detail
 * (definition, period, source, freshness, reason). No section of later phases is shown.
 * Modern Web Guidance : responsive-table (a named table region, keyboard reachable) ; values formatted with Intl.
 */
import { $platformApi } from '@/utils/platformApi'
import AppPageHeader from '@/components/app/AppPageHeader.vue'
import AppStatStrip from '@/components/app/AppStatStrip.vue'
import AppStatusText from '@/components/app/AppStatusText.vue'

definePage({
  meta: {
    layout: 'platform',
    platform: true,
    module: 'platform.live_cockpit',
    permission: 'view_live_cockpit',
  },
})

const { t, locale } = useI18n()

const catalog = ref([])
const values = ref({})
const isLoading = ref(true)
const loadError = ref(false)
const searchQuery = ref('')
const selectedFamily = ref()
const selectedQuality = ref()
const expanded = ref([])
const now = ref(Date.now())
let timer = null

const FAMILIES = ['commercial', 'finance', 'activity', 'technical']
const QUALITIES = ['canonical', 'estimated', 'unavailable']

const load = async () => {
  loadError.value = false
  try {
    if (!catalog.value.length) {
      const c = await $platformApi('/cockpit/metrics/catalog')

      catalog.value = c.metrics
    }
    const v = await $platformApi('/cockpit/metrics')

    values.value = Object.fromEntries(v.metrics.map(m => [m.key, m]))
  }
  catch {
    loadError.value = true
  }
  finally {
    isLoading.value = false
    now.value = Date.now()
  }
}

const tick = () => {
  now.value = Date.now()
  if (document.visibilityState === 'visible')
    load()
}

onMounted(() => { load(); timer = setInterval(tick, 30000) })
onBeforeUnmount(() => clearInterval(timer))

// The quality shown is the one of the LAST value (a resolver may downgrade it, e.g. several currencies)
const rows = computed(() => catalog.value.map(m => {
  const v = values.value[m.key]

  return { ...m, quality: v?.quality ?? m.quality, reason: v ? v.reason : m.reason, v, label: t(`liveCockpit.metrics.${m.key}.label`) }
}))

const filtered = computed(() => {
  const q = searchQuery.value.trim().toLocaleLowerCase(locale.value)

  return rows.value.filter(r => (!selectedFamily.value || r.family === selectedFamily.value)
    && (!selectedQuality.value || r.quality === selectedQuality.value)
    && (!q || r.label.toLocaleLowerCase(locale.value).includes(q)))
})

const count = quality => rows.value.filter(r => r.quality === quality).length

const stripItems = computed(() => [
  ...QUALITIES.map(q => ({
    key: q,
    label: t(`liveCockpit.quality.${q}`),
    value: catalog.value.length ? count(q) : '—',
    tone: qualityTone(q),
    active: selectedQuality.value === q,
    dataTest: `cockpit-strip-${q}`,
  })),
  {
    key: 'stale',
    label: t('liveCockpit.freshness.staleOrError'),
    value: catalog.value.length ? rows.value.filter(r => r.v && (r.v.freshness === 'stale' || r.v.error)).length : '—',
    tone: 'muted',
    dataTest: 'cockpit-strip-stale',
  },
])

const onStrip = key => {
  if (QUALITIES.includes(key))
    selectedQuality.value = selectedQuality.value === key ? undefined : key
}

const qualityTone = q => ({ canonical: 'success', estimated: 'warning', unavailable: 'info' }[q] || 'info')

const familyOptions = computed(() => FAMILIES.map(f => ({ title: t(`liveCockpit.family.${f}`), value: f })))
const qualityOptions = computed(() => QUALITIES.map(q => ({ title: t(`liveCockpit.quality.${q}`), value: q })))

const headers = computed(() => [
  { title: t('liveCockpit.columns.metric'), key: 'label' },
  { title: t('liveCockpit.columns.family'), key: 'family' },
  { title: t('liveCockpit.columns.quality'), key: 'quality' },
  { title: t('liveCockpit.columns.value'), key: 'value', sortable: false },
  { title: t('liveCockpit.columns.freshness'), key: 'freshness', sortable: false },
  { title: '', key: 'data-table-expand', sortable: false },
])

// ── Formatting (Intl, locale of the interface) ─────────────────────────────
const nf = computed(() => new Intl.NumberFormat(locale.value))
const money = (cents, currency) => new Intl.NumberFormat(locale.value, { style: 'currency', currency }).format(cents / 100)
const rtf = computed(() => new Intl.RelativeTimeFormat(locale.value, { numeric: 'auto' }))

const formatValue = r => {
  const v = r.v
  if (!v)
    return isLoading.value ? '…' : '—'
  if (v.error && v.value === null && v.by_currency === null)
    return t('liveCockpit.value.error')
  if (v.quality === 'unavailable')
    return t('liveCockpit.value.unavailable')
  if (r.unit === 'money') {
    const entries = Object.entries(v.by_currency || {})

    return entries.length ? entries.map(([c, n]) => money(n, c)).join(' · ') : t('liveCockpit.value.noAmount')
  }
  if (r.unit === 'state')
    return t(`liveCockpit.state.${v.value}`)
  if (r.unit === 'breakdown') {
    const entries = Object.entries(v.value || {})

    return entries.length ? entries.map(([k, n]) => `${t(`liveCockpit.companyStatus.${k}`, k)} ${nf.value.format(n)}`).join(' · ') : nf.value.format(0)
  }
  if (r.unit === 'series') {
    const s = v.value?.series || []

    return t('liveCockpit.value.series', { n: s.length, last: s.length && v.value.currency ? money(s[s.length - 1], v.value.currency) : '—' })
  }

  return nf.value.format(v.value)
}

const ago = iso => {
  if (!iso)
    return '—'
  const s = Math.round((new Date(iso).getTime() - now.value) / 1000)

  return Math.abs(s) < 60 ? rtf.value.format(s, 'second') : rtf.value.format(Math.round(s / 60), 'minute')
}

const freshnessDetail = item => item.quality === 'unavailable' ? '—' : [t('liveCockpit.detail.ttl', { s: item.ttl }), item.v?.as_of ? t('liveCockpit.detail.computedAt', { at: new Date(item.v.as_of).toLocaleString(locale.value) }) : null].filter(Boolean).join(' · ')

const freshnessTone = v => (v?.error ? 'error' : v?.freshness === 'stale' ? 'warning' : 'success')
const freshnessText = v => (v?.error ? t('liveCockpit.freshness.error') : v?.freshness === 'stale' ? t('liveCockpit.freshness.stale') : t('liveCockpit.freshness.fresh'))
</script>

<template>
  <section>
    <AppPageHeader
      :eyebrow="t('liveCockpit.title')"
      :title="t('liveCockpit.metricsTitle')"
      :description="t('liveCockpit.metricsDescription')"
      data-test="cockpit-header"
    />

    <AppStatStrip
      :items="stripItems"
      :loading="isLoading"
      :aria-label="t('liveCockpit.stripLabel')"
      selectable
      class="mb-6"
      @select="onStrip"
    />

    <VCard>
      <VCardText class="d-flex flex-wrap gap-4">
        <AppTextField
          v-model="searchQuery"
          :placeholder="t('liveCockpit.search')"
          :aria-label="t('liveCockpit.search')"
          type="search"
          style="inline-size: 15.625rem;"
          data-test="cockpit-search"
        />
        <AppSelect
          v-model="selectedFamily"
          :placeholder="t('liveCockpit.filterFamily')"
          :aria-label="t('liveCockpit.filterFamily')"
          :items="familyOptions"
          clearable
          clear-icon="tabler-x"
          style="inline-size: 12rem;"
          data-test="cockpit-family"
        />
        <AppSelect
          v-model="selectedQuality"
          :placeholder="t('liveCockpit.filterQuality')"
          :aria-label="t('liveCockpit.filterQuality')"
          :items="qualityOptions"
          clearable
          clear-icon="tabler-x"
          style="inline-size: 12rem;"
          data-test="cockpit-quality"
        />
      </VCardText>

      <VAlert
        v-if="loadError"
        type="error"
        variant="tonal"
        class="mx-6 mb-4"
        role="alert"
      >
        {{ t('liveCockpit.loadError') }}
      </VAlert>

      <VDivider />

      <VDataTable
        v-model:expanded="expanded"
        :items="filtered"
        :headers="headers"
        :loading="isLoading"
        :items-per-page="-1"
        item-value="key"
        :no-data-text="t('liveCockpit.empty')"
        :aria-label="t('liveCockpit.tableLabel')"
        show-expand
        hide-default-footer
        class="text-no-wrap"
        data-test="cockpit-table"
      >
        <template #item.label="{ item }">
          <span
            class="font-weight-medium"
            :data-test="`cockpit-row-${item.key}`"
          >{{ item.label }}</span>
        </template>

        <template #item.family="{ item }">
          {{ t(`liveCockpit.family.${item.family}`) }}
        </template>

        <template #item.quality="{ item }">
          <AppStatusText
            :tone="qualityTone(item.quality)"
            :text="t(`liveCockpit.quality.${item.quality}`)"
          />
        </template>

        <template #item.value="{ item }">
          <span
            :class="{ 'text-disabled': item.quality === 'unavailable' }"
            :data-test="`cockpit-value-${item.key}`"
          >{{ formatValue(item) }}</span>
        </template>

        <template #item.freshness="{ item }">
          <AppStatusText
            v-if="item.v && item.quality !== 'unavailable'"
            :tone="freshnessTone(item.v)"
            :text="`${freshnessText(item.v)} · ${ago(item.v.as_of)}`"
          />
          <span
            v-else
            class="text-disabled"
          >—</span>
        </template>

        <template #expanded-row="{ columns, item }">
          <tr>
            <td :colspan="columns.length">
              <dl
                class="py-4 cockpit-detail"
                :data-test="`cockpit-detail-${item.key}`"
              >
                <dt>{{ t('liveCockpit.detail.definition') }}</dt>
                <dd>{{ t(`liveCockpit.metrics.${item.key}.definition`) }}</dd>
                <dt>{{ t('liveCockpit.detail.period') }}</dt>
                <dd>{{ t(`liveCockpit.period.${item.period}`) }}</dd>
                <template v-if="item.reason">
                  <dt>{{ item.quality === 'estimated' ? t('liveCockpit.detail.estimate') : t('liveCockpit.detail.reason') }}</dt>
                  <dd>{{ t(`liveCockpit.reasons.${item.reason}`) }}</dd>
                </template>
                <dt>{{ t('liveCockpit.detail.source') }}</dt>
                <dd>{{ item.source }}</dd>
                <dt>{{ t('liveCockpit.detail.freshness') }}</dt>
                <dd>{{ freshnessDetail(item) }}</dd>
              </dl>
            </td>
          </tr>
        </template>
      </VDataTable>
    </VCard>
  </section>
</template>

<style scoped>
.cockpit-detail { display: grid; gap: 4px 24px; grid-template-columns: max-content 1fr; margin: 0; }
.cockpit-detail dt { color: rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity)); }
.cockpit-detail dd { margin: 0; white-space: normal; }
</style>
