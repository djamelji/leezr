<script setup>
import StatusChip from '@/core/components/StatusChip.vue'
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

// ── Idempotency key generator ──────────────────────────
const generateKey = action => {
  const now = new Date()
  const ts = now.toISOString().replace(/[-:T.Z]/g, '').slice(0, 14)
  const rand = Math.random().toString(36).slice(2, 8)

  return `ui-${action}-${ts}-${rand}`
}

// ── Can-act guards ─────────────────────────────────────
const canMarkPaid = invoice => ['open', 'overdue'].includes(invoice.status)
const canVoid = invoice => ['open', 'overdue'].includes(invoice.status)
const canEditNotes = invoice => !!invoice.finalized_at || !!invoice.number

// ADR-962.97 — paid invoices, and void ones that may have received a payment after the void (the dialog shows what is left)
const canRefund = invoice => ['paid', 'void', 'voided'].includes(invoice.status) && (invoice.refund_headroom == null || invoice.refund_headroom > 0)
const canRetryPayment = invoice => invoice.status === 'overdue'
const canWriteOff = invoice => invoice.status === 'overdue'

const canForceDunning = invoice => {
  return invoice.status === 'open' || invoice.status === 'overdue'
}

const dunningTarget = invoice => {
  if (invoice.status === 'open') return 'overdue'
  if (invoice.status === 'overdue') return 'uncollectible'

  return null
}

const canIssueCreditNote = invoice => {
  // BILL-010: the canonical voided status stored by the backend is 'void' (not 'voided').
  // Using the wrong literal here would wrongly allow a credit note against a voided invoice.
  return !!invoice.finalized_at && invoice.status !== 'void'
}

