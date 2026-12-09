<script setup>
import { displayLocale } from '@/utils/datetime'
import { useCompanyBillingStore } from '@/modules/company/billing/billing.store'
import { subscriptionStatusColor } from '@/utils/billing'
import { formatMoney } from '@/utils/money'
import { $api } from '@/utils/api'
import { useAnalytics } from '@/composables/useAnalytics'
import EmptyState from '@/core/components/EmptyState.vue'
import BillingAlerts from './_BillingAlerts.vue'
import BillingNextInvoice from './_BillingNextInvoice.vue'
import BillingCards from './_BillingCards.vue'
import BillingCancelDialog from './_BillingCancelDialog.vue'

const { t } = useI18n()
const { toast } = useAppToast()
const store = useCompanyBillingStore()
const { track } = useAnalytics()

const isLoading = ref(true)
const loadError = ref(false)

const fetchAll = async () => {
  isLoading.value = true
  loadError.value = false
  try {
    await Promise.all([
      store.fetchOverview(),
      store.fetchNextInvoicePreview(),
    ])

    const days = store.overview?.trial?.days_remaining
    if (days != null) {
      track('trial_banner_seen', { days_remaining: days })
    }
  }
  catch {
    loadError.value = true
  }
  finally {
    isLoading.value = false
  }
}

onMounted(fetchAll)

// ── Derived state ──────────────────────────────────────────────
const overview = computed(() => store.overview)
const preview = computed(() => store.nextInvoicePreview)

const planName = computed(() => overview.value?.plan?.name ?? '—')

const planInterval = computed(() => {
  const interval = overview.value?.subscription?.interval
  if (!interval) return ''

  return interval === 'yearly'
    ? t('companyBilling.overview.yearly')
    : t('companyBilling.overview.monthly')
})

const planPrice = computed(() => {
  // ADR-587: show the CONTRACTED price honoured at renewal (snapshot), not the current public price.
  const sub = overview.value?.subscription
  const plan = overview.value?.plan
  if (sub?.plan_price_cents != null) return formatMoney(sub.plan_price_cents, { currency: overview.value?.currency })
  if (!plan) return '—'
  const price = sub?.interval === 'yearly' ? plan.price_yearly : plan.price_monthly

  return formatMoney(price, { currency: overview.value?.currency })
})

const nextBillingDate = computed(() => {
  // Audit 13: never present a past period end as a future estimate — show the
  // renewal-pending state instead (consistent with the Plan tab).
  if (preview.value?.renewal_overdue) return t('companyPlan.renewalPending')

  const date = preview.value?.next_billing_date
  if (!date) return '—'

  return new Date(date).toLocaleDateString(displayLocale(), {
    year: 'numeric',
    month: 'long',
    day: 'numeric',
  })
})

const trialDaysRemaining = computed(() => overview.value?.trial?.days_remaining ?? 0)

const trialProgress = computed(() => {
  if (!overview.value?.trial) return 0
  const total = overview.value.trial.total_days ?? 14
  const used = total - trialDaysRemaining.value

  return Math.min(100, Math.round((used / total) * 100))
})

const paymentMethod = computed(() => overview.value?.payment_method)

const paymentMethodLabel = computed(() => {
  const pm = paymentMethod.value
  if (!pm) return null
  const brand = pm.brand ? pm.brand.charAt(0).toUpperCase() + pm.brand.slice(1) : 'Card'

  return `${brand} •••• ${pm.last4}`
})

const walletBalance = computed(() => {
  if (overview.value?.wallet_balance == null) return '—'

  return formatMoney(overview.value.wallet_balance, { currency: overview.value?.currency })
})

// ADR-614 (LOT 2): a payment issue is a REAL overdue document or a failed payment — never a bill
// that is merely awaiting its due date. Backend computes `has_payment_issue` from reconciled data.
const hasPaymentIssue = computed(() => overview.value?.has_payment_issue === true)
const invoicesNotDue = computed(() => overview.value?.invoices_not_due ?? 0)
const invoicesOverdue = computed(() => overview.value?.invoices_overdue ?? 0)

