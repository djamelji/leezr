<script setup>
import AppPageHeader from '@/components/app/AppPageHeader.vue'
import { useAppToast } from '@/composables/useAppToast'
import StatusChip from '@/core/components/StatusChip.vue'
import { useDsnStore } from '@/modules/company/workforce/dsn.store'
import PayrollRunPicker from '@/components/workforce/PayrollRunPicker.vue'

// ADR-962.35 (C-045 → C-055) — the DSN declarations live in ONE place : Paie › Déclarations (this view, gated there by
// `workforce.payroll_export`, the right of every DSN data endpoint since ANO-014). `/company/workforce/dsn` resolves here.
// `embedded` kept for its header/export layout.
defineProps({ embedded: { type: Boolean, default: false } })

const { t, locale } = useI18n()
const { toast } = useAppToast()
const router = useRouter()
const store = useDsnStore()

// Honest gateway capability — the UI must never present a simulated submit/accept
// as an official filing (ADR-681).
const capability = computed(() => store.capability)
const realTransmission = computed(() => capability.value?.real_transmission === true)
const capabilityBanner = computed(() => {
  const mode = capability.value?.mode
  const map = {
    disabled: { type: 'warning', text: t('dsn.capability.disabled') },
    simulation: { type: 'warning', text: t('dsn.capability.simulation') },
    file: { type: 'info', text: t('dsn.capability.file') },
    sandbox: { type: 'info', text: t('dsn.capability.sandbox') },
    production: { type: 'success', text: t('dsn.capability.production') },
  }
  return map[mode] ?? map.disabled
})
// M-D.1 : the ROW says how it was filed (transmission_kind) — a simulated acceptance stays a simulation even after the
// platform switches to real sending ; the global setting is only a fallback for a row filed before M-D.1 without it.
const statusLabel = item => {
  // M-D.2 : no answer in the follow-up delay is not a refusal by the organisation
  if (item.status === 'rejected' && item.gateway_status === 'poll_timeout')
    return t('dsn.workflow.noAnswer')
  const base = t(`dsn.statuses.${item.status}`)
  if (!['submitted', 'accepted'].includes(item.status))
    return base
  const kind = item.transmission_kind // M-D.1 : never assumed from the platform's current setting
  if (!kind || kind === 'production')
    return base
  if (kind === 'unknown')
    return `${base} ${t('dsn.capability.unknownSuffix')}`
  if (kind === 'simulation')
    return `${base} ${t('dsn.capability.simulatedSuffix')}`
  if (kind === 'sandbox')
    return `${base} ${t('dsn.capability.sandboxSuffix')}`

  return base
}

// ── Table state ──────────────────────────────────────────────
const statusFilter = ref(null)
const periodMonthFilter = ref(null)
const options = ref({ page: 1, itemsPerPage: 15 })
const loading = ref(false)

const statusOptions = [
  { title: t('dsn.statuses.draft'), value: 'draft' },
  { title: t('dsn.statuses.validated'), value: 'validated' },
  { title: t('dsn.statuses.exported'), value: 'exported' },
  { title: t('dsn.statuses.submitted'), value: 'submitted' },
  { title: t('dsn.statuses.accepted'), value: 'accepted' },
  { title: t('dsn.statuses.rejected'), value: 'rejected' },
]

const headers = computed(() => [
  { title: t('dsn.columns.periodMonth'), key: 'period_month', sortable: false },
  { title: t('dsn.columns.status'), key: 'status', sortable: false, width: 130 },
  { title: t('dsn.columns.gatewayStatus'), key: 'gateway_status', sortable: false, width: 140 },
  { title: t('dsn.columns.submittedAt'), key: 'submitted_at', sortable: false, width: 160 },
  { title: t('dsn.columns.actions'), key: 'actions', sortable: false, width: 80 },
])

// ── Data fetching ────────────────────────────────────────────
const fetchData = async () => {
  loading.value = true
  try {
    await store.fetchDeclarations({
      status: statusFilter.value || undefined,
      periodMonth: periodMonthFilter.value || undefined,
      perPage: options.value.itemsPerPage,
      page: options.value.page,
    })
  }
  finally {
    loading.value = false
  }
}

const fetchStats = async () => {
  try {
    await store.fetchStatistics()
  }
  catch {
    // Statistics are optional
  }
}

watchDebounced([statusFilter, periodMonthFilter], () => {
  options.value.page = 1
  fetchData()
}, { debounce: 300 })

watch(options, fetchData, { deep: true })

onMounted(() => {
  fetchData()
  fetchStats()
  store.fetchCapability()
})

// ── Stats ────────────────────────────────────────────────────
const stats = computed(() => store.statistics)
const dsnKpis = computed(() => [
  { key: 'total', icon: 'tabler-file-description', color: 'primary', value: stats.value?.total ?? 0 },
  { key: 'submitted', icon: 'tabler-send', color: 'info', value: stats.value?.by_status?.submitted ?? 0 },
  { key: 'accepted', icon: 'tabler-circle-check', color: 'success', value: stats.value?.by_status?.accepted ?? 0 },
  { key: 'rejected', icon: 'tabler-circle-x', color: 'error', value: stats.value?.by_status?.rejected ?? 0 },
])

