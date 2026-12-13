<script setup>
/**
 * Mission 2 — immersive Command Center : a celebration staged full screen (a new company, a payment collected, a trial
 * converted, a new subscription). Only real data : the fact's own amount (summed per currency when a burst was grouped,
 * never across currencies) and, when the screen is granted it, the matching real total (companies on Leezr, collected
 * this month). No company name, no person : a wall screen may be seen by anyone in the room.
 * Motion : a medallion that lights up, confetti falling (CSS transforms and opacity only), the headline rising. With
 * animations off (setting, night) or prefers-reduced-motion : the same scene, still — never a flash (WCAG 2.3.1).
 */
const props = defineProps({
  scene: { type: Object, required: true }, // { type, count, amount: { cents, currency } | null }
  total: { type: String, default: '' }, // a real total, already formatted, or ''
  animate: { type: Boolean, default: true },
})

const { t, locale } = useI18n()

const KIND = {
  'company.created': { icon: 'tabler-sparkles', tone: 'green' },
  'payment.succeeded': { icon: 'tabler-coin-euro', tone: 'green' },
  'trial.converted': { icon: 'tabler-rocket', tone: 'violet' },
  'subscription.activated': { icon: 'tabler-rosette-discount-check', tone: 'green' },
}

const kind = computed(() => KIND[props.scene.type] || { icon: 'tabler-confetti', tone: 'violet' })

const headline = computed(() => {
  const { type, count, amount } = props.scene
  if (amount)
    return `+${new Intl.NumberFormat(locale.value, { style: 'currency', currency: amount.currency }).format(amount.cents / 100)}`
  if (type === 'company.created')
    return t('liveCockpit.celebrate.companies', { n: count }, count)

  return count > 1 ? `×${count}` : ''
})

const eyebrow = computed(() => t(`liveCockpit.celebrate.eyebrow.${props.scene.type}`, t('liveCockpit.command.facts.other')))

const caption = computed(() => {
  if (props.scene.amount && props.scene.count > 1)
    return t('liveCockpit.celebrate.payments', { n: props.scene.count })

  return ''
})

// confetti : a fixed set of pieces with deterministic variety (no layout work, transforms only)
const PIECES = Array.from({ length: 44 }, (_, i) => ({
  x: (i * 37) % 100,
  delay: ((i * 53) % 100) / 60,
  dur: 2.6 + ((i * 29) % 100) / 70,
  rot: (i * 47) % 360,
  hue: i % 4,
  w: 6 + (i % 3) * 3,
}))
</script>

<template>
  <div
    class="cc-party"
    :class="[`cc-party--${kind.tone}`, { 'cc-party--animate': animate }]"
    role="status"
    aria-live="assertive"
    data-test="cockpit-celebration"
    :data-type="scene.type"
    :data-count="scene.count"
  >
    <div
      v-if="animate"
      class="cc-confetti"
      aria-hidden="true"
    >
      <i
        v-for="(p, i) in PIECES"
        :key="i"
        :class="`h${p.hue}`"
        :style="{ '--x': `${p.x}%`, '--d': `${p.delay}s`, '--t': `${p.dur}s`, '--r': `${p.rot}deg`, '--w': `${p.w}px` }"
      />
    </div>

    <div
      class="cc-medal"
      aria-hidden="true"
    >
      <VIcon
        :icon="kind.icon"
        size="56"
      />
    </div>
    <span class="cc-party-eyebrow">{{ eyebrow }}</span>
    <span
      v-if="headline"
      class="cc-party-headline"
      data-test="cockpit-celebration-headline"
    >{{ headline }}</span>
    <span
      v-if="caption"
      class="cc-party-caption"
    >{{ caption }}</span>
    <span
      v-if="total"
      class="cc-party-total"
      data-test="cockpit-celebration-total"
    >{{ total }}</span>
  </div>
</template>

