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

const isLoading = ref(true)
// ADR-962.45 — « À traiter › Approbations » opens the same list already filtered on the requests to approve
const props = defineProps({ initialStatus: { type: String, default: '' } })
const statusFilter = ref(props.initialStatus)
const searchQuery = ref('')
let searchDebounce = null

const headers = computed(() => [
  { title: t('platformBilling.company'), key: 'company', sortable: false },
  { title: t('platformBilling.planKey'), key: 'plan_key' },
  { title: t('platformBilling.interval'), key: 'interval' },
  { title: t('platformBilling.status'), key: 'status', width: '130px' },
  { title: t('platformBilling.estimatedNext'), key: 'estimated_next_amount', align: 'end', width: '140px' },
  { title: t('platformBilling.currentPeriodEnd'), key: 'current_period_end' },
  { title: t('platformBilling.cancelAtPeriodEnd'), key: 'cancel_at_period_end', align: 'center', width: '120px' },
  { title: t('platformBilling.actions'), key: 'actions', sortable: false, align: 'center', width: '160px' },
])

const statusOptions = computed(() => [
  { title: t('platformBilling.filterAll'), value: '' },
  { title: t('platformBilling.statusPending'), value: 'pending' },
  { title: t('platformBilling.statusPendingPayment'), value: 'pending_payment' },
  { title: t('platformBilling.statusActive'), value: 'active' },
  { title: t('platformBilling.statusTrialing'), value: 'trialing' },
  { title: t('platformBilling.statusPastDue'), value: 'past_due' },
  { title: t('platformBilling.statusCancelled'), value: 'cancelled' },
  { title: t('platformBilling.statusSuspended'), value: 'suspended' },
])

const statusLabel = status => {
  const map = {
    pending: 'statusPending',
    pending_payment: 'statusPendingPayment',
    active: 'statusActive',
    trialing: 'statusTrialing',
    past_due: 'statusPastDue',
    cancelled: 'statusCancelled',
    suspended: 'statusSuspended',
    rejected: 'statusRejected',
    expired: 'statusExpired',
  }

  return t(`platformBilling.${map[status] || status}`)
}

const actionLoading = ref({})

const load = async (page = 1) => {
  isLoading.value = true
  try {
    await store.fetchAllSubscriptions({
      page,
      status: statusFilter.value || undefined,
      search: searchQuery.value || undefined,
    })
  }
  catch {
    toast(t('common.loadError'), 'error')
  }
  finally {
    isLoading.value = false
  }
}

const { toast } = useAppToast()

const handleApprove = async item => {
  actionLoading.value = { ...actionLoading.value, [item.id]: 'approve' }
  try {
    await store.approveSubscription(item.id)
    toast(t('platformBilling.toasts.approveSuccess'), 'success')
    await load(store.allSubscriptionsPagination.current_page)
  }
  catch {
    toast(t('platformBilling.errorGeneric'), 'error')
  }
  finally {
    delete actionLoading.value[item.id]
  }
}

const rejectTarget = ref(null)
const isRejectDialogOpen = ref(false)

const confirmReject = item => {
  rejectTarget.value = item
  isRejectDialogOpen.value = true
}

const handleReject = async () => {
  const item = rejectTarget.value
  if (!item) return

  isRejectDialogOpen.value = false
  actionLoading.value = { ...actionLoading.value, [item.id]: 'reject' }
  try {
    await store.rejectSubscription(item.id)
    toast(t('platformBilling.toasts.rejectSuccess'), 'success')
    await load(store.allSubscriptionsPagination.current_page)
  }
  catch {
    toast(t('platformBilling.errorGeneric'), 'error')
  }
  finally {
    delete actionLoading.value[item.id]
    rejectTarget.value = null
  }
}

onMounted(() => load())
watch(statusFilter, () => load(1))
watch(searchQuery, () => {
  clearTimeout(searchDebounce)
  searchDebounce = setTimeout(() => load(1), 400)
})
</script>

