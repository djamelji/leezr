<script setup>
/**
 * Mission 2 — scenes 04 « Nouvelle entreprise » and 05 « Paiement confirmé », reproduced from the owner's mock-up
 * (reference-maquette, render(3) / render(4)) : an orb (✦ / ✓) popping in, the muted green eyebrow, the monumental
 * headline (« +1 CLIENT » ; the amount in green, rising from 0 over 1.1 s), and in small green the real total.
 * Confetti only for a new client, as in the mock-up (45 pieces, its four colours, its fall) — no card.
 * Only real data : the fact's own amount (summed per currency for a grouped burst, never across currencies) and the
 * real total this screen is granted. The company's name and plan are NOT shown here (a separate, opt-in capability).
 * Animations off (setting, night) or prefers-reduced-motion : the same scene, still, no confetti.
 */
const props = defineProps({
  scene: { type: Object, required: true }, // { type, count, amount: { cents, currency } | null }
  total: { type: String, default: '' }, // a real total, already formatted, or ''
  animate: { type: Boolean, default: true },
})

// container query units (Chrome 105, Safari 16) : a Smart TV's embedded browser may not know them — a fallback then
const CQ = typeof CSS !== 'undefined' && CSS.supports?.('width', '1cqi')

const { t, te, locale } = useI18n()

const payment = computed(() => Boolean(props.scene.amount))
const client = computed(() => props.scene.type === 'company.created')
const orb = computed(() => client.value ? '✦' : '✓')

// the payment's amount rises from 0 to its real value (the mock-up's count(), 1.1 s, cubic ease-out)
const rise = ref(1)
let frame = null

onMounted(() => {
  if (!payment.value || !props.animate || window.matchMedia?.('(prefers-reduced-motion: reduce)').matches)
    return
  const t0 = performance.now()

  const step = now => {
    const p = Math.min(1, (now - t0) / 1100)

    rise.value = p >= 1 ? 1 : 1 - (1 - p) ** 3
    frame = p < 1 ? requestAnimationFrame(step) : null
  }

  rise.value = 0
  frame = requestAnimationFrame(step)
})
onBeforeUnmount(() => { if (frame !== null) cancelAnimationFrame(frame) })

const headline = computed(() => {
  const { type, count, amount } = props.scene
  if (amount)
    return new Intl.NumberFormat(locale.value, { style: 'currency', currency: amount.currency, minimumFractionDigits: amount.cents % 100 === 0 ? 0 : 2 }).format((rise.value < 1 ? Math.round((amount.cents * rise.value) / 100) * 100 : amount.cents) / 100)
  const key = `liveCockpit.celebrate.headline.${type}`

  return te(key) ? t(key, { n: count }, count) : ''
})

const eyebrow = computed(() => t(`liveCockpit.celebrate.eyebrow.${props.scene.type}`, t('liveCockpit.command.facts.other')))

// the line under the headline (the mock-up's « Nova Services · Plan Business » / « Abonnement Business · Mensuel ») :
// only what the server added for THIS screen (opt-in capabilities, a single fact) ; a grouped burst says its count
const caption = computed(() => {
  const d = props.scene.details
  if (payment.value && props.scene.count > 1)
    return t('liveCockpit.celebrate.payments', { n: props.scene.count })
  if (!d)
    return ''
  const period = d.interval ? t(`liveCockpit.celebrate.interval.${d.interval}`) : ''
  if (client.value)
    return [d.company, d.plan ? t('liveCockpit.celebrate.plan', { plan: d.plan }) : ''].filter(Boolean).join(' · ')

  return [d.company, d.plan ? t('liveCockpit.celebrate.subscriptionPlan', { plan: d.plan }) : '', period].filter(Boolean).join(' · ')
})

// the mock-up's confetti() : 45 pieces, random left and delay (< 0.7 s), its four colours in turn
const COLORS = ['#50e6af', '#ad96ff', '#ffcc70', '#f3f5ff']
const pieces = Array.from({ length: 45 }, (_, i) => ({ left: `${Math.random() * 100}%`, background: COLORS[i % 4], animationDelay: `${Math.random() * 0.7}s` }))
</script>

<template>
  <div
    class="scene event"
    role="status"
    aria-live="assertive"
    data-test="cockpit-celebration"
    :data-type="scene.type"
    :data-count="scene.count"
  >
    <template v-if="client && animate">
      <span
        v-for="(p, i) in pieces"
        :key="i"
        class="confetti"
        aria-hidden="true"
        :style="p"
      />
    </template>
    <div
      class="orb"
      aria-hidden="true"
    >
      {{ orb }}
    </div>
    <div
      class="muted green"
      :style="{ marginTop: 'calc(17 * var(--u))', letterSpacing: 'calc(3 * var(--u))' }"
    >
      {{ eyebrow }}
    </div>
    <div
      v-if="headline"
      class="hero"
      :class="{ green: payment }"
      :style="payment ? undefined : { fontSize: CQ ? 'min(calc(58 * var(--u)), 16cqi)' : 'min(calc(58 * var(--u)), calc(var(--cc-w, 100vw) * 0.12))', letterSpacing: 'calc(-2 * var(--u))' }"
      data-test="cockpit-celebration-headline"
    >
      {{ headline }}
    </div>
    <div
      v-if="caption"
      :style="{ color: client ? '#b4bdd3' : '#a2adc4', fontSize: 'calc(16 * var(--u))' }"
      data-test="cockpit-celebration-details"
    >
      {{ caption }}
    </div>
    <div
      v-if="total"
      class="small"
      :class="{ green: client }"
      style="margin-top: calc(12 * var(--u));"
      data-test="cockpit-celebration-total"
    >
      {{ total }}
    </div>
  </div>
</template>
