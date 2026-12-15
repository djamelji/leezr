<script setup>
import AppStatStrip from '@/components/app/AppStatStrip.vue'
import StatusChip from '@/core/components/StatusChip.vue'
import EmptyState from '@/core/components/EmptyState.vue'
import { usePlatformPaymentsStore } from '@/modules/platform-admin/billing/billing.store'
import { formatMoney } from '@/utils/money'
import { formatDate, formatDateTime } from '@/utils/datetime'

const { t } = useI18n()
const store = usePlatformPaymentsStore()
const { toast } = useAppToast()

const isLoading = ref(true)
const search = ref('')
const dunningStatusFilter = ref('')
const actionLoading = ref({})

const headers = computed(() => [
  // M-F list template — 9 columns → 5 : the invoice (number, company), state (days late under it), what is owed,
  // the retries (next one under it), actions (retry first ; escalate / write off in the menu).
  { title: t('platformBilling.invoices.invoiceColumn'), key: 'number', minWidth: '280px' },
  { title: t('platformBilling.status'), key: 'status', width: '180px' },
  { title: t('platformBilling.amountDue'), key: 'amount_due', align: 'end', width: '150px' },
  { title: t('platformBilling.retryCount'), key: 'retry_count', width: '220px' },
  { title: '', key: 'actions', sortable: false, align: 'end', width: '170px' },
])

const dunningStatusOptions = computed(() => [
  { title: t('platformBilling.filterAll'), value: '' },
  { title: t('platformBilling.dunning.filterOverdue'), value: 'overdue' },
  { title: t('platformBilling.dunning.filterUncollectible'), value: 'uncollectible' },
])

const statusLabel = status => {
  const map = { overdue: 'statusOverdue', uncollectible: 'statusUncollectible' }

  return t(`platformBilling.${map[status] || status}`)
}

const daysOverdue = dueAt => {
  if (!dueAt) return 0
  const diff = Date.now() - new Date(dueAt).getTime()

  return Math.max(0, Math.floor(diff / (1000 * 60 * 60 * 24)))
}

const dunningStats = computed(() => {
  const invoices = store.dunningInvoices || []
  const total = invoices.reduce((sum, inv) => sum + (inv.amount_due || 0), 0)

  return {
    count: invoices.length,
    totalAtRisk: total,
    currency: invoices[0]?.currency || 'EUR',
  }
})

// M-F — the page opens on what is at stake (one strip), not a red banner
const stakes = computed(() => {
  const items = store.dunningInvoices || []
  const late30 = items.filter(i => daysOverdue(i.due_at) > 30).length
  const exhausted = items.filter(i => (i.retry_count || 0) >= 3).length

  return [
    { key: 'at_risk', label: t('platformBilling.dunning.totalAtRisk'), value: formatMoney(dunningStats.value.totalAtRisk, { currency: dunningStats.value.currency }), tone: 'error' },
    { key: 'count', label: t('platformBilling.dunning.invoicesLabel'), value: String(dunningStats.value.count) },
    { key: 'late30', label: t('platformBilling.dunning.lateOver30'), value: String(late30), tone: late30 ? 'warning' : 'muted' },
    { key: 'exhausted', label: t('platformBilling.dunning.retriesExhausted'), value: String(exhausted), tone: exhausted ? 'warning' : 'muted' },
  ]
})

const filteredInvoices = computed(() => {
  let items = store.dunningInvoices || []
  if (dunningStatusFilter.value)
    items = items.filter(i => i.status === dunningStatusFilter.value)

  if (search.value) {
    const q = search.value.toLowerCase()

    items = items.filter(i =>
      i.company?.name?.toLowerCase().includes(q)
      || i.number?.toLowerCase().includes(q),
    )
  }

  return items
})

// Retry confirmation dialog
const retryTarget = ref(null)
const isRetryDialogOpen = ref(false)

const confirmRetry = item => {
  retryTarget.value = item
  isRetryDialogOpen.value = true
}

const handleRetry = async () => {
  const item = retryTarget.value
  if (!item) return

  isRetryDialogOpen.value = false
  actionLoading.value = { ...actionLoading.value, [item.id]: 'retry' }
  try {
    await store.retryInvoicePayment(item.id, {
      idempotency_key: `ui-retry-${Date.now()}-${Math.random().toString(36).slice(2)}`,
    })
    toast(t('platformBilling.toasts.retrySuccess'), 'success')
    await load(store.dunningPagination.current_page)
  }
  catch {
    toast(t('platformBilling.errorGeneric'), 'error')
  }
  finally {
    delete actionLoading.value[item.id]
  }
}

// Escalate confirmation dialog
const escalateTarget = ref(null)
const isEscalateDialogOpen = ref(false)

const confirmEscalate = item => {
  escalateTarget.value = item
  isEscalateDialogOpen.value = true
}

