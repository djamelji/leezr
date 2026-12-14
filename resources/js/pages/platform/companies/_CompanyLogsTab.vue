<script setup>
import AppEmptyState from '@/components/app/AppEmptyState.vue'
import { auditSeverityColor } from '@/utils/auditSeverity'
/**
 * Company Logs Tab — Extracted from audit/index.vue (company tab)
 * ADR-446: Moved from supervision/ to companies/
 * Pattern: VDataTable with show-expand
 * ADR-381
 */
import { usePlatformAuditStore } from '@/modules/platform-admin/audit/audit.store'
import { formatDateTime } from '@/utils/datetime'

// ADR-962.36 — opened on one company from its page (`company-id`) ; the filter can be cleared
// M-C.2 : `embedded` — inside the Company record's Log tab : the company is fixed (no chip to clear, no company column)
const props = defineProps({ companyId: { type: Number, default: null }, embedded: { type: Boolean, default: false } })
const router = useRouter()
const route = useRoute()
const clearCompany = () => router.replace({ query: { ...route.query, company: undefined } })
const { t } = useI18n()
const auditStore = usePlatformAuditStore()
const isLoading = ref(true)

// Filters
const filterAction = ref('')
const filterSeverity = ref('')

const severityOptions = [
  { title: t('audit.allSeverities'), value: '' },
  { title: t('audit.info'), value: 'info' },
  { title: t('audit.warning'), value: 'warning' },
  { title: t('audit.critical'), value: 'critical' },
]


const headers = computed(() => [
  { title: t('audit.timestamp'), key: 'created_at', width: '180px' },
  ...(props.embedded ? [] : [{ title: t('audit.companyId'), key: 'company_id', width: '100px' }]),
  { title: t('audit.action'), key: 'action' },
  { title: t('audit.actorType'), key: 'actor_type', width: '100px' },
  { title: t('audit.target'), key: 'target_type', width: '120px' },
  { title: t('audit.targetId'), key: 'target_id', width: '100px' },
  { title: t('audit.severity'), key: 'severity', width: '100px' },
  { title: t('audit.details'), key: 'data-table-expand', width: '80px' },
])

const expanded = ref([])

const buildParams = (page = 1) => {
  const params = { page, per_page: 25 }

  if (filterAction.value) params.action = filterAction.value
  if (filterSeverity.value) params.severity = filterSeverity.value
  if (props.companyId) params.company_id = props.companyId

  return params
}

const loadData = async (page = 1) => {
  isLoading.value = true
  try {
    await auditStore.fetchCompanyLogs(buildParams(page))
  }
  finally {
    isLoading.value = false
  }
}

watch([filterAction, filterSeverity], () => loadData())

onMounted(async () => {
  await Promise.all([
    loadData(),
    auditStore.fetchActions(),
  ])
})

const actionOptions = computed(() => [
  { title: t('audit.allActions'), value: '' },
  ...auditStore.actions.map(a => ({ title: a, value: a })),
])
</script>

<template>
  <section>
    <VChip
      v-if="companyId && !embedded"
      closable
      color="primary"
      variant="tonal"
      class="mb-4"
      data-test="audit-company-filter"
      @click:close="clearCompany"
    >
      {{ t('audit.companyFilter', { id: companyId }) }}
    </VChip>
    <VCard>
      <!-- Filters -->
      <VCardText class="d-flex gap-4">
        <AppSelect
          v-model="filterAction"
          :items="actionOptions"
          :label="t('audit.filterByAction')"
          clearable
          style="max-inline-size: 250px;"
        />
        <AppSelect
          v-model="filterSeverity"
          :items="severityOptions"
          :label="t('audit.filterBySeverity')"
          clearable
          style="max-inline-size: 200px;"
        />
      </VCardText>

      <VDataTable
        v-model:expanded="expanded"
        :headers="headers"
        :items="auditStore.companyLogs"
        :loading="isLoading"
        :items-per-page="-1"
        hide-default-footer
        show-expand
        item-value="id"
      >
        <template #item.created_at="{ item }">
          <span class="text-body-2 text-no-wrap">{{ formatDateTime(item.created_at) }}</span>
        </template>

        <template #item.action="{ item }">
          <code class="text-body-2">{{ item.action }}</code>
        </template>

        <template #item.actor_type="{ item }">
          <VChip
            size="small"
            variant="tonal"
            :color="item.actor_type === 'admin' ? 'primary' : 'secondary'"
          >
            {{ item.actor_type }}
          </VChip>
        </template>

        <template #item.severity="{ item }">
          <VChip
            size="small"
            variant="tonal"
            :color="auditSeverityColor(item.severity)"
          >
            {{ item.severity }}
          </VChip>
        </template>

        <template #expanded-row="{ columns, item }">
          <tr>
            <td :colspan="columns.length">
              <div class="pa-4">
                <!--
                  M-C.1 : Platform reads a company's log through an explicit projection \u2014 the details of an HR or
                  unlisted event stay the company's own (no network trace of its members either)
                -->
                <VAlert
                  v-if="item.details_withheld"
                  type="info"
                  variant="tonal"
                  density="compact"
                  class="mb-2"
                  data-test="audit-details-withheld"
                >
                  {{ t('audit.detailsWithheld') }}
                </VAlert>
                <div
                  v-if="item.diff_before || item.diff_after"
                  class="d-flex gap-4"
                >
                  <VCard
                    v-if="item.diff_before"
                    variant="outlined"
                    class="flex-grow-1"
                  >
                    <VCardTitle class="text-body-2 pa-2">
                      {{ t('audit.diffBefore') }}
                    </VCardTitle>
                    <VCardText class="pa-2">
                      <pre class="text-caption">{{ JSON.stringify(item.diff_before, null, 2) }}</pre>
                    </VCardText>
                  </VCard>
                  <VCard
                    v-if="item.diff_after"
                    variant="outlined"
                    class="flex-grow-1"
                  >
                    <VCardTitle class="text-body-2 pa-2">
                      {{ t('audit.diffAfter') }}
                    </VCardTitle>
                    <VCardText class="pa-2">
                      <pre class="text-caption">{{ JSON.stringify(item.diff_after, null, 2) }}</pre>
                    </VCardText>
                  </VCard>
                </div>
                <div
                  v-if="item.metadata"
                  class="mt-2"
                >
                  <strong class="text-caption">Metadata:</strong>
                  <pre class="text-caption">{{ JSON.stringify(item.metadata, null, 2) }}</pre>
                </div>
              </div>
            </td>
          </tr>
        </template>

        <template #no-data>
          <AppEmptyState
            compact
            :title="t('audit.noLogs')"
          />
        </template>
      </VDataTable>

      <!-- Pagination -->
      <VCardText
        v-if="auditStore.companyLogsPagination.last_page > 1"
        class="d-flex justify-center"
      >
        <VPagination
          :model-value="auditStore.companyLogsPagination.current_page"
          :length="auditStore.companyLogsPagination.last_page"
          @update:model-value="loadData"
        />
      </VCardText>
    </VCard>
  </section>
</template>
