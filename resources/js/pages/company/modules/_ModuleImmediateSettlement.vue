<script setup>
import { loadStripe } from '@stripe/stripe-js'
import { $api } from '@/utils/api'
import { formatMoney } from '@/utils/money'

/**
 * Billing Lot 6b — immediate card settlement of a paid activation (docs/bmad/billing-lot6/02-6b-conception.md).
 * Accept the quote shown (its hash) → the server creates the spend intent + PaymentIntent → the card is confirmed with
 * Stripe (3-D Secure handled by Stripe) → the server re-reads the payment and activates. The module is never
 * activated by this dialog itself : the state shown is always the server's (intent status).
 * Modern Web Guidance : descriptive call to action, one polite live region for progress and errors, no double submit.
 * UI : Vuexy VDialog / VCard / VAlert / VBtn, same structure as the quote dialog ; Stripe card element styled like
 * pages/company/billing/pay.vue.
 */

const props = defineProps({
  isDialogVisible: { type: Boolean, required: true },
  moduleKey: { type: String, default: null },
  moduleName: { type: String, default: '' },
  quoteHash: { type: String, default: null },
  amountTtc: { type: Number, default: 0 },
  currency: { type: String, default: 'EUR' },
})

const emit = defineEmits(['update:isDialogVisible', 'settled'])

const { t } = useI18n()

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

const close = () => {
  if (step.value === 'paying') return // never close while the card is being confirmed
  card?.destroy()
  card = null
  emit('update:isDialogVisible', false)
}

const fail = message => {
  errorMessage.value = message || t('companyModules.settle.genericError')
  step.value = intent.value ? 'card' : 'error'
}

const start = async () => {
  step.value = 'loading'
  errorMessage.value = ''
  statusMessage.value = ''
  try {
    // eslint-disable-next-line camelcase -- API field
    const res = await $api(`/modules/${props.moduleKey}/settle`, { method: 'POST', body: { quote_hash: props.quoteHash } })

    intent.value = res.intent
    clientSecret = res.client_secret
    stripe = await loadStripe(res.publishable_key)
    step.value = 'card'
    await nextTick()
    card = stripe.elements().create('card', { style: elementStyle, hidePostalCode: true })
    card.mount(cardMount.value)
  }
  catch (error) {
    errorMessage.value = error?.data?.message || t('companyModules.settle.genericError')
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
  statusMessage.value = t('companyModules.settle.paying')

  // eslint-disable-next-line camelcase -- Stripe field
  const { error } = await stripe.confirmCardPayment(clientSecret, { payment_method: { card } })
  if (error) {
    // refused or authentication failed : nothing activated, the same quote can be paid again until it expires
    await readState().catch(() => {})

    return fail(error.message)
  }

  step.value = 'waiting'
  statusMessage.value = t('companyModules.settle.activating')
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
      statusMessage.value = t('companyModules.settle.done', { module: props.moduleName })
      emit('settled', intent.value)

      return
    }
    if (status === 'paid' && intent.value?.failure_reason) {
      // paid, activation pending (anomaly or retry) : the payment is kept, never charged again
      step.value = 'done'
      statusMessage.value = t('companyModules.settle.paidPending')
      emit('settled', intent.value)

      return
    }
    await new Promise(resolve => setTimeout(resolve, 1500))
  }

  // still processing (e.g. a debit in flight) : the server finishes it (webhook / task)
  step.value = 'done'
  statusMessage.value = t('companyModules.settle.processing')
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
    <VCard data-test="module-settle-dialog">
      <VCardTitle class="d-flex align-center pt-5 px-6">
        <VIcon
          icon="tabler-credit-card"
          class="me-2"
        />
        {{ t('companyModules.settle.title', { module: moduleName }) }}
      </VCardTitle>

      <VCardText class="px-6">
        <VSkeletonLoader
          v-if="step === 'loading'"
          type="paragraph"
        />

        <template v-else>
          <div class="d-flex justify-space-between align-center mb-4">
            <span class="text-body-1">{{ t('companyModules.settle.amount') }}</span>
            <span
              class="text-h6"
              data-test="module-settle-amount"
            >{{ amountLabel }}</span>
          </div>

          <div
            v-show="step === 'card' || step === 'paying'"
            class="mb-2"
          >
            <div
              id="module-settle-card-label"
              class="text-body-2 mb-1"
            >
              {{ t('companyModules.settle.cardLabel') }}
            </div>
            <div
              ref="cardMount"
              class="stripe-element-container"
              role="group"
              aria-labelledby="module-settle-card-label"
            />
            <div class="text-caption text-medium-emphasis mt-2">
              {{ t('companyModules.settle.notice') }}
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
              data-test="module-settle-status"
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
            data-test="module-settle-error"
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
          data-test="module-settle-pay"
          :loading="step === 'paying'"
          :disabled="step === 'paying'"
          @click="pay"
        >
          {{ t('companyModules.settle.pay', { amount: amountLabel }) }}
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
