<script setup>
import { formatDate } from '@/utils/datetime'
import { formatMoney } from '@/utils/money'
import { $api } from '@/utils/api'
import EmptyState from '@/core/components/EmptyState.vue'

// ADR-962.95 — financial history : payments, credit notes, wallet movements in one server-paginated list.
// Preset : VCard filters + VDataTableServer + TablePagination (docs/ui/presets/tables.md) ; detail in a
// VNavigationDrawer (same composition as the existing detail drawers). Deep link : ?ref=<type>:<id>.

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const { toast } = useAppToast()

const rows = ref([])
const total = ref(0)
const loading = ref(false)
const failed = ref(false)
const options = ref({ page: 1, itemsPerPage: 20 })
const filters = ref({ type: null, status: null, from: '', to: '' })

const drawerOpen = ref(false)
const detail = ref(null)
const detailLoading = ref(false)

const headers = computed(() => [
  { title: t('billingHistory.columns.date'), key: 'occurred_at', sortable: false },
  { title: t('billingHistory.columns.operation'), key: 'operation', sortable: false },
  { title: t('billingHistory.columns.status'), key: 'status', sortable: false },
  { title: t('billingHistory.columns.document'), key: 'invoice', sortable: false },
  { title: t('billingHistory.columns.amount'), key: 'amount', align: 'end', sortable: false },
])

const typeOptions = computed(() => [
  { title: t('billingHistory.types.all'), value: null },
  { title: t('billingHistory.types.payment'), value: 'payment' },
  { title: t('billingHistory.types.credit_note'), value: 'credit_note' },
  { title: t('billingHistory.types.wallet'), value: 'wallet' },
  { title: t('billingHistory.types.refund'), value: 'refund' },
])

const STATUSES = { 'payment': ['succeeded', 'pending', 'processing', 'failed', 'refunded'], 'credit_note': ['issued', 'applied'], 'wallet': ['credit', 'debit'], 'refund': ['requested', 'pending', 'succeeded', 'failed', 'canceled', 'reversed'] }

const statusOptions = computed(() => [
  { title: t('billingHistory.statuses.all'), value: null },
  ...(STATUSES[filters.value.type] || []).map(s => ({ title: t(`billingHistory.status.${filters.value.type}.${s}`), value: s })),
])

const NATURE_COLOR = { funds: 'success', attempt: 'warning', document: 'info', wallet: 'primary', 'refunded': 'success', 'refund_attempt': 'warning' }
const STATUS_COLOR = { succeeded: 'success', refunded: 'info', failed: 'error', pending: 'warning', processing: 'warning', issued: 'info', applied: 'success', credit: 'success', debit: 'secondary', requested: 'warning', canceled: 'secondary', reversed: 'error' }

// What the row is, in words : « Paiement en ligne », « Avoir — remboursement », « Portefeuille — règlement de facture »
const label = r => {
  if (r.type === 'payment')
    return t(`billingHistory.label.payment.${r.channel}`)
  if (r.type === 'credit_note')
    return t(`billingHistory.label.credit_note.${r.kind}`, { number: r.number })
  if (r.type === 'refund')
    return t(`billingHistory.label.refund.${r.destination}`)

  return t(`billingHistory.label.wallet.${r.origin}`)
}

const statusLabel = r => t(`billingHistory.status.${r.type}.${r.status}`)

// A debit of the wallet lowers the balance : shown negative ; a credit note is a document : no sign
const signed = r => (r.type === 'wallet' && r.status === 'debit' ? -r.amount : r.amount)

const load = async () => {
  loading.value = true
  failed.value = false
  try {
    const query = { 'page': options.value.page, 'per_page': options.value.itemsPerPage }
    for (const [k, v] of Object.entries(filters.value)) {
      if (v)
        query[k] = v
    }
    const res = await $api('/billing/history', { query })

    rows.value = res.data
    total.value = res.total
  }
  catch {
    failed.value = true
    toast(t('common.loadError'), 'error')
  }
  finally {
    loading.value = false
  }
}

const open = async ref_ => {
  const [type, id] = String(ref_ || '').split(':')
  if (!type || !id)
    return
  drawerOpen.value = true
  detailLoading.value = true
  detail.value = null
  try {
    detail.value = await $api(`/billing/history/${type}/${id}`)
  }
  catch {
    drawerOpen.value = false
  }
  finally {
    detailLoading.value = false
  }
}