<template>
  <VAlert
    v-if="!initialStatus"
    type="info"
    variant="tonal"
    density="compact"
    class="mb-4"
  >
    <VAlertTitle>
      <VIcon
        icon="tabler-receipt"
        size="20"
        class="me-2"
      />
      {{ t('platformBilling.subscriptions.headerTitle') }}
    </VAlertTitle>
    {{ t('platformBilling.subscriptions.headerDesc') }}
  </VAlert>

  <VCard>
    <VCardTitle>
      <VIcon
        icon="tabler-receipt"
        class="me-2"
      />
      {{ t('platformBilling.tabs.subscriptions') }}
    </VCardTitle>

    <VCardText class="pb-0">
      <VRow>
        <VCol
          cols="12"
          md="3"
        >
          <AppSelect
            v-model="statusFilter"
            :items="statusOptions"
            :label="t('platformBilling.status')"
            density="compact"
          />
        </VCol>
        <VCol
          cols="12"
          md="4"
        >
          <AppTextField
            v-model="searchQuery"
            :label="t('common.search')"
            density="compact"
            prepend-inner-icon="tabler-search"
            clearable
          />
        </VCol>
      </VRow>
    </VCardText>

    <VCardText class="pa-0">
      <VSkeletonLoader
        v-if="isLoading && store.allSubscriptions.length === 0"
        type="table"
      />

      <EmptyState
        v-else-if="store.allSubscriptions.length === 0 && !isLoading"
        icon="tabler-receipt-off"
        :title="t('platformBilling.noSubscriptions')"
      />

      <VDataTable
        v-else
        :headers="headers"
        :items="store.allSubscriptions"
        :loading="isLoading"
        :items-per-page="store.allSubscriptionsPagination.per_page"
        hide-default-footer
      >
        <template #item.company="{ item }">
          <RouterLink
            v-if="item.company?.id"
            :to="{ name: 'platform-companies-id', params: { id: item.company.id, tab: 'billing' } }"
            class="font-weight-medium text-high-emphasis text-decoration-none"
          >
            {{ item.company.name }}
          </RouterLink>
          <span v-else class="font-weight-medium">—</span>
        </template>

        <template #item.plan_key="{ item }">
          <VChip
            size="small"
            variant="tonal"
            color="primary"
          >
            {{ bl('plan', item.plan_key) }}
          </VChip>
        </template>

        <template #item.interval="{ item }">
          {{ bl('interval', item.interval) }}
        </template>

        <template #item.status="{ item }">
          <StatusChip
            :status="item.status"
            domain="subscription"
          >
            {{ statusLabel(item.status) }}
          </StatusChip>
        </template>

        <template #item.estimated_next_amount="{ item }">
          <div class="d-flex align-center justify-end gap-1">
            <span class="font-weight-medium" :class="{ 'text-medium-emphasis': item.renewal_blocked }">
              {{ item.estimated_next_amount == null ? '—' : formatMoney(item.estimated_next_amount) }}
            </span>
            <VIcon
              v-if="item.renewal_blocked"
              icon="tabler-lock-exclamation"
              size="18"
              color="warning"
              data-test="sub-renewal-blocked"
            >
              <VTooltip activator="parent" location="top">
                {{ t('platformBilling.subscriptions.renewalBlocked') }}
              </VTooltip>
            </VIcon>
          </div>
        </template>

        <template #item.current_period_end="{ item }">
          {{ formatDate(item.current_period_end) }}
        </template>

        <template #item.cancel_at_period_end="{ item }">
          <VChip
            v-if="item.cancel_at_period_end"
            size="small"
            color="warning"
          >
            {{ t('platformBilling.yes') }}
          </VChip>
          <span
            v-else
            class="text-disabled"
          >{{ t('platformBilling.no') }}</span>
        </template>

        <template #item.actions="{ item }">
          <div class="d-flex gap-1 justify-center">
            <template v-if="item.status === 'pending'">
              <VBtn
                v-platform-can="'manage_billing'"
                size="small"
                color="success"
                variant="tonal"
                :loading="actionLoading[item.id] === 'approve'"
                :disabled="!!actionLoading[item.id]"
                @click="handleApprove(item)"
              >
                {{ t('platformBilling.actionApprove') }}
              </VBtn>
              <VBtn
                v-platform-can="'manage_billing'"
                size="small"
                color="error"
                variant="tonal"
                :loading="actionLoading[item.id] === 'reject'"
                :disabled="!!actionLoading[item.id]"
                @click="confirmReject(item)"
              >
                {{ t('platformBilling.actionReject') }}
              </VBtn>
            </template>
            <VBtn
              :aria-label="$t('l7.a11y.openCompany')"
              v-if="item.company?.id"
              size="x-small"
              variant="text"
              icon="tabler-building"
              :to="{ name: 'platform-companies-id', params: { id: item.company.id, tab: 'billing' } }"
            />
          </div>
        </template>

        <template #bottom>
          <VDivider />
          <div class="d-flex align-center justify-space-between flex-wrap gap-3 pa-4">
            <span class="text-body-2 text-disabled">
              {{ t('platformBilling.subscriptionCount', { count: store.allSubscriptionsPagination.total }) }}
            </span>
            <VPagination
              v-if="store.allSubscriptionsPagination.last_page > 1"
              :model-value="store.allSubscriptionsPagination.current_page"
              :length="store.allSubscriptionsPagination.last_page"
              :total-visible="5"
              @update:model-value="load"
            />
          </div>
        </template>
      </VDataTable>
    </VCardText>
  </VCard>

  <!-- Reject Confirm Dialog -->
  <VDialog
    v-model="isRejectDialogOpen"
    max-width="460"
  >
    <VCard>
      <VCardTitle class="text-h5 pa-5">
        {{ t('platformBilling.rejectConfirmTitle') }}
      </VCardTitle>
      <VCardText>
        {{ t('platformBilling.rejectConfirmText', { company: rejectTarget?.company?.name || '—' }) }}
      </VCardText>
      <VCardActions>
        <VSpacer />
        <VBtn
          variant="text"
          @click="isRejectDialogOpen = false"
        >
          {{ t('common.cancel') }}
        </VBtn>
        <VBtn
          color="error"
          variant="elevated"
          @click="handleReject"
        >
          {{ t('platformBilling.actionReject') }}
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>
</template>