const handleEscalate = async () => {
  const item = escalateTarget.value
  if (!item) return

  isEscalateDialogOpen.value = false
  actionLoading.value = { ...actionLoading.value, [item.id]: 'escalate' }
  try {
    await store.forceDunningTransition(item.id, {
      target_status: 'uncollectible',
      idempotency_key: `ui-escalate-${Date.now()}-${Math.random().toString(36).slice(2)}`,
    })
    toast(t('platformBilling.toasts.escalateSuccess'), 'success')
    await load(store.dunningPagination.current_page)
  }
  catch {
    toast(t('platformBilling.errorGeneric'), 'error')
  }
  finally {
    delete actionLoading.value[item.id]
  }
}

// Write-off dialog
const writeOffTarget = ref(null)
const isWriteOffDialogOpen = ref(false)

const confirmWriteOff = item => {
  writeOffTarget.value = item
  isWriteOffDialogOpen.value = true
}

const handleWriteOff = async () => {
  const item = writeOffTarget.value
  if (!item) return

  isWriteOffDialogOpen.value = false
  actionLoading.value = { ...actionLoading.value, [item.id]: 'writeoff' }
  try {
    await store.writeOffInvoice(item.id, {
      idempotency_key: `ui-writeoff-${Date.now()}-${Math.random().toString(36).slice(2)}`,
    })
    toast(t('platformBilling.toasts.writeOffSuccess'), 'success')
    await load(store.dunningPagination.current_page)
  }
  catch {
    toast(t('platformBilling.errorGeneric'), 'error')
  }
  finally {
    delete actionLoading.value[item.id]
    writeOffTarget.value = null
  }
}

const load = async (page = 1) => {
  isLoading.value = true
  try {
    await store.fetchDunning({ page })
  }
  catch {
    toast(t('common.loadError'), 'error')
  }
  finally {
    isLoading.value = false
  }
}

onMounted(() => load())
</script>

