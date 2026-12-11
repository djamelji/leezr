<script setup>
import { loadStripe } from '@stripe/stripe-js'
import { $api } from '@/utils/api'
import { formatMoney } from '@/utils/money'

/**
 * Billing Lot 6b — immediate card settlement of a new spend (docs/bmad/billing-lot6/02-6b-conception.md) : a paid module
 * activation (step 1) or the first period of a subscription awaiting its payment (step 2) — ONE dialog for both.
 * Accept the quote shown (its hash, POST acceptPath) → the server creates the spend intent + PaymentIntent → the card is
 * confirmed with Stripe (3-D Secure handled by Stripe) → the server re-reads the payment and executes. Nothing is
 * activated by this dialog itself : the state shown is always the server's (intent status).
 * Texts : `${i18nPrefix}.*` (title, amount, cardLabel, notice, pay, paying, activating, done, paidPending, processing,
 * genericError) with {subject} ; data-test attributes prefixed by testPrefix.
 * Modern Web Guidance : descriptive call to action, one polite live region for progress and errors, no double submit.
 * UI : Vuexy VDialog / VCard / VAlert / VBtn, same structure as the quote dialog ; Stripe card element styled like
 * pages/company/billing/pay.vue.
 */

const props = defineProps({
  isDialogVisible: { type: Boolean, required: true },
  acceptPath: { type: String, required: true },
  acceptBody: { type: Object, default: () => ({}) }, // extra fields of the acceptance (e.g. the plan change target)
  subject: { type: String, default: '' },
  i18nPrefix: { type: String, default: 'companyModules.settle' },
  testPrefix: { type: String, default: 'module-settle' },
  quoteHash: { type: String, default: null },
  amountTtc: { type: Number, default: 0 },
  walletAmount: { type: Number, default: 0 }, // ADR-964.2 — the part the wallet pays (shown before acceptance)
  currency: { type: String, default: 'EUR' },
})

const emit = defineEmits(['update:isDialogVisible', 'settled'])

const { t } = useI18n()
const tx = (key, params) => t(`${props.i18nPrefix}.${key}`, params)

const step = ref('loading') // loading | card | paying | waiting | done | error
const statusMessage = ref('')
const errorMessage = ref('')
const intent = ref(null)
const cardMount = ref(null)

let stripe = null
let card = null
let clientSecret = null

const elementStyle = {
  base: {
    color: '#2F2B3D',
    fontFamily: '"Public Sans", sans-serif',
    fontSize: '15px',
    lineHeight: '24px',
    '::placeholder': { color: '#808390' },
  },
  invalid: { color: '#FF4C51' },
}

const amountLabel = computed(() => formatMoney(intent.value?.amount_ttc ?? props.amountTtc, { currency: intent.value?.currency ?? props.currency }))

// ADR-964.2 — mixed settlement : the wallet part (reserved at acceptance) and the card part, fixed by the accepted intent
const money = cents => formatMoney(cents, { currency: intent.value?.currency ?? props.currency })
const walletPart = computed(() => intent.value?.wallet_amount ?? props.walletAmount ?? 0)
const cardPart = computed(() => intent.value?.card_amount ?? Math.max(0, props.amountTtc - walletPart.value))
const payLabel = computed(() => walletPart.value > 0 ? money(cardPart.value) : amountLabel.value)

const close = () => {
  if (step.value === 'paying') return // never close while the card is being confirmed
  card?.destroy()
  card = null

  // ADR-964.2 — closed before paying : the spend is abandoned (the server cancels it only if no money can be moving and
  // gives the reserved balance back) ; best effort, the quote expiry stays the safety net
  if (intent.value?.id && ['card', 'error'].includes(step.value))
    $api(`/billing/spend-intents/${intent.value.id}/abandon`, { method: 'POST' }).catch(() => {})
  emit('update:isDialogVisible', false)
}

const fail = message => {
  errorMessage.value = message || tx('genericError')
  step.value = intent.value ? 'card' : 'error'
}

const start = async () => {
  step.value = 'loading'
  errorMessage.value = ''
  statusMessage.value = ''
  try {
    // eslint-disable-next-line camelcase -- API field
    const res = await $api(props.acceptPath, { method: 'POST', body: { ...props.acceptBody, quote_hash: props.quoteHash } })

    intent.value = res.intent
    clientSecret = res.client_secret
    stripe = await loadStripe(res.publishable_key)
    step.value = 'card'
    await nextTick()
    card = stripe.elements().create('card', { style: elementStyle, hidePostalCode: true })
    card.mount(cardMount.value)
  }
  catch (error) {
    errorMessage.value = error?.data?.message || tx('genericError')
    step.value = 'error'
  }
}

const readState = async () => {
  const res = await $api(`/billing/spend-intents/${intent.value.id}/confirm`, { method: 'POST' })

  intent.value = res.intent

  return res.intent.status
}

