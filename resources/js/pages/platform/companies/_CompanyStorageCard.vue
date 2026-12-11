<script setup>
import { $platformApi } from '@/utils/platformApi'
import { formatDateTime } from '@/utils/datetime'
import { useByteFormat } from '@/composables/useByteFormat'

// ADR-963 addendum 3 — « Stockage » of one Company (read-only, view_companies) : the commercial counter the Company sees,
// then what Leezr keeps physically for it (out-of-quota retention, temporary files, reservations) and the anomalies of
// the last surveillance run. Volumes and counts only : no path, no document name, no content.
const props = defineProps({ companyId: { type: Number, required: true } })

const { t, te } = useI18n()
const { formatBytes, formatPercent } = useByteFormat()
const data = ref(null)

const load = async () => {
  try { data.value = await $platformApi(`/companies/${props.companyId}/storage`) }
  catch { data.value = null }
}

onMounted(load)

const STATE_COLOR = { over: 'error', full: 'error', near: 'warning', normal: 'success', empty: 'secondary', unlimited: 'info' }
const SEVERITY_COLOR = { anomaly: 'error', metadata: 'warning', info: 'info' }
const c = computed(() => data.value?.commercial ?? {})
const unlimited = computed(() => c.value.state === 'unlimited')
const cat = key => te(`companyStorage.categories.${key}`) ? t(`companyStorage.categories.${key}`) : key

const rows = computed(() => [
  { k: 'physical', v: data.value.physical_bytes },
  { k: 'retained', v: data.value.retained_bytes },
  { k: 'unreferenced', v: data.value.unreferenced_bytes },
  { k: 'temporary', v: data.value.temporary_bytes },
  { k: 'reserved', v: data.value.reserved_bytes },
])
</script>

<template>
  <VCard
    v-if="data"
    flat
    border
    class="mb-4"
    data-test="company-storage"
  >
    <VCardItem
      :title="t('platformStorage.companyTitle')"
      :subtitle="t('platformStorage.companyHint')"
    >
      <template #prepend>
        <VIcon icon="tabler-database" />
      </template>
      <template #append>
        <VChip
          size="small"
          label
          :color="STATE_COLOR[c.state] ?? 'secondary'"
        >
          {{ t(`platformStorage.state.${c.state ?? 'empty'}`) }}
        </VChip>
      </template>
    </VCardItem>
    <VCardText>
      <VRow>
        <VCol
          cols="12"
          md="6"
        >
          <div class="d-flex justify-space-between text-body-2 mb-1">
            <span id="platform-company-storage-label">{{ t('platformStorage.commercial') }}</span>
            <span>{{ formatBytes(c.used_bytes) }} / {{ unlimited ? t('companyPlan.unlimited') : formatBytes(c.limit_bytes) }}</span>
          </div>
          <VProgressLinear
            v-if="!unlimited"
            :model-value="Math.min(100, c.percentage ?? 0)"
            :color="STATE_COLOR[c.state] === 'success' ? 'primary' : STATE_COLOR[c.state]"
            rounded
            height="6"
            aria-labelledby="platform-company-storage-label"
          />
          <div class="d-flex justify-space-between text-caption text-medium-emphasis mt-1">
            <span v-if="!unlimited">{{ t('companyStorage.percentUsed', { percent: formatPercent(c.percentage) }) }}</span>
            <span v-if="c.over_bytes > 0">{{ t('platformStorage.over', { size: formatBytes(c.over_bytes) }) }}</span>
            <span v-else-if="!unlimited">{{ t('companyStorage.remaining', { size: formatBytes(c.remaining_bytes) }) }}</span>
          </div>

          <div
            v-if="data.categories.length"
            class="mt-4"
          >
            <div class="text-caption text-medium-emphasis mb-1">
              {{ t('platformStorage.physicalByCategory') }}
            </div>
            <div
              v-for="x in data.categories"
              :key="x.key"
              class="d-flex justify-space-between text-body-2"
            >
              <span>{{ cat(x.key) }}</span><span>{{ formatBytes(x.bytes) }}</span>
            </div>
          </div>
        </VCol>
        <VCol
          cols="12"
          md="6"
        >
          <div
            v-for="r in rows"
            :key="r.k"
            class="d-flex justify-space-between text-body-2 mb-1"
          >
            <span>{{ t(`platformStorage.measures.${r.k}`) }}</span><span>{{ formatBytes(r.v) }}</span>
          </div>

          <div class="text-caption text-medium-emphasis mt-4 mb-1">
            {{ t('platformStorage.anomalies') }}
            <span v-if="data.measured_at">· {{ t('platformStorage.measuredAt', { date: formatDateTime(data.measured_at) }) }}</span>
          </div>
          <div
            v-if="!data.measured_at"
            class="text-body-2 text-medium-emphasis"
          >
            {{ t('platformStorage.notMeasured') }}
          </div>
          <div
            v-else-if="!data.anomalies.length"
            class="text-body-2 text-medium-emphasis"
          >
            {{ t('platformStorage.noAnomaly') }}
          </div>
          <div
            v-else
            class="d-flex flex-wrap gap-2"
          >
            <VChip
              v-for="a in data.anomalies"
              :key="a.type"
              size="small"
              label
              :color="SEVERITY_COLOR[a.severity]"
            >
              {{ te(`platformStorage.anomalyTypes.${a.type}`) ? t(`platformStorage.anomalyTypes.${a.type}`) : a.type }} · {{ a.count }}
            </VChip>
          </div>
        </VCol>
      </VRow>
    </VCardText>
  </VCard>
</template>
