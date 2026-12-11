<script setup>
import { $platformApi } from '@/utils/platformApi'
import { formatDateTime } from '@/utils/datetime'
import { useByteFormat } from '@/composables/useByteFormat'

// ADR-963 addendum 3 — storage supervision of the whole SaaS (view_usage_monitoring) : exact registry volumes by
// nature, the dated measures of the last surveillance run (quarantine, volume capacity, anomalies) and the companies
// to watch, without opening each Company page. Volumes and counts only : no path, no document, no content.
const { t, te } = useI18n()
const { formatBytes, formatPercent } = useByteFormat()
const data = ref(null)
const loading = ref(true)
const watchOnly = ref(true)

const load = async () => {
  loading.value = true
  try { data.value = await $platformApi('/storage/overview') }
  catch { data.value = null }
  finally { loading.value = false }
}

onMounted(load)

const STATE_COLOR = { over: 'error', full: 'error', near: 'warning', normal: 'success', empty: 'secondary', unlimited: 'info' }
const SEVERITY_COLOR = { anomaly: 'error', metadata: 'warning', info: 'info' }
const totals = computed(() => data.value?.totals ?? {})
const run = computed(() => data.value?.last_run ?? null)
const anomalyLabel = type => te(`platformStorage.anomalyTypes.${type}`) ? t(`platformStorage.anomalyTypes.${type}`) : type

const kpis = computed(() => [
  { k: 'commercial', v: formatBytes(totals.value.commercial_bytes), icon: 'tabler-receipt', c: 'primary' },
  { k: 'attributable', v: formatBytes(totals.value.attributable_bytes), icon: 'tabler-building', c: 'info' },
  { k: 'platform', v: formatBytes(totals.value.platform_bytes), icon: 'tabler-server', c: 'secondary' },
  { k: 'retained', v: formatBytes(totals.value.retained_bytes), icon: 'tabler-archive', c: 'secondary' },
  { k: 'temporary', v: formatBytes(totals.value.temporary_bytes), icon: 'tabler-clock', c: 'secondary' },
  { k: 'quarantine', v: run.value?.quarantine_bytes == null ? t('platformStorage.unavailable') : formatBytes(run.value.quarantine_bytes), icon: 'tabler-shield-lock', c: 'warning', measured: true },
  { k: 'overQuota', v: totals.value.companies_over_quota ?? 0, icon: 'tabler-alert-triangle', c: (totals.value.companies_over_quota ?? 0) > 0 ? 'error' : 'success' },
  { k: 'volume', v: run.value?.volume_free_bytes == null ? t('platformStorage.unavailable') : t('platformStorage.volumeFree', { free: formatBytes(run.value.volume_free_bytes), total: formatBytes(run.value.volume_total_bytes) }), icon: 'tabler-device-sd-card', c: 'success', measured: true },
])

const companies = computed(() => (data.value?.companies ?? [])
  .filter(c => !watchOnly.value || ['near', 'full', 'over'].includes(c.state) || c.anomalies > 0))
</script>

