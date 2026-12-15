<script setup>
import { billingLabel } from '@/utils/billingLabels'
import StatusChip from '@/core/components/StatusChip.vue'
import EmptyState from '@/core/components/EmptyState.vue'
import { usePlatformPaymentsStore } from '@/modules/platform-admin/billing/billing.store'
import { formatMoney } from '@/utils/money'
import { formatDate } from '@/utils/datetime'

const { t, te } = useI18n()
const bl = (kind, value) => billingLabel(t, te, kind, value) // ADR-962.47
const store = usePlatformPaymentsStore()
const { toast } = useAppToast()

const isLoading = ref(true)
const statusFilter = ref('')
const search = ref('')

// M-F list template — 6 columns → 4 : who paid (company, how under it), state, amount, date.
const headers = computed(() => [
  { title: t('platformBilling.company'), key: 'company', sortable: false },
  { title: t('platformBilling.status'), key: 'status', width: '180px' },
  { title: t('platformBilling.amount'), key: 'amount', align: 'end', width: '160px' },
  { title: t('platformBilling.issuedAt'), key: 'created_at', width: '140px' },
])

const statusOptions = computed(() => [
  { title: t('platformBilling.filterAll'), value: '' },
  { title: t('platformBilling.statusSucceeded'), value: 'succeeded' },
  { title: t('platformBilling.statusPending'), value: 'pending' },
  { title: t('platformBilling.statusProcessing'), value: 'processing' },
  { title: t('platformBilling.statusCanceled'), value: 'canceled' },
  { title: t('platformBilling.statusFailed'), value: 'failed' },
  { title: t('platformBilling.statusRefunded'), value: 'refunded' },
])

const statusLabel = status => {
  const map = { succeeded: 'statusSucceeded', pending: 'statusPending', processing: 'statusProcessing', canceled: 'statusCanceled', failed: 'statusFailed', refunded: 'statusRefunded' }

  return t(`platformBilling.${map[status] || status}`)
}

const filteredPayments = computed(() => {
  if (!search.value) return store.allPayments
  const q = search.value.toLowerCase()

  return store.allPayments.filter(p =>
    p.company?.name?.toLowerCase().includes(q)
    || p.provider_payment_id?.toLowerCase().includes(q),
  )
})

const load = async (page = 1) => {
  isLoading.value = true
  try {
    await store.fetchAllPayments({
      page,
      status: statusFilter.value || undefined,
    })
  }
  catch {
    toast(t('common.loadError'), 'error')
  }
  finally {
    isLoading.value = false
  }
}

onMounted(() => load())
watch(statusFilter, () => load(1))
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
        style="min-inline-size: 220px; max-inline-size: 420px;"
        class="flex-grow-1"
        clearable
      />
      <VSpacer />
      <AppSelect
        v-model="statusFilter"
        :items="statusOptions"
        density="compact"
        style="inline-size: 200px;"
      />
    </div>
    <VDivider />

    <VCardText class="pa-0">
      <VSkeletonLoader
        v-if="isLoading && store.allPayments.length === 0"
        type="table"
      />

      <EmptyState
        v-else-if="store.allPayments.length === 0 && !isLoading"
        icon="tabler-cash-off"
        :title="t('platformBilling.noPayments')"
      />

      <VDataTable
        v-else
        :headers="headers"
        :items="filteredPayments"
        :loading="isLoading"
        :items-per-page="store.allPaymentsPagination.per_page"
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
            <div class="text-body-2 text-medium-emphasis">
              {{ bl('provider', item.provider) }}<template v-if="item.payment_method_brand || item.payment_method_last4">
                · {{ item.payment_method_brand || '' }} •••• {{ item.payment_method_last4 || '' }}
              </template>
            </div>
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
            domain="payment"
          >
            {{ statusLabel(item.status) }}
          </StatusChip>
        </template>

        <template #item.created_at="{ item }">
          <span class="text-no-wrap">{{ formatDate(item.created_at) }}</span>
        </template>

        <template #bottom>
          <VDivider />
          <div class="d-flex align-center justify-space-between flex-wrap gap-3 pa-4">
            <span class="text-body-2 text-disabled">
              {{ t('platformBilling.paymentCount', { count: store.allPaymentsPagination.total }) }}
            </span>
            <VPagination
              v-if="store.allPaymentsPagination.last_page > 1"
              :model-value="store.allPaymentsPagination.current_page"
              :length="store.allPaymentsPagination.last_page"
              :total-visible="5"
              @update:model-value="load"
            />
          </div>
        </template>
      </VDataTable>
    </VCardText>
  </VCard>
</template>