<template>

  <AppStatStrip
    v-if="dunningStats.count > 0"
    :items="stakes"
    class="mb-4"
    data-testid="dunning-stakes"
  />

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
        v-model="dunningStatusFilter"
        :items="dunningStatusOptions"
        density="compact"
        style="inline-size: 220px;"
      />
    </div>
    <VDivider />

    <VCardText class="pa-0">
      <VSkeletonLoader
        v-if="isLoading && store.dunningInvoices.length === 0"
        type="table"
      />

      <EmptyState
        v-else-if="store.dunningInvoices.length === 0 && !isLoading"
        icon="tabler-mood-happy"
        :title="t('platformBilling.noDunning')"
      />

      <VDataTable
        v-else
        :headers="headers"
        :items="filteredInvoices"
        :loading="isLoading"
        :items-per-page="store.dunningPagination.per_page"
        hide-default-footer
      >
        <template #item.number="{ item }">
          <div class="py-2">
            <RouterLink
              :to="`/platform/billing/invoices/${item.id}`"
              class="font-weight-medium text-primary text-decoration-none text-no-wrap"
            >
              {{ item.number || `#${item.id}` }}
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
            class="text-body-2 mt-1 text-no-wrap"
            :class="daysOverdue(item.due_at) > 30 ? 'text-error' : 'text-warning'"
          >
            {{ t('platformBilling.dunning.daysLate', { days: daysOverdue(item.due_at) }) }}
          </div>
        </template>

        <template #item.amount_due="{ item }">
          <span class="font-weight-medium">
            {{ formatMoney(item.amount_due, { currency: item.currency }) }}
          </span>
        </template>

        <template #item.retry_count="{ item }">
          <div :class="item.retry_count >= 3 ? 'text-error' : ''">
            {{ t('platformBilling.dunning.retriesDone', { n: item.retry_count || 0 }) }}
          </div>
          <div class="text-body-2 text-medium-emphasis text-no-wrap">
            {{ item.next_retry_at ? t('platformBilling.dunning.nextOn', { date: formatDateTime(item.next_retry_at) }) : t('platformBilling.dunning.noNextRetry') }}
          </div>
        </template>

        <template #item.actions="{ item }">
          <div class="d-flex gap-1 justify-end align-center">
            <VBtn
              v-if="item.status === 'overdue'"
              v-platform-can="'manage_billing'"
              size="small"
              color="primary"
              variant="tonal"
              prepend-icon="tabler-refresh"
              :loading="actionLoading[item.id] === 'retry'"
              :disabled="!!actionLoading[item.id]"
              @click="confirmRetry(item)"
            >
              {{ t('platformBilling.dunning.retryNow') }}
            </VBtn>
            <VMenu v-if="item.status === 'overdue' || item.company?.id">
              <template #activator="{ props }">
                <VBtn
                  v-bind="props"
                  :aria-label="$t('common.actions')"
                  icon="tabler-dots-vertical"
                  size="small"
                  variant="text"
                />
              </template>
              <VList density="compact">
                <VListItem
                  v-if="item.status === 'overdue'"
                  v-platform-can="'manage_billing'"
                  prepend-icon="tabler-arrow-up"
                  :title="$t('l7.a11y.escalate')"
                  :disabled="!!actionLoading[item.id]"
                  @click="confirmEscalate(item)"
                />
                <VListItem
                  v-if="item.status === 'overdue'"
                  v-platform-can="'manage_billing'"
                  prepend-icon="tabler-file-off"
                  base-color="error"
                  :title="$t('l7.a11y.writeOff')"
                  :disabled="!!actionLoading[item.id]"
                  @click="confirmWriteOff(item)"
                />
                <VListItem
                  v-if="item.company?.id"
                  prepend-icon="tabler-building"
                  :title="$t('l7.a11y.openCompany')"
                  :to="{ name: 'platform-companies-id', params: { id: item.company.id, tab: 'billing' } }"
                />
              </VList>
            </VMenu>
          </div>
        </template>

        <template #bottom>
          <VDivider />
          <div class="d-flex align-center justify-space-between flex-wrap gap-3 pa-4">
            <span class="text-body-2 text-disabled">
              {{ t('platformBilling.dunningCount', { count: store.dunningPagination.total }) }}
            </span>
            <VPagination
              v-if="store.dunningPagination.last_page > 1"
              :model-value="store.dunningPagination.current_page"
              :length="store.dunningPagination.last_page"
              :total-visible="5"
              @update:model-value="load"
            />
          </div>
        </template>
      </VDataTable>
    </VCardText>
  </VCard>

  <!-- Write-off Confirm Dialog -->
  <VDialog
    v-model="isWriteOffDialogOpen"
    max-width="460"
  >
    <VCard>
      <VCardTitle class="text-h5 pa-5">
        {{ t('platformBilling.dunning.writeOffTitle') }}
      </VCardTitle>
      <VCardText>
        <p class="mb-3">
          {{ t('platformBilling.dunning.writeOffConfirm') }}
        </p>
        <!-- ADR-631f: write-off is financially sensitive — surface the amount removed from AR. -->
        <VAlert
          v-if="writeOffTarget"
          type="error"
          variant="tonal"
          density="compact"
          data-test="writeoff-impact"
        >
          {{ t('platformBilling.dunning.writeOffImpact', { amount: formatMoney(writeOffTarget.total_amount, writeOffTarget.currency), number: writeOffTarget.number }) }}
        </VAlert>
      </VCardText>
      <VCardActions>
        <VSpacer />
        <VBtn
          variant="text"
          @click="isWriteOffDialogOpen = false"
        >
          {{ t('common.cancel') }}
        </VBtn>
        <VBtn
          color="error"
          variant="elevated"
          @click="handleWriteOff"
        >
          {{ t('platformBilling.dunning.writeOff') }}
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>

  <!-- Retry Confirm Dialog (ADR-446: Billing Safety) -->
  <VDialog
    v-model="isRetryDialogOpen"
    max-width="460"
  >
    <VCard>
      <VCardTitle class="text-h5 pa-5">
        {{ t('billingActions.retryConfirmTitle') }}
      </VCardTitle>
      <VCardText>
        <p class="mb-3">
          {{ t('billingActions.retryConfirmMessage', { amount: retryTarget ? formatMoney(retryTarget.total_amount, retryTarget.currency) : '', currency: retryTarget?.currency, number: retryTarget?.number }) }}
        </p>
        <div
          v-if="retryTarget"
          class="pa-3 rounded"
          style="background: rgb(var(--v-theme-surface))"
        >
          <div class="text-body-2 text-medium-emphasis">
            {{ t('billingActions.retryConfirmInfo', { count: retryTarget.retry_count || 0 }) }}
          </div>
        </div>
      </VCardText>
      <VCardActions>
        <VSpacer />
        <VBtn
          variant="text"
          @click="isRetryDialogOpen = false"
        >
          {{ t('common.cancel') }}
        </VBtn>
        <VBtn
          color="primary"
          variant="elevated"
          @click="handleRetry"
        >
          {{ t('billingActions.retryConfirmButton') }}
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>

  <!-- Escalate Confirm Dialog (ADR-446: Billing Safety) -->
  <VDialog
    v-model="isEscalateDialogOpen"
    max-width="500"
  >
    <VCard>
      <VCardTitle class="text-h5 pa-5">
        {{ t('billingActions.escalateConfirmTitle') }}
      </VCardTitle>
      <VCardText>
        <p class="mb-3">
          {{ t('billingActions.escalateConfirmMessage', { number: escalateTarget?.number }) }}
        </p>
        <VAlert
          type="warning"
          variant="tonal"
          density="compact"
          class="mb-2"
        >
          {{ t('billingActions.escalateImpact1', { amount: escalateTarget ? formatMoney(escalateTarget.total_amount, escalateTarget.currency) : '', currency: escalateTarget?.currency }) }}
        </VAlert>
        <VAlert
          type="error"
          variant="tonal"
          density="compact"
        >
          {{ t('billingActions.escalateImpact2') }}
        </VAlert>
      </VCardText>
      <VCardActions>
        <VSpacer />
        <VBtn
          variant="text"
          @click="isEscalateDialogOpen = false"
        >
          {{ t('common.cancel') }}
        </VBtn>
        <VBtn
          color="warning"
          variant="elevated"
          @click="handleEscalate"
        >
          {{ t('billingActions.escalateConfirmButton') }}
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>
</template>
