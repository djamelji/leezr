<script setup>
import { formatMoney } from '@/utils/money'
import TrustBadges from '@/core/components/TrustBadges.vue'
import { amountLabel } from '@/core/registration/registrationFlow'
import { $api } from '@/utils/api'
import { useCatalogText } from '@/composables/useCatalogText'

const props = defineProps({
  // Summary data
  selectedJobdomainLabel: { type: String, default: '—' },

  // ADR-950.2 : the convention chosen or proposed, recalled with its status (never shown as validated)
  conventionLabel: { type: String, default: null },
  conventionConfirmed: { type: Boolean, default: false },
  selectedPlanData: { type: Object, default: null },
  annualToggle: { type: Boolean, default: false },
  displayPrice: { type: String, default: '' },
  hasTrial: { type: Boolean, default: false },
  selectedAddons: { type: Array, default: () => [] },

  // owner's feedback — options asked for that the chosen plan does not offer : said before consent, never dropped silently
  unavailableAddons: { type: Array, default: () => [] },

  // MF-3A : the offer (to say which option a needed module comes with) and the trade (the commercial authority needs it)
  addons: { type: Array, default: () => [] },
  selectedJobdomainKey: { type: String, default: null },
  selectedAddonLabels: { type: Array, default: () => [] },
  addonsTotalPrice: { type: Number, default: 0 },
  form: { type: Object, required: true },
  legalStatusKey: { type: String, default: null },
  selectedLegalStatusLabel: { type: String, default: '—' },
  selectedMarketLabel: { type: String, default: '—' },
  selectedMarketKey: { type: String, default: null },
  filledDynamicFields: { type: Array, default: () => [] },

  // Pricing
  hasCost: { type: Boolean, default: false },
  planPrice: { type: Number, default: 0 },
  totalMonthlyPrice: { type: Number, default: 0 },
  immediatePaymentAmount: { type: Number, default: 0 },
  trialChargeImmediate: { type: Boolean, default: false },
  needsPayment: { type: Boolean, default: false },

  // State
  errorMessage: { type: String, default: '' },
  paymentPhase: { type: Boolean, default: false },
  cardError: { type: String, default: '' },
  paymentSuccess: { type: Boolean, default: false },
  isConfirmingPayment: { type: Boolean, default: false },
  isLoading: { type: Boolean, default: false },

  // Payment method
  selectedPaymentMethod: { type: String, default: 'card' },
  sepaName: { type: String, default: '' },
  sepaEmail: { type: String, default: '' },

  // R2.5 — the terms changed between the estimate and the submit (409 / quote_hash) : the new total is shown and nothing
  // is created until the person accepts it again
  quoteChanged: { type: Boolean, default: false },
  companyLine: { type: String, default: '' },
})

const reconsent = defineModel('reconsent', { type: Boolean, default: false })

const emit = defineEmits([
  'goToStep',
  'submit',
  'confirmPayment',
  'clearError',
  'clearCardError',
  'retryPayment',
  'switchPaymentMethod',
  'update:sepaName',
  'update:sepaEmail',
  'back',
])

const { t, locale } = useI18n()
const { moduleName } = useCatalogText() // the same catalogue names as the options step

// ─── Coupon code ─────────────────────────────────────────
// ADR-964.5 — the server estimate is for the chosen cycle : a yearly total reads « /an », never « /mois »
const estimatePeriod = computed(() => pricingEstimate.value && props.annualToggle ? t('common.perYear') : t('common.perMonth'))

const couponCode = ref('')
const couponLoading = ref(false)
const couponResult = ref(null)
const couponError = ref('')

const applyCoupon = async () => {
  if (!couponCode.value.trim()) return

  couponLoading.value = true
  couponError.value = ''
  couponResult.value = null

  try {
    const data = await $api('/public/validate-coupon', {
      method: 'POST',
      body: {
        code: couponCode.value.trim(),
        plan_key: props.selectedPlanData?.key || '',
        'billing_interval': props.annualToggle ? 'yearly' : 'monthly', // ADR-851 : cycle-restricted codes
        subtotal_cents: props.totalMonthlyPrice,
      },
    })

    if (data.valid) {
      couponResult.value = data
    }
    else {
      couponError.value = t(`register.couponError_${data.error}`) || t('register.couponInvalid')
    }
  }
  catch {
    couponError.value = t('register.couponInvalid')
  }
  finally {
    couponLoading.value = false
  }
}

const clearCoupon = () => {
  couponCode.value = ''
  couponResult.value = null
  couponError.value = ''
}

