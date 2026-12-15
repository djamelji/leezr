<script setup>
import { displayLocale } from '@/utils/datetime'
import { useCompanyBillingStore } from '@/modules/company/billing/billing.store'
import { formatMoney } from '@/utils/money'
import { useAnalytics } from '@/composables/useAnalytics'
import EmptyState from '@/core/components/EmptyState.vue'
import BillingAlerts from './_BillingAlerts.vue'
import BillingSummary from './_BillingSummary.vue'
import BillingAtAGlance from './_BillingAtAGlance.vue'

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

// the end of the current period — the date a scheduled cancellation takes effect (no next payment then)
const periodEndDate = computed(() => {
  const end = overview.value?.subscription?.current_period_end
  if (!end) return '—'

  return new Date(end).toLocaleDateString(displayLocale(), { year: 'numeric', month: 'long', day: 'numeric' })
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

const cancelAtPeriodEnd = computed(() => overview.value?.subscription?.cancel_at_period_end)
const scheduledChange = computed(() => overview.value?.subscription?.scheduled_change)
const pendingSub = computed(() => store.pendingSubscription)

// ADR-585: consolidated finance summary (shared ledger definitions) + ADR-575 deferred renewal.
const financeSummary = computed(() => overview.value?.finance_summary?.[0] ?? null)
const renewalReview = computed(() => overview.value?.subscription?.renewal_review_required === true)

// ── Actions ────────────────────────────────────────────────────
const isDismissing = ref(false)
const isCancellingChange = ref(false)

// the cancellation lives in « Données et fin de contrat » (ADR-845) : one place, with its full context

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

      <!--
        ADR-618 (LOT 6): owner overview hierarchy — contextual alerts, THEN subscription,
        THEN next due estimate, THEN financial situation. The owner reads top-down what they
        have, what's coming, and where they stand. 
      -->
      <BillingAlerts
        :overview="overview"
        :has-payment-issue="hasPaymentIssue"
        :trial-days-remaining="trialDaysRemaining"
        :trial-progress="trialProgress"
        :payment-method="paymentMethod"
        :cancel-at-period-end="cancelAtPeriodEnd"
        :next-billing-date="cancelAtPeriodEnd ? periodEndDate : nextBillingDate"
        :scheduled-change="scheduledChange"
        :is-cancelling-change="isCancellingChange"
        :pending-sub="pendingSub"
        :is-dismissing="isDismissing"
        @cancel-scheduled-change="cancelScheduledPlanChange"
        @dismiss-rejected="dismissRejected"
      />

      <!-- ADR-964.3 : ONE summary — the offer, the next payment (detail on demand), the balance and what is owed -->
      <!-- no current subscription (first period awaiting payment) : the payment request below is the first thing to read -->
      <BillingSummary
        v-if="overview.subscription"
        :period-end-date="periodEndDate"
        :overview="overview"
        :preview="preview"
        :plan-name="planName"
        :plan-price="planPrice"
        :plan-interval="planInterval"
        :next-billing-date="nextBillingDate"
        :payment-method-label="paymentMethodLabel"
        :outstanding-cents="financeSummary ? financeSummary.outstanding_cents : null"
        :currency="overview?.currency ?? 'EUR'"
      />
      <BillingAtAGlance
        v-if="overview.subscription"
        :preview="preview"
        :payment-method-label="paymentMethodLabel"
      />
    </template>

    <VCard v-else>
      <EmptyState
        icon="tabler-diamond"
        :title="t('companyBilling.noSubscription')"
        :description="t('companyBilling.overview.choosePlan')"
        :cta-label="t('companyBilling.overview.browsePlans')"
        :cta-to="{ name: 'company-billing-tab', params: { tab: 'plan' }, query: { change: '1' }, hash: '#compare-plans' }"
      />
    </VCard>
  </div>
</template>
