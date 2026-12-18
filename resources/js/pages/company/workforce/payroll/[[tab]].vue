<script setup>
import PayrollRegularizations from './_PayrollRegularizations.vue'
import AppPageHeader from '@/components/app/AppPageHeader.vue'
import { useAppToast } from '@/composables/useAppToast'
import { useCan } from '@/composables/useCan'
import { usePayrollStore } from '@/modules/company/workforce/payroll.store'
import StatusChip from '@/core/components/StatusChip.vue'
import PayrollDisclaimer from './_PayrollDisclaimer.vue'
import DsnPage from './_PayrollDeclarations.vue' // ADR-962.35 : the DSN's one place
import { useModuleHistory } from '@/composables/useModuleHistory'

// ADR-820 — onglet dans le chemin (/payroll/declarations), nom historique conservé, ancien `?tab=` réécrit.
definePage({ name: 'company-workforce-payroll', meta: { module: 'workforce_payroll', moduleHistory: true, historyEntry: true, permission: 'workforce.payroll_prepare' } })

const { t, locale } = useI18n()
const { toast } = useAppToast()
const { can } = useCan()
const route = useRoute()
const router = useRouter()
const store = usePayrollStore()

// PRODUCT-UX-2 / LOT C3 — unified "Paie & déclarations" space: periods are the
// central object; DSN declarations (period-linked) live in a dedicated tab.
const canDeclare = computed(() => can('workforce.payroll_export'))
const activeTab = ref(['declarations', 'dsn'].includes(route.params.tab || route.query.tab) && canDeclare.value ? 'declarations' : ((route.params.tab || route.query.tab) === 'regularizations' ? 'regularizations' : 'periods')) // ADR-824 : alias « dsn »
const syncTabPath = v => {
  const { tab: _, ...query } = route.query
  const tab = v === 'periods' ? undefined : v
  if (route.params.tab !== tab || route.query.tab !== undefined) router.replace({ name: 'company-workforce-payroll', params: { tab }, query })
}
watch(activeTab, syncTabPath)
if (route.query.tab || (route.params.tab && route.params.tab !== activeTab.value)) syncTabPath(activeTab.value)

// Server scrubs confidential amounts. Keep columns consistent with that permission.
const canReadComp = computed(() => can('workforce.compensation_read'))

const nextActionOf = item => {
  if (item.status === 'computed' && item.staleness?.stale)
    return { label: t('payroll.nextAction.recompute'), icon: 'tabler-refresh', color: 'warning' }
  if (item.status === 'computed' && item.population_complete === false)
    return { label: t('payroll.calendar.resolve'), icon: 'tabler-list-check', color: 'warning' }

  return nextAction(item.status)
}
const unresolvedCount = item => {
  const counts = item.population_counts

  return counts ? counts.missing + counts.blocked + counts.pending_exclusion : item.anomaly_count
}
const nextAction = status => ({
  draft: { label: t('payroll.nextAction.compute'), icon: 'tabler-calculator', color: 'info' },
  computed: { label: t('payroll.calendar.check'), icon: 'tabler-checks', color: 'warning' },
  validated: { label: t('payroll.nextAction.export'), icon: 'tabler-download', color: 'primary' },
  exported: { label: t('payroll.nextAction.closed'), icon: 'tabler-lock-check', color: 'success', done: true },
}[status] ?? { label: '—', icon: 'tabler-help', color: 'secondary' })

// ── Table state ──────────────────────────────────────────────
const statusFilter = ref(null)
const periodStartFilter = ref(null)
const periodEndFilter = ref(null)
const options = ref({ page: 1, itemsPerPage: 15 })
const loading = ref(false)

const statusOptions = [
  { title: t('payroll.statuses.draft'), value: 'draft' },
  { title: t('payroll.statuses.computed'), value: 'computed' },
  { title: t('payroll.statuses.validated'), value: 'validated' },
  { title: t('payroll.statuses.exported'), value: 'exported' },
]

const { readOnly } = useModuleHistory()