const subscriptionStatus = computed(() => overview.value?.subscription?.status)
const cancelAtPeriodEnd = computed(() => overview.value?.subscription?.cancel_at_period_end)
const scheduledChange = computed(() => overview.value?.subscription?.scheduled_change)
const pendingSub = computed(() => store.pendingSubscription)

// ADR-585: consolidated finance summary (shared ledger definitions) + ADR-575 deferred renewal.
const financeSummary = computed(() => overview.value?.finance_summary?.[0] ?? null)
const renewalReview = computed(() => overview.value?.subscription?.renewal_review_required === true)
const fmtSum = key => financeSummary.value ? formatMoney(financeSummary.value[key], { currency: financeSummary.value.currency }) : '—'

const statusColor = computed(() => subscriptionStatusColor(subscriptionStatus.value))

const canCancel = computed(() => {
  const status = subscriptionStatus.value

  return (status === 'active' || status === 'trialing') && !cancelAtPeriodEnd.value
})

// ── Actions ────────────────────────────────────────────────────
const isDismissing = ref(false)
const isCancellingChange = ref(false)
const isCancelDialogVisible = ref(false)
const isCancelling = ref(false)
const cancelPreview = ref(null)

// ADR-340: Fetch cancel preview before opening dialog
const openCancelDialog = async () => {
  try {
    cancelPreview.value = await $api('/billing/subscription/cancel-preview')
  }
  catch {
    cancelPreview.value = null
  }
  isCancelDialogVisible.value = true
}

const dismissRejected = async () => {
  isDismissing.value = true
  try {
    await store.dismissPendingSubscription()
    toast(t('companyBilling.overview.rejectedDismissed'), 'success')
    await store.fetchOverview()
  }
  catch {
    toast(t('companyBilling.overview.rejectedDismissFailed'), 'error')
  }
  finally {
    isDismissing.value = false
  }
}

const cancelScheduledPlanChange = async () => {
  isCancellingChange.value = true
  try {
    await store.cancelScheduledPlanChange()
    toast(t('companyBilling.overview.scheduledChangeCancelled'), 'success')
    await store.fetchOverview()
  }
  catch {
    toast(t('companyBilling.overview.scheduledChangeCancelFailed'), 'error')
  }
  finally {
    isCancellingChange.value = false
  }
}

const cancelSubscription = async () => {
  isCancelling.value = true
  try {
    const result = await store.cancelSubscription()
    isCancelDialogVisible.value = false
    const msg = result.timing === 'end_of_period'
      ? t('companyBilling.overview.cancelScheduledSuccess')
      : t('companyBilling.overview.cancelImmediateSuccess')

    toast(msg, 'success')
    await store.fetchOverview()
  }
  catch {
    toast(t('companyBilling.overview.cancelFailed'), 'error')
  }
  finally {
    isCancelling.value = false
  }
}
</script>

