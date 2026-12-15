<script setup>
import { formatMoney } from '@/utils/money'
import StatusChip from '@/core/components/StatusChip.vue'
import BillingNextInvoice from './_BillingNextInvoice.vue'

/**
 * ADR-964.3 — the Billing summary : what the company has, what will be taken next, what it holds and owes — in that
 * order, in ONE card. The next invoice detail is shown on demand (one presentation, never duplicated) ; the amount
 * taken is told apart from the invoice total when the balance pays part of it, and an estimate is said as such.
 * UI : Vuexy VCard / VRow / VCol / VBtn / VExpandTransition (cards & statistics presets).
 */
const props = defineProps({
  overview: { type: Object, required: true },
  preview: { type: Object, default: null },
  planName: { type: String, default: '—' },
  planPrice: { type: String, default: '—' },
  planInterval: { type: String, default: '' },
  nextBillingDate: { type: String, default: '—' },
  periodEndDate: { type: String, default: '—' },
  paymentMethodLabel: { type: String, default: null },
  outstandingCents: { type: Number, default: null },
  currency: { type: String, default: 'EUR' },
})

const { t } = useI18n()
const showDetail = ref(false)

const sub = computed(() => props.overview?.subscription ?? null)
const money = cents => formatMoney(cents, { currency: props.preview?.currency ?? props.currency })
const amountTaken = computed(() => props.preview ? (props.preview.estimated_amount_due ?? props.preview.total) : null)
const walletUsed = computed(() => props.preview?.estimated_wallet_credit ?? 0)
const balance = computed(() => props.overview?.wallet_balance ?? null)

// ADR-962.59 — what the bank is already paying is not a problem : red only for what is really left to pay
const inFlight = computed(() => props.overview?.in_flight_amount ?? 0)
const outstandingColor = computed(() => (inFlight.value >= (props.outstandingCents ?? 0) ? 'text-info' : 'text-error'))
</script>

