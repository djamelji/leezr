<script setup>
import StatusChip from '@/core/components/StatusChip.vue'
import InvoiceActions from './_InvoiceActions.vue'
import { usePlatformPaymentsStore } from '@/modules/platform-admin/billing/billing.store'
import { usePlatformAuthStore } from '@/core/stores/platformAuth'
import { useAppToast } from '@/composables/useAppToast'
import { formatMoney } from '@/utils/money'
import { formatDate } from '@/utils/datetime'

const { t } = useI18n()
const store = usePlatformPaymentsStore()
const authStore = usePlatformAuthStore()
const { toast } = useAppToast()

const isLoading = ref(true)
const loadError = ref(false)
// ADR-962.45 — the list state lives in the address : opening an invoice then coming back (or refreshing) keeps the
// filters, the search and the page
const route = useRoute()
const router = useRouter()
const statusFilter = ref(route.query.status || '')
const searchQuery = ref(route.query.q || '')
const dateFrom = ref(route.query.from || null)
const dateTo = ref(route.query.to || null)
const selectedInvoices = ref([])
const bulkLoading = ref(false)

// ── Debounced search ──────────────────────────────────
let searchTimer = null
const debouncedSearch = () => {
  clearTimeout(searchTimer)
  searchTimer = setTimeout(() => load(1), 400)
}

const canManage = computed(() => authStore.hasPermission('manage_billing'))
const invoiceActions = ref(null)


// ── Headers ────────────────────────────────────────────
const headers = computed(() => {
  // M-F list template — 7 columns → 4 : the invoice (number, company under it), its state (due date under it while
  // something is owed), the amount (what remains under it), the issue date ; actions last.
  const cols = [
    { title: t('platformBilling.invoices.invoiceColumn'), key: 'number', minWidth: '220px' },
    { title: t('platformBilling.status'), key: 'status', width: '170px' },
    { title: t('platformBilling.amount'), key: 'amount', align: 'end', width: '150px' },
    { title: t('platformBilling.issuedAt'), key: 'issued_at', width: '120px' },
  ]

  if (canManage.value) {
    cols.push({ title: t('platformBilling.actions'), key: 'actions', sortable: false, width: '80px', align: 'center' })
  }

  return cols
})

const statusOptions = computed(() => [
  { title: t('platformBilling.filterAll'), value: '' },
  { title: t('platformBilling.statusOpen'), value: 'open' },
  { title: t('platformBilling.statusOverdue'), value: 'overdue' },
  { title: t('platformBilling.statusPaid'), value: 'paid' },
  { title: t('platformBilling.statusVoided'), value: 'void' },
])

const statusLabel = status => {
  // Keys mapped from the canonical stored values ('void', not 'voided' — BILL-010).
  const map = { draft: 'statusDraft', open: 'statusOpen', overdue: 'statusOverdue', paid: 'statusPaid', void: 'statusVoided', uncollectible: 'statusUncollectible' }

  // Unknown status → show the raw value, never silently mislabel it as "Draft".
  return map[status] ? t(`platformBilling.${map[status]}`) : status
}



// ── Data loading ───────────────────────────────────────
const load = async (page = 1) => {
  isLoading.value = true
  loadError.value = false
  try {
    await store.fetchAllInvoices({
      page,
      status: statusFilter.value || undefined,
      search: searchQuery.value || undefined,
      from: dateFrom.value || undefined,
      to: dateTo.value || undefined,
    })
    const query = { status: statusFilter.value || undefined, q: searchQuery.value || undefined, from: dateFrom.value || undefined, to: dateTo.value || undefined, page: page > 1 ? String(page) : undefined }
    if (route.name === 'platform-billing-tab' && JSON.stringify(Object.fromEntries(Object.entries(query).filter(([, v]) => v))) !== JSON.stringify(Object.fromEntries(Object.entries(route.query).filter(([, v]) => v))))
      router.replace({ query: Object.fromEntries(Object.entries(query).filter(([, v]) => v)) })
  }
  catch {
    loadError.value = true
  }
  finally {
    isLoading.value = false
  }
}

onMounted(() => load(Number(route.query.page) || 1))
watch(statusFilter, () => load(1))
watch(dateFrom, () => load(1))
watch(dateTo, () => load(1))

