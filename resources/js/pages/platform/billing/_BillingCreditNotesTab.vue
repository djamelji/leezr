<script setup>
import EmptyState from '@/core/components/EmptyState.vue'
import { usePlatformPaymentsStore } from '@/modules/platform-admin/billing/billing.store'
import { formatMoney } from '@/utils/money'
import { formatDate } from '@/utils/datetime'

const { t } = useI18n()
const store = usePlatformPaymentsStore()
const { toast } = useAppToast()

const isLoading = ref(true)
const statusFilter = ref('')
const search = ref('')

const headers = computed(() => [
  // M-F list template — 7 columns → 4 : the credit note (number, company under it), state (applied date under it),
  // amount, issue date ; the reason under the number.
  { title: t('platformBilling.creditNoteNumber'), key: 'number', minWidth: '300px' },
  { title: t('platformBilling.status'), key: 'status', width: '200px' },
  { title: t('platformBilling.creditNoteAmount'), key: 'amount', align: 'end', width: '160px' },
  { title: t('platformBilling.creditNoteIssuedAt'), key: 'issued_at', width: '140px' },
])

const statusOptions = computed(() => [
  { title: t('platformBilling.filterAll'), value: '' },
  { title: t('platformBilling.creditNoteStatusDraft'), value: 'draft' },
  { title: t('platformBilling.creditNoteStatusIssued'), value: 'issued' },
  { title: t('platformBilling.creditNoteStatusApplied'), value: 'applied' },
])

const creditNoteStatusMap = {
  draft: 'secondary',
  issued: 'info',
  applied: 'success',
}

const statusLabel = status => {
  const map = { draft: 'creditNoteStatusDraft', issued: 'creditNoteStatusIssued', applied: 'creditNoteStatusApplied' }

  return t(`platformBilling.${map[status] || status}`)
}

const filteredCreditNotes = computed(() => {
  if (!search.value) return store.allCreditNotes
  const q = search.value.toLowerCase()

  return store.allCreditNotes.filter(cn =>
    cn.company?.name?.toLowerCase().includes(q)
    || cn.number?.toLowerCase().includes(q),
  )
})

const load = async (page = 1) => {
  isLoading.value = true
  try {
    await store.fetchAllCreditNotes({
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
        class="flex-grow-1"
        style="min-inline-size: 220px; max-inline-size: 420px;"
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
        v-if="isLoading && store.allCreditNotes.length === 0"
        type="table"
      />

      <EmptyState
        v-else-if="store.allCreditNotes.length === 0 && !isLoading"
        icon="tabler-receipt-refund"
        :title="t('platformBilling.noCreditNotes')"
      />

      <VDataTable
        v-else
        :headers="headers"
        :items="filteredCreditNotes"
        :loading="isLoading"
        :items-per-page="store.allCreditNotesPagination.per_page"
        hide-default-footer
      >
        <template #item.number="{ item }">
          <div class="py-2">
            <span class="font-weight-medium text-no-wrap">{{ item.number || '—' }}</span>
            <div class="text-body-2 text-medium-emphasis">
              <RouterLink
                v-if="item.company?.id"
                :to="{ name: 'platform-companies-id', params: { id: item.company.id, tab: 'billing' } }"
                class="text-medium-emphasis text-decoration-none"
              >
                {{ item.company.name }}
              </RouterLink>
              <template v-if="item.reason">
                · {{ item.reason }}
              </template>
            </div>
          </div>
        </template>

        <template #item.status="{ item }">
          <VChip
            :color="creditNoteStatusMap[item.status] || 'secondary'"
            size="small"
            variant="tonal"
          >
            {{ statusLabel(item.status) }}
          </VChip>
          <div
            v-if="item.applied_at"
            class="text-body-2 text-medium-emphasis mt-1 text-no-wrap"
          >
            {{ t('platformBilling.creditNotes.appliedOn', { date: formatDate(item.applied_at) }) }}
          </div>
        </template>

        <template #item.amount="{ item }">
          <span class="font-weight-medium">
            {{ formatMoney(item.amount, { currency: item.currency }) }}
          </span>
        </template>

        <template #item.issued_at="{ item }">
          <span class="text-no-wrap">{{ formatDate(item.issued_at) }}</span>
        </template>

        <template #bottom>
          <VDivider />
          <div class="d-flex align-center justify-space-between flex-wrap gap-3 pa-4">
            <span class="text-body-2 text-disabled">
              {{ t('platformBilling.creditNoteCount', { count: store.allCreditNotesPagination.total }) }}
            </span>
            <VPagination
              v-if="store.allCreditNotesPagination.last_page > 1"
              :model-value="store.allCreditNotesPagination.current_page"
              :length="store.allCreditNotesPagination.last_page"
              :total-visible="5"
              @update:model-value="load"
            />
          </div>
        </template>
      </VDataTable>
    </VCardText>
  </VCard>
</template>
