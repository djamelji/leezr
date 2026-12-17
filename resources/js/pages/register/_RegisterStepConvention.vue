<script setup>
// ADR-918 (O2) + R2.5 — shown ONLY when Leezr cannot propose one convention : the company picks among the candidates (each
// with its plain explanation) or says it does not know yet (then the country rules apply and the Home asks again).
// Nothing is checked on arrival ; « Correspond le mieux » only for a convention an establishment declares.
import { conventionOptions } from '@/core/registration/registrationFlow'

const { t } = useI18n()

const props = defineProps({
  lookup: { type: Object, default: null },
  choice: { type: String, default: null },
})

const emit = defineEmits(['update:choice'])

// only the person's own action (click, space, arrows) sets the choice — never the recommendation
const pick = value => emit('update:choice', value)
const options = computed(() => conventionOptions(props.lookup, props.choice))

const onKey = (e, i) => {
  const step = { ArrowDown: 1, ArrowRight: 1, ArrowUp: -1, ArrowLeft: -1 }[e.key]
  if (!step) return
  e.preventDefault()
  const list = options.value
  const next = list[(i + step + list.length) % list.length]
  const group = e.currentTarget?.parentElement

  pick(next.value)
  nextTick(() => group?.querySelector(`[data-value="${next.value}"]`)?.focus())
}
</script>

<template>
  <h1 class="lzr-step-title">
    {{ t('register.r25.convention.title') }}
  </h1>
  <p class="lzr-step-lead">
    {{ t('register.r25.convention.lead') }}
  </p>

  <div
    class="lzr-options"
    role="radiogroup"
    :aria-label="t('register.r25.convention.title')"
    data-test="register-convention-choice"
  >
    <div
      v-for="(o, i) in options"
      :key="o.value"
      class="lzr-option"
      :class="{ 'is-selected': o.checked }"
      role="radio"
      :aria-checked="o.checked ? 'true' : 'false'"
      :tabindex="o.checked || (!options.some(x => x.checked) && i === 0) ? 0 : -1"
      data-test="r25-convention-option"
      :data-value="o.value"
      @click="pick(o.value)"
      @keydown.space.prevent="pick(o.value)"
      @keydown="onKey($event, i)"
    >
      <span
        class="lzr-option__mark"
        aria-hidden="true"
      />
      <span class="lzr-option__text">
        <span class="lzr-option__title">
          <template v-if="o.value === 'none'">{{ t('register.intelligent.conventionUnknown') }}</template>
          <template v-else>{{ o.label }}<span
            v-if="o.idcc"
            class="lzr-option__aside"
          > · IDCC <bdi class="is-num">{{ String(o.idcc).padStart(4, '0') }}</bdi></span></template>
        </span>
        <span
          v-if="o.value === 'none' || o.bestMatch || o.explanation"
          class="lzr-option__desc"
        >{{ o.value === 'none' ? t('register.r25.convention.unknownHint') : (o.bestMatch ? t('register.r25.convention.declared') : o.explanation) }}</span>
      </span>
      <span
        v-if="o.bestMatch"
        class="lzr-tag"
        data-test="register-convention-best"
      >{{ t('register.r25.convention.bestMatch') }}</span>
    </div>
  </div>
  <p class="lzr-hint">
    {{ t('register.r25.convention.nothingPreselected') }}
  </p>
</template>