const headers = computed(() => [
  { title: t('payroll.columns.period'), key: 'period', sortable: false },
  { title: t('payroll.columns.status'), key: 'status', sortable: false, width: 120 },
  { title: t('payroll.columns.employees'), key: 'employee_count', sortable: false, width: 110 },
  ...(canReadComp.value ? [{ title: t('payroll.columns.grossTotal'), key: 'total_gross_cents', sortable: false, width: 140 }] : []),
  { title: t('payroll.columns.anomalies'), key: 'anomaly_count', sortable: false, width: 110 },
  ...(readOnly.value ? [] : [{ title: t('payroll.columns.nextAction'), key: 'next_action', sortable: false, width: 180 }]), // P3-c : no next step on an archive
  { title: t('payroll.columns.actions'), key: 'actions', sortable: false, width: 90 },
])

// ── Data fetching ────────────────────────────────────────────
const fetchData = async () => {
  loading.value = true
  try {
    await store.fetchRuns({
      status: statusFilter.value || undefined,
      periodStart: periodStartFilter.value || undefined,
      periodEnd: periodEndFilter.value || undefined,
      perPage: options.value.itemsPerPage,
      page: options.value.page,
    })
  } finally {
    loading.value = false
  }
}

const calendar = ref(null)
const fetchStats = async () => {
  try {
    calendar.value = (await store.fetchStatistics()).calendar ?? null
  } catch {
    calendar.value = null
  }
}

watchDebounced([statusFilter, periodStartFilter, periodEndFilter], () => {
  options.value.page = 1
  fetchData()
}, { debounce: 300 })

watch(options, fetchData, { deep: true })

onMounted(() => {
  fetchData()
  fetchStats()
})

// ── Stats ────────────────────────────────────────────────────
const stats = computed(() => store.statistics)
const payrollKpis = computed(() => {
  const by = stats.value?.by_status || {}
  const n = k => by[k]?.count ?? 0

  return [
    { key: 'total', icon: 'tabler-receipt', color: 'primary', value: stats.value?.total_runs ?? 0 },
    { key: 'inProgress', icon: 'tabler-pencil', color: 'warning', value: n('draft') + n('computed') },
    { key: 'validated', icon: 'tabler-circle-check', color: 'success', value: n('validated') },
    { key: 'closed', icon: 'tabler-lock', color: 'info', value: n('exported') + n('closed') },
  ]
})

// ── Format helpers ───────────────────────────────────────────
const formatCents = cents => {
  if (cents == null) return '—'

  return new Intl.NumberFormat(locale.value, { style: 'currency', currency: 'EUR' }).format(cents / 100)
}

const formatPeriod = run => {
  const start = new Date(`${run.period_start.slice(0, 10)}T12:00:00`).toLocaleDateString(locale.value, { day: '2-digit', month: 'short', year: 'numeric' })
  const end = new Date(`${run.period_end.slice(0, 10)}T12:00:00`).toLocaleDateString(locale.value, { day: '2-digit', month: 'short', year: 'numeric' })

  return `${start} — ${end}`
}

// ── Drawer ───────────────────────────────────────────────────
const isDrawerOpen = ref(false)
const formData = ref({
  periodStart: '',
  periodEnd: '',
})
const formLoading = ref(false)
const createForm = ref()
const prefilled = ref(false)

const resetForm = () => {
  formData.value = {
    periodStart: '',
    periodEnd: '',
  }
  prefilled.value = false
}

// Dates come from the company calendar. Never overwrite a manual choice on a late HTTP response.
const openPeriod = (period = calendar.value?.periods[0]) => {
  resetForm()
  if (period) {
    formData.value = { periodStart: period.period_start, periodEnd: period.period_end }
    prefilled.value = true
  }
  isDrawerOpen.value = true
}
const endAfterStart = v => !v || !formData.value.periodStart || v > formData.value.periodStart || t('payroll.periodEndAfterStart')

