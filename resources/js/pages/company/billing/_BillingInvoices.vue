<script setup>
import { formatDate } from '@/utils/datetime'
import { useCompanyBillingStore } from '@/modules/company/billing/billing.store'
import { $api } from '@/utils/api'
import { formatMoney } from '@/utils/money'
import EmptyState from '@/core/components/EmptyState.vue'
import StatusChip from '@/core/components/StatusChip.vue'

const { t } = useI18n()
const router = useRouter()
const store = useCompanyBillingStore()
const { toast } = useAppToast()

const isLoading = ref(true)
const statusFilter = ref('')

// ADR-623 (LOT 6f): a "Pay" action is only offered when the provider can actually collect online
// (Stripe). internal/null providers cannot self-service pay → no misleading button.
const canPayOnline = computed(() => store.overview?.can_pay_online === true)

// MF-3B — 9 columns → 6 : the period reads under the number, HT and VAT under the amount (Stripe invoice list)
const headers = computed(() => [
  { title: t('companyBilling.invoiceNumber'), key: 'number' },
  { title: t('companyBilling.invoiceIssuedAt'), key: 'issued_at' },
  { title: t('companyBilling.invoiceAmount'), key: 'amount', align: 'end' },
  { title: t('companyBilling.invoiceAmountDue'), key: 'amount_due', align: 'end' },
  { title: t('companyBilling.invoiceStatus'), key: 'status', width: '130px' },
  { title: '', key: 'actions', align: 'end', width: '120px', sortable: false },
])

const statusOptions = computed(() => [
  { title: t('companyBilling.filterAll'), value: '' },
  { title: t('companyBilling.invoiceStatusOpen'), value: 'open' },
  { title: t('companyBilling.invoiceStatusOverdue'), value: 'overdue' },
  { title: t('companyBilling.invoiceStatusPaid'), value: 'paid' },
  { title: t('companyBilling.invoiceStatusVoided'), value: 'void' },
])

const statusLabel = status => {
  const labels = {
    draft: t('companyBilling.invoiceStatusDraft'),
    open: t('companyBilling.invoiceStatusOpen'),
    overdue: t('companyBilling.invoiceStatusOverdue'),
    paid: t('companyBilling.invoiceStatusPaid'),
    void: t('companyBilling.invoiceStatusVoided'),
    voided: t('companyBilling.invoiceStatusVoided'),
  }

  return labels[status] || status
}

const formatPeriod = item => {
  if (!item.period_start || !item.period_end) return '—'

  return `${formatDate(item.period_start)} – ${formatDate(item.period_end)}`
}

