<script setup>
import { useAuthStore } from '@/core/stores/auth'
import { useCompanySettingsStore } from '@/modules/company/settings/settings.store'
import { useCompanyBillingStore } from '@/modules/company/billing/billing.store'
import { useJobdomainStore } from '@/modules/company/jobdomain/jobdomain.store'
import { usePublicPlans } from '@/composables/usePublicPlans'
import { $api } from '@/utils/api'
import { useAppToast } from '@/composables/useAppToast'
import { formatDate } from '@/utils/datetime'
import { formatMoney } from '@/utils/money'
import StatusChip from '@/core/components/StatusChip.vue'
import { cacheRemove } from '@/core/runtime/cache'
import { useAnalytics } from '@/composables/useAnalytics'
import BillingStorage from './_BillingStorage.vue'

// ADR-964.3 — embedded under the Billing summary : the summary already shows the offer, its price, status and the next
// invoice ; this part keeps the usage, the period, the profile and the payment flows — and the plan comparison only on
// demand (« Changer d'offre », or a link suggesting a plan)
const props = defineProps({ embedded: { type: Boolean, default: false } })

const { t } = useI18n()
const { dataText } = useCatalogText() // plan texts administered in English (ADR-834)
const route = useRoute()
const router = useRouter()
const showCompare = computed(() => !props.embedded || route.query.change === '1' || !!route.query.suggest)
const closeCompare = () => router.replace({ query: { ...route.query, change: undefined, suggest: undefined }, hash: '' })

// opened from « Changer d'offre » : brought into view (the comparison is rendered on demand, after the summary)
watch(showCompare, async open => {
  if (!open || !props.embedded)
    return
  await nextTick()
  document.getElementById('compare-plans')?.scrollIntoView({ behavior: 'smooth', block: 'start' })
}, { immediate: true })

const auth = useAuthStore()
const settingsStore = useCompanySettingsStore()
const billingStore = useCompanyBillingStore()
const jobdomainStore = useJobdomainStore()
const { toast } = useAppToast()
const { plans, loading, fetchPlans } = usePublicPlans()
const { track } = useAnalytics()

// Accept ?suggest=plan_key from modules upsell navigation
const suggestedPlan = computed(() => route.query.suggest || null)

const memberQuota = computed(() => settingsStore.company?.member_quota ?? { current: 0, limit: null })
const storageInfo = computed(() => settingsStore.company?.storage ?? {})

const annualToggle = ref(true)
const changingPlan = ref(false)
const isPreviewDialogVisible = ref(false)
const pendingPlanKey = ref(null)
const checkingPending = ref(true)
const previewLoading = ref(false)
const previewError = ref(false)
const cancellingScheduledChange = ref(false)
const loadError = ref(false)
const dismissingRejected = ref(false)

// Billing Lot 6b step 2 — the first period the current `pending_payment` subscription waits for (quote + decision) :
// payable now by card through the shared immediate-settlement dialog ; otherwise its reason is shown.
const firstPeriod = ref(null)
const firstPeriodDialog = ref(false)
const canPay = computed(() => auth.hasPermission('billing.manage'))

const fetchFirstPeriod = async () => {
  try {
    firstPeriod.value = await $api('/billing/subscription/settlement')
  }
  catch {
    firstPeriod.value = null
  }
}

const firstPeriodPlanName = computed(() => {
  const key = firstPeriod.value?.quote?.plan_key

  return plans.value.find(p => p.key === key)?.name ?? key ?? ''
})

const firstPeriodAmount = computed(() => firstPeriod.value?.quote
  ? formatMoney(firstPeriod.value.quote.total, { currency: firstPeriod.value.quote.currency })
  : '')

const onFirstPeriodSettled = async () => {
  cacheRemove('auth:companies')
  await Promise.all([fetchFirstPeriod(), billingStore.fetchSubscription(), billingStore.fetchNextInvoicePreview(), auth.fetchMyCompanies()]).catch(() => {})
}

// Billing Lot 6b step 3 — the supplement of an immediate plan change that cannot be deferred (402 payment_required)
const planChangeSettle = ref(null)
const planChangeDialog = ref(false)

const onPlanChangeSettled = async () => {
  cacheRemove('auth:companies')
  await Promise.all([billingStore.fetchSubscription(), billingStore.fetchNextInvoicePreview(), auth.fetchMyCompanies()]).catch(() => {})
  await fetchAwaitingChange()
}

// ADR-964.1 (D) — a scheduled upgrade held at renewal, waiting for its supplement : pay it (prorata of the current
// period, accepted amount) or cancel it ; it expires at the next renewal otherwise
const awaitingChange = ref(null)
const cancellingAwaiting = ref(false)

const fetchAwaitingChange = async () => {
  if (!billingStore.subscription?.awaiting_change) {
    awaitingChange.value = null

    return
  }
  try {
    const data = await $api('/billing/plan-change/awaiting')

    awaitingChange.value = data?.needed ? data : null
  }
  catch {
    awaitingChange.value = null
  }
}

const awaitingPlanName = computed(() => {
  const key = awaitingChange.value?.quote?.to_plan_key

  return plans.value.find(p => p.key === key)?.name ?? key ?? ''
})

const awaitingAmount = computed(() => awaitingChange.value?.quote
  ? formatMoney(awaitingChange.value.quote.total, { currency: awaitingChange.value.quote.currency })
  : '')

const payAwaitingChange = () => {
  planChangeSettle.value = { ...awaitingChange.value, planName: awaitingPlanName.value }
  planChangeDialog.value = true
}

const cancelAwaitingChange = async () => {
  cancellingAwaiting.value = true
  try {
    await $api('/billing/plan-change', { method: 'DELETE' })
    toast(t('companyPlan.awaitingChange.cancelled'), 'success')
    await billingStore.fetchSubscription()
    await fetchAwaitingChange()
  }
  catch (error) {
    toast(error?.data?.message || t('companyPlan.failedToSubmit'), 'error')
  }
  finally {
    cancellingAwaiting.value = false
  }
}

const currentPlanKey = computed(() => auth.currentCompany?.plan_key ?? 'starter')
const currentPlan = computed(() => plans.value.find(p => p.key === currentPlanKey.value))
const currentInterval = computed(() => sub.value?.interval ?? 'monthly')
const selectedInterval = computed(() => annualToggle.value ? 'yearly' : 'monthly')
const scheduledChange = computed(() => sub.value?.scheduled_change ?? null)

const fetchData = async () => {
  loadError.value = false
  checkingPending.value = true

  try {
    await Promise.all([
      fetchPlans(),
      settingsStore.fetchCompany(),
      billingStore.fetchSubscription(),
      billingStore.fetchNextInvoicePreview(),
      fetchFirstPeriod(),
    ])
    await fetchAwaitingChange()

    // Initialize toggle from current subscription interval
    if (billingStore.subscription?.interval)
      annualToggle.value = billingStore.subscription.interval === 'yearly'

    // Show suggestion toast if navigated from modules page
    if (suggestedPlan.value) {
      const plan = plans.value.find(p => p.key === suggestedPlan.value)
      if (plan)
        toast(t('companyPlan.suggestUpgrade', { plan: plan.name }), 'info')
    }

    track('plan_change_viewed', { current_plan: currentPlanKey.value })
  }
  catch {
    loadError.value = true
  }
  finally {
    checkingPending.value = false
  }
}

onMounted(fetchData)