// ─── Server-side pricing estimate (ADR-324) ─────────────
const pricingEstimate = ref(null)
const pricingLoading = ref(false)
const estimateError = ref('')

// the signup carries the fingerprint of the terms shown (MF-3A) : the validation waits for them, never sent before
// (a click during the estimate used to leave without them and was refused with « confirmez le récapitulatif »)
const termsPending = computed(() => pricingLoading.value || (!!props.selectedPlanData?.key && !!props.selectedMarketKey && !pricingEstimate.value && !estimateError.value))

// MF-3A — what the subscription bills, module by module (the server's lines : options AND the paid modules they need)
const addonName = key => props.addons.find(a => a.key === key)?.name || key
const neededBy = key => props.addons.filter(a => props.selectedAddons.includes(a.key) && (a.requires || []).includes(key)).map(a => addonName(a.key))
const addonLines = computed(() => (pricingEstimate.value?.lines || []).filter(l => l.type === 'addon'))

// the modules the trade includes at no extra cost (public preview of the JobDomain and plan)
const includedModules = ref([])

watch(() => [props.selectedJobdomainKey, props.selectedPlanData?.key], async ([jd, plan]) => {
  includedModules.value = []
  if (!jd || !plan) return
  try {
    const data = await $api('/public/plans/preview', { params: { jobdomain: jd, plan } })

    includedModules.value = (data.modules || []).filter(m => m.source === 'jobdomain').map(m => moduleName(m.key, m.name))
  }
  catch { includedModules.value = [] }
}, { immediate: true })

const fetchEstimate = async () => {
  const planKey = props.selectedPlanData?.key
  const marketKey = props.selectedMarketKey
  if (!planKey || !marketKey) {
    pricingEstimate.value = null
    
    return
  }

  pricingLoading.value = true
  try {
    const data = await $api('/public/plans/estimate-registration', {
      method: 'POST',
      body: {
        plan_key: planKey,
        interval: props.annualToggle ? 'yearly' : 'monthly',
        market_key: marketKey,
        coupon_code: couponResult.value ? couponCode.value : undefined,
        addon_keys: props.selectedAddons.length > 0 ? props.selectedAddons : undefined,
        'jobdomain_key': props.selectedJobdomainKey || undefined,
      },
    })

    pricingEstimate.value = data
    estimateError.value = ''
  }
  catch (error) {
    pricingEstimate.value = null
    estimateError.value = error?.data?.message || '' // MF-3A : a refused option is said, never totalled
  }
  finally {
    pricingLoading.value = false
  }
}

watch(
  () => [props.selectedPlanData?.key, props.annualToggle, props.selectedMarketKey, props.selectedAddons, props.selectedJobdomainKey, couponResult.value],
  fetchEstimate,
  { immediate: true, deep: true },
)

// Re-fetch when coupon applied/cleared
watch(couponResult, fetchEstimate)

// ADR-325: Allowed payment methods from backend (replaces hardcoded hasTrial check)
const allowedPaymentMethods = computed(() => pricingEstimate.value?.allowed_payment_methods ?? ['card'])
const showSepaOption = computed(() => allowedPaymentMethods.value.includes('sepa_debit'))

// Stripe element mount points — exposed to parent
const cardElementRef = ref(null)
const ibanElementRef = ref(null)

// R2.5 — every amount shown is the server's, in the server's currency (never a local sum, never « free » by default)
const money = cents => amountLabel({ amount_cents: cents, currency: pricingEstimate.value?.currency }, locale.value)
const planLine = computed(() => (pricingEstimate.value?.lines || []).find(l => l.type === 'plan') || null)
const promoOpen = ref(false)
const perLabel = computed(() => props.annualToggle ? t('register.r25.summary.perYear') : t('register.r25.summary.perMonth'))
const submitDisabled = computed(() => termsPending.value || (props.quoteChanged && !reconsent.value))

defineExpose({
  cardElementRef,
  ibanElementRef,
  couponCode: computed(() => couponResult.value ? couponCode.value : null),
  quoteHash: computed(() => pricingEstimate.value?.quote_hash ?? null), // MF-3A : the terms accepted
  refreshEstimate: fetchEstimate,
  total: computed(() => pricingEstimate.value?.total ?? null),
})
</script>