const submitCreateRun = async () => {
  const { valid } = await createForm.value.validate()
  if (!valid)
    return
  formLoading.value = true
  try {
    const run = await store.createRun({
      periodStart: formData.value.periodStart,
      periodEnd: formData.value.periodEnd,
    })

    toast(t('payroll.created'), 'success')
    isDrawerOpen.value = false
    resetForm()
    router.push({ name: 'company-workforce-payroll-id', params: { id: run.id } })
  } catch (e) {
    toast((e?.data?.message || e?.response?._data?.message) || e.message, 'error')
  } finally {
    formLoading.value = false
  }
}

// ── Delete confirmation ──────────────────────────────────────
const confirmDialog = ref(false)
const confirmTargetId = ref(null)

const openDeleteConfirm = item => {
  confirmTargetId.value = item.id
  confirmDialog.value = true
}

const executeDelete = async () => {
  try {
    await store.deleteRun(confirmTargetId.value)
    toast(t('payroll.deleted'), 'success')
    confirmDialog.value = false
    fetchData()
    fetchStats()
  } catch (e) {
    toast((e?.data?.message || e?.response?._data?.message) || e.message, 'error')
    confirmDialog.value = false
  }
}

// ── Navigation ───────────────────────────────────────────────
const goToRun = id => {
  router.push({ name: 'company-workforce-payroll-id', params: { id } })
}
</script>