const loadInvoices = async (page = 1) => {
  isLoading.value = true
  try {
    await store.fetchInvoices({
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

const onPageChange = page => {
  loadInvoices(page)
}

// ADR-334/336: Redirect to pay page with pre-selected invoice via store (no query param)
const goToPay = invoice => {
  store.setPreSelectedInvoices([invoice.id])
  router.push('/company/billing/pay')
}

const downloadPdf = async invoice => {
  try {
    const blob = await $api(`/billing/invoices/${invoice.id}/pdf`, {
      responseType: 'blob',
    })

    const url = URL.createObjectURL(blob)
    const a = document.createElement('a')

    a.href = url
    a.download = `${invoice.number || `invoice-${invoice.id}`}.pdf`
    a.click()
    URL.revokeObjectURL(url)
  }
  catch {
    // Error handled by $api onResponseError
  }
}

// ADR-964.3 — the totals live here (the summary shows only what is owed), over an explicit period
const totals = computed(() => store.overview?.finance_summary?.[0] ?? null)
const fmtTotal = key => formatMoney(totals.value?.[key] ?? 0, { currency: totals.value?.currency })

onMounted(() => {
  loadInvoices()
  if (!store.overview) store.fetchOverview().catch(() => {}) // ensure payability capability is known
})
watch(statusFilter, () => loadInvoices(1))
</script>

<template>
  <VCard
    v-if="totals"
    class="mb-6"
    data-test="billing-finance-summary"
  >
    <VCardItem>
      <VCardTitle>{{ t('companyBilling.totals.title') }}</VCardTitle>
      <VCardSubtitle
        class="text-wrap"
        data-test="totals-period"
      >
        {{ totals.since ? t('companyBilling.totals.since', { date: formatDate(totals.since) }) : t('companyBilling.totals.noInvoice') }}
      </VCardSubtitle>
    </VCardItem>
    <VCardText class="d-flex flex-wrap gap-6">
      <div>
        <div class="text-body-2 text-medium-emphasis">
          {{ t('companyBilling.summary.billed') }}
        </div>
        <div class="text-h6">
          {{ fmtTotal('billed_cents') }}
        </div>
      </div>
      <div>
        <div class="text-body-2 text-medium-emphasis">
          {{ t('companyBilling.totals.settled') }}
        </div>
        <div
          class="text-h6 text-success"
          data-test="totals-settled"
        >
          {{ fmtTotal('settled_cents') }}
        </div>
      </div>
      <div>
        <div class="text-body-2 text-medium-emphasis">
          {{ t('companyBilling.summary.outstanding') }}
        </div>
        <div
          class="text-h6"
          :class="totals.outstanding_cents > 0 ? 'text-error' : ''"
          data-test="totals-outstanding"
        >
          {{ fmtTotal('outstanding_cents') }}
        </div>
      </div>
      <div v-if="totals.overdue_cents > 0">
        <div class="text-body-2 text-medium-emphasis">
          {{ t('companyBilling.summary.overdue') }}
        </div>
        <div class="text-h6 text-error">
          {{ fmtTotal('overdue_cents') }}
        </div>
      </div>
    </VCardText>
    <VCardText class="pt-0 text-body-2 text-medium-emphasis">
      {{ t('companyBilling.totals.hint') }}
    </VCardText>
  </VCard>

  <VCard>
    <VCardTitle class="d-flex align-center">
      <VIcon
        icon="tabler-file-invoice"
        class="me-2"
      />
      {{ t('companyBilling.invoices') }}
      <VSpacer />
      <AppSelect
        v-model="statusFilter"
        :items="statusOptions"
        density="compact"
        style="max-inline-size: 160px;"
      />
    </VCardTitle>

    <VCardText class="pa-0">
      <VSkeletonLoader
        v-if="isLoading && store.invoices.length === 0"
        type="table"
      />

      <EmptyState
        v-else-if="store.invoices.length === 0 && !isLoading"
        icon="tabler-file-invoice"
        :title="t('companyBilling.noInvoices')"
        :description="t('companyBilling.noInvoicesDescription')"
      />

      <VDataTable
        v-else
        :headers="headers"
        :items="store.invoices"
        :loading="isLoading"
        :items-per-page="store.invoicePagination.per_page"
        hide-default-footer
        class="text-no-wrap"
      >
        <template #item.number="{ item }">
          <RouterLink
            :to="`/company/billing/invoices/${item.id}`"
            class="text-body-1 font-weight-medium text-primary text-decoration-none"
          >
            {{ item.display_number || item.number }}
          </RouterLink>
          <div
            v-if="item.period_start && item.period_end"
            class="text-body-2 text-medium-emphasis"
          >
            {{ formatPeriod(item) }}
          </div>
        </template>

        <template #item.status="{ item }">
          <!-- ADR-962.59 — the bank is paying it : « Paiement en cours », not « à payer » -->
          <StatusChip
            v-if="item.payment_in_flight"
            status="processing"
            domain="scheduledDebit"
            data-test="invoice-in-flight"
          >
            {{ t('companyBilling.inFlight.status') }}
          </StatusChip>
          <StatusChip
            v-else
            :status="item.status"
            domain="invoice"
          >
            {{ statusLabel(item.status) }}
          </StatusChip>
        </template>




        <template #item.amount="{ item }">
          <div class="font-weight-medium">
            {{ formatMoney(item.amount, { currency: item.currency }) }}
          </div>
          <div
            v-if="item.tax_amount"
            class="text-caption text-medium-emphasis text-no-wrap"
          >
            {{ t('companyBilling.invoiceHtVat', { ht: formatMoney(item.subtotal, { currency: item.currency }), vat: formatMoney(item.tax_amount, { currency: item.currency }) }) }}
          </div>
        </template>

        <template #item.amount_due="{ item }">
          <span :class="item.payment_in_flight ? 'text-info' : (item.amount_due > 0 ? 'text-error' : 'text-success')">
            {{ formatMoney(item.amount_due, { currency: item.currency }) }}
          </span>
        </template>

        <template #item.issued_at="{ item }">
          {{ formatDate(item.issued_at) }}
        </template>

        <template #item.actions="{ item }">
          <div class="d-flex gap-1 justify-end">
            <IconBtn
              size="small"
              :title="t('companyBilling.invoiceDownloadPdf')"
              @click="downloadPdf(item)"
            >
              <VIcon icon="tabler-download" />
            </IconBtn>
            <VBtn
              v-if="canPayOnline && ['open', 'overdue'].includes(item.status) && item.amount_due > 0 && !item.payment_in_flight"
              v-can="'billing.manage'"
              size="small"
              variant="tonal"
              :color="item.status === 'overdue' ? 'error' : 'primary'"
              @click="goToPay(item)"
            >
              {{ t('companyBilling.invoicePay') }}
            </VBtn>
          </div>
        </template>

        <template #bottom>
          <VDivider />
          <div class="d-flex align-center justify-space-between flex-wrap gap-3 pa-4">
            <span class="text-body-2 text-disabled">
              {{ t('companyBilling.invoiceCount', { count: store.invoicePagination.total }) }}
            </span>
            <VPagination
              v-if="store.invoicePagination.last_page > 1"
              :model-value="store.invoicePagination.current_page"
              :length="store.invoicePagination.last_page"
              :total-visible="5"
              @update:model-value="onPageChange"
            />
          </div>
        </template>
      </VDataTable>
    </VCardText>
  </VCard>
</template>