// ── Format helpers ───────────────────────────────────────────
function formatDate(dateStr) {
  if (!dateStr)
    return '\u2014'

  return new Date(dateStr).toLocaleDateString(locale.value, {
    day: '2-digit',
    month: 'short',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  })
}

// ── Drawer ───────────────────────────────────────────────────
const isDrawerOpen = ref(false)
const exportPayrollRunId = ref(null)
const exportLoading = ref(false)
// ADR-785 : identité employeur incomplète → message en ligne + lien vers les champs du profil (aucun fichier créé).
const identityError = ref(null)
const route = useRoute()
const fixLink = computed(() => identityError.value?.fix
  ? { ...identityError.value.fix, query: { ...(identityError.value.fix.query || {}), back: route.fullPath } }
  : null)

const submitExport = async () => {
  if (!exportPayrollRunId.value)
    return

  exportLoading.value = true
  identityError.value = null
  try {
    const declaration = await store.exportDsn(exportPayrollRunId.value)

    toast(t('dsn.exported'), 'success')
    isDrawerOpen.value = false
    exportPayrollRunId.value = null
    router.push({ name: 'company-workforce-dsn-id', params: { id: declaration.id } })
  } catch (e) {
    const body = e?.data || e?.response?._data || {}
    if (body.code === 'dsn_employer_identity') {
      identityError.value = body
      isDrawerOpen.value = false
    }
    else toast(body.message || e.message, 'error')
  } finally {
    exportLoading.value = false
  }
}

// ── Navigation ───────────────────────────────────────────────
function goToDeclaration(id) {
  router.push({ name: 'company-workforce-dsn-id', params: { id } })
}
</script>

