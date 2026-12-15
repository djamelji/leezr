<script setup>
import StatusChip from '@/core/components/StatusChip.vue'
import EmptyState from '@/core/components/EmptyState.vue'
import { formatMoney } from '@/utils/money'
import { formatDate } from '@/utils/datetime'
import { $platformApi } from '@/utils/platformApi'

const { t, te } = useI18n()

// ADR-962.47 — never the raw translation key when a status has no label
const scheduledStatus = status => {
  const key = `platformBilling.scheduledDebits.status${String(status).charAt(0).toUpperCase() + String(status).slice(1)}`

  return te(key) ? t(key) : String(status).replace(/_/g, ' ')
}
const { toast } = useAppToast()

const isLoading = ref(true)
const items = ref([])
const pagination = ref({ current_page: 1, per_page: 25, total: 0, last_page: 1 })
const statusFilter = ref(null)
const search = ref('')

// M-F list template — 8 columns → 4 : who (company, invoice · method under it), when (date, countdown), amount, state.
const headers = computed(() => [
  { title: t('platformBilling.scheduledDebits.company'), key: 'company', sortable: false },
  { title: t('platformBilling.scheduledDebits.debitDate'), key: 'debit_date', width: '220px' },
  { title: t('platformBilling.scheduledDebits.amount'), key: 'amount', align: 'end', width: '160px' },
  { title: t('platformBilling.scheduledDebits.status'), key: 'status', width: '160px' },
])

const statusOptions = computed(() => [
  { title: t('platformBilling.scheduledDebits.statusPending'), value: 'pending' },
  { title: t('platformBilling.scheduledDebits.statusProcessing'), value: 'processing' },
  { title: t('platformBilling.scheduledDebits.statusCollected'), value: 'collected' },
  { title: t('platformBilling.scheduledDebits.statusFailed'), value: 'failed' },
  { title: t('platformBilling.scheduledDebits.statusCancelled'), value: 'cancelled' },
])


const daysUntil = debitDate => {
  if (!debitDate) return null
  const diff = new Date(debitDate).getTime() - Date.now()

  return Math.ceil(diff / (1000 * 60 * 60 * 24))
}

const filteredItems = computed(() => {
  if (!search.value) return items.value
  const q = search.value.toLowerCase()

  return items.value.filter(d =>
    d.company?.name?.toLowerCase().includes(q)
    || d.invoice?.number?.toLowerCase().includes(q),
  )
})

const load = async (page = 1) => {
  isLoading.value = true
  try {
    const params = new URLSearchParams({ page, per_page: 25 })

    if (statusFilter.value)
      params.append('status', statusFilter.value)

    const data = await $platformApi(`/billing/scheduled-debits?${params}`)

    items.value = data.data
    pagination.value = {
      current_page: data.current_page,
      per_page: data.per_page,
      total: data.total,
      last_page: data.last_page,
    }
  }
  catch {
    toast(t('common.loadError'), 'error')
  }
  finally {
    isLoading.value = false
  }
}

watch(statusFilter, () => load())

onMounted(() => load())
</script>

<template>

  <VCard>
    <!-- M-F list template : the tools on one line, no title repeating the page's -->
    <div class="d-flex flex-wrap align-center gap-3 pa-4">
      <AppTextField
        v-model="search"
        :placeholder="t('common.search')"
        density="compact"
        prepend-inner-icon="tabler-search"
        clearable
        class="flex-grow-1"
        style="min-inline-size: 220px; max-inline-size: 420px;"
      />
      <VSpacer />
      <AppSelect
        v-model="statusFilter"
        :items="statusOptions"
        :placeholder="t('platformBilling.status')"
        density="compact"
        clearable
        style="inline-size: 220px;"
      />
    </div>
    <VDivider />

    <VCardText class="pa-0">
      <VSkeletonLoader
        v-if="isLoading && items.length === 0"
        type="table"
      />

      <EmptyState
        v-else-if="items.length === 0 && !isLoading"
        icon="tabler-calendar-off"
        :title="t('platformBilling.scheduledDebits.empty')"
        :description="t('platformBilling.scheduledDebits.emptyExplained')"
      />

      <VDataTable
        v-else
        :headers="headers"
        :items="filteredItems"
        :loading="isLoading"
        :items-per-page="pagination.per_page"
        hide-default-footer
      >
        <template #item.company="{ item }">
          <div class="py-2">
            <RouterLink
              v-if="item.company?.id"
              :to="{ name: 'platform-companies-id', params: { id: item.company.id, tab: 'billing' } }"
              class="font-weight-medium text-high-emphasis text-decoration-none"
            >
              {{ item.company.name }}
            </RouterLink>
            <span
              v-else
              class="font-weight-medium"
            >—</span>
            <div class="text-body-2 text-medium-emphasis d-flex align-center gap-1">
              <span v-if="item.invoice?.number">{{ item.invoice.number }} ·</span>
              <template v-if="item.payment_profile">
                <VIcon
                  :icon="item.payment_profile.method_key === 'sepa_debit' ? 'tabler-building-bank' : 'tabler-credit-card'"
                  size="14"
                />
                {{ item.payment_profile.label || item.payment_profile.method_key }}
              </template>
            </div>
          </div>
        </template>

        <template #item.debit_date="{ item }">
          <div class="text-no-wrap">
            {{ formatDate(item.debit_date) }}
          </div>
          <div
            class="text-body-2"
            :class="daysUntil(item.debit_date) !== null && daysUntil(item.debit_date) >= 0 && daysUntil(item.debit_date) <= 3 ? 'text-warning' : 'text-medium-emphasis'"
          >
            {{ daysUntil(item.debit_date) !== null && daysUntil(item.debit_date) >= 0 ? t('platformBilling.scheduledDebits.inDays', { days: daysUntil(item.debit_date) }) : t('platformBilling.scheduledDebits.past') }}
          </div>
        </template>

        <template #item.amount="{ item }">
          <span class="font-weight-medium">
            {{ formatMoney(item.amount, { currency: item.currency }) }}
          </span>
        </template>

        <template #item.status="{ item }">
          <StatusChip
            :status="item.status"
            domain="scheduledDebit"
          >
            {{ scheduledStatus(item.status) }}
          </StatusChip>
        </template>

        <template #bottom>
          <VDivider />
          <div class="d-flex align-center justify-space-between flex-wrap gap-3 pa-4">
            <span class="text-body-2 text-disabled">
              {{ t('platformBilling.scheduledDebits.count', { count: pagination.total }) }}
            </span>
            <VPagination
              v-if="pagination.last_page > 1"
              :model-value="pagination.current_page"
              :length="pagination.last_page"
              :total-visible="5"
              @update:model-value="load"
            />
          </div>
        </template>
      </VDataTable>
    </VCardText>
  </VCard>
</template>