const pay = async () => {
  if (!stripe || !card || step.value === 'paying') return
  step.value = 'paying'
  errorMessage.value = ''
  statusMessage.value = tx('paying')

  // eslint-disable-next-line camelcase -- Stripe field
  const { error } = await stripe.confirmCardPayment(clientSecret, { payment_method: { card } })
  if (error) {
    // refused or authentication failed : nothing activated, the same quote can be paid again until it expires
    await readState().catch(() => {})

    return fail(error.message)
  }

  step.value = 'waiting'
  statusMessage.value = tx('activating')
  for (let attempt = 0; attempt < 10; attempt++) {
    let status
    try {
      status = await readState()
    }
    catch {
      status = null
    }
    if (status === 'fulfilled') {
      step.value = 'done'
      statusMessage.value = tx('done', { module: props.subject, subject: props.subject })
      emit('settled', intent.value)

      return
    }
    if (status === 'paid' && intent.value?.failure_reason) {
      // paid, activation pending (anomaly or retry) : the payment is kept, never charged again
      step.value = 'done'
      statusMessage.value = tx('paidPending')
      emit('settled', intent.value)

      return
    }
    await new Promise(resolve => setTimeout(resolve, 1500))
  }

  // still processing (e.g. a debit in flight) : the server finishes it (webhook / task)
  step.value = 'done'
  statusMessage.value = tx('processing')
  emit('settled', intent.value)
}

watch(() => props.isDialogVisible, visible => {
  if (visible) start()
}, { immediate: true })

onBeforeUnmount(() => card?.destroy())
</script>

<template>
  <VDialog
    :model-value="isDialogVisible"
    max-width="480"
    persistent
    @update:model-value="close"
  >
    <VCard :data-test="`${testPrefix}-dialog`">
      <VCardTitle class="d-flex align-center pt-5 px-6">
        <VIcon
          icon="tabler-credit-card"
          class="me-2"
        />
        {{ tx('title', { module: subject, subject }) }}
      </VCardTitle>

      <VCardText class="px-6">
        <VSkeletonLoader
          v-if="step === 'loading'"
          type="paragraph"
        />

        <template v-else>
          <div class="d-flex justify-space-between align-center mb-4">
            <span class="text-body-1">{{ tx('amount') }}</span>
            <span
              class="text-h6"
              :data-test="`${testPrefix}-amount`"
            >{{ amountLabel }}</span>
          </div>

          <VList
            v-if="walletPart > 0"
            density="compact"
            class="mb-4 pa-0"
            :data-test="`${testPrefix}-split`"
          >
            <VListItem class="px-0">
              <VListItemTitle class="text-body-2">
                {{ t('settleSplit.walletPart') }}
              </VListItemTitle>
              <template #append>
                <span
                  class="text-body-1 text-success"
                  :data-test="`${testPrefix}-wallet`"
                >− {{ money(walletPart) }}</span>
              </template>
            </VListItem>
            <VListItem class="px-0">
              <VListItemTitle class="text-body-2 font-weight-medium">
                {{ t('settleSplit.cardPart') }}
              </VListItemTitle>
              <template #append>
                <span
                  class="text-h6"
                  :data-test="`${testPrefix}-card-amount`"
                >{{ money(cardPart) }}</span>
              </template>
            </VListItem>
            <VListItemSubtitle class="text-caption text-wrap">
              {{ t('settleSplit.reserved') }}
            </VListItemSubtitle>
          </VList>

          <div
            v-show="step === 'card' || step === 'paying'"
            class="mb-2"
          >
            <div
              :id="`${testPrefix}-card-label`"
              class="text-body-2 mb-1"
            >
              {{ tx('cardLabel') }}
            </div>
            <div
              ref="cardMount"
              class="stripe-element-container"
              role="group"
              :aria-labelledby="`${testPrefix}-card-label`"
            />
            <div class="text-caption text-medium-emphasis mt-2">
              {{ tx('notice') }}
            </div>
          </div>

          <!-- one live region : progress and outcome announced politely, errors assertively -->
          <div aria-live="polite">
            <VAlert
              v-if="statusMessage && !errorMessage"
              :type="step === 'done' ? 'success' : 'info'"
              variant="tonal"
              density="compact"
              class="mt-3"
              :data-test="`${testPrefix}-status`"
            >
              {{ statusMessage }}
            </VAlert>
          </div>
          <VAlert
            v-if="errorMessage"
            type="error"
            variant="tonal"
            density="compact"
            class="mt-3"
            role="alert"
            :data-test="`${testPrefix}-error`"
          >
            {{ errorMessage }}
          </VAlert>
        </template>
      </VCardText>

      <VCardActions class="px-6 pb-5">
        <VSpacer />
        <VBtn
          color="secondary"
          variant="tonal"
          :disabled="step === 'paying'"
          @click="close"
        >
          {{ step === 'done' ? t('common.close') : t('common.cancel') }}
        </VBtn>
        <VBtn
          v-if="step === 'card' || step === 'paying'"
          color="primary"
          variant="elevated"
          :data-test="`${testPrefix}-pay`"
          :loading="step === 'paying'"
          :disabled="step === 'paying'"
          @click="pay"
        >
          {{ tx('pay', { amount: payLabel }) }}
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>
</template>

<style scoped>
.stripe-element-container {
  padding: 12px 14px;
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  border-radius: 6px;
  min-block-size: 44px;
}
</style>