<template>
  <div data-test="usage-section-storage">
    <div class="d-flex align-center justify-space-between flex-wrap gap-2 mt-6 mb-3">
      <h5 class="text-h5 d-flex align-center gap-2">
        <VIcon
          icon="tabler-database"
          size="22"
        /> {{ t('platformStorage.title') }}
      </h5>
      <span
        v-if="run"
        class="text-caption text-medium-emphasis"
      >{{ t('platformStorage.measuredAt', { date: formatDateTime(run.ran_at) }) }}</span>
    </div>

    <VSkeletonLoader
      v-if="loading && !data"
      type="image, table"
    />
    <template v-else-if="data">
      <VAlert
        v-if="!data.canonical"
        type="info"
        variant="tonal"
        density="compact"
        class="mb-3"
      >
        {{ t('platformStorage.legacyMode') }}
      </VAlert>

      <VRow class="match-height mb-2">
        <VCol
          v-for="kpi in kpis"
          :key="kpi.k"
          cols="12"
          sm="6"
          md="3"
        >
          <VCard>
            <VCardText class="d-flex flex-column gap-1">
              <VAvatar
                :color="kpi.c"
                variant="tonal"
                rounded
                size="38"
              >
                <VIcon
                  :icon="kpi.icon"
                  size="22"
                />
              </VAvatar>
              <div class="text-h6 mt-2">
                {{ kpi.v }}
              </div>
              <div class="text-caption text-medium-emphasis">
                {{ t(`platformStorage.kpi.${kpi.k}`) }}<span v-if="kpi.measured"> · {{ t('platformStorage.lastMeasure') }}</span>
              </div>
            </VCardText>
          </VCard>
        </VCol>
      </VRow>
      <p class="text-caption text-medium-emphasis mb-4">
        {{ t('platformStorage.scopeNote') }}
      </p>

      <VRow>
        <VCol
          cols="12"
          lg="4"
        >
          <VCard :title="t('platformStorage.reconciliation')">
            <VCardText>
              <div
                v-if="!run"
                class="text-body-2 text-medium-emphasis"
              >
                {{ t('platformStorage.notMeasured') }}
              </div>
              <template v-else>
                <div
                  v-if="!run.anomalies.length"
                  class="text-body-2 text-medium-emphasis"
                >
                  {{ t('platformStorage.noAnomaly') }}
                </div>
                <div
                  v-for="a in run.anomalies"
                  :key="a.type"
                  class="d-flex justify-space-between align-center text-body-2 mb-2"
                >
                  <span class="d-flex align-center gap-2">
                    <VBadge
                      dot
                      inline
                      :color="SEVERITY_COLOR[a.severity]"
                    />
                    {{ anomalyLabel(a.type) }}
                  </span>
                  <strong>{{ a.count }}</strong>
                </div>
                <div
                  v-if="run.orphan_bytes"
                  class="text-caption text-medium-emphasis mt-2"
                >
                  {{ t('platformStorage.orphanBytes', { size: formatBytes(run.orphan_bytes) }) }}
                </div>
                <div class="text-caption text-medium-emphasis mt-2">
                  {{ t('platformStorage.severityNote') }}
                </div>
              </template>
            </VCardText>
          </VCard>
        </VCol>
        <VCol
          cols="12"
          lg="8"
        >
          <VCard :title="t('platformStorage.companies')">
            <template #append>
              <VSwitch
                v-model="watchOnly"
                :label="t('platformStorage.watchOnly')"
                density="compact"
                hide-details
                data-test="storage-watch-only"
              />
            </template>
            <VTable
              v-if="companies.length"
              density="comfortable"
              data-test="storage-companies"
            >
              <thead>
                <tr>
                  <th>{{ t('common.company') }}</th>
                  <th class="text-end">
                    {{ t('platformStorage.commercial') }}
                  </th>
                  <th class="text-end">
                    {{ t('platformStorage.measures.physical') }}
                  </th>
                  <th>{{ t('platformStorage.stateLabel') }}</th>
                  <th class="text-end">
                    {{ t('platformStorage.anomalies') }}
                  </th>
                </tr>
              </thead>
              <tbody>
                <tr
                  v-for="c in companies"
                  :key="c.id"
                >
                  <td>
                    <RouterLink :to="`/platform/companies/${c.id}/billing`">
                      {{ c.name }}
                    </RouterLink>
                  </td>
                  <td class="text-end">
                    {{ formatBytes(c.used_bytes) }}<span
                      v-if="c.limit_bytes"
                      class="text-medium-emphasis"
                    > / {{ formatBytes(c.limit_bytes) }}</span>
                  </td>
                  <td class="text-end">
                    {{ formatBytes(c.physical_bytes) }}
                  </td>
                  <td>
                    <VChip
                      size="small"
                      label
                      :color="STATE_COLOR[c.state]"
                    >
                      {{ t(`platformStorage.state.${c.state}`) }}<span v-if="c.percentage !== null">&nbsp;· {{ formatPercent(c.percentage) }} %</span>
                    </VChip>
                  </td>
                  <td class="text-end">
                    {{ c.anomalies }}
                  </td>
                </tr>
              </tbody>
            </VTable>
            <VCardText
              v-else
              class="text-center py-8 text-medium-emphasis"
            >
              {{ watchOnly ? t('platformStorage.nothingToWatch') : t('platformStorage.noCompany') }}
            </VCardText>
          </VCard>
        </VCol>
      </VRow>
    </template>
  </div>
</template>