<template>
  <h1 class="lzr-step-title">
    {{ t('register.r25.summary.title') }}
  </h1>
  <p class="lzr-step-lead">
    {{ t('register.r25.summary.lead') }}
  </p>

  <VAlert
    v-if="errorMessage && !quoteChanged"
    type="error"
    variant="tonal"
    class="mb-6"
    closable
    @click:close="emit('clearError')"
  >
    {{ errorMessage }}
  </VAlert>

  <!-- the terms : every amount from the server estimate (MF-3A), in its currency -->
  <section
    class="lzr-panel lzr-bill"
    data-test="r25-summary"
    :aria-busy="pricingLoading ? 'true' : 'false'"
  >
    <div class="lzr-bill__line">
      <span>{{ t('register.r25.summary.planLine', { plan: selectedPlanData?.name || '—', interval: annualToggle ? t('register.r25.summary.yearly') : t('register.r25.summary.monthly') }) }}</span>
      <span class="is-num"><bdi v-if="planLine">{{ money(planLine.amount) }}</bdi><bdi v-else-if="pricingEstimate && !(selectedPlanData?.price_monthly || selectedPlanData?.price_yearly)">{{ money(0) }}</bdi><span
        v-else
        class="lzr-skel is-amount"
      /></span>
    </div>

    <div
      v-if="!addonLines.length"
      class="lzr-bill__line"
    >
      <span>{{ t('register.r25.summary.options') }}</span>
      <span class="lzr-bill__strong">{{ t('register.r25.summary.none') }}</span>
    </div>
    <div
      v-for="line in addonLines"
      :key="line.moduleKey"
      class="lzr-bill__line"
      :data-test="`register-summary-line-${line.moduleKey}`"
    >
      <span>
        {{ line.description }}
        <small
          v-if="neededBy(line.moduleKey).length || line.metadata?.required"
          class="lzr-bill__note"
        >{{ t('register.neededFor', { modules: neededBy(line.moduleKey).join(', ') }) }}</small>
      </span>
      <span class="is-num"><bdi>{{ money(line.amount) }}</bdi></span>
    </div>
    <div
      v-if="includedModules.length"
      class="lzr-bill__line is-muted"
      data-test="register-summary-included"
    >
      <span>{{ t('register.includedWithTrade', { modules: includedModules.join(', ') }) }}</span>
      <span>{{ t('register.included') }}</span>
    </div>
    <p
      v-for="(terms, key) in (pricingEstimate?.seat_terms || {})"
      :key="`seat-${key}`"
      class="lzr-bill__note"
      :data-test="`register-summary-seat-terms-${key}`"
    >
      {{ t('register.seatTerms', { module: addonName(key), n: terms.included, price: formatMoney(terms.unit_cents, { currency: pricingEstimate?.currency }) }) }}
    </p>
    <p
      v-if="unavailableAddons.length"
      class="lzr-bill__note"
      data-test="register-summary-unavailable"
    >
      {{ t('register.summaryUnavailable', { plan: selectedPlanData?.name || '', list: unavailableAddons.map(a => a.name).join(', ') }) }}
    </p>
    <div
      v-if="pricingEstimate?.coupon"
      class="lzr-bill__line"
    >
      <span>{{ couponResult?.coupon_name || pricingEstimate.coupon.code }}</span>
      <span class="is-num">−<bdi>{{ money(pricingEstimate.coupon.discount) }}</bdi></span>
    </div>

    <div class="lzr-bill__line">
      <span>{{ t('register.r25.summary.subtotal', { per: perLabel }) }}</span>
      <span class="is-num"><bdi v-if="pricingEstimate">{{ money(pricingEstimate.subtotal) }}</bdi><span
        v-else
        class="lzr-skel is-amount"
      /></span>
    </div>
    <div
      v-if="pricingEstimate && pricingEstimate.tax_rate_bps > 0"
      class="lzr-bill__line"
    >
      <span>{{ t('register.r25.summary.tax', { rate: (pricingEstimate.tax_rate_bps / 100).toLocaleString(locale) }) }}</span>
      <span class="is-num"><bdi>{{ money(pricingEstimate.tax_amount) }}</bdi></span>
    </div>
    <p
      v-if="pricingEstimate?.tax_exemption_reason"
      class="lzr-bill__note"
    >
      {{ t('billing.tax_exemption.' + pricingEstimate.tax_exemption_reason) }}
    </p>
    <div
      class="lzr-bill__line is-total"
      data-test="r25-summary-total"
      :data-amount-cents="pricingEstimate ? pricingEstimate.total : ''"
    >
      <span>{{ t('register.r25.summary.total', { per: perLabel }) }}</span>
      <span class="is-num"><bdi
        v-if="pricingEstimate"
        data-test="register-summary-total"
      >{{ money(pricingEstimate.total) }}</bdi><span
        v-else
        class="lzr-skel is-amount"
      /></span>
    </div>

    <p
      v-if="estimateError"
      class="lzr-bill__note is-error"
      role="alert"
      data-test="register-estimate-error"
    >
      {{ estimateError }}
    </p>
    <p
      v-if="hasTrial && !trialChargeImmediate"
      class="lzr-bill__trial"
    >
      <VIcon
        icon="tabler-calendar-check"
        size="16"
      />
      <span>{{ t('register.r25.summary.trial', { days: selectedPlanData?.trial_days }) }}</span>
    </p>
    <p
      v-if="hasTrial && !trialChargeImmediate && addonsTotalPrice > 0"
      class="lzr-bill__note"
    >
      {{ t('register.addonsAfterTrial', { days: selectedPlanData?.trial_days }) }}
    </p>
  </section>

  <!-- R2.5 — the terms changed since they were shown : the new total, and nothing is created until accepted again -->
  <section
    v-if="quoteChanged"
    class="lzr-panel lzr-changed"
    role="alert"
    data-test="r25-quote-changed"
  >
    <p class="lzr-changed__title">
      {{ t('register.r25.summary.changedTitle') }}
    </p>
    <p class="lzr-changed__text">
      {{ pricingEstimate ? t('register.r25.summary.changedText', { total: money(pricingEstimate.total), per: perLabel }) : t('register.r25.summary.changedPending') }}
    </p>
    <VCheckbox
      v-model="reconsent"
      :disabled="!pricingEstimate || pricingLoading"
      hide-details
      density="compact"
      :label="t('register.r25.summary.changedAccept')"
      data-test="r25-quote-reconsent"
    />
  </section>

  <!-- what will be created (the rail keeps the rest) -->
  <dl class="lzr-recap">
    <div>
      <dt>{{ t('register.sectionCompany') }}</dt>
      <dd>{{ companyLine || form.company_name || '—' }}</dd>
      <button
        type="button"
        class="lzr-link"
        @click="emit('goToStep', 'company')"
      >
        {{ t('register.edit') }}
      </button>
    </div>
    <div data-test="register-summary-convention">
      <dt>{{ t('register.intelligent.conventionStep') }}</dt>
      <dd>{{ conventionLabel ? `${conventionLabel} — ${t(conventionConfirmed ? 'register.intelligent.summaryConventionConfirmed' : 'register.intelligent.summaryConventionProposed')}` : t('register.intelligent.summaryConventionNone') }}</dd>
    </div>
    <div>
      <dt>{{ t('register.sectionAccount') }}</dt>
      <dd>{{ [[form.first_name, form.last_name].filter(Boolean).join(' '), form.email].filter(Boolean).join(' — ') || '—' }}</dd>
      <button
        type="button"
        class="lzr-link"
        @click="emit('goToStep', 'account')"
      >
        {{ t('register.edit') }}
      </button>
    </div>
  </dl>

  <!-- Payment phase: Stripe Card/SEPA Element (ADR-302) -->
  <template v-if="paymentPhase">
    <VDivider class="my-4" />
    <h5 class="text-h5 mb-2">
      <VIcon
        icon="tabler-credit-card"
        class="me-1"
      />
      {{ t('register.paymentTitle') }}
    </h5>
    <p class="text-body-2 text-medium-emphasis mb-4">
      {{ hasTrial ? t('register.paymentDescriptionTrial') : t('register.paymentDescription') }}
    </p>

    <VAlert
      v-if="cardError"
      type="error"
      class="mb-4"
      closable
      @click:close="emit('clearCardError')"
    >
      {{ cardError }}
      <template #append>
        <VBtn
          variant="text"
          size="small"
          @click="emit('retryPayment')"
        >
          {{ t('register.retryPayment') }}
        </VBtn>
      </template>
    </VAlert>

    <VAlert
      v-if="paymentSuccess"
      type="success"
      class="mb-4"
    >
      {{ t('register.paymentSuccess') }}
    </VAlert>

    <!-- Payment method selector — ADR-325: driven by backend allowed_payment_methods -->
    <VRadioGroup
      v-if="showSepaOption"
      :model-value="selectedPaymentMethod"
      inline
      class="mb-4"
    >
      <VRadio
        value="card"
        @click="emit('switchPaymentMethod', 'card')"
      >
        <template #label>
          <VIcon
            icon="tabler-credit-card"
            class="me-1"
          />
          {{ t('register.paymentCard') }}
        </template>
      </VRadio>
      <VRadio
        value="sepa_debit"
        @click="emit('switchPaymentMethod', 'sepa_debit')"
      >
        <template #label>
          <VIcon
            icon="tabler-building-bank"
            class="me-1"
          />
          {{ t('register.paymentSepa') }}
        </template>
      </VRadio>
    </VRadioGroup>

    <!-- Card element -->
    <div
      v-show="selectedPaymentMethod === 'card'"
      ref="cardElementRef"
      class="stripe-card-element pa-4 rounded border mb-4"
    />

    <!-- SEPA element -->
    <template v-if="selectedPaymentMethod === 'sepa_debit'">
      <AppTextField
        :model-value="sepaName"
        :label="t('register.sepaHolderName')"
        class="mb-4"
        @update:model-value="emit('update:sepaName', $event)"
      />
      <AppTextField
        :model-value="sepaEmail"
        :label="t('register.sepaEmail')"
        type="email"
        class="mb-4"
        @update:model-value="emit('update:sepaEmail', $event)"
      />
      <div
        ref="ibanElementRef"
        class="stripe-card-element pa-4 rounded border mb-4"
      />
      <p class="text-caption text-medium-emphasis mb-4">
        {{ t('register.sepaMandate') }}
      </p>
    </template>

    <VBtn
      block
      size="x-large"
      color="primary"
      :loading="isConfirmingPayment"
      :disabled="paymentSuccess"
      @click="emit('confirmPayment')"
    >
      <VIcon
        icon="tabler-lock"
        start
      />
      {{ immediatePaymentAmount > 0
        ? t(annualToggle ? 'register.confirmPaymentYearly' : 'register.confirmPayment', { amount: formatMoney(immediatePaymentAmount) })
        : t('register.savePaymentMethod')
      }}
    </VBtn>

    <TrustBadges
      variant="horizontal"
      :show="['secure']"
      class="justify-center mt-3"
    />
  </template>


  <!-- Pre-payment : the promo code, the true reassurances (Q6), one main action -->
  <template v-else>
    <div class="lzr-promo">
      <button
        v-if="!promoOpen && !couponResult"
        type="button"
        class="lzr-promo__toggle"
        :aria-expanded="promoOpen ? 'true' : 'false'"
        @click="promoOpen = true"
      >
        <VIcon
          icon="tabler-ticket"
          size="18"
        />
        <span>{{ t('register.r25.summary.promo') }}</span>
      </button>
      <div
        v-else-if="!couponResult"
        class="lzr-promo__field"
      >
        <AppTextField
          v-model="couponCode"
          :label="t('register.couponCode')"
          :error-messages="couponError ? [couponError] : []"
          @keyup.enter="applyCoupon"
        />
        <VBtn
          variant="outlined"
          color="secondary"
          :loading="couponLoading"
          :disabled="!couponCode.trim()"
          @click="applyCoupon"
        >
          {{ t('register.applyCoupon') }}
        </VBtn>
      </div>
      <p
        v-else
        class="lzr-promo__applied"
      >
        <VIcon
          icon="tabler-ticket"
          size="18"
        />
        <span>{{ couponResult.coupon_name }}</span>
        <button
          type="button"
          class="lzr-link"
          @click="clearCoupon"
        >
          {{ t('register.r25.summary.removePromo') }}
        </button>
      </p>
    </div>

    <!-- Q6 : only what the code makes true — card data handled by Stripe ; a trial only when the plan has one -->
    <TrustBadges
      v-if="needsPayment"
      variant="horizontal"
      :show="hasTrial ? ['secure', 'trial'] : ['secure']"
      class="lzr-badges"
    />
    <!-- R1 slot : consent to the terms of use (absent until R1 ships its versioned terms — Q1) -->
    <slot name="consent" />

    <div class="lzr-actions">
      <VBtn
        size="large"
        :loading="isLoading || termsPending"
        :disabled="submitDisabled"
        data-test="r25-submit"
        @click="emit('submit')"
      >
        {{ hasTrial
          ? t('register.startFreeTrial')
          : needsPayment
            ? t('register.proceedToPayment')
            : t('register.createAccountBtn')
        }}
      </VBtn>
      <VBtn
        size="large"
        variant="outlined"
        color="secondary"
        @click="emit('back')"
      >
        {{ t('register.r25.back') }}
      </VBtn>
    </div>
  </template>
</template>