<template>
  <div>
    <!-- Header -->
    <AppPageHeader
      v-if="!embedded"
      :eyebrow="$t('l7.family.payroll')"
      :title="$t('dsn.title')"
      :description="$t('dsn.subtitle')"
    >
      <template #actions>
        <VBtn
          v-can.write="'workforce.payroll_export'"
          color="primary"
          prepend-icon="tabler-file-export"
          @click="isDrawerOpen = true"
        >
          {{ $t('dsn.exportDsn') }}
        </VBtn>
      </template>
    </AppPageHeader>

    <VAlert
      v-if="identityError"
      type="warning"
      variant="tonal"
      class="mb-6"
      data-test="dsn-identity-incomplete"
    >
      {{ $t('dsn.identityIncomplete') }}
      <div class="mt-2">
        <VBtn
          size="small"
          variant="flat"
          color="warning"
          :to="fixLink"
        >
          {{ $t('generateContract.completeProfile') }}
        </VBtn>
      </div>
    </VAlert>

    <!-- Honest gateway capability banner (zero ambiguity on transmission) -->
    <VAlert
      v-if="capability"
      :type="capabilityBanner.type"
      variant="tonal"
      density="comfortable"
      class="mb-6"
      border="start"
    >
      <template #prepend>
        <VIcon :icon="realTransmission ? 'tabler-cloud-check' : 'tabler-cloud-off'" />
      </template>
      <div class="text-body-2">
        <strong>{{ $t('dsn.capability.title') }}</strong> — {{ capabilityBanner.text }}
      </div>
    </VAlert>

    <!-- Export action in embedded mode (header is hidden) -->
    <div
      v-if="embedded"
      class="d-flex justify-end mb-4"
    >
      <VBtn
        v-can.write="'workforce.payroll_export'"
        color="primary"
        prepend-icon="tabler-file-export"
        @click="isDrawerOpen = true"
      >
        {{ $t('dsn.exportDsn') }}
      </VBtn>
    </div>

    <!-- Stats — ADR-824 : bande compacte (même modèle que Pointage, Congés, Paie) -->
    <VCard
      v-if="stats"
      class="mb-6"
      data-test="dsn-stats"
    >
      <div class="d-flex flex-wrap">
        <div
          v-for="(k, i) in dsnKpis"
          :key="k.key"
          class="d-flex align-center gap-3 pa-4 flex-grow-1"
          :class="{ 'border-e': i < dsnKpis.length - 1 }"
          style="min-inline-size: 150px;"
        >
          <VAvatar
            :color="k.color"
            variant="tonal"
            rounded
            size="34"
          >
            <VIcon
              :icon="k.icon"
              size="20"
            />
          </VAvatar>
          <div>
            <div class="text-h6 font-weight-medium">
              {{ k.value }}
            </div>
            <div class="text-caption text-medium-emphasis">
              {{ $t(`dsn.stats.${k.key}`) }}
            </div>
          </div>
        </div>
      </div>
    </VCard>

    <!-- Filters + Table -->
    <VCard>
      <VCardText>
        <VRow>
          <VCol
            cols="12"
            md="4"
          >
            <AppTextField
              v-model="periodMonthFilter"
              :placeholder="$t('dsn.filters.periodMonth')"
              clearable
              density="compact"
            />
          </VCol>
          <VCol
            cols="12"
            md="4"
          >
            <AppSelect
              v-model="statusFilter"
              :items="statusOptions"
              :placeholder="$t('dsn.filters.status')"
              clearable
              density="compact"
            />
          </VCol>
        </VRow>
      </VCardText>

      <!-- Table -->
      <VDataTableServer
        v-model:options="options"
        :headers="headers"
        :items="store.declarations"
        :items-length="store.totalDeclarations"
        :loading="loading"
        class="text-no-wrap"
        @click:row="(_, { item }) => goToDeclaration(item.id)"
      >
        <!-- Period month -->
        <template #item.period_month="{ item }">
          <span class="font-weight-medium">
            {{ item.period_month }}
          </span>
        </template>

        <!-- Status -->
        <template #item.status="{ item }">
          <div class="d-flex align-center gap-1 flex-wrap">
            <StatusChip
              :status="item.status"
              domain="dsn"
            >
              {{ statusLabel(item) }}
            </StatusChip>
            <!-- ADR-981 : kept in the list (history), marked replaced -->
            <VChip
              v-if="item.superseded_at"
              size="small"
              variant="tonal"
              color="secondary"
              data-testid="dsn-list-superseded"
            >
              {{ $t('dsn.history.superseded') }}
            </VChip>
          </div>
        </template>

        <!-- Gateway status -->
        <template #item.gateway_status="{ item }">
          <VChip
            v-if="item.gateway_status"
            size="small"
            variant="tonal"
            color="secondary"
          >
            {{ $t(`dsn.gatewayStatuses.${item.gateway_status}`, item.gateway_status) }}
          </VChip>
          <span
            v-else
            class="text-medium-emphasis"
          >&mdash;</span>
        </template>

        <!-- Submitted at -->
        <template #item.submitted_at="{ item }">
          {{ formatDate(item.submitted_at) }}
        </template>

        <!-- Actions -->
        <template #item.actions="{ item }">
          <VBtn
            icon
            variant="text"
            size="small"
            :title="$t('dsn.actions.view')"
            @click.stop="goToDeclaration(item.id)"
          >
            <VIcon icon="tabler-chevron-right" />
          </VBtn>
        </template>

        <!-- Empty state -->
        <template #no-data>
          <div class="text-center pa-8">
            <VIcon
              icon="tabler-file-description"
              size="48"
              color="secondary"
              class="mb-4"
            />
            <h6 class="text-h6 mb-2">
              {{ $t('dsn.emptyState.title') }}
            </h6>
            <p class="text-body-1 text-medium-emphasis mb-4">
              {{ $t('dsn.emptyState.description') }}
            </p>
            <VBtn
              v-can.write="'workforce.payroll_export'"
              color="primary"
              prepend-icon="tabler-file-export"
              @click="isDrawerOpen = true"
            >
              {{ $t('dsn.exportDsn') }}
            </VBtn>
          </div>
        </template>
      </VDataTableServer>
    </VCard>

    <!-- Export DSN Drawer -->
    <VNavigationDrawer class="wf-scroll-drawer"
      v-model="isDrawerOpen"
      temporary
      location="end"
      width="400"
    >
      <div class="d-flex align-center pa-4">
        <h5 class="text-h5 flex-grow-1">
          {{ $t('dsn.exportDsn') }}
        </h5>
        <VBtn
          :aria-label="$t('common.close')"
          icon
          variant="text"
          size="small"
          @click="isDrawerOpen = false"
        >
          <VIcon icon="tabler-x" />
        </VBtn>
      </div>

      <VDivider />

      <div class="pa-4">
        <VForm @submit.prevent="submitExport">
          <VRow>
            <VCol cols="12">
              <PayrollRunPicker
                v-model="exportPayrollRunId"
                :label="$t('dsn.fields.selectRun')"
                status-filter="validated"
                :rules="[v => !!v || $t('validation.required')]"
              />
            </VCol>
            <VCol cols="12">
              <div class="d-flex gap-3 justify-end">
                <VBtn
                  variant="outlined"
                  @click="isDrawerOpen = false"
                >
                  {{ $t('common.cancel') }}
                </VBtn>
                <VBtn
                  v-can.write="'workforce.payroll_export'"
                  type="submit"
                  color="primary"
                  :loading="exportLoading"
                  :disabled="!exportPayrollRunId"
                >
                  {{ $t('dsn.exportDsn') }}
                </VBtn>
              </div>
            </VCol>
          </VRow>
        </VForm>
      </div>
    </VNavigationDrawer>
  </div>
</template>