<template>
  <div>
    <!-- Header -->
    <AppPageHeader
      :eyebrow="$t('l7.family.payroll')"
      :title="$t('payroll.spaceTitle')"
      :description="$t('payroll.spaceSubtitle')"
    >
      <template #actions>
        <VBtn
          v-can.write="'workforce.payroll_prepare'"
          color="primary"
          data-test="pr-create-open"
          prepend-icon="tabler-calendar-plus"
          @click="openPeriod()"
        >
          {{ $t('payroll.newPeriod') }}
        </VBtn>
      </template>
    </AppPageHeader>

    <!-- Honest capability disclaimer (preparation, not certified payroll / no filing) -->
    <PayrollDisclaimer dense />

    <!-- Period-centric cycle: Périodes (préparation) + Déclarations (DSN) -->
    <VTabs
      v-model="activeTab"
      class="v-tabs-pill mb-6"
    >
      <VTab value="periods" data-test="pd-tab-periods">
        <VIcon icon="tabler-calendar-stats" class="me-2" />
        {{ $t('payroll.tabs.periods') }}
      </VTab>
      <!-- C3.1 (ADR-907) — corrections after validation : distinct adjustments of a later period -->
      <VTab value="regularizations" data-test="pd-tab-regularizations">
        <VIcon icon="tabler-history" class="me-2" />
        {{ $t('payrollReg.tab') }}
      </VTab>
      <VTab v-if="canDeclare" value="declarations" data-test="pd-tab-declarations">
        <VIcon icon="tabler-file-certificate" class="me-2" />
        {{ $t('payroll.tabs.declarations') }}
      </VTab>
    </VTabs>

    <VWindow v-model="activeTab" :touch="false">
      <VWindowItem value="periods">
        <VCard
          v-if="calendar && !readOnly && (calendar.periods.length || calendar.review)"
          class="mb-4"
          data-test="pr-calendar"
        >
          <VCardText>
            <h3 class="text-h6">{{ t('payroll.calendar.title') }}</h3>
            <p v-if="calendar.review" class="mb-2 text-warning">
              {{ t(`payroll.calendar.${calendar.review}`) }}
            </p>
            <template v-if="calendar.periods.length">
              <p class="mb-2">{{ t(`payroll.calendar.${calendar.frequency}`) }} {{ t('payroll.calendar.hint') }}</p>
              <div class="d-flex flex-wrap gap-2">
                <VBtn
                  v-for="period in calendar.periods"
                  :key="period.period_start"
                  v-can.write="'workforce.payroll_prepare'"
                  variant="tonal"
                  size="small"
                  prepend-icon="tabler-calendar-plus"
                  :data-test="`pr-period-${period.period_start}`"
                  @click="openPeriod(period)"
                >
                  {{ formatPeriod(period) }}
                </VBtn>
              </div>
            </template>
          </VCardText>
        </VCard>

    <!-- Stats — ADR-822 : bande compacte ; chaque période apparaît dans UN état (une période exportée
         n'était comptée nulle part). -->
    <VCard
      v-if="stats"
      class="mb-6"
      data-test="payroll-stats"
    >
      <div class="d-flex flex-wrap">
        <div
          v-for="(k, i) in payrollKpis"
          :key="k.key"
          class="d-flex align-center gap-3 pa-4 flex-grow-1"
          :class="{ 'border-e': i < payrollKpis.length - 1 }"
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
            <div class="text-caption text-medium-emphasis text-no-wrap">
              {{ $t(`payroll.kpi.${k.key}`) }}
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
            md="3"
          >
            <AppDateField
              v-model="periodStartFilter"
              :placeholder="$t('payroll.filters.periodStart')"
              clearable
              density="compact"
            />
          </VCol>
          <VCol
            cols="12"
            md="3"
          >
            <AppDateField
              v-model="periodEndFilter"
              :min="periodStartFilter || null"
              :placeholder="$t('payroll.filters.periodEnd')"
              clearable
              density="compact"
            />
          </VCol>
          <VCol
            cols="12"
            md="3"
          >
            <AppSelect
              v-model="statusFilter"
              :items="statusOptions"
              :placeholder="$t('payroll.filters.status')"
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
        :items="store.runs"
        :items-length="store.totalRuns"
        :loading="loading"
        class="text-no-wrap"
        @click:row="(_, { item }) => goToRun(item.id)"
      >
        <!-- Period -->
        <template #item.period="{ item }">
          {{ formatPeriod(item) }}
        </template>

        <!-- Status -->
        <template #item.status="{ item }">
          <VChip v-if="item.staleness?.stale" color="warning" size="small">
            {{ $t('payroll.nextAction.recompute') }}
          </VChip>
          <VChip v-else-if="item.population_complete === false" color="warning" size="small">
            {{ t('payrollPopulation.prepIncomplete') }}
          </VChip>
          <StatusChip
            v-else
            :status="item.status"
            domain="payrollRun"
          >
            {{ $t(`payroll.statuses.${item.status}`) }}
          </StatusChip>
        </template>

        <!-- Employees -->
        <template #item.employee_count="{ item }">
          <div class="d-flex align-center gap-2">
            <VIcon
              icon="tabler-users"
              size="18"
              color="primary"
            />
            {{ item.employee_count ?? 0 }}
          </div>
        </template>

        <!-- Gross Total -->
        <template #item.total_gross_cents="{ item }">
          {{ formatCents(item.total_gross_cents) }}
        </template>

        <!-- Anomalies -->
        <template #item.anomaly_count="{ item }">
          <VChip
            v-if="unresolvedCount(item) > 0"
            size="small"
            color="warning"
            variant="tonal"
          >
            <VIcon
              icon="tabler-alert-triangle"
              size="14"
              class="me-1"
            />
            {{ unresolvedCount(item) }}
          </VChip>
          <span
            v-else
            class="text-medium-emphasis"
          >0</span>
        </template>

        <!-- Next action (period-centric guidance) -->
        <template #item.next_action="{ item }">
          <VChip
            size="small"
            :color="nextActionOf(item).color"
            :variant="nextActionOf(item).done ? 'tonal' : 'elevated'"
            @click.stop="goToRun(item.id)"
          >
            <VIcon
              :icon="nextActionOf(item).icon"
              size="14"
              class="me-1"
            />
            {{ nextActionOf(item).label }}
          </VChip>
        </template>

        <!-- Actions -->
        <template #item.actions="{ item }">
          <div class="d-flex gap-1">
            <VBtn
              icon
              variant="text"
              size="small"
              :title="$t('payroll.actions.view')"
              @click.stop="goToRun(item.id)"
            >
              <VIcon icon="tabler-chevron-right" />
            </VBtn>
            <VBtn
              v-if="item.status === 'draft'"
              v-can.write="'workforce.payroll_prepare'"
              icon
              variant="text"
              size="x-small"
              color="error"
              :title="$t('payroll.actions.delete')"
              @click.stop="openDeleteConfirm(item)"
            >
              <VIcon
                icon="tabler-trash"
                size="18"
              />
            </VBtn>
          </div>
        </template>

        <!-- Empty state -->
        <template #no-data>
          <div class="text-center pa-8">
            <VIcon
              icon="tabler-receipt"
              size="48"
              color="secondary"
              class="mb-4"
            />
            <h6 class="text-h6 mb-2">
              {{ $t('payroll.emptyState.title') }}
            </h6>
            <p class="text-body-1 text-medium-emphasis mb-4">
              {{ $t('payroll.emptyState.description') }}
            </p>
            <VBtn
              v-can.write="'workforce.payroll_prepare'"
              color="primary"
              prepend-icon="tabler-receipt-2"
              @click="openPeriod()"
            >
              {{ $t('payroll.newPeriod') }}
            </VBtn>
          </div>
        </template>
      </VDataTableServer>
    </VCard>

      </VWindowItem>

      <VWindowItem value="regularizations">
        <PayrollRegularizations v-if="activeTab === 'regularizations'" />
      </VWindowItem>

      <VWindowItem v-if="canDeclare" value="declarations">
        <DsnPage embedded />
      </VWindowItem>
    </VWindow>


    <!-- Create Payroll Run Drawer -->
    <VNavigationDrawer class="wf-scroll-drawer"
      v-model="isDrawerOpen"
      temporary
      location="end"
      width="400"
    >
      <div class="d-flex align-center pa-4">
        <h5 class="text-h5 flex-grow-1">
          {{ $t('payroll.newPeriod') }}
        </h5>
        <VBtn
          :aria-label="$t('common.close')"
          data-test="pr-create-close"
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
        <VForm
          ref="createForm"
          @submit.prevent="submitCreateRun"
        >
          <VRow>
            <VCol
              v-if="prefilled"
              cols="12"
            >
              <div
                class="text-body-2 text-medium-emphasis"
                data-test="pr-prefilled"
              >
                {{ $t('payroll.periodPrefilled') }}
              </div>
            </VCol>
            <VCol cols="12">
              <AppDateField
                v-model="formData.periodStart"
                data-test="pr-start"
                :label="$t('payroll.fields.periodStart')"
                :placeholder="$t('payroll.periodFormatHint')"
                :rules="[v => !!v || $t('validation.required')]"
              />
            </VCol>
            <VCol cols="12">
              <AppDateField
                v-model="formData.periodEnd"
                data-test="pr-end"
                :label="$t('payroll.fields.periodEnd')"
                :placeholder="$t('payroll.periodFormatHint')"
                :min="formData.periodStart || null"
                :rules="[v => !!v || $t('validation.required'), endAfterStart]"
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
                  type="submit"
                  color="primary"
                  data-test="pr-create-submit"
                  :loading="formLoading"
                >
                  {{ $t('common.create') }}
                </VBtn>
              </div>
            </VCol>
          </VRow>
        </VForm>
      </div>
    </VNavigationDrawer>

    <!-- Delete Confirm Dialog -->
    <VDialog
      v-model="confirmDialog"
      max-width="440"
    >
      <VCard>
        <VCardTitle class="text-h5 pa-4">
          {{ $t('payroll.confirm.deleteTitle') }}
        </VCardTitle>
        <VCardText>
          {{ $t('payroll.confirm.deleteText') }}
        </VCardText>
        <VCardActions class="pa-4">
          <VSpacer />
          <VBtn
            variant="outlined"
            @click="confirmDialog = false"
          >
            {{ $t('common.cancel') }}
          </VBtn>
          <VBtn
            color="error"
            @click="executeDelete"
          >
            {{ $t('common.delete') }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>
  </div>
</template>