const sub = computed(() => billingStore.subscription)
const pendingSub = computed(() => billingStore.pendingSubscription)
const hasPendingSubscription = computed(() => pendingSub.value?.status === 'pending')

const dismissRejected = async () => {
  dismissingRejected.value = true
  try {
    await billingStore.dismissPendingSubscription()
    toast(t('companyPlan.rejectedDismissed'), 'success')
  }
  catch {
    toast(t('companyPlan.failedToSubmit'), 'error')
  }
  finally {
    dismissingRejected.value = false
  }
}

const planColor = key => {
  const colors = { starter: 'secondary', pro: 'primary', business: 'warning' }

  return colors[key] || 'primary'
}

const changePreview = computed(() => billingStore.planChangePreview)

const requestPlanChange = async planKey => {
  // Block only when both plan key AND interval are the same
  if (planKey === currentPlanKey.value && selectedInterval.value === currentInterval.value) return

  pendingPlanKey.value = planKey
  previewLoading.value = true
  previewError.value = false
  isPreviewDialogVisible.value = true

  try {
    await billingStore.fetchPlanChangePreview(planKey, selectedInterval.value)

    const cp = billingStore.planChangePreview
    if (cp) {
      track('plan_change_previewed', {
        from: currentPlanKey.value,
        to: planKey,
        timing: cp.timing,
        amount_due: cp.amount_due,
      })
    }
  }
  catch {
    previewError.value = true
  }
  finally {
    previewLoading.value = false
  }
}

const cancelPreview = () => {
  isPreviewDialogVisible.value = false
  pendingPlanKey.value = null
  billingStore.clearPlanChangePreview()
}

const confirmPlanChange = async () => {
  if (!pendingPlanKey.value) return

  track('plan_change_confirmed', {
    from: currentPlanKey.value,
    to: pendingPlanKey.value,
    timing: changePreview.value?.timing,
  })

  changingPlan.value = true

  try {
    if (sub.value) {
      // Existing subscription → use plan-change endpoint (PlanChangeExecutor)
      const idempotencyKey = `plan-change-${Date.now()}-${Math.random().toString(36).slice(2, 8)}`

      const result = await $api('/billing/plan-change', {
        method: 'POST',
        body: {
          idempotency_key: idempotencyKey,
          to_plan_key: pendingPlanKey.value,
          to_interval: selectedInterval.value,
        },
      })

      isPreviewDialogVisible.value = false

      if (result.intent?.status === 'scheduled') {
        toast(t('companyPlan.changeScheduled'), 'info')
      }
      else {
        toast(t('companyPlan.changeApplied'), 'success')
      }
    }
    else {
      // No subscription → use checkout endpoint (initial subscription)
      const result = await $api('/billing/checkout', {
        method: 'POST',
        body: {
          plan_key: pendingPlanKey.value,
          billing_interval: selectedInterval.value,
        },
      })

      isPreviewDialogVisible.value = false

      if (result.mode === 'internal') {
        toast(result.message, 'info')

        // a paid first period that could not be deferred : offer to pay it now (no dead end)
        await fetchFirstPeriod()
        if (firstPeriod.value?.needed && firstPeriod.value?.immediate_available && canPay.value)
          firstPeriodDialog.value = true
      }
      else if (result.mode === 'redirect' && result.redirect_url) {
        window.location.href = result.redirect_url
      }
    }
  }
  catch (error) {
    // Billing Lot 6b step 3 — not deferrable : the supplement is paid now, the current offer is kept until confirmed
    if ((error?.status === 402 || error?.statusCode === 402) && error?.data?.reason === 'payment_required') {
      isPreviewDialogVisible.value = false
      if (error.data.immediate_available && canPay.value) {
        planChangeSettle.value = { ...error.data, planName: plans.value.find(p => p.key === pendingPlanKey.value)?.name ?? pendingPlanKey.value }
        planChangeDialog.value = true
      }
      else {
        toast(error.data.decision?.message || error.data.message, 'warning')
      }
    }
    else {
      toast(error?.data?.message || t('companyPlan.failedToSubmit'), 'error')
    }
  }
  finally {
    changingPlan.value = false
    pendingPlanKey.value = null
    billingStore.clearPlanChangePreview()

    // Bust cache + refresh — real-time UI update without masking plan change result
    cacheRemove('auth:companies')
    await Promise.all([
      billingStore.fetchSubscription(),
      billingStore.fetchNextInvoicePreview(),
      auth.fetchMyCompanies(),
    ]).catch(() => {})
  }
}

const cancelScheduledChange = async () => {
  cancellingScheduledChange.value = true
  try {
    await billingStore.cancelScheduledPlanChange()
    toast(t('companyPlan.scheduledChange.cancelled'), 'success')
  }
  catch {
    toast(t('companyPlan.scheduledChange.cancelFailed'), 'error')
  }
  finally {
    cancellingScheduledChange.value = false
    cacheRemove('auth:companies')
    await Promise.all([
      billingStore.fetchSubscription(),
      auth.fetchMyCompanies(),
    ]).catch(() => {})
  }
}

const planButtonLabel = plan => {
  if (plan.key === currentPlanKey.value && selectedInterval.value !== currentInterval.value) {
    return selectedInterval.value === 'yearly'
      ? t('companyPlan.switchToAnnual')
      : t('companyPlan.switchToMonthly')
  }

  return plan.level > (currentPlan.value?.level ?? 0)
    ? t('common.upgrade')
    : t('common.downgrade')
}

const displayPrice = (plan, annual) => {
  // ADR-616: plan catalog prices are in EUROS (PlanRegistry) → ×100 to cents for formatMoney.
  const monthlyCents = plan.price_monthly * 100
  const monthlyFromAnnual = Math.round(plan.price_yearly / 12 * 100)

  return formatMoney(annual ? monthlyFromAnnual : monthlyCents)
}

const planMonthlyDisplay = plan => {
  if (annualToggle.value)
    return formatMoney(Math.round(plan.price_yearly / 12 * 100))

  return formatMoney(plan.price_monthly * 100)
}

const yearlyTotal = plan => {
  return formatMoney(plan.price_yearly * 100)
}

const preview = computed(() => billingStore.nextInvoicePreview)

const estimatedInvoice = computed(() => {
  const p = preview.value
  if (!p) return null

  const addonsTotal = p.addons?.reduce((sum, a) => sum + (a.price || 0), 0) ?? 0
  const planPrice = p.plan?.price ?? 0

  return {
    planName: p.plan?.name,
    planPrice,
    addons: p.addons ?? [],
    addonsTotal,
    coupon: p.coupon ?? null,
    subtotal: p.subtotal ?? (planPrice + addonsTotal),
    taxAmount: p.tax_amount ?? 0,
    taxRateBps: p.tax_rate_bps ?? 0,
    total: p.total ?? (planPrice + addonsTotal),
    walletCredit: p.estimated_wallet_credit ?? 0,
    amountDue: p.estimated_amount_due ?? p.total ?? (planPrice + addonsTotal),
    currency: p.currency,
    nextBillingDate: p.next_billing_date,
    renewalOverdue: p.renewal_overdue ?? false,
    isEstimate: p.is_estimate ?? true,
  }
})
</script>