// ── Headers ────────────────────────────────────────────
const headers = computed(() => {
  const cols = [
    { title: t('platformBilling.company'), key: 'company', sortable: false },
    { title: t('platformBilling.invoiceNumber'), key: 'number' },
    { title: t('platformBilling.status'), key: 'status', width: '130px' },
    { title: t('platformBilling.amount'), key: 'amount', align: 'end' },
    { title: t('platformBilling.amountDue'), key: 'amount_due', align: 'end' },
    { title: t('platformBilling.issuedAt'), key: 'issued_at' },
    { title: t('platformBilling.dueAt'), key: 'due_at' },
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

// ── Confirm dialog state (mark-paid / void / retry / writeoff) ──
const confirmDialog = ref(false)
const confirmAction = ref(null) // 'markPaid' | 'void' | 'retry' | 'writeOff'
const confirmInvoice = ref(null)
const confirmLoading = ref(false)

const confirmTitle = computed(() => {
  const map = {
    markPaid: t('platformBilling.confirmMarkPaidTitle'),
    void: t('platformBilling.confirmVoidTitle'),
    retry: t('platformBilling.dialogs.retry.title'),
    writeOff: t('platformBilling.dialogs.writeOff.title'),
  }

  return map[confirmAction.value] || ''
})

const confirmBody = computed(() => {
  const number = confirmInvoice.value?.number || '—'
  const map = {
    markPaid: t('platformBilling.confirmMarkPaidBody', { number }),
    void: t('platformBilling.confirmVoidBody', { number }),
    retry: t('platformBilling.dialogs.retry.body', { number }),
    writeOff: t('platformBilling.dialogs.writeOff.body', { number }),
  }

  return map[confirmAction.value] || ''
})

const confirmColor = computed(() => {
  if (confirmAction.value === 'void' || confirmAction.value === 'writeOff')
    return 'error'

  if (confirmAction.value === 'retry')
    return 'warning'

  return 'primary'
})

const openConfirm = (action, invoice) => {
  confirmAction.value = action
  confirmInvoice.value = invoice
  confirmDialog.value = true
}

const handleConfirm = async confirmed => {
  if (!confirmed || !confirmInvoice.value) {
    confirmDialog.value = false

    return
  }

  const invoice = confirmInvoice.value
  const action = confirmAction.value

  confirmLoading.value = true
  try {
    if (action === 'markPaid') {
      await store.markPaidOffline(invoice.id, generateKey('mark-paid'))
      toast(t('platformBilling.markPaidSuccess'), 'success')
    }
    else if (action === 'void') {
      await store.voidInvoice(invoice.id, generateKey('void'))
      toast(t('platformBilling.voidSuccess'), 'success')
    }
    else if (action === 'retry') {
      await store.retryInvoicePayment(invoice.id, { idempotency_key: generateKey('retry') })
      toast(t('platformBilling.toasts.retrySuccess'), 'success')
    }
    else if (action === 'writeOff') {
      await store.writeOffInvoice(invoice.id, { idempotency_key: generateKey('writeoff') })
      toast(t('platformBilling.toasts.writeOffSuccess'), 'success')
    }
  }
  catch (error) {
    handleError(error)
  }
  finally {
    confirmLoading.value = false
    confirmDialog.value = false
  }
}

// ── Notes dialog state ─────────────────────────────────
const notesDialog = ref(false)
const notesInvoice = ref(null)
const notesText = ref('')
const notesSaving = ref(false)

const openNotes = invoice => {
  notesInvoice.value = invoice
  notesText.value = invoice.notes || ''
  notesDialog.value = true
}

const saveNotes = async () => {
  if (!notesInvoice.value || notesSaving.value) return
  notesSaving.value = true

  try {
    await store.updateInvoiceNotes(notesInvoice.value.id, notesText.value || null)
    toast(t('platformBilling.notesSuccess'), 'success')
    notesDialog.value = false
  }
  catch (error) {
    handleError(error)
  }
  finally {
    notesSaving.value = false
  }
}

// ── Refund dialog state (ADR-962.97) ──────────────────
// The operator picks the PAYMENT to give back, its destination (bank through the provider, or the wallet), the amount in
// the invoice currency (≤ what is still refundable), an internal reason and the wording the company reads.
const refundDialog = ref(false)
const refundInvoice = ref(null)
const refundInfo = ref(null)
const refundLoading = ref(false)
const refundPaymentId = ref(null)
const refundDestination = ref('bank')
const refundAmount = ref(null)
const refundReason = ref('')
const refundPublicReason = ref('')
const refundSaving = ref(false)
const refundKey = ref('')

const refundPayment = computed(() => refundInfo.value?.payments?.find(p => p.id === refundPaymentId.value) || null)
const refundMax = computed(() => Math.min(refundPayment.value?.refundable ?? 0, refundInfo.value?.invoice_headroom ?? 0))
const refundCents = computed(() => Math.round(Number(refundAmount.value || 0) * 100))

const refundPaymentItems = computed(() => (refundInfo.value?.payments || []).map(p => ({
  value: p.id,
  title: t('platformBilling.dialogs.refund.paymentItem', {
    id: p.id,
    provider: p.provider,
    date: formatDate(p.created_at),
    refundable: formatMoney(p.refundable, { currency: p.currency }),
    collected: formatMoney(p.collected, { currency: p.currency }),
  }),
  props: { disabled: p.refundable <= 0 },
})))

const refundDestinations = computed(() => [
  { value: 'bank', title: t('platformBilling.dialogs.refund.destBank'), props: { disabled: !refundPayment.value?.bank_refundable } },
  { value: 'wallet', title: t('platformBilling.dialogs.refund.destWallet') },
])

const openRefund = async invoice => {
  refundInvoice.value = invoice
  refundInfo.value = null
  refundPaymentId.value = null
  refundAmount.value = null
  refundReason.value = ''
  refundPublicReason.value = ''
  refundKey.value = generateKey('refund') // one operation = one key, kept across a retry of the same submission
  refundDialog.value = true
  refundLoading.value = true
  try {
    refundInfo.value = await store.fetchRefundable(invoice.id)

    const refundable = refundInfo.value.payments.filter(p => p.refundable > 0)
    if (refundable.length === 1)
      refundPaymentId.value = refundable[0].id
  }
  catch (error) {
    handleError(error)
  }
  finally {
    refundLoading.value = false
  }
}

watch(refundPayment, p => { refundDestination.value = p?.bank_refundable ? 'bank' : 'wallet' })

const refundValid = computed(() => !!refundPayment.value && refundCents.value > 0 && refundCents.value <= refundMax.value
  && refundReason.value.trim().length > 0)

const submitRefund = async () => {
  if (!refundInvoice.value || refundSaving.value || !refundValid.value) return
  refundSaving.value = true

  try {
    const res = await store.refundInvoice(refundInvoice.value.id, {
      'payment_id': refundPaymentId.value,
      'destination': refundDestination.value,
      'amount': refundCents.value,
      'reason': refundReason.value.trim(),
      'public_reason': refundPublicReason.value.trim() || null,
      'idempotency_key': refundKey.value,
    })

    const status = res?.refund?.status

    toast(t(`platformBilling.toasts.refund_${status}`, t('platformBilling.toasts.refundSuccess')), status === 'succeeded' ? 'success' : 'info')
    refundDialog.value = false
  }
  catch (error) {
    handleError(error)
  }
  finally {
    refundSaving.value = false
  }
}

// ── Dunning transition dialog state ────────────────────
const dunningDialog = ref(false)
const dunningInvoice = ref(null)
const dunningSaving = ref(false)

const openDunning = invoice => {
  dunningInvoice.value = invoice
  dunningDialog.value = true
}

const submitDunning = async () => {
  if (!dunningInvoice.value || dunningSaving.value) return
  const target = dunningTarget(dunningInvoice.value)
  if (!target) return

  dunningSaving.value = true

  try {
    await store.forceDunningTransition(dunningInvoice.value.id, {
      target_status: target,
      idempotency_key: generateKey('dunning'),
    })

    toast(t('platformBilling.toasts.dunningSuccess'), 'success')
    dunningDialog.value = false
  }
  catch (error) {
    handleError(error)
  }
  finally {
    dunningSaving.value = false
  }
}

// ── Credit note dialog state ───────────────────────────
const creditNoteDialog = ref(false)
const creditNoteInvoice = ref(null)
const creditNoteAmount = ref(null) // in currency units (euros), like the refund dialog — sent in cents (ADR-964.5)
const creditNoteCents = computed(() => Math.round(Number(creditNoteAmount.value || 0) * 100))
const creditNoteReason = ref('')
const creditNoteApplyWallet = ref(false)
const creditNoteSaving = ref(false)
const creditNoteKey = ref('') // one credit note = one key, kept across a retry of the same submission (ADR-964.5)

const openCreditNote = invoice => {
  creditNoteInvoice.value = invoice
  creditNoteAmount.value = null
  creditNoteReason.value = ''
  creditNoteApplyWallet.value = false
  creditNoteKey.value = generateKey('credit-note')
  creditNoteDialog.value = true
}

const creditNoteValid = computed(() => {
  return creditNoteCents.value > 0 && creditNoteCents.value <= (creditNoteInvoice.value?.amount ?? 0) && creditNoteReason.value.trim().length > 0
})

const submitCreditNote = async () => {
  if (!creditNoteInvoice.value || creditNoteSaving.value || !creditNoteValid.value) return
  creditNoteSaving.value = true

  try {
    await store.issueManualCreditNote(creditNoteInvoice.value.id, {
      amount: creditNoteCents.value,
      reason: creditNoteReason.value.trim(),
      apply_to_wallet: creditNoteApplyWallet.value,
      idempotency_key: creditNoteKey.value,
    })

    toast(t('platformBilling.toasts.creditNoteSuccess'), 'success')
    creditNoteDialog.value = false
  }
  catch (error) {
    handleError(error)
  }
  finally {
    creditNoteSaving.value = false
  }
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

const downloadPdf = invoice => {
  window.open(`/api/platform/billing/invoices/${invoice.id}/pdf`, '_blank')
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
  <VAlert
    type="info"
    variant="tonal"
    density="compact"
    class="mb-4"
  >
    <VAlertTitle>
      <VIcon
        icon="tabler-file-invoice"
        size="20"
        class="me-2"
      />
      {{ t('platformBilling.invoices.headerTitle') }}
    </VAlertTitle>
    {{ t('platformBilling.invoices.headerDesc') }}
  </VAlert>

  <VCard>
    <VCardTitle class="d-flex align-center">
      <VIcon
        icon="tabler-file-invoice"
        class="me-2"
      />
      {{ t('platformBilling.tabs.invoices') }}
      <VSpacer />
      <VBtn
        variant="tonal"
        size="small"
        prepend-icon="tabler-download"
        @click="exportCsv"
      >
        {{ t('platformBilling.exportCsv') }}
      </VBtn>
    </VCardTitle>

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

    <VCardText>
      <VRow
        dense
        class="mb-2"
      >
        <VCol
          cols="12"
          md="4"
        >
          <AppTextField
            v-model="searchQuery"
            :placeholder="t('platformBilling.searchInvoices')"
            prepend-inner-icon="tabler-search"
            density="compact"
            clearable
            @input="debouncedSearch"
            @click:clear="searchQuery = ''; load(1)"
          />
        </VCol>
        <VCol
          cols="6"
          md="2"
        >
          <AppSelect
            v-model="statusFilter"
            :items="statusOptions"
            density="compact"
          />
        </VCol>
        <VCol
          cols="6"
          md="3"
        >
          <AppDateField
            v-model="dateFrom"
            :placeholder="t('platformBilling.dateFrom')"
            density="compact"
            clearable
          />
        </VCol>
        <VCol
          cols="6"
          md="3"
        >
          <AppDateField
            v-model="dateTo"
            :min="dateFrom || null"
            :placeholder="t('platformBilling.dateTo')"
            density="compact"
            clearable
          />
        </VCol>
      </VRow>
    </VCardText>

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
        <template #item.company="{ item }">
          <div
            v-if="item.company?.id"
            class="d-flex align-center gap-1"
          >
            <RouterLink
              :to="{ name: 'platform-companies-id', params: { id: item.company.id, tab: 'billing' } }"
              class="font-weight-medium text-high-emphasis text-decoration-none"
            >
              {{ item.company.name }}
            </RouterLink>
          </div>
          <span
            v-else
            class="font-weight-medium"
          >—</span>
        </template>

        <template #item.number="{ item }">
          <RouterLink
            :to="`/platform/billing/invoices/${item.id}`"
            class="text-body-1 font-weight-medium text-primary text-decoration-none"
          >
            {{ item.number }}
          </RouterLink>
        </template>

        <template #item.status="{ item }">
          <StatusChip
            :status="item.status"
            domain="invoice"
          >
            {{ statusLabel(item.status) }}
          </StatusChip>
        </template>

        <template #item.amount="{ item }">
          {{ formatMoney(item.amount, { currency: item.currency }) }}
        </template>

        <template #item.amount_due="{ item }">
          <span :class="item.amount_due > 0 ? 'text-error' : 'text-success'">
            {{ formatMoney(item.amount_due, { currency: item.currency }) }}
          </span>
        </template>

        <template #item.issued_at="{ item }">
          {{ formatDate(item.issued_at) }}
        </template>

        <template #item.due_at="{ item }">
          {{ formatDate(item.due_at) }}
        </template>

        <!-- Actions column (manage_billing only) -->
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
              <!-- Basic actions (D2b) -->
              <VListItem
                :disabled="!canMarkPaid(item)"
                @click="openConfirm('markPaid', item)"
              >
                <template #prepend>
                  <VIcon
                    icon="tabler-cash"
                    size="20"
                  />
                </template>
                <VListItemTitle>{{ t('platformBilling.actionMarkPaid') }}</VListItemTitle>
              </VListItem>

              <VListItem
                :disabled="!canVoid(item)"
                @click="openConfirm('void', item)"
              >
                <template #prepend>
                  <VIcon
                    icon="tabler-file-off"
                    size="20"
                  />
                </template>
                <VListItemTitle>{{ t('platformBilling.actionVoid') }}</VListItemTitle>
              </VListItem>

              <VListItem
                :disabled="!canEditNotes(item)"
                @click="openNotes(item)"
              >
                <template #prepend>
                  <VIcon
                    icon="tabler-notes"
                    size="20"
                  />
                </template>
                <VListItemTitle>{{ t('platformBilling.actionEditNotes') }}</VListItemTitle>
              </VListItem>

              <VListItem
                :disabled="!item.finalized_at"
                @click="downloadPdf(item)"
              >
                <template #prepend>
                  <VIcon
                    icon="tabler-download"
                    size="20"
                  />
                </template>
                <VListItemTitle>{{ t('platformBilling.downloadPdf') }}</VListItemTitle>
              </VListItem>

              <VDivider class="my-1" />

              <!-- Advanced actions (D4a) -->
              <VListItem
                :disabled="!canRefund(item)"
                @click="openRefund(item)"
              >
                <template #prepend>
                  <VIcon
                    icon="tabler-receipt-refund"
                    size="20"
                  />
                </template>
                <VListItemTitle>{{ t('platformBilling.advancedActions.refund') }}</VListItemTitle>
              </VListItem>

              <VListItem
                :disabled="!canRetryPayment(item)"
                @click="openConfirm('retry', item)"
              >
                <template #prepend>
                  <VIcon
                    icon="tabler-refresh"
                    size="20"
                  />
                </template>
                <VListItemTitle>{{ t('platformBilling.advancedActions.retryPayment') }}</VListItemTitle>
              </VListItem>

              <VListItem
                :disabled="!canForceDunning(item)"
                @click="openDunning(item)"
              >
                <template #prepend>
                  <VIcon
                    icon="tabler-arrow-right"
                    size="20"
                  />
                </template>
                <VListItemTitle>{{ t('platformBilling.advancedActions.forceDunning') }}</VListItemTitle>
              </VListItem>

              <VListItem
                :disabled="!canIssueCreditNote(item)"
                @click="openCreditNote(item)"
              >
                <template #prepend>
                  <VIcon
                    icon="tabler-credit-card-refund"
                    size="20"
                  />
                </template>
                <VListItemTitle>{{ t('platformBilling.advancedActions.creditNote') }}</VListItemTitle>
              </VListItem>

              <VListItem
                :disabled="!canWriteOff(item)"
                @click="openConfirm('writeOff', item)"
              >
                <template #prepend>
                  <VIcon
                    icon="tabler-file-x"
                    size="20"
                    color="error"
                  />
                </template>
                <VListItemTitle class="text-error">
                  {{ t('platformBilling.advancedActions.writeOff') }}
                </VListItemTitle>
              </VListItem>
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

  <!-- ═══ Confirm Dialog (mark-paid / void / retry / writeoff) ═══ -->
  <VDialog
    v-model="confirmDialog"
    max-width="480"
    :persistent="confirmLoading"
  >
    <VCard>
      <VCardTitle class="text-h6 pa-6 pb-2">
        {{ confirmTitle }}
      </VCardTitle>
      <VCardText class="pa-6 pt-2">
        <p class="text-body-1 mb-0">
          {{ confirmBody }}
        </p>
      </VCardText>
      <VCardActions class="pa-6 pt-0">
        <VSpacer />
        <VBtn
          variant="tonal"
          color="secondary"
          :disabled="confirmLoading"
          @click="handleConfirm(false)"
        >
          {{ t('common.cancel') }}
        </VBtn>
        <VBtn
          :color="confirmColor"
          :loading="confirmLoading"
          @click="handleConfirm(true)"
        >
          {{ t('common.confirm') }}
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>

  <!-- ═══ Notes Dialog ═══ -->
  <VDialog
    v-model="notesDialog"
    max-width="500"
  >
    <VCard>
      <VCardTitle class="pa-6 pb-2">
        {{ t('platformBilling.notesDialogTitle') }}
      </VCardTitle>
      <VCardSubtitle class="px-6">
        {{ t('platformBilling.notesDialogSubtitle', { number: notesInvoice?.number || '—' }) }}
      </VCardSubtitle>
      <VCardText class="pa-6">
        <AppTextarea
          v-model="notesText"
          :placeholder="t('platformBilling.notesPlaceholder')"
          rows="4"
          counter="2000"
          maxlength="2000"
        />
      </VCardText>
      <VCardActions class="pa-6 pt-0">
        <VSpacer />
        <VBtn
          variant="tonal"
          color="secondary"
          @click="notesDialog = false"
        >
          {{ t('common.cancel') }}
        </VBtn>
        <VBtn
          color="primary"
          :loading="notesSaving"
          @click="saveNotes"
        >
          {{ t('common.save') }}
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>

  <!-- ═══ Refund Dialog (D4a, ADR-962.97) ═══ -->
  <VDialog
    v-model="refundDialog"
    max-width="620"
  >
    <VCard data-test="refund-dialog">
      <VCardTitle class="pa-6 pb-2">
        {{ t('platformBilling.dialogs.refund.title') }}
      </VCardTitle>
      <VCardSubtitle class="px-6">
        {{ t('platformBilling.dialogs.refund.subtitle', { number: refundInvoice?.number || '—' }) }}
      </VCardSubtitle>
      <VCardText class="pa-6">
        <VProgressLinear
          v-if="refundLoading"
          indeterminate
        />
        <VAlert
          v-else-if="refundInfo && !refundInfo.payments.some(p => p.refundable > 0)"
          type="info"
          variant="tonal"
        >
          {{ t('platformBilling.dialogs.refund.nothing') }}
        </VAlert>
        <VRow v-else-if="refundInfo">
          <VCol
            v-if="['void', 'voided'].includes(refundInfo.invoice_status)"
            cols="12"
          >
            <VAlert
              type="warning"
              variant="tonal"
              density="compact"
            >
              {{ t('platformBilling.dialogs.refund.afterVoid') }}
            </VAlert>
          </VCol>
          <VCol cols="12">
            <AppSelect
              v-model="refundPaymentId"
              :items="refundPaymentItems"
              :label="t('platformBilling.dialogs.refund.payment')"
            />
          </VCol>
          <VCol
            cols="12"
            sm="6"
          >
            <AppSelect
              v-model="refundDestination"
              :items="refundDestinations"
              :disabled="!refundPayment"
              :label="t('platformBilling.dialogs.refund.destination')"
            />
          </VCol>
          <VCol
            cols="12"
            sm="6"
          >
            <AppTextField
              v-model="refundAmount"
              :label="t('platformBilling.dialogs.refund.amountMajor', { currency: refundPayment?.currency || 'EUR' })"
              type="number"
              min="0.01"
              step="0.01"
              :disabled="!refundPayment"
              :hint="refundPayment ? t('platformBilling.dialogs.refund.max', { max: formatMoney(refundMax, { currency: refundPayment.currency }) }) : ''"
              persistent-hint
              :rules="[v => (Math.round(Number(v || 0) * 100) > 0 && Math.round(Number(v || 0) * 100) <= refundMax) || t('platformBilling.dialogs.refund.amountRange')]"
            />
          </VCol>
          <VCol cols="12">
            <AppTextarea
              v-model="refundReason"
              :label="t('platformBilling.dialogs.refund.reason')"
              :hint="t('platformBilling.dialogs.refund.reasonHint')"
              persistent-hint
              rows="2"
              counter="500"
              maxlength="500"
              :rules="[v => !!v?.trim() || t('platformBilling.dialogs.refund.reasonRequired')]"
            />
          </VCol>
          <VCol cols="12">
            <AppTextField
              v-model="refundPublicReason"
              :label="t('platformBilling.dialogs.refund.publicReason')"
              :hint="t('platformBilling.dialogs.refund.publicReasonHint')"
              persistent-hint
              maxlength="255"
            />
          </VCol>
          <VCol
            v-if="refundPayment && refundCents > 0"
            cols="12"
          >
            <VAlert
              type="info"
              variant="tonal"
              density="compact"
              data-test="refund-preview"
            >
              {{ t(`platformBilling.dialogs.refund.preview_${refundDestination}`, { amount: formatMoney(refundCents, { currency: refundPayment.currency }) }) }}
            </VAlert>
          </VCol>
          <VCol
            v-if="refundInfo.refunds.length"
            cols="12"
          >
            <div class="text-overline">
              {{ t('platformBilling.dialogs.refund.previous') }}
            </div>
            <VTable density="compact">
              <tbody>
                <tr
                  v-for="r in refundInfo.refunds"
                  :key="r.id"
                >
                  <td>{{ formatDate(r.created_at) }}</td>
                  <td>{{ formatMoney(r.amount, { currency: r.currency }) }}</td>
                  <td>{{ t(`platformBilling.dialogs.refund.dest_${r.destination}`) }}</td>
                  <td>
                    <VChip
                      size="x-small"
                      label
                      :color="{ succeeded: 'success', failed: 'error', canceled: 'secondary' }[r.status] || 'warning'"
                    >
                      {{ t(`platformBilling.dialogs.refund.status_${r.status}`) }}
                    </VChip>
                  </td>
                  <td class="text-caption">
                    {{ r.reason_internal }}
                  </td>
                </tr>
              </tbody>
            </VTable>
          </VCol>
        </VRow>
      </VCardText>
      <VCardActions class="pa-6 pt-0">
        <VSpacer />
        <VBtn
          variant="tonal"
          color="secondary"
          @click="refundDialog = false"
        >
          {{ t('common.cancel') }}
        </VBtn>
        <VBtn
          color="warning"
          :loading="refundSaving"
          :disabled="!refundValid"
          @click="submitRefund"
        >
          {{ t('platformBilling.dialogs.refund.confirm') }}
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>

  <!-- ═══ Dunning Transition Dialog (D4a) ═══ -->
  <VDialog
    v-model="dunningDialog"
    max-width="480"
  >
    <VCard>
      <VCardTitle class="pa-6 pb-2">
        {{ t('platformBilling.dialogs.dunning.title') }}
      </VCardTitle>
      <VCardText class="pa-6 pt-2">
        <p class="text-body-1 mb-4">
          {{ t('platformBilling.dialogs.dunning.body', { number: dunningInvoice?.number || '—' }) }}
        </p>
        <StatusChip
          :status="dunningInvoice?.status || 'open'"
          domain="invoice"
          class="me-2"
        >
          {{ statusLabel(dunningInvoice?.status) }}
        </StatusChip>
        <VIcon icon="tabler-arrow-right" />
        <StatusChip
          :status="dunningTarget(dunningInvoice)"
          domain="invoice"
          class="ms-2"
        >
          {{ statusLabel(dunningTarget(dunningInvoice)) }}
        </StatusChip>
      </VCardText>
      <VCardActions class="pa-6 pt-0">
        <VSpacer />
        <VBtn
          variant="tonal"
          color="secondary"
          @click="dunningDialog = false"
        >
          {{ t('common.cancel') }}
        </VBtn>
        <VBtn
          :color="dunningTarget(dunningInvoice) === 'uncollectible' ? 'error' : 'warning'"
          :loading="dunningSaving"
          @click="submitDunning"
        >
          {{ t('platformBilling.dialogs.dunning.confirm') }}
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>

  <!-- ═══ Credit Note Dialog (D4a) ═══ -->
  <VDialog
    v-model="creditNoteDialog"
    max-width="500"
  >
    <VCard>
      <VCardTitle class="pa-6 pb-2">
        {{ t('platformBilling.dialogs.creditNote.title') }}
      </VCardTitle>
      <VCardSubtitle class="px-6">
        {{ t('platformBilling.dialogs.creditNote.subtitle', { number: creditNoteInvoice?.number || '—' }) }}
      </VCardSubtitle>
      <VCardText class="pa-6">
        <VRow>
          <VCol cols="12">
            <AppTextField
              v-model="creditNoteAmount"
              :label="t('platformBilling.dialogs.creditNote.amountMajor', { currency: creditNoteInvoice?.currency || 'EUR' })"
              type="number"
              min="0.01"
              step="0.01"
              :hint="creditNoteInvoice ? t('platformBilling.dialogs.refund.max', { max: formatMoney(creditNoteInvoice.amount, { currency: creditNoteInvoice.currency }) }) : ''"
              persistent-hint
              :rules="[v => (Math.round(Number(v || 0) * 100) > 0 && Math.round(Number(v || 0) * 100) <= (creditNoteInvoice?.amount ?? 0)) || t('platformBilling.dialogs.creditNote.amountRange')]"
            />
          </VCol>
          <VCol cols="12">
            <AppTextarea
              v-model="creditNoteReason"
              :label="t('platformBilling.dialogs.creditNote.reason')"
              rows="3"
              counter="500"
              maxlength="500"
              :rules="[v => !!v?.trim() || t('platformBilling.dialogs.creditNote.reasonRequired')]"
            />
          </VCol>
          <VCol cols="12">
            <VSwitch
              v-model="creditNoteApplyWallet"
              :label="t('platformBilling.dialogs.creditNote.applyToWallet')"
              color="primary"
              density="compact"
            />
          </VCol>
        </VRow>
      </VCardText>
      <VCardActions class="pa-6 pt-0">
        <VSpacer />
        <VBtn
          variant="tonal"
          color="secondary"
          @click="creditNoteDialog = false"
        >
          {{ t('common.cancel') }}
        </VBtn>
        <VBtn
          color="primary"
          :loading="creditNoteSaving"
          :disabled="!creditNoteValid"
          @click="submitCreditNote"
        >
          {{ t('platformBilling.dialogs.creditNote.confirm') }}
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>
</template>