<template>
  <VCard
    class="mb-6"
    data-test="billing-summary"
  >
    <VCardText>
      <VRow>
        <!-- 1. The offer -->
        <VCol
          cols="12"
          md="4"
          class="d-flex flex-column gap-2"
        >
          <span class="text-body-2 text-medium-emphasis">{{ t('companyBilling.summaryCard.offer') }}</span>
          <div class="d-flex align-center flex-wrap gap-2">
            <h4
              class="text-h4"
              data-test="summary-plan"
            >
              {{ planName }}
            </h4>
            <StatusChip
              v-if="sub?.status"
              :status="sub.status"
              domain="subscription"
              size="small"
            >
              {{ t(`subscriptionStatus.${sub.status}`) }}
            </StatusChip>
          </div>
          <span class="text-body-1">{{ planPrice }} {{ t('companyBilling.ht') }} / {{ planInterval }}</span>
          <div class="d-flex flex-wrap gap-2 mt-2">
            <VBtn
              size="small"
              variant="tonal"
              prepend-icon="tabler-arrows-exchange"
              :to="{ name: 'company-billing-tab', params: { tab: 'plan' }, query: { change: '1' }, hash: '#compare-plans' }"
              data-test="summary-change-plan"
            >
              {{ t('companyBilling.summaryCard.changePlan') }}
            </VBtn>
          </div>
        </VCol>

        <!-- 2. The next payment : amount taken, date, method -->
        <VCol
          cols="12"
          md="4"
          class="d-flex flex-column gap-2"
        >
          <span class="text-body-2 text-medium-emphasis">
            {{ preview?.is_estimate === false ? t('companyBilling.summaryCard.nextPayment') : t('companyBilling.summaryCard.nextPaymentEstimated') }}
          </span>
          <span
            v-if="sub?.cancel_at_period_end"
            class="text-body-1"
            data-test="summary-ends"
          >{{ t('companyBilling.summaryCard.ends', { date: periodEndDate }) }}</span>
          <template v-else-if="preview">
            <h4
              class="text-h4"
              data-test="summary-next-amount"
            >
              {{ money(amountTaken) }}
              <span class="text-body-2 text-medium-emphasis">{{ t('companyBilling.ttc') }}</span>
            </h4>
            <span
              v-if="preview?.renewal_overdue"
              class="text-body-1"
            >{{ t('companyPlan.renewalPending') }}</span>
            <span
              v-else
              class="text-body-1"
            >{{ t('companyBilling.summaryCard.on', { date: nextBillingDate }) }}</span>
            <span
              v-if="walletUsed > 0"
              class="text-body-2 text-medium-emphasis"
              data-test="summary-wallet-used"
            >
              {{ t('companyBilling.summaryCard.walletUsed', { total: money(preview.total), wallet: money(walletUsed) }) }}
            </span>
            <span
              v-if="paymentMethodLabel"
              class="text-body-2"
            >
              <VIcon
                icon="tabler-credit-card"
                size="16"
                class="me-1"
              />{{ paymentMethodLabel }}
            </span>
            <RouterLink
              v-else
              class="text-body-2 text-warning"
              :to="{ name: 'company-billing-tab', params: { tab: 'payment-methods' } }"
            >
              {{ t('companyBilling.overview.addPaymentMethod') }}
            </RouterLink>
          </template>
          <span
            v-else
            class="text-body-1"
          >—</span>
        </VCol>

        <!-- 3. What the company holds and owes -->
        <VCol
          cols="12"
          md="4"
          class="d-flex flex-column gap-2"
        >
          <span class="text-body-2 text-medium-emphasis">{{ t('companyBilling.summaryCard.balance') }}</span>
          <h4
            class="text-h4"
            data-test="summary-balance"
          >
            {{ balance != null ? money(balance) : '—' }}
          </h4>
          <span class="text-body-2 text-medium-emphasis">{{ t('companyBilling.summaryCard.outstanding') }}</span>
          <RouterLink
            v-if="outstandingCents > 0"
            :class="`text-h6 ${outstandingColor}`"
            :to="{ name: 'company-billing-tab', params: { tab: 'invoices' } }"
            data-test="summary-outstanding"
          >
            {{ money(outstandingCents) }}
          </RouterLink>
          <span
            v-else
            class="text-h6 text-success"
            data-test="summary-outstanding"
          >{{ outstandingCents != null ? money(0) : '—' }}</span>
          <span
            v-if="outstandingCents > 0 && inFlight > 0"
            class="text-body-2 text-info"
            data-test="cards-in-flight"
          >{{ t('companyBilling.inFlight.cardsNote', { amount: money(inFlight) }) }}</span>
          <div v-if="outstandingCents > inFlight">
            <VBtn
              v-can="'billing.manage'"
              size="small"
              color="error"
              variant="tonal"
              prepend-icon="tabler-credit-card-pay"
              to="/company/billing/pay"
              data-test="summary-pay"
            >
              {{ t('companyBilling.invoicePay') }}
            </VBtn>
          </div>
        </VCol>
      </VRow>
    </VCardText>

    <VDivider />

    <VCardActions class="px-6 flex-wrap">
      <VBtn
        v-if="preview && !sub?.cancel_at_period_end"
        variant="text"
        size="small"
        :append-icon="showDetail ? 'tabler-chevron-up' : 'tabler-chevron-down'"
        :aria-expanded="showDetail ? 'true' : 'false'"
        aria-controls="billing-next-invoice-detail"
        data-test="summary-toggle-detail"
        @click="showDetail = !showDetail"
      >
        {{ showDetail ? t('companyBilling.summaryCard.hideDetail') : t('companyBilling.summaryCard.showDetail') }}
      </VBtn>
      <VSpacer />
      <VBtn
        variant="text"
        size="small"
        prepend-icon="tabler-history"
        :to="{ name: 'company-billing-tab', params: { tab: 'activity' } }"
        data-test="summary-activity"
      >
        {{ t('companyBilling.summaryCard.activity') }}
      </VBtn>
    </VCardActions>

    <VExpandTransition>
      <div
        v-show="showDetail && preview"
        id="billing-next-invoice-detail"
      >
        <BillingNextInvoice
          v-if="preview"
          :preview="preview"
          :next-billing-date="nextBillingDate"
          class="ma-4 mt-0"
          flat
        />
      </div>
    </VExpandTransition>
  </VCard>
</template>