// ── Error handler ──────────────────────────────────────
const handleError = error => {
  const status = error?.status || error?.statusCode
  if (status === 401 || status === 403)
    toast(t('platformBilling.errorNotAuthorized'), 'error')
  else if (status === 409)
    toast(error?.data?.message || t('platformBilling.errorConflict'), 'error')
  else
    toast(error?.data?.message || t('platformBilling.errorGeneric'), 'error')
}

// ── Export CSV ──────────────────────────────────────────
const exportCsv = () => {
  const params = new URLSearchParams()
  if (statusFilter.value) params.set('status', statusFilter.value)
  if (searchQuery.value) params.set('search', searchQuery.value)
  if (dateFrom.value) params.set('from', dateFrom.value)
  if (dateTo.value) params.set('to', dateTo.value)

  window.open(`/api/platform/billing/invoices/export?${params}`, '_blank')
}


// ── Bulk actions ────────────────────────────────────────
const bulkVoid = async () => {
  if (!selectedInvoices.value.length) return
  bulkLoading.value = true
  try {
    const data = await store.bulkVoidInvoices(selectedInvoices.value)
    toast(t('platformBilling.bulkVoidSuccess', { count: data.voided }), 'success')
    selectedInvoices.value = []
    await load(store.allInvoicesPagination.current_page)
  }
  catch (error) {
    handleError(error)
  }
  finally {
    bulkLoading.value = false
  }
}

const bulkRetry = async () => {
  if (!selectedInvoices.value.length) return
  bulkLoading.value = true
  try {
    const data = await store.bulkRetryInvoices(selectedInvoices.value)
    toast(t('platformBilling.bulkRetrySuccess', { count: data.retried }), 'success')
    selectedInvoices.value = []
    await load(store.allInvoicesPagination.current_page)
  }
  catch (error) {
    handleError(error)
  }
  finally {
    bulkLoading.value = false
  }
}
</script>

