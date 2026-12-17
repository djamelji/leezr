<script setup>
// R2.3 LEEZR ONE — « Leezr vous accompagne » (sketch x 496–661, y 239–355). Rendered by the home ONLY when the offer is
// real and the company eligible (Q2, companyHome.showOffer) : never a price, never for someone without billing.manage.
defineProps({
  quota: { type: Object, required: true }, // { current, limit }
})

const { t } = useI18n()
</script>

<template>
  <aside
    class="lz-offer"
    aria-labelledby="lz-offer-title"
    data-test="r23-home-offer"
  >
    <p class="lz-offer__eyebrow">
      {{ t('home.cockpit.offer.eyebrow') }}
    </p>
    <h2
      id="lz-offer-title"
      class="lz-offer__title"
    >
      {{ t('home.cockpit.offer.title') }}
    </h2>
    <p class="lz-offer__text">
      {{ t('home.cockpit.offer.text', { current: quota.current, limit: quota.limit }) }}
    </p>
    <div
      class="lz-offer__bar"
      role="progressbar"
      :aria-valuenow="quota.current"
      aria-valuemin="0"
      :aria-valuemax="quota.limit"
      :aria-label="t('home.cockpit.offer.progress', { current: quota.current, limit: quota.limit })"
    >
      <span :style="{ inlineSize: `${Math.min(100, Math.round(quota.current / quota.limit * 100))}%` }" />
    </div>
    <VBtn
      color="primary"
      block
      :to="{ name: 'company-billing-tab', params: { tab: 'plan' } }"
      data-test="r23-home-offer-compare"
    >
      {{ t('companyPlan.comparePlans') }}
    </VBtn>
  </aside>
</template>

<style scoped>
.lz-offer {
  border-radius: 16px;
  padding: 1.25rem;
  background: color-mix(in srgb, rgb(var(--v-theme-primary)) 8%, rgb(var(--v-theme-surface)));
  border: 1px solid color-mix(in srgb, rgb(var(--v-theme-primary)) 18%, transparent);
}
.lz-offer__eyebrow { margin: 0 0 .75rem; font-size: var(--lz-type-caption-size); line-height: var(--lz-type-caption-line); font-weight: 600; color: rgb(var(--v-theme-primary)); }
.lz-offer__title { margin: 0; font-size: var(--lz-type-section-size); line-height: var(--lz-type-section-line); font-weight: 600; color: rgb(var(--v-theme-on-surface)); }
.lz-offer__text { margin: .25rem 0 1rem; font-size: var(--lz-type-body-size); line-height: var(--lz-type-body-line); color: rgba(var(--v-theme-on-surface), var(--v-high-emphasis-opacity)); }
.lz-offer__bar { block-size: 6px; border-radius: 3px; background: rgb(var(--v-theme-surface)); overflow: hidden; margin-block-end: 1.25rem; }
.lz-offer__bar span { display: block; block-size: 100%; border-radius: inherit; background: rgb(var(--v-theme-primary)); }
</style>