<template>
  <div>
    <VSkeletonLoader
      v-if="isLoading"
      type="card, card, card"
    />

    <VAlert
      v-else-if="loadError"
      type="error"
      variant="tonal"
      class="mb-4"
    >
      {{ t('common.loadError') }}
      <template #append>
        <VBtn
          variant="text"
          size="small"
          @click="fetchAll"
        >
          {{ t('common.retry') }}
        </VBtn>
      </template>
    </VAlert>

    <template v-else-if="overview">
      <!-- ADR-575: deferred renewal awaiting review — next invoice not confirmed, no auto retro-charge -->
      <VAlert
        v-if="renewalReview"
        type="warning"
        variant="tonal"
        class="mb-4"
        data-test="billing-renewal-review"
      >
        <VAlertTitle>{{ t('companyBilling.renewalReview.title') }}</VAlertTitle>
        {{ t('companyBilling.renewalReview.desc') }}
      </VAlert>

      <!-- ADR-618 (LOT 6): owner overview hierarchy — contextual alerts, THEN subscription,
           THEN next due estimate, THEN financial situation. The owner reads top-down what they
           have, what's coming, and where they stand. -->
      <BillingAlerts
        :overview="overview"
        :has-payment-issue="hasPaymentIssue"
        :trial-days-remaining="trialDaysRemaining"
        :trial-progress="trialProgress"
        :payment-method="paymentMethod"
        :cancel-at-period-end="cancelAtPeriodEnd"
        :next-billing-date="nextBillingDate"
        :scheduled-change="scheduledChange"
        :is-cancelling-change="isCancellingChange"
        :pending-sub="pendingSub"
        :is-dismissing="isDismissing"
        @cancel-scheduled-change="cancelScheduledPlanChange"
        @dismiss-rejected="dismissRejected"
      />

      <!-- A. Mon abonnement -->
      <h6 class="text-h6 mb-2 mt-2">{{ t('companyBilling.sections.subscription') }}</h6>
      <BillingCards
        :overview="overview"
        :plan-name="planName"
        :plan-price="planPrice"
        :plan-interval="planInterval"
        :subscription-status="subscriptionStatus"
        :status-color="statusColor"
        :can-cancel="canCancel"
        :payment-method="paymentMethod"
        :payment-method-label="paymentMethodLabel"
        :wallet-balance="walletBalance"
        @open-cancel-dialog="openCancelDialog"
      />

      <!-- B. Prochaine échéance -->
      <h6 class="text-h6 mb-2 mt-6">{{ t('companyBilling.sections.nextInvoice') }}</h6>
      <BillingNextInvoice
        v-if="preview"
        :preview="preview"
        :next-billing-date="nextBillingDate"
      />

      <!-- C. Ma situation financière (montants TTC) -->
      <h6 class="text-h6 mb-2 mt-6">{{ t('companyBilling.sections.situation') }}</h6>
      <VCard
        v-if="financeSummary"
        data-test="billing-finance-summary"
      >
        <VCardText class="d-flex flex-wrap gap-6">
          <div>
            <div class="text-caption text-medium-emphasis">{{ t('companyBilling.summary.billed') }}</div>
            <div class="text-h6">{{ fmtSum('billed_cents') }}</div>
          </div>
          <div>
            <div class="text-caption text-medium-emphasis">{{ t('companyBilling.summary.paid') }}</div>
            <div class="text-h6 text-success">{{ fmtSum('paid_cents') }}</div>
          </div>
          <div>
            <div class="text-caption text-medium-emphasis">{{ t('companyBilling.summary.outstanding') }}</div>
            <div class="text-h6 text-primary" data-test="summary-outstanding">{{ fmtSum('outstanding_cents') }}</div>
          </div>
          <div v-if="financeSummary.overdue_cents > 0">
            <div class="text-caption text-medium-emphasis">{{ t('companyBilling.summary.overdue') }}</div>
            <div class="text-h6 text-error">{{ fmtSum('overdue_cents') }}</div>
          </div>
        </VCardText>
      </VCard>
    </template>

    <VCard v-else>
      <EmptyState
        icon="tabler-diamond"
        :title="t('companyBilling.noSubscription')"
        :description="t('companyBilling.overview.choosePlan')"
        :cta-label="t('companyBilling.overview.browsePlans')"
        :cta-to="{ name: 'company-billing-tab', params: { tab: 'plan' } }"
      />
    </VCard>

    <BillingCancelDialog
      :is-visible="isCancelDialogVisible"
      :is-cancelling="isCancelling"
      :cancel-preview="cancelPreview"
      @update:is-visible="isCancelDialogVisible = $event"
      @confirm="cancelSubscription"
    />
  </div>
</template>