<template>

  <VCard>
    <!-- Bulk actions bar -->
    <VToolbar
      v-if="selectedInvoices.length > 0"
      color="primary"
      density="compact"
      class="px-4"
    >
      <span class="text-body-2">
        {{ t('platformBilling.bulkSelected', { count: selectedInvoices.length }) }}
      </span>
      <VSpacer />
      <VBtn
        variant="text"
        size="small"
        :loading="bulkLoading"
        @click="bulkVoid"
      >
        {{ t('platformBilling.bulkVoid') }}
      </VBtn>
      <VBtn
        variant="text"
        size="small"
        :loading="bulkLoading"
        @click="bulkRetry"
      >
        {{ t('platformBilling.bulkRetry') }}
      </VBtn>
      <VBtn
        variant="text"
        size="small"
        @click="selectedInvoices = []"
      >
        {{ t('platformBilling.bulkClear') }}
      </VBtn>
    </VToolbar>

    <!-- M-F list template : the tools on one line, no title repeating the page's -->
    <div class="d-flex flex-wrap align-center gap-3 pa-4">
      <AppTextField
        v-model="searchQuery"
        :placeholder="t('platformBilling.searchInvoices')"
        prepend-inner-icon="tabler-search"
        density="compact"
        clearable
        style="min-inline-size: 220px; max-inline-size: 360px;"
        class="flex-grow-1"
        @input="debouncedSearch"
        @click:clear="searchQuery = ''; load(1)"
      />
      <AppSelect
        v-model="statusFilter"
        :items="statusOptions"
        density="compact"
        style="inline-size: 180px;"
      />
      <AppDateField
        v-model="dateFrom"
        :placeholder="t('platformBilling.dateFrom')"
        density="compact"
        clearable
        style="inline-size: 150px;"
      />
      <AppDateField
        v-model="dateTo"
        :min="dateFrom || null"
        :placeholder="t('platformBilling.dateTo')"
        density="compact"
        clearable
        style="inline-size: 150px;"
      />
      <VSpacer />
      <VBtn
        variant="text"
        size="small"
        prepend-icon="tabler-download"
        @click="exportCsv"
      >
        {{ t('platformBilling.exportCsv') }}
      </VBtn>
    </div>
    <VDivider />

    <VAlert
      v-if="loadError"
      type="error"
      variant="tonal"
      class="mx-6 mb-4"
    >
      {{ t('common.loadError') }}
      <template #append>
        <VBtn
          variant="text"
          size="small"
          @click="load"
        >
          {{ t('common.retry') }}
        </VBtn>
      </template>
    </VAlert>

    <VCardText class="pa-0">
      <VSkeletonLoader
        v-if="isLoading && store.allInvoices.length === 0"
        type="table"
      />

      <div
        v-else-if="store.allInvoices.length === 0 && !isLoading"
        class="text-center pa-6 text-disabled"
      >
        <VIcon
          icon="tabler-file-invoice"
          size="48"
          class="mb-2"
        />
        <p class="text-body-1">
          {{ t('platformBilling.noInvoices') }}
        </p>
      </div>

      <VDataTable
        v-else
        v-model="selectedInvoices"
        :headers="headers"
        :items="store.allInvoices"
        :loading="isLoading"
        :items-per-page="store.allInvoicesPagination.per_page"
        show-select
        item-value="id"
        return-object
        hide-default-footer
      >
        <template #item.number="{ item }">
          <div class="py-2">
            <RouterLink
              :to="`/platform/billing/invoices/${item.id}`"
              class="font-weight-medium text-primary text-decoration-none text-no-wrap"
            >
              {{ item.number }}
            </RouterLink>
            <div class="text-body-2 text-medium-emphasis">
              <RouterLink
                v-if="item.company?.id"
                :to="{ name: 'platform-companies-id', params: { id: item.company.id, tab: 'billing' } }"
                class="text-medium-emphasis text-decoration-none"
              >
                {{ item.company.name }}
              </RouterLink>
              <span v-else>—</span>
            </div>
          </div>
        </template>

        <template #item.status="{ item }">
          <StatusChip
            :status="item.status"
            domain="invoice"
          >
            {{ statusLabel(item.status) }}
          </StatusChip>
          <div
            v-if="item.amount_due > 0 && item.due_at"
            class="text-body-2 text-medium-emphasis mt-1 text-no-wrap"
          >
            {{ t('platformBilling.invoices.dueOn', { date: formatDate(item.due_at) }) }}
          </div>
        </template>

        <template #item.amount="{ item }">
          <div class="font-weight-medium">
            {{ formatMoney(item.amount, { currency: item.currency }) }}
          </div>
          <div
            v-if="item.amount_due > 0"
            class="text-body-2 text-error text-no-wrap"
          >
            {{ t('platformBilling.invoices.remaining', { amount: formatMoney(item.amount_due, { currency: item.currency }) }) }}
          </div>
        </template>

        <template #item.issued_at="{ item }">
          <span class="text-no-wrap">{{ formatDate(item.issued_at) }}</span>
        </template>
        <!-- Actions column (manage_billing only) — the shared invoice actions (_InvoiceActions) -->
        <template
          v-if="canManage"
          #item.actions="{ item }"
        >
          <VMenu>
            <template #activator="{ props }">
              <VBtn
                :aria-label="$t('common.actions')"
                v-bind="props"
                icon="tabler-dots-vertical"
                variant="text"
                size="small"
                :loading="store.isMutationLoading(item.id)"
                :disabled="store.isMutationLoading(item.id)"
                @click.stop
              />
            </template>
            <VList density="compact">
              <template
                v-for="a in invoiceActions?.actionsFor(item) || []"
                :key="a.key"
              >
                <VDivider
                  v-if="a.divider"
                  class="my-1"
                />
                <VListItem
                  :disabled="!a.enabled"
                  @click="invoiceActions.run(a.key, item)"
                >
                  <template #prepend>
                    <VIcon
                      :icon="a.icon"
                      size="20"
                      :color="a.danger ? 'error' : undefined"
                    />
                  </template>
                  <VListItemTitle :class="{ 'text-error': a.danger }">
                    {{ a.label }}
                  </VListItemTitle>
                </VListItem>
              </template>
            </VList>
          </VMenu>
        </template>

        <template #bottom>
          <VDivider />
          <div class="d-flex align-center justify-space-between flex-wrap gap-3 pa-4">
            <span class="text-body-2 text-disabled">
              {{ t('platformBilling.invoiceCount', { count: store.allInvoicesPagination.total }) }}
            </span>
            <VPagination
              v-if="store.allInvoicesPagination.last_page > 1"
              :model-value="store.allInvoicesPagination.current_page"
              :length="store.allInvoicesPagination.last_page"
              :total-visible="5"
              @update:model-value="load"
            />
          </div>
        </template>
      </VDataTable>
    </VCardText>
  </VCard>

  <InvoiceActions
    ref="invoiceActions"
    @changed="load(store.allInvoicesPagination.current_page)"
  />
</template>