<template>
  <div>
    <!-- Load Error -->
    <VAlert
      v-if="loadError"
      type="error"
      variant="tonal"
      class="mb-6"
    >
      {{ t('common.loadError') }}
      <template #append>
        <VBtn
          variant="text"
          size="small"
          @click="fetchData"
        >
          {{ t('common.retry') }}
        </VBtn>
      </template>
    </VAlert>

    <!-- Scheduled Plan Change Alert -->
    <VAlert
      v-if="scheduledChange && !embedded"
      type="info"
      variant="tonal"
      icon="tabler-clock"
      class="mb-6"
    >
      <VAlertTitle class="mb-1">
        {{ t('companyPlan.scheduledChange.title') }}
      </VAlertTitle>
      <span>
        {{ t('companyPlan.scheduledChange.message', {
          plan: scheduledChange.to_plan_name ?? scheduledChange.to_plan_key,
          date: formatDate(scheduledChange.effective_at),
        }) }}
      </span>
      <template #append>
        <VBtn
          v-can="'billing.manage'"
          variant="outlined"
          color="error"
          size="small"
          :loading="cancellingScheduledChange"
          @click="cancelScheduledChange"
        >
          {{ t('companyPlan.scheduledChange.cancel') }}
        </VBtn>
      </template>
    </VAlert>

    <!-- Pending Upgrade Request (ADR-289) -->
    <VAlert
      v-if="pendingSub?.status === 'pending'"
      type="warning"
      variant="tonal"
      icon="tabler-hourglass"
      class="mb-6"
    >
      <VAlertTitle class="mb-1">
        {{ t('companyPlan.pendingApproval') }}
      </VAlertTitle>
      <span>{{ t('companyPlan.pendingMessage', { plan: pendingSub.plan_key }) }}</span>
    </VAlert>

    <!-- Rejected Upgrade Request (ADR-289) -->
    <VAlert
      v-if="pendingSub?.status === 'rejected'"
      type="error"
      variant="tonal"
      icon="tabler-x"
      class="mb-6"
    >
      <VAlertTitle class="mb-1">
        {{ t('companyPlan.rejectedTitle') }}
      </VAlertTitle>
      <span>{{ t('companyPlan.rejectedMessage', { plan: pendingSub.plan_key }) }}</span>
      <template #append>
        <VBtn
          v-can="'billing.manage'"
          variant="outlined"
          color="error"
          size="small"
          :loading="dismissingRejected"
          @click="dismissRejected"
        >
          {{ t('companyPlan.dismissRejected') }}
        </VBtn>
      </template>
    </VAlert>

    <!-- ADR-964.1 (D) — scheduled upgrade held at renewal, waiting for its supplement -->
    <VAlert
      v-if="awaitingChange"
      type="warning"
      variant="tonal"
      icon="tabler-arrow-big-up-lines"
      class="mb-6"
      data-test="awaiting-change"
    >
      <VAlertTitle class="mb-1">
        {{ t('companyPlan.awaitingChange.title', { plan: awaitingPlanName }) }}
      </VAlertTitle>
      <span v-if="awaitingChange.immediate_available">
        {{ t('companyPlan.awaitingChange.message', { amount: awaitingAmount }) }}
      </span>
      <span v-else>{{ awaitingChange.message }}</span>
      <span
        v-if="awaitingChange.expires_at"
        class="d-block mt-1"
      >{{ t('companyPlan.awaitingChange.until', { date: formatDate(awaitingChange.expires_at) }) }}</span>
      <span
        v-if="awaitingChange.immediate_available && !canPay"
        class="d-block mt-1"
      >{{ t('companyPlan.firstPeriod.needsBillingManager') }}</span>
      <template
        v-if="canPay"
        #append
      >
        <div class="d-flex flex-wrap gap-2">
          <VBtn
            v-if="awaitingChange.immediate_available"
            color="warning"
            variant="elevated"
            size="small"
            data-test="awaiting-change-pay"
            @click="payAwaitingChange"
          >
            {{ t('companyPlan.awaitingChange.pay', { amount: awaitingAmount }) }}
          </VBtn>
          <VBtn
            variant="text"
            size="small"
            :loading="cancellingAwaiting"
            data-test="awaiting-change-cancel"
            @click="cancelAwaitingChange"
          >
            {{ t('companyPlan.awaitingChange.cancel') }}
          </VBtn>
        </div>
      </template>
    </VAlert>

    <!-- Billing Lot 6b step 2 — subscription awaiting the payment of its first period -->
    <VAlert
      v-if="firstPeriod?.needed"
      type="warning"
      variant="tonal"
      icon="tabler-credit-card"
      class="mb-6"
      data-test="first-period-pending"
    >
      <VAlertTitle class="mb-1">
        {{ t('companyPlan.firstPeriod.title', { plan: firstPeriodPlanName }) }}
      </VAlertTitle>
      <span v-if="firstPeriod.immediate_available">
        {{ t('companyPlan.firstPeriod.message', { amount: firstPeriodAmount }) }}
      </span>
      <span v-else>{{ firstPeriod.decision?.message }}</span>
      <span
        v-if="firstPeriod.immediate_available && !canPay"
        class="d-block mt-1"
      >{{ t('companyPlan.firstPeriod.needsBillingManager') }}</span>
      <template
        v-if="firstPeriod.immediate_available && canPay"
        #append
      >
        <VBtn
          color="warning"
          variant="elevated"
          size="small"
          data-test="first-period-pay"
          @click="firstPeriodDialog = true"
        >
          {{ t('companyPlan.firstPeriod.pay', { amount: firstPeriodAmount }) }}
        </VBtn>
      </template>
    </VAlert>

    <ImmediateSettlementDialog
      v-if="firstPeriodDialog"
      v-model:is-dialog-visible="firstPeriodDialog"
      accept-path="/billing/subscription/settle"
      :subject="firstPeriodPlanName"
      i18n-prefix="companyPlan.settle"
      test-prefix="first-period-settle"
      :quote-hash="firstPeriod?.quote_hash"
      :amount-ttc="firstPeriod?.quote?.total ?? 0"
      :wallet-amount="firstPeriod?.quote?.wallet_amount ?? 0"
      :currency="firstPeriod?.quote?.currency ?? 'EUR'"
      @settled="onFirstPeriodSettled"
    />

    <ImmediateSettlementDialog
      v-if="planChangeDialog"
      v-model:is-dialog-visible="planChangeDialog"
      accept-path="/billing/plan-change/settle"
      :accept-body="{ to_plan_key: planChangeSettle?.quote?.to_plan_key, to_interval: planChangeSettle?.quote?.to_interval }"
      :subject="planChangeSettle?.planName"
      i18n-prefix="companyPlan.settleChange"
      test-prefix="plan-change-settle"
      :quote-hash="planChangeSettle?.quote_hash"
      :amount-ttc="planChangeSettle?.quote?.total ?? 0"
      :wallet-amount="planChangeSettle?.quote?.wallet_amount ?? 0"
      :currency="planChangeSettle?.quote?.currency ?? 'EUR'"
      @settled="onPlanChangeSettled"
    />

    <!-- Current Plan + Industry Profile -->
    <VRow class="card-grid card-grid-sm mb-6">
      <VCol
        cols="12"
        md="6"
      >
        <VCard>
          <VCardTitle>
            <VIcon
              :icon="embedded ? 'tabler-chart-bar' : 'tabler-credit-card'"
              class="me-2"
            />
            {{ embedded ? t('companyPlan.usageAndPeriod') : t('companyPlan.currentPlan') }}
          </VCardTitle>
          <VCardText>
            <div
              v-if="!embedded"
              class="mb-4"
            >
              <h3 class="text-body-1 text-high-emphasis font-weight-medium mb-1">
                {{ t('companyPlan.yourCurrentPlanIs') }}
                <VChip
                  :color="planColor(currentPlanKey)"
                  label
                  size="small"
                  class="ms-1"
                >
                  {{ currentPlan?.name || currentPlanKey }}
                </VChip>
              </h3>
              <p class="text-body-1 mt-2">
                {{ dataText(currentPlan?.description) || '' }}
              </p>
            </div>

            <div v-if="currentPlan && !embedded">
              <!-- ADR-620 (LOT 6c): catalog plan prices are HT (tax_mode=exclusive) → qualify them. -->
              <h3 class="text-body-1 text-high-emphasis font-weight-medium mb-1">
                <template v-if="currentInterval === 'yearly'">
                  <span class="me-2">
                    {{ formatMoney(Math.round(currentPlan.price_yearly / 12 * 100)) }} {{ t('companyBilling.ht') }} / {{ t('common.monthly').toLowerCase() }}
                  </span>
                  <span class="text-body-2 text-disabled">
                    ({{ formatMoney(currentPlan.price_yearly * 100) }} {{ t('companyBilling.ht') }} / {{ t('common.annually').toLowerCase() }})
                  </span>
                </template>
                <template v-else>
                  {{ formatMoney(currentPlan.price_monthly * 100) }} {{ t('companyBilling.ht') }} / {{ t('common.monthly').toLowerCase() }}
                </template>
              </h3>
            </div>

            <!-- ADR-172: Usage meters -->
            <div
              v-if="currentPlan"
              :class="embedded ? '' : 'mt-4'"
            >
              <div class="mb-3">
                <div class="d-flex justify-space-between text-body-2 mb-1">
                  <span>{{ t('companyPlan.membersUsage') }}</span>
                  <span>
                    {{ memberQuota.current }}
                    /
                    {{ memberQuota.limit !== null ? memberQuota.limit : t('companyPlan.unlimited') }}
                  </span>
                </div>
                <VProgressLinear
                  :model-value="memberQuota.limit ? (memberQuota.current / memberQuota.limit) * 100 : 10"
                  :color="memberQuota.limit && memberQuota.current >= memberQuota.limit ? 'error' : 'primary'"
                  rounded
                  height="6"
                />
              </div>

              <BillingStorage :storage="storageInfo" />
            </div>

            <!-- Subscription period details -->
            <div
              v-if="sub"
              class="mt-4"
            >
              <VDivider class="mb-4" />
              <div class="d-flex flex-column gap-2">
                <div
                  v-if="sub.current_period_start && sub.current_period_end"
                  class="d-flex align-center gap-2"
                >
                  <VIcon
                    icon="tabler-calendar"
                    size="18"
                  />
                  <span class="text-body-2">
                    {{ t('companyPlan.currentPeriod') }}:
                    <strong>{{ formatDate(sub.current_period_start) }} — {{ formatDate(sub.current_period_end) }}</strong>
                  </span>
                </div>

                <div
                  v-if="sub.current_period_end"
                  class="d-flex align-center gap-2"
                >
                  <VIcon
                    icon="tabler-refresh"
                    size="18"
                  />
                  <span class="text-body-2">
                    {{ t('companyPlan.nextRenewal') }}:
                    <strong>{{ formatDate(sub.current_period_end) }}</strong>
                  </span>
                </div>

                <div
                  v-if="sub.trial_ends_at"
                  class="d-flex align-center gap-2"
                >
                  <VIcon
                    icon="tabler-clock"
                    size="18"
                    color="warning"
                  />
                  <span class="text-body-2">
                    {{ t('companyPlan.trialEnds') }}:
                    <strong>{{ formatDate(sub.trial_ends_at) }}</strong>
                  </span>
                </div>

                <div
                  v-if="sub.status && !embedded"
                  class="d-flex align-center gap-2"
                >
                  <VIcon
                    icon="tabler-circle-check"
                    size="18"
                  />
                  <span class="text-body-2">
                    {{ t('companyPlan.subscriptionStatus') }}:
                    <StatusChip
                      :status="sub.status"
                      domain="subscription"
                      size="x-small"
                    >
                      {{ t(`subscriptionStatus.${sub.status}`) }}
                    </StatusChip>
                  </span>
                </div>
              </div>
            </div>

            <VAlert
              v-if="currentPlanKey === 'starter' && !hasPendingSubscription"
              icon="tabler-rocket"
              type="info"
              variant="tonal"
              class="mt-4"
            >
              <VAlertTitle class="mb-1">
                {{ t('companyPlan.upgradeToUnlock') }}
              </VAlertTitle>
              <span>{{ t('companyPlan.upgradeToUnlockMessage') }}</span>
            </VAlert>
          </VCardText>
        </VCard>
      </VCol>

      <VCol
        cols="12"
        md="6"
      >
        <VCard>
          <VCardTitle>
            <VIcon
              icon="tabler-briefcase"
              class="me-2"
            />
            {{ t('jobdomain.title') }}
          </VCardTitle>
          <VCardText>
            <div
              v-if="jobdomainStore.assigned"
              class="mb-4"
            >
              <h3 class="text-body-1 text-high-emphasis font-weight-medium mb-1">
                {{ t('jobdomain.currentProfile') }}
                <VChip
                  color="primary"
                  label
                  size="small"
                  class="ms-1"
                >
                  {{ jobdomainStore.jobdomain?.label }}
                </VChip>
              </h3>
            </div>

            <!-- MF-3B : a fixed fact, not a warning — said once, quietly -->
            <p
              v-if="jobdomainStore.assigned"
              class="d-flex gap-2 text-body-2 text-medium-emphasis mb-0"
              data-test="jobdomain-locked-note"
            >
              <VIcon
                icon="tabler-lock"
                size="16"
                class="mt-1 flex-shrink-0"
              />
              {{ t('jobdomain.immutableNotice') }}
            </p>

            <VAlert
              v-else
              type="info"
              variant="tonal"
              icon="tabler-info-circle"
            >
              {{ t('jobdomain.noProfileAssigned') }}
            </VAlert>
          </VCardText>
        </VCard>
      </VCol>
    </VRow>

    <!-- Plan Comparison (embedded : on demand) -->
    <VCard
      v-if="showCompare"
      id="compare-plans"
      data-test="compare-plans"
    >
      <VCardTitle class="d-flex align-center">
        {{ t('companyPlan.comparePlans') }}
        <VSpacer />
        <IconBtn
          v-if="embedded"
          :aria-label="t('common.close')"
          data-test="compare-plans-close"
          @click="closeCompare"
        >
          <VIcon icon="tabler-x" />
        </IconBtn>
      </VCardTitle>
      <VCardText>
        <!-- Toggle -->
        <div class="d-flex font-weight-medium text-body-1 align-center justify-center mb-6">
          <VLabel
            for="plan-compare-toggle"
            class="me-3"
          >
            {{ t('common.monthly') }}
          </VLabel>
          <VSwitch
            id="plan-compare-toggle"
            v-model="annualToggle"
          >
            <template #label>
              <div class="text-body-1 font-weight-medium">
                {{ t('common.annually') }}
              </div>
            </template>
          </VSwitch>
        </div>

        <VSkeletonLoader
          v-if="loading"
          type="card"
        />

        <VRow
          v-else
          class="card-grid card-grid-md"
        >
          <VCol
            v-for="plan in plans"
            :key="plan.key"
            cols="12"
            md="4"
          >
            <VCard
              flat
              border
              :class="{
                'border-primary border-opacity-100': plan.key === currentPlanKey,
                'border-warning border-opacity-100': suggestedPlan && plan.key === suggestedPlan && plan.key !== currentPlanKey,
              }"
            >
              <VCardText
                style="block-size: 2.5rem;"
                class="text-end"
              >
                <VChip
                  v-if="plan.key === currentPlanKey"
                  label
                  color="success"
                  size="small"
                >
                  {{ t('common.current') }}
                </VChip>
                <VChip
                  v-else-if="suggestedPlan && plan.key === suggestedPlan"
                  label
                  color="warning"
                  size="small"
                >
                  {{ t('companyPlan.suggested') }}
                </VChip>
                <VChip
                  v-else-if="plan.is_popular"
                  label
                  color="primary"
                  size="small"
                >
                  {{ t('common.popular') }}
                </VChip>
              </VCardText>

              <VCardText class="text-center">
                <h4 class="text-h4 mb-1">
                  {{ plan.name }}
                </h4>
                <p class="text-body-1 mb-4">
                  {{ dataText(plan.description) }}
                </p>

                <div class="d-flex justify-center align-baseline pb-6">
                  <span class="text-h2 font-weight-medium text-primary">
                    {{ planMonthlyDisplay(plan) }}
                  </span>
                  <span class="text-body-1 font-weight-medium">{{ t('common.perMonth') }}</span>
                  <span class="text-caption text-disabled ms-1">{{ t('common.exclTax') }}</span>
                </div>

                <VList
                  density="compact"
                  class="card-list mb-4 text-start"
                >
                  <VListItem
                    v-for="feature in plan.feature_labels"
                    :key="feature"
                  >
                    <template #prepend>
                      <VIcon
                        size="8"
                        icon="tabler-circle-filled"
                        color="rgba(var(--v-theme-on-surface), var(--v-medium-emphasis-opacity))"
                      />
                    </template>
                    <VListItemTitle class="text-body-1 text-wrap">
                      {{ dataText(feature) }}
                    </VListItemTitle>
                  </VListItem>
                </VList>

                <!-- ADR-287: Trial badge — only for new subscriptions, not upgrades/downgrades -->
                <VChip
                  v-if="plan.trial_days > 0 && !sub"
                  color="info"
                  variant="tonal"
                  size="small"
                  prepend-icon="tabler-clock"
                  class="mb-3"
                >
                  {{ t('companyPlan.freeTrialDays', { days: plan.trial_days }) }}
                </VChip>

                <!-- ADR-172: Concrete limits -->
                <div class="text-start mb-4">
                  <div class="d-flex align-center gap-2 mb-1">
                    <VIcon
                      icon="tabler-users"
                      size="18"
                    />
                    <span class="text-body-2">
                      {{ t('companyPlan.membersLimit') }}:
                      <strong>{{ plan.limits?.members ? t('companyPlan.nMembers', { n: plan.limits.members }) : t('companyPlan.unlimited') }}</strong>
                    </span>
                  </div>
                  <div class="d-flex align-center gap-2">
                    <VIcon
                      icon="tabler-database"
                      size="18"
                    />
                    <span class="text-body-2">
                      {{ t('companyPlan.storageLimit') }}:
                      <strong>{{ plan.limits?.storage_quota_gb ? t('companyPlan.nGb', { n: plan.limits.storage_quota_gb }) : t('companyPlan.unlimited') }}</strong>
                    </span>
                  </div>
                </div>

                <VBtn
                  v-if="plan.key === currentPlanKey && selectedInterval === currentInterval"
                  block
                  color="success"
                  variant="tonal"
                  disabled
                >
                  {{ t('companyPlan.yourCurrentPlan') }}
                </VBtn>
                <VBtn
                  v-else
                  v-can="'billing.manage'"
                  block
                  :color="plan.key === currentPlanKey
                    ? 'info'
                    : (plan.level > (currentPlan?.level ?? 0) ? 'primary' : 'secondary')"
                  :variant="plan.is_popular ? 'elevated' : 'tonal'"
                  :loading="changingPlan && pendingPlanKey === plan.key"
                  :disabled="hasPendingSubscription"
                  :data-test="`plan-select-${plan.key}`"
                  @click="requestPlanChange(plan.key)"
                >
                  {{ planButtonLabel(plan) }}
                </VBtn>
              </VCardText>
            </VCard>
          </VCol>
        </VRow>
      </VCardText>
    </VCard>

    <!-- Estimated Next Invoice (embedded : shown once, in the summary) -->
    <VCard
      v-if="estimatedInvoice && !embedded"
      class="mt-6"
    >
      <VCardItem>
        <template #prepend>
          <VAvatar
            color="primary"
            variant="tonal"
            size="40"
            rounded
          >
            <VIcon icon="tabler-file-invoice" />
          </VAvatar>
        </template>
        <VCardTitle>{{ t('companyPlan.estimatedInvoice') }}</VCardTitle>
        <VCardSubtitle
          v-if="estimatedInvoice.renewalOverdue"
          class="text-warning"
        >
          {{ t('companyPlan.renewalPending') }}
        </VCardSubtitle>
        <VCardSubtitle v-else-if="estimatedInvoice.nextBillingDate">
          {{ formatDate(estimatedInvoice.nextBillingDate) }}
        </VCardSubtitle>
      </VCardItem>

      <VCardText class="pa-0">
        <VList density="compact">
          <VListItem v-if="estimatedInvoice.planName">
            <VListItemTitle class="font-weight-medium">
              {{ estimatedInvoice.planName }}
            </VListItemTitle>
            <VListItemSubtitle>
              {{ t('companyBilling.nextInvoice.planLabel') }}
            </VListItemSubtitle>

            <template #append>
              <span class="font-weight-medium">
                {{ formatMoney(estimatedInvoice.planPrice, { currency: estimatedInvoice.currency }) }}
              </span>
            </template>
          </VListItem>

          <VListItem
            v-for="addon in estimatedInvoice.addons"
            :key="addon.module_key"
          >
            <VListItemTitle class="font-weight-medium">
              {{ addon.name }}
            </VListItemTitle>
            <VListItemSubtitle>
              {{ t('companyBilling.nextInvoice.addonLabel') }}
            </VListItemSubtitle>

            <template #append>
              <span class="font-weight-medium">
                +{{ formatMoney(addon.price, { currency: estimatedInvoice.currency }) }}
              </span>
            </template>
          </VListItem>

          <!-- Coupon discount -->
          <VListItem v-if="estimatedInvoice.coupon">
            <VListItemTitle class="font-weight-medium text-success">
              <VIcon
                icon="tabler-ticket"
                size="16"
                start
              />
              {{ t('companyBilling.nextInvoice.couponLabel') }}: {{ estimatedInvoice.coupon.code }}
            </VListItemTitle>

            <template #append>
              <span class="font-weight-medium text-success">
                -{{ formatMoney(estimatedInvoice.coupon.discount, { currency: estimatedInvoice.currency }) }}
              </span>
            </template>
          </VListItem>

          <VDivider />

          <VListItem>
            <VListItemTitle class="font-weight-medium">
              {{ t('companyBilling.nextInvoice.subtotal') }}
            </VListItemTitle>

            <template #append>
              <span class="font-weight-medium">
                {{ formatMoney(estimatedInvoice.subtotal, { currency: estimatedInvoice.currency }) }}
              </span>
            </template>
          </VListItem>

          <VListItem v-if="estimatedInvoice.taxAmount > 0">
            <VListItemTitle class="text-body-2 text-disabled">
              {{ t('companyBilling.nextInvoice.tax') }}
              <span v-if="estimatedInvoice.taxRateBps">({{ (estimatedInvoice.taxRateBps / 100).toFixed(1) }}%)</span>
            </VListItemTitle>

            <template #append>
              <span class="text-body-2">
                +{{ formatMoney(estimatedInvoice.taxAmount, { currency: estimatedInvoice.currency }) }}
              </span>
            </template>
          </VListItem>

          <!-- Tax exemption -->
          <VListItem v-if="preview?.tax_exemption_reason">
            <VListItemTitle>
              <VChip
                color="info"
                variant="tonal"
                size="small"
              >
                {{ t('billing.tax_exemption.' + preview.tax_exemption_reason) }}
              </VChip>
            </VListItemTitle>
          </VListItem>

          <VListItem v-if="estimatedInvoice.walletCredit > 0">
            <VListItemTitle class="text-body-2 text-success">
              {{ t('companyBilling.nextInvoice.walletCredit') }}
            </VListItemTitle>

            <template #append>
              <span class="text-body-2 text-success">
                -{{ formatMoney(estimatedInvoice.walletCredit, { currency: estimatedInvoice.currency }) }}
              </span>
            </template>
          </VListItem>

          <VDivider />

          <VListItem>
            <VListItemTitle class="text-h6 font-weight-bold">
              {{ t('companyBilling.nextInvoice.estimatedAmountDue') }}
            </VListItemTitle>

            <template #append>
              <span class="text-h6 font-weight-bold">
                {{ formatMoney(estimatedInvoice.amountDue, { currency: estimatedInvoice.currency }) }}
              </span>
            </template>
          </VListItem>
        </VList>
      </VCardText>

      <VCardText
        v-if="estimatedInvoice.isEstimate"
        class="pt-0"
      >
        <p class="text-caption text-disabled mb-0">
          {{ t('companyBilling.nextInvoice.estimateDisclaimer') }}
        </p>
      </VCardText>
    </VCard>

    <!-- Plan Change Preview Dialog -->
    <VDialog
      v-model="isPreviewDialogVisible"
      max-width="560"
      persistent
    >
      <VCard>
        <VCardTitle class="d-flex align-center gap-2 pa-5 pb-3">
          <VAvatar
            :color="changePreview?.is_upgrade ? 'success' : 'warning'"
            variant="tonal"
            size="40"
            rounded
          >
            <VIcon :icon="changePreview?.is_upgrade ? 'tabler-trending-up' : 'tabler-trending-down'" />
          </VAvatar>
          {{ t('companyPlan.planChangePreview.title') }}
        </VCardTitle>

        <VCardText
          v-if="previewLoading"
          class="text-center pa-8"
        >
          <VProgressCircular
            indeterminate
            color="primary"
            class="mb-3"
          />
          <p class="text-body-1">
            {{ t('companyPlan.planChangePreview.loading') }}
          </p>
        </VCardText>

        <VCardText
          v-else-if="previewError"
          class="text-center pa-8"
        >
          <VIcon
            icon="tabler-alert-triangle"
            color="error"
            size="48"
            class="mb-3"
          />
          <p class="text-body-1">
            {{ t('companyPlan.planChangePreview.errorLoading') }}
          </p>
        </VCardText>

        <VCardText
          v-else-if="changePreview"
          class="pa-5 pt-0"
        >
          <!-- From → To -->
          <div
            class="d-flex align-center justify-space-between mb-4 pa-3 rounded"
            style="background: rgba(var(--v-theme-on-surface), 0.04);"
          >
            <div class="text-center">
              <p class="text-caption text-disabled mb-1">
                {{ t('companyPlan.planChangePreview.from') }}
              </p>
              <VChip
                color="secondary"
                label
                size="small"
              >
                {{ changePreview.from_plan.name }}
              </VChip>
              <p class="text-caption mt-1">
                {{ formatMoney(changePreview.from_plan.price, { currency: changePreview.currency }) }}/{{ changePreview.from_plan.interval === 'yearly' ? t('common.annually').toLowerCase() : t('common.monthly').toLowerCase() }}
              </p>
            </div>
            <VIcon
              icon="tabler-arrow-right"
              size="20"
            />
            <div class="text-center">
              <p class="text-caption text-disabled mb-1">
                {{ t('companyPlan.planChangePreview.to') }}
              </p>
              <VChip
                :color="changePreview.is_upgrade ? 'success' : 'warning'"
                label
                size="small"
              >
                {{ changePreview.to_plan.name }}
              </VChip>
              <p class="text-caption mt-1">
                {{ formatMoney(changePreview.to_plan.price, { currency: changePreview.currency }) }}/{{ changePreview.to_plan.interval === 'yearly' ? t('common.annually').toLowerCase() : t('common.monthly').toLowerCase() }}
              </p>
            </div>
          </div>

          <!-- ADR-962.91 (D2) : usage above the target limits — nothing deleted, only new creations refused -->
          <VAlert
            v-if="changePreview.over_limits?.length"
            type="warning"
            variant="tonal"
            density="compact"
            class="mb-4"
          >
            <VAlertTitle class="mb-1">
              {{ t('companyPlan.planChangePreview.overLimitTitle') }}
            </VAlertTitle>
            <div
              v-for="o in changePreview.over_limits"
              :key="o.key"
            >
              {{ t(`companyPlan.planChangePreview.overLimit_${o.key}`, { used: o.used, limit: o.limit }) }}
            </div>
            <div class="mt-1 text-body-2">
              {{ t('companyPlan.planChangePreview.overLimitText') }}
            </div>
          </VAlert>

          <!-- Downgrade warning -->
          <VAlert
            v-if="!changePreview.is_upgrade"
            type="warning"
            variant="tonal"
            density="compact"
            class="mb-4"
          >
            <template #title>
              {{ t('companyPlan.planChangePreview.downgradeWarningTitle') }}
            </template>
            {{ t('companyPlan.planChangePreview.downgradeWarningText') }}
          </VAlert>

          <!-- Wallet deduction highlight -->
          <VAlert
            v-if="changePreview.immediate?.wallet_deduction > 0"
            type="info"
            variant="tonal"
            density="compact"
            icon="tabler-wallet"
            class="mb-4"
          >
            {{ t('companyPlan.planChangePreview.walletDeductionAlert', { amount: formatMoney(changePreview.immediate.wallet_deduction, { currency: changePreview.currency }), balance: formatMoney(changePreview.wallet_balance, { currency: changePreview.currency }) }) }}
          </VAlert>

          <!-- Timing + Fiscal context -->
          <div class="d-flex flex-column gap-2 mb-4">
            <div class="d-flex align-center gap-2">
              <VIcon
                icon="tabler-clock"
                size="18"
              />
              <span class="text-body-2">
                {{ t('companyPlan.planChangePreview.timing') }}:
                <strong>{{ changePreview.timing === 'immediate' ? t('companyPlan.planChangePreview.immediate') : t('companyPlan.planChangePreview.endOfPeriod') }}</strong>
              </span>
            </div>
            <div class="d-flex align-center gap-2">
              <VIcon
                icon="tabler-receipt-tax"
                size="18"
              />
              <span class="text-body-2">
                {{ t('companyPlan.planChangePreview.taxInfo') }}:
                <strong>{{ t('companyPlan.planChangePreview.taxRate', { rate: (changePreview.tax_rate_bps / 100).toFixed(1), mode: changePreview.tax_mode }) }}</strong>
              </span>
            </div>
            <div
              v-if="changePreview.tax_exemption_reason"
              class="d-flex align-center gap-2"
            >
              <VIcon
                icon="tabler-certificate"
                size="18"
              />
              <VChip
                color="info"
                variant="tonal"
                size="small"
              >
                {{ t('billing.tax_exemption.' + changePreview.tax_exemption_reason) }}
              </VChip>
            </div>
            <div
              v-if="changePreview.market_name || changePreview.legal_status_name"
              class="d-flex align-center gap-2"
            >
              <VIcon
                icon="tabler-map-pin"
                size="18"
              />
              <span class="text-body-2 text-disabled">
                {{ [changePreview.market_name, changePreview.legal_status_name].filter(Boolean).join(' · ') }}
              </span>
            </div>
          </div>

          <!-- Active coupon info -->
          <VAlert
            v-if="changePreview.active_coupon"
            type="success"
            variant="tonal"
            density="compact"
            class="mb-4"
          >
            <div class="d-flex align-center gap-2">
              <VIcon
                icon="tabler-ticket"
                size="18"
              />
              <span class="text-body-2">
                {{ t('companyPlan.planChangePreview.couponKept', { code: changePreview.active_coupon.code }) }}
              </span>
            </div>
          </VAlert>

          <!-- Proration breakdown (immediate only) -->
          <!-- ADR-952 : Platform « Prorata = aucun » — the consequence is said before confirmation -->
          <VAlert
            v-if="changePreview.timing === 'immediate' && changePreview.proration_policy === 'none'"
            type="info"
            variant="tonal"
            density="compact"
            class="mb-4"
            data-test="plan-change-no-proration"
          >
            {{ t('companyPlan.planChangePreview.noProration') }}
          </VAlert>
          <template v-if="changePreview.timing === 'immediate' && changePreview.proration">
            <VDivider class="mb-3" />

            <VCard
              variant="outlined"
              class="mb-3"
            >
              <VCardText class="pa-4">
                <!-- Title -->
                <div class="d-flex align-center gap-2 mb-3">
                  <VIcon
                    icon="tabler-calculator"
                    size="20"
                    color="primary"
                  />
                  <span class="text-subtitle-1 font-weight-medium">{{ t('companyPlan.planChangePreview.prorationTitle') }}</span>
                </div>

                <!-- Plan info -->
                <div class="text-body-2 mb-1">
                  {{ t('companyPlan.planChangePreview.currentPlanAt', { name: changePreview.from_plan.name, price: formatMoney(changePreview.from_plan.price_monthly * 100, { currency: changePreview.currency }) }) }}
                </div>
                <div class="text-body-2 mb-3">
                  {{ t('companyPlan.planChangePreview.newPlanAt', { name: changePreview.to_plan.name, price: formatMoney(changePreview.to_plan.price_monthly * 100, { currency: changePreview.currency }) }) }}
                </div>

                <!-- Days remaining with progress -->
                <div class="mb-1">
                  <div class="d-flex align-center justify-space-between mb-1">
                    <span class="text-body-2 text-medium-emphasis">
                      {{ t('companyPlan.planChangePreview.daysDetail', { remaining: changePreview.proration.days_remaining, total: changePreview.proration.total_days }) }}
                    </span>
                    <VChip
                      size="x-small"
                      color="info"
                      variant="tonal"
                    >
                      {{ Math.round(changePreview.proration.days_remaining / changePreview.proration.total_days * 100) }}%
                    </VChip>
                  </div>
                  <VProgressLinear
                    :model-value="changePreview.proration.days_remaining / changePreview.proration.total_days * 100"
                    color="info"
                    rounded
                    height="6"
                  />
                </div>

                <VDivider class="my-3" />

                <!-- Calculation breakdown -->
                <VList
                  density="compact"
                  class="pa-0"
                >
                  <!-- Credit old plan -->
                  <VListItem v-if="changePreview.proration.credit_old_plan > 0">
                    <VListItemTitle class="text-body-2 text-success">
                      {{ t('companyPlan.planChangePreview.creditOldPlan', { name: changePreview.from_plan.name }) }}
                    </VListItemTitle>
                    <VListItemSubtitle class="text-caption text-disabled">
                      {{ t('companyPlan.planChangePreview.creditFormula', { price: formatMoney(changePreview.from_plan.price_monthly * 100, { currency: changePreview.currency }), remaining: changePreview.proration.days_remaining, total: changePreview.proration.total_days }) }}
                    </VListItemSubtitle>
                    <template #append>
                      <span class="text-body-2 font-weight-medium text-success">
                        -{{ formatMoney(changePreview.proration.credit_old_plan, { currency: changePreview.currency }) }}
                      </span>
                    </template>
                  </VListItem>

                  <!-- Charge new plan -->
                  <VListItem v-if="changePreview.proration.charge_new_plan > 0">
                    <VListItemTitle class="text-body-2">
                      {{ t('companyPlan.planChangePreview.chargeNewPlan', { name: changePreview.to_plan.name }) }}
                    </VListItemTitle>
                    <VListItemSubtitle class="text-caption text-disabled">
                      {{ t('companyPlan.planChangePreview.chargeFormula', { price: formatMoney(changePreview.to_plan.price_monthly * 100, { currency: changePreview.currency }), remaining: changePreview.proration.days_remaining, total: changePreview.proration.total_days }) }}
                    </VListItemSubtitle>
                    <template #append>
                      <span class="text-body-2 font-weight-medium">
                        +{{ formatMoney(changePreview.proration.charge_new_plan, { currency: changePreview.currency }) }}
                      </span>
                    </template>
                  </VListItem>

                  <VDivider class="my-1" />

                  <!-- Net total -->
                  <VListItem>
                    <VListItemTitle class="text-subtitle-2 font-weight-bold">
                      {{ changePreview.proration.net > 0 ? t('companyPlan.planChangePreview.netToPay') : t('companyPlan.planChangePreview.netCredit') }}
                    </VListItemTitle>
                    <template #append>
                      <VChip
                        :color="changePreview.proration.net > 0 ? 'warning' : 'success'"
                        variant="tonal"
                        size="small"
                        class="font-weight-bold"
                      >
                        {{ changePreview.proration.net > 0 ? '+' : '' }}{{ formatMoney(changePreview.proration.net, { currency: changePreview.currency }) }}
                      </VChip>
                    </template>
                  </VListItem>
                </VList>
              </VCardText>
            </VCard>
          </template>

          <!-- Addon impact -->
          <template v-if="changePreview.addons?.length">
            <VDivider class="my-3" />
            <p class="text-subtitle-2 font-weight-medium mb-2">
              {{ t('companyPlan.planChangePreview.addonsImpact') }}
            </p>
            <VList
              density="compact"
              class="pa-0"
            >
              <VListItem
                v-for="addon in changePreview.addons"
                :key="addon.module_key"
              >
                <VListItemTitle class="text-body-2">
                  {{ addon.name }}
                </VListItemTitle>
                <template #append>
                  <span
                    v-if="addon.difference !== 0"
                    class="text-body-2"
                    :class="addon.difference > 0 ? '' : 'text-success'"
                  >
                    {{ formatMoney(addon.current_amount, { currency: changePreview.currency }) }} → {{ formatMoney(addon.new_amount, { currency: changePreview.currency }) }}
                  </span>
                  <span
                    v-else
                    class="text-body-2 text-disabled"
                  >{{ formatMoney(addon.current_amount, { currency: changePreview.currency }) }}</span>
                </template>
              </VListItem>
            </VList>
          </template>

          <!-- Due now (immediate) -->
          <template v-if="changePreview.timing === 'immediate'">
            <VDivider class="my-3" />
            <p class="text-subtitle-2 font-weight-medium mb-2">
              {{ t('companyPlan.planChangePreview.dueNow') }}
            </p>
            <VList
              density="compact"
              class="pa-0"
            >
              <VListItem>
                <VListItemTitle class="text-body-2">
                  {{ t('companyPlan.planChangePreview.subtotal') }}
                </VListItemTitle>
                <template #append>
                  <span class="text-body-2">{{ formatMoney(changePreview.immediate.subtotal, { currency: changePreview.currency }) }}</span>
                </template>
              </VListItem>

              <VListItem>
                <VListItemTitle class="text-body-2 text-disabled">
                  {{ t('companyPlan.planChangePreview.tax') }}
                  <span v-if="changePreview.immediate.tax_rate_bps">({{ (changePreview.immediate.tax_rate_bps / 100).toFixed(1) }}%)</span>
                </VListItemTitle>
                <template #append>
                  <span class="text-body-2">{{ changePreview.immediate.tax_amount > 0 ? '+' : '' }}{{ formatMoney(changePreview.immediate.tax_amount, { currency: changePreview.currency }) }}</span>
                </template>
              </VListItem>

              <!-- Wallet deduction (upgrade: wallet pays part of amount due) -->
              <VListItem v-if="changePreview.immediate.wallet_deduction > 0">
                <VListItemTitle class="text-body-2 text-success">
                  {{ t('companyPlan.planChangePreview.walletDeduction') }}
                </VListItemTitle>
                <template #append>
                  <span class="text-body-2 text-success">-{{ formatMoney(changePreview.immediate.wallet_deduction, { currency: changePreview.currency }) }}</span>
                </template>
              </VListItem>

              <!-- Credit to wallet (downgrade: unused credit goes to wallet) -->
              <VListItem v-if="changePreview.immediate.wallet_credit_added > 0">
                <VListItemTitle class="text-body-2 text-success">
                  {{ t('companyPlan.planChangePreview.walletCreditAdded') }}
                </VListItemTitle>
                <template #append>
                  <span class="text-body-2 text-success">+{{ formatMoney(changePreview.immediate.wallet_credit_added, { currency: changePreview.currency }) }}</span>
                </template>
              </VListItem>

              <VDivider />

              <VListItem>
                <VListItemTitle class="text-h6 font-weight-bold">
                  {{ t('companyPlan.planChangePreview.estimatedAmountDue') }}
                </VListItemTitle>
                <template #append>
                  <span class="text-h6 font-weight-bold">{{ formatMoney(changePreview.immediate.estimated_amount_due, { currency: changePreview.currency }) }}</span>
                </template>
              </VListItem>
            </VList>
          </template>

          <!-- No charge (end_of_period) -->
          <template v-else>
            <VDivider class="my-3" />
            <VAlert
              type="info"
              variant="tonal"
              icon="tabler-info-circle"
              density="compact"
            >
              {{ t('companyPlan.planChangePreview.noImmediateCharge') }}
            </VAlert>
          </template>

          <!-- Wallet balance (always shown if > 0) -->
          <template v-if="changePreview.wallet_balance > 0">
            <div class="d-flex align-center gap-2 mt-3">
              <VIcon
                icon="tabler-wallet"
                size="18"
                color="success"
              />
              <span class="text-body-2">
                {{ t('companyPlan.planChangePreview.walletBalance') }}:
                <strong class="text-success">{{ formatMoney(changePreview.wallet_balance, { currency: changePreview.currency }) }}</strong>
              </span>
            </div>
          </template>

          <!-- Next period preview -->
          <VDivider class="my-3" />
          <p class="text-subtitle-2 font-weight-medium mb-2">
            {{ t('companyPlan.planChangePreview.nextPeriod') }}
          </p>
          <VList
            density="compact"
            class="pa-0"
          >
            <VListItem>
              <VListItemTitle class="text-body-2">
                {{ t('companyPlan.planChangePreview.subtotalHT') }}
              </VListItemTitle>
              <template #append>
                <span class="text-body-2">{{ formatMoney(changePreview.next_period.subtotal, { currency: changePreview.currency }) }}</span>
              </template>
            </VListItem>

            <VListItem v-if="changePreview.next_period.coupon_discount">
              <VListItemTitle class="text-body-2 text-success">
                {{ t('companyPlan.planChangePreview.couponDiscount') }}
              </VListItemTitle>
              <template #append>
                <span class="text-body-2 text-success">{{ t('companyPlan.planChangePreview.includedInSubtotal') }}</span>
              </template>
            </VListItem>

            <VListItem>
              <VListItemTitle class="text-body-2 text-disabled">
                {{ t('companyPlan.planChangePreview.tax') }}
                <span v-if="changePreview.next_period.tax_rate_bps">({{ (changePreview.next_period.tax_rate_bps / 100).toFixed(1) }}%)</span>
              </VListItemTitle>
              <template #append>
                <span class="text-body-2">{{ changePreview.next_period.tax_amount > 0 ? '+' : '' }}{{ formatMoney(changePreview.next_period.tax_amount, { currency: changePreview.currency }) }}</span>
              </template>
            </VListItem>

            <VDivider />

            <VListItem>
              <VListItemTitle class="font-weight-medium">
                {{ t('companyPlan.planChangePreview.totalTTC') }} / {{ changePreview.next_period.interval === 'yearly' ? t('common.annually').toLowerCase() : t('common.monthly').toLowerCase() }}
              </VListItemTitle>
              <template #append>
                <span class="font-weight-medium">{{ formatMoney(changePreview.next_period.total, { currency: changePreview.currency }) }}</span>
              </template>
            </VListItem>
          </VList>

          <p class="text-caption text-disabled mt-3 mb-0">
            {{ t('companyBilling.nextInvoice.estimateDisclaimer') }}
          </p>
        </VCardText>

        <VCardActions class="pa-5 pt-2">
          <VSpacer />
          <VBtn
            variant="tonal"
            color="secondary"
            @click="cancelPreview"
          >
            {{ t('companyPlan.planChangePreview.cancel') }}
          </VBtn>
          <VBtn
            v-can="'billing.manage'"
            :color="changePreview?.is_upgrade ? 'success' : 'warning'"
            :loading="changingPlan"
            :disabled="previewLoading || previewError"
            data-test="plan-change-confirm"
            @click="confirmPlanChange"
          >
            <VIcon
              icon="tabler-check"
              class="me-1"
            />
            {{ changePreview?.is_upgrade ? t('companyPlan.planChangePreview.confirm') : t('companyPlan.planChangePreview.confirmDowngrade') }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>
  </div>
</template>

<style lang="scss" scoped>
.card-list {
  --v-card-list-gap: 0.5rem;
}
</style>
