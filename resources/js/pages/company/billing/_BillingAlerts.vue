<script setup>
import { formatDate } from '@/utils/datetime'

const props = defineProps({
  overview: { type: Object, default: null },
  hasPaymentIssue: { type: Boolean, default: false },
  trialDaysRemaining: { type: Number, default: 0 },
  trialProgress: { type: Number, default: 0 },
  paymentMethod: { type: Object, default: null },
  cancelAtPeriodEnd: { type: Boolean, default: false },
  nextBillingDate: { type: String, default: '—' },
  scheduledChange: { type: Object, default: null },
  isCancellingChange: { type: Boolean, default: false },
  pendingSub: { type: Object, default: null },
  isDismissing: { type: Boolean, default: false },
})

const emit = defineEmits(['cancel-scheduled-change', 'dismiss-rejected'])

const { t } = useI18n()
</script>

<template>
  <!-- ADR-962.59 — a bank payment is being processed : said plainly, no action asked -->
  <VAlert
    v-if="(overview?.invoices_in_flight ?? 0) > 0 || (overview?.in_flight_amount ?? 0) > 0"
    type="info"
    variant="tonal"
    icon="tabler-building-bank"
    class="mb-6"
    data-test="billing-in-flight"
  >
    <VAlertTitle>{{ t('companyBilling.inFlight.title') }}</VAlertTitle>
    {{ t('companyBilling.inFlight.overviewDesc', { amount: formatMoney(overview.in_flight_amount, { currency: overview.currency }) }) }}
  </VAlert>

  <!-- Payment Failure Alert -->
  <VAlert
    v-if="hasPaymentIssue"
    type="error"
    variant="tonal"
    icon="tabler-alert-triangle"
    class="mb-6"
  >
    <VAlertTitle>
      {{ t('companyBilling.overview.paymentFailedTitle') }}
    </VAlertTitle>
    <!-- ADR-782 (UX6.1) : texte puis action, sur une seule colonne (plus de colonne de droite déséquilibrée) -->
    <div>
      {{ t('companyBilling.overview.paymentFailedDesc', { count: overview.invoices_overdue ?? 0 }) }}
    </div>
    <!-- ADR-623 (LOT 6f): online payment actions only when the provider can actually collect. -->
    <div
      v-if="overview.can_pay_online"
      class="d-flex flex-wrap gap-2 mt-3"
    >
      <VBtn
        v-can="'billing.manage'"
        variant="flat"
        color="error"
        size="small"
        to="/company/billing/pay"
      >
        {{ t('companyBilling.overview.retryPayment') }}
      </VBtn>
      <VBtn
        v-can="'billing.manage'"
        variant="outlined"
        color="error"
        size="small"
        :to="{ name: 'company-billing-tab', params: { tab: 'payment-methods' } }"
      >
        {{ t('companyBilling.overview.changePaymentMethod') }}
      </VBtn>
    </div>
    <div
      v-else
      class="text-body-2 mt-2 font-weight-medium"
    >
      {{ t('companyBilling.overview.contactSupportToPay') }}
    </div>
  </VAlert>

  <!-- ADR-614 (LOT 2): upcoming (not yet due) invoices — informational, NOT a payment problem. -->
  <VAlert
    v-if="!hasPaymentIssue && (overview.invoices_not_due ?? 0) > 0"
    type="info"
    variant="tonal"
    icon="tabler-calendar-due"
    class="mb-6"
    data-test="billing-upcoming-invoices"
  >
    <VAlertTitle>
      {{ t('companyBilling.overview.invoicesUpcomingTitle', { count: overview.invoices_not_due }) }}
    </VAlertTitle>
    <span>{{ t('companyBilling.overview.invoicesUpcomingDesc') }}</span>
    <template #append>
      <VBtn
        v-can="'billing.manage'"
        variant="tonal"
        color="info"
        size="small"
        :to="{ name: 'company-billing-tab', params: { tab: 'invoices' } }"
      >
        {{ t('companyBilling.overview.viewInvoices') }}
      </VBtn>
    </template>
  </VAlert>

  <!-- ADR-962.90 : trial ended, conversion not paid — business operations paused (ADR-571), data readable -->
  <VAlert
    v-if="overview.commercial_state === 'trial_ended_payment_due'"
    type="warning"
    variant="tonal"
    icon="tabler-hourglass-off"
    class="mb-6"
  >
    <VAlertTitle class="mb-1">
      {{ t('companyBilling.overview.trialEndedTitle') }}
    </VAlertTitle>
    {{ t('companyBilling.overview.trialEndedText') }}
    <template #append>
      <VBtn
        v-can="'billing.manage'"
        variant="tonal"
        color="warning"
        size="small"
        :to="{ name: 'company-billing-tab', params: { tab: paymentMethod ? 'invoices' : 'payment-methods' } }"
      >
        {{ paymentMethod ? t('companyBilling.overview.viewInvoices') : t('companyBilling.overview.addPaymentMethod') }}
      </VBtn>
    </template>
  </VAlert>

  <!-- Trial Banner -->
  <VAlert
    v-if="overview.trial"
    type="info"
    variant="tonal"
    icon="tabler-clock"
    class="mb-6"
  >
    <VAlertTitle class="mb-1">
      {{ t('companyBilling.overview.trialTitle', { days: trialDaysRemaining }) }}
    </VAlertTitle>
    <VProgressLinear
      :model-value="trialProgress"
      color="info"
      rounded
      class="mt-2"
      height="6"
    />

    <template #append>
      <VBtn
        v-if="!paymentMethod"
        v-can="'billing.manage'"
        variant="tonal"
        color="info"
        size="small"
        :to="{ name: 'company-billing-tab', params: { tab: 'payment-methods' } }"
      >
        {{ t('companyBilling.overview.addPaymentMethod') }}
      </VBtn>
    </template>
  </VAlert>

  <!-- Cancellation pending -->
  <VAlert
    v-if="cancelAtPeriodEnd"
    type="warning"
    variant="tonal"
    icon="tabler-alert-circle"
    class="mb-6"
  >
    <VAlertTitle>
      {{ t('companyBilling.overview.cancelPendingTitle') }}
    </VAlertTitle>
    <span>
      {{ t('companyBilling.overview.cancelPendingDesc', { date: nextBillingDate }) }}
    </span>
  </VAlert>

  <!-- Scheduled Plan Change -->
  <VAlert
    v-if="scheduledChange"
    type="info"
    variant="tonal"
    icon="tabler-switch-horizontal"
    class="mb-6"
  >
    <VAlertTitle>
      {{ t('companyBilling.overview.scheduledChangeTitle') }}
    </VAlertTitle>
    <span>
      {{ t('companyBilling.overview.scheduledChangeDesc', {
        plan: scheduledChange.to_plan_name ?? scheduledChange.to_plan_key,
        interval: (scheduledChange.interval_to === 'yearly' ? t('common.annually') : t('common.monthly')).toLowerCase(),
        date: formatDate(scheduledChange.effective_at),
      }) }}
    </span>

    <template #append>
      <VBtn
        v-can="'billing.manage'"
        variant="outlined"
        color="error"
        size="small"
        :loading="isCancellingChange"
        @click="emit('cancel-scheduled-change')"
      >
        {{ t('companyBilling.overview.cancelScheduledChange') }}
      </VBtn>
    </template>
  </VAlert>

  <!-- Pending Upgrade Request (ADR-289) -->
  <VAlert
    v-if="pendingSub?.status === 'pending'"
    type="warning"
    variant="tonal"
    prominent
    class="mb-6"
  >
    <VAlertTitle>
      {{ t('companyPlan.pendingApproval') }}
    </VAlertTitle>
    <span>
      {{ t('companyPlan.pendingMessage', { plan: pendingSub.plan_key }) }}
    </span>
  </VAlert>

  <!-- Rejected Upgrade Request (ADR-289) -->
  <VAlert
    v-if="pendingSub?.status === 'rejected'"
    type="error"
    variant="tonal"
    prominent
    class="mb-6"
  >
    <VAlertTitle>
      {{ t('companyPlan.rejectedTitle') }}
    </VAlertTitle>
    <span>
      {{ t('companyPlan.rejectedMessage', { plan: pendingSub.plan_key }) }}
    </span>
    <template #append>
      <VBtn
        v-can="'billing.manage'"
        variant="outlined"
        color="error"
        size="small"
        :loading="isDismissing"
        @click="emit('dismiss-rejected')"
      >
        {{ t('companyPlan.dismissRejected') }}
      </VBtn>
    </template>
  </VAlert>
</template>