<style scoped>
.cc-party {
  --tone: 167 139 250;

  position: absolute;
  z-index: 2;
  display: flex;
  overflow: hidden;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  background:
    radial-gradient(ellipse 60% 55% at 50% 45%, rgb(var(--tone) / 18%), transparent 70%),
    radial-gradient(ellipse at 50% 120%, rgb(var(--tone) / 12%), transparent 60%);
  gap: clamp(0.5rem, 2vh, 1.25rem);
  inset: 0;
  text-align: center;
}

.cc-party--green { --tone: 74 222 128; }

.cc-medal {
  display: grid;
  border: 1px solid rgb(var(--tone) / 55%);
  border-radius: 50%;
  margin-block-end: clamp(0.5rem, 2vh, 1.5rem);
  background: radial-gradient(circle, rgb(var(--tone) / 30%), rgb(var(--tone) / 6%) 70%);
  block-size: clamp(6rem, 16cqmin, 10rem);
  box-shadow: 0 0 4rem rgb(var(--tone) / 45%), inset 0 0 2rem rgb(var(--tone) / 25%);
  color: rgb(var(--tone));
  inline-size: clamp(6rem, 16cqmin, 10rem);
  place-items: center;
}

.cc-party-eyebrow {
  color: rgb(var(--tone));
  font-size: clamp(0.9rem, 1.8cqi, 1.6rem);
  font-weight: 600;
  letter-spacing: 0.35em;
  text-transform: uppercase;
}

.cc-party-headline {
  color: #f8fafc;
  font-size: clamp(3rem, 11cqi, 10rem);
  font-weight: 800;
  letter-spacing: -0.02em;
  line-height: 1;
  text-shadow: 0 0 3rem rgb(var(--tone) / 45%);
}

.cc-party-caption {
  color: rgba(226, 232, 240, 0.75);
  font-size: clamp(1rem, 2cqi, 1.75rem);
}

.cc-party-total {
  margin-block-start: clamp(0.25rem, 1.5vh, 1rem);
  color: rgb(var(--tone));
  font-size: clamp(1rem, 2.2cqi, 2rem);
  letter-spacing: 0.04em;
}

/* the confetti : pieces falling with a slight sway — transforms and opacity only */
.cc-confetti {
  position: absolute;
  inset: 0;
  pointer-events: none;
}

.cc-confetti i {
  position: absolute;
  border-radius: 2px;
  block-size: calc(var(--w) * 1.8);
  inline-size: var(--w);
  inset-block-start: -5%;
  inset-inline-start: var(--x);
  opacity: 0;
}

.cc-confetti .h0 { background: #a78bfa; }
.cc-confetti .h1 { background: #4ade80; }
.cc-confetti .h2 { background: #f8fafc; }
.cc-confetti .h3 { background: #fbbf24; }

@media (prefers-reduced-motion: no-preference) {
  .cc-party--animate .cc-confetti i {
    animation: cc-fall var(--t) var(--d) cubic-bezier(0.25, 0.6, 0.5, 1) both;
  }

  .cc-party--animate .cc-medal {
    animation: cc-medal 0.9s cubic-bezier(0.2, 1.4, 0.4, 1) both;
  }

  .cc-party--animate .cc-party-eyebrow,
  .cc-party--animate .cc-party-headline,
  .cc-party--animate .cc-party-caption,
  .cc-party--animate .cc-party-total {
    animation: cc-rise 0.8s ease-out both;
  }

  .cc-party--animate .cc-party-headline { animation-delay: 0.25s; }
  .cc-party--animate .cc-party-caption { animation-delay: 0.45s; }
  .cc-party--animate .cc-party-total { animation-delay: 0.65s; }
}

@keyframes cc-fall {
  0% { opacity: 0; transform: translate3d(0, 0, 0) rotate(var(--r)); }
  10% { opacity: 1; }
  100% { opacity: 0; transform: translate3d(4cqi, 110vh, 0) rotate(calc(var(--r) + 540deg)); }
}

@keyframes cc-medal {
  from { opacity: 0; scale: 0.4; }
}

@keyframes cc-rise {
  from { opacity: 0; translate: 0 1.5rem; }
}
</style>