const closeDrawer = value => {
  drawerOpen.value = value
  if (!value && route.query.ref)
    router.replace({ query: { ...route.query, ref: undefined } })
}

watch(() => filters.value.type, () => { filters.value.status = null })
watch(filters, () => {
  if (options.value.page !== 1)
    options.value.page = 1 // the page watcher reloads
  else
    load()
}, { deep: true })
watch(() => [options.value.page, options.value.itemsPerPage], load)
watch(() => route.query.ref, r => { if (r) open(r) })

onMounted(() => {
  load()
  if (route.query.ref)
    open(route.query.ref)
})
</script>

<template>
  <VCard data-test="billing-history">
    <VCardItem class="pb-2">
      <VCardTitle>{{ t('billingHistory.title') }}</VCardTitle>
      <VCardSubtitle class="text-wrap">
        {{ t('billingHistory.hint') }}
      </VCardSubtitle>
    </VCardItem>

    <VCardText>
      <VRow>
        <VCol
          cols="12"
          sm="3"
        >
          <AppSelect
            v-model="filters.type"
            :items="typeOptions"
            :label="t('billingHistory.filters.type')"
            data-test="history-type"
          />
        </VCol>
        <VCol
          cols="12"
          sm="3"
        >
          <AppSelect
            v-model="filters.status"
            :items="statusOptions"
            :disabled="!filters.type"
            :label="t('billingHistory.filters.status')"
          />
        </VCol>
        <VCol
          cols="6"
          sm="3"
        >
          <AppTextField
            v-model="filters.from"
            type="date"
            :label="t('billingHistory.filters.from')"
          />
        </VCol>
        <VCol
          cols="6"
          sm="3"
        >
          <AppTextField
            v-model="filters.to"
            type="date"
            :label="t('billingHistory.filters.to')"
          />
        </VCol>
      </VRow>
    </VCardText>

    <VDivider />

    <EmptyState
      v-if="!loading && !failed && rows.length === 0"
      icon="tabler-receipt"
      :title="t('billingHistory.empty')"
      :description="t('billingHistory.emptyHint')"
    />

    <VDataTableServer
      v-else
      v-model:items-per-page="options.itemsPerPage"
      v-model:page="options.page"
      :headers="headers"
      :items="rows"
      :items-length="total"
      :loading="loading"
      item-value="ref"
      class="text-no-wrap cursor-pointer"
      hover
      @click:row="(_, { item }) => router.replace({ query: { ...route.query, ref: item.ref } })"
    >
      <template #item.occurred_at="{ item }">
        {{ formatDate(item.occurred_at) }}
      </template>

      <template #item.operation="{ item }">
        <div class="d-flex flex-column py-2">
          <span class="font-weight-medium">{{ label(item) }}</span>
          <span class="text-caption">
            <VChip
              size="x-small"
              variant="tonal"
              label
              :color="NATURE_COLOR[item.nature]"
            >{{ t(`billingHistory.nature.${item.nature}`) }}</VChip>
            <span
              v-if="item.method"
              class="ms-1 text-disabled"
            >{{ item.method }}</span>
          </span>
        </div>
      </template>

      <template #item.status="{ item }">
        <VChip
          size="small"
          label
          :color="STATUS_COLOR[item.status]"
        >
          {{ statusLabel(item) }}
        </VChip>
        <div
          v-if="item.failure_reason"
          class="text-caption text-error text-wrap"
        >
          {{ t(`billingHistory.failure.${item.failure_reason}`) }}
        </div>
      </template>

      <template #item.invoice="{ item }">
        <RouterLink
          v-if="item.invoice"
          :to="`/company/billing/invoices/${item.invoice.id}`"
          class="text-primary text-decoration-none"
          @click.stop
        >
          {{ item.invoice.number }}
        </RouterLink>
        <span v-else>—</span>
      </template>

      <template #item.amount="{ item }">
        <span :class="['attempt', 'refund_attempt'].includes(item.nature) ? 'text-disabled' : ''">
          {{ formatMoney(signed(item), { currency: item.currency }) }}
        </span>
      </template>

      <template #bottom>
        <TablePagination
          v-model:page="options.page"
          :items-per-page="options.itemsPerPage"
          :total-items="total"
        />
      </template>
    </VDataTableServer>
  </VCard>

  <VNavigationDrawer
    temporary
    location="end"
    width="440"
    :model-value="drawerOpen"
    data-test="history-drawer"
    @update:model-value="closeDrawer"
  >
    <div class="d-flex align-center justify-space-between pa-4">
      <h5 class="text-h5">
        {{ detail ? label(detail.item) : t('billingHistory.title') }}
      </h5>
      <VBtn
        :aria-label="t('common.close')"
        icon
        variant="text"
        size="small"
        color="default"
        @click="closeDrawer(false)"
      >
        <VIcon icon="tabler-x" />
      </VBtn>
    </div>
    <VDivider />

    <div
      v-if="detailLoading"
      class="pa-6 text-center"
    >
      <VProgressCircular
        indeterminate
        color="primary"
      />
    </div>

    <div
      v-else-if="detail"
      class="pa-4"
    >
      <VList density="compact">
        <VListItem
          :title="formatMoney(signed(detail.item), { currency: detail.item.currency })"
          :subtitle="t('billingHistory.columns.amount')"
        />
        <VListItem :subtitle="t('billingHistory.columns.status')">
          <template #title>
            <VChip
              size="small"
              label
              :color="STATUS_COLOR[detail.item.status]"
            >
              {{ statusLabel(detail.item) }}
            </VChip>
            <VChip
              size="small"
              variant="tonal"
              label
              class="ms-1"
              :color="NATURE_COLOR[detail.item.nature]"
            >
              {{ t(`billingHistory.nature.${detail.item.nature}`) }}
            </VChip>
          </template>
        </VListItem>
        <VListItem
          :title="formatDate(detail.item.occurred_at)"
          :subtitle="t('billingHistory.columns.date')"
        />
        <VListItem
          v-if="detail.item.method"
          :title="detail.item.method"
          :subtitle="t('billingHistory.detail.method')"
        />
        <VListItem
          v-if="detail.item.reason"
          :title="detail.item.reason"
          :subtitle="t('billingHistory.detail.reason')"
        />
        <VListItem
          v-if="detail.item.failure_reason"
          :title="t(`billingHistory.failure.${detail.item.failure_reason}`)"
          :subtitle="t('billingHistory.detail.failure')"
        />
        <VListItem
          v-if="detail.item.balance_after !== undefined && detail.item.balance_after !== null"
          :title="formatMoney(detail.item.balance_after, { currency: detail.item.currency })"
          :subtitle="t('billingHistory.detail.balanceAfter')"
        />
        <VListItem
          v-if="detail.item.invoice"
          :to="`/company/billing/invoices/${detail.item.invoice.id}`"
          :title="detail.item.invoice.number"
          :subtitle="t('billingHistory.columns.document')"
          append-icon="tabler-chevron-right"
        />
        <VListItem
          v-if="detail.item.subscription_id"
          :to="{ name: 'company-billing-tab', params: { tab: 'plan' } }"
          :title="t('billingHistory.detail.subscription')"
          append-icon="tabler-chevron-right"
        />
      </VList>

      <VAlert
        :type="['attempt', 'refund_attempt'].includes(detail.item.nature) ? 'warning' : 'info'"
        variant="tonal"
        density="compact"
        class="my-3"
      >
        {{ t(`billingHistory.natureHint.${detail.item.nature}`) }}
      </VAlert>

      <template v-if="detail.related.length">
        <div class="text-overline mt-2">
          {{ t('billingHistory.detail.related') }}
        </div>
        <VList density="compact">
          <VListItem
            v-for="r in detail.related"
            :key="r.ref"
            :title="label(r)"
            :subtitle="`${formatDate(r.occurred_at)} · ${statusLabel(r)} · ${formatMoney(signed(r), { currency: r.currency })}`"
            append-icon="tabler-chevron-right"
            @click="router.replace({ query: { ...route.query, ref: r.ref } })"
          />
        </VList>
      </template>
    </div>
  </VNavigationDrawer>
</template>
