<script setup>
import { useCatalogText } from '@/composables/useCatalogText'

const { t } = useI18n()
const { dataText } = useCatalogText() // ADR-950.2 (G) : the activity description administered in English is shown translated

defineProps({
  jobdomains: { type: Array, required: true },
  loading: { type: Boolean, default: false },
  bare: { type: Boolean, default: false }, // R2.5 : the page gives the heading (« Votre métier »)
})

const selectedJobdomain = defineModel('selectedJobdomain', { type: String })
</script>

<template>
  <template v-if="!bare">
    <h1 class="lzr-step-title">
      {{ t('register.whatsYourIndustry') }}
    </h1>
    <p class="lzr-step-lead">
      {{ t('register.industryDescription') }}
    </p>
  </template>

  <VSkeletonLoader
    v-if="loading"
    type="card"
  />

  <template v-else>
    <!-- MF-6 — the trade : a real radio group (keyboard, screen reader), one row per trade, its description read in full -->
    <div
      class="lzr-choices"
      role="radiogroup"
      :aria-label="t('register.whatsYourIndustry')"
    >
      <label
        v-for="jd in jobdomains"
        :key="jd.key"
        class="lzr-choice"
        :class="{ 'is-selected': selectedJobdomain === jd.key }"
        :data-test="`register-trade-${jd.key}`"
      >
        <input
          v-model="selectedJobdomain"
          type="radio"
          name="register-jobdomain"
          :value="jd.key"
          class="lzr-choice__input"
        >
        <span
          class="lzr-choice__mark"
          aria-hidden="true"
        />
        <span class="lzr-choice__text">
          <span class="lzr-choice__title">{{ jd.label }}</span>
          <span
            v-if="dataText(jd.description)"
            class="lzr-choice__desc"
          >{{ dataText(jd.description) }}</span>
        </span>
      </label>
    </div>

    <p
      v-if="jobdomains.length === 0"
      class="text-body-1 text-disabled"
    >
      {{ t('register.noIndustriesAvailable') }}
    </p>
  </template>
</template>

<style lang="scss">
.lzr-step-title {
  margin-block-end: 6px;
  font-size: clamp(1.5rem, 1.2rem + 1vw, 2rem);
  font-weight: 600;
  letter-spacing: -0.02em;
  line-height: 1.2;
  text-wrap: balance;
}

.lzr-step-lead {
  max-inline-size: 60ch;
  margin-block-end: 24px;
  color: rgb(var(--v-theme-muted));
}

.lzr-choices {
  display: grid;
  gap: 12px;
  grid-template-columns: repeat(auto-fill, minmax(240px, 1fr));
}

.lzr-choice {
  position: relative;
  display: flex;
  align-items: flex-start;
  padding: 16px;
  border: 1px solid rgba(var(--v-theme-on-surface), 0.14);
  border-radius: 10px;
  cursor: pointer;
  gap: 12px;
  transition: border-color 0.2s ease, background-color 0.2s ease;

  &:hover { border-color: rgba(var(--v-theme-on-surface), 0.3); }

  &.is-selected {
    border-color: rgb(var(--v-theme-primary));
    background: rgba(var(--v-theme-primary), 0.05);
  }

  &:has(.lzr-choice__input:focus-visible) {
    outline: 2px solid rgb(var(--v-theme-primary));
    outline-offset: 2px;
  }
}

.lzr-choice__input {
  position: absolute;
  block-size: 1px;
  clip-path: inset(50%);
  inline-size: 1px;
  opacity: 0;
}

.lzr-choice__mark {
  flex: none;
  border: 1.5px solid rgba(var(--v-theme-on-surface), 0.4);
  border-radius: 50%;
  block-size: 18px;
  inline-size: 18px;
  margin-block-start: 1px;

  .is-selected & {
    border: 5px solid rgb(var(--v-theme-primary));
  }
}

.lzr-choice__text {
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.lzr-choice__title { font-weight: 500; }

.lzr-choice__desc {
  color: rgb(var(--v-theme-muted));
  font-size: 0.875rem;
}
</style>
