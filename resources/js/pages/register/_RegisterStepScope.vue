<script setup>
// ADR-918 (O3) — shown ONLY when validated wage tables / classifications of the convention depend on the sub-sector :
// one question, before anything is prepared. « Another activity » = those sub-sector items are not applied.
const { t } = useI18n()

defineProps({ options: { type: Array, default: () => [] }, conventionName: { type: String, default: '' } })

const scope = defineModel('scope', { type: String, default: null })
</script>

<template>
  <h4 class="text-h4 mb-1">
    {{ t('register.intelligent.scopeTitle') }}
  </h4>
  <p class="text-body-1 mb-6">
    {{ t('register.intelligent.scopeIntro', { name: conventionName }) }}
  </p>
  <CustomRadios
    :selected-radio="scope || ''"
    :radio-content="[...options.map(o => ({ title: o.label.charAt(0).toUpperCase() + o.label.slice(1), desc: '', value: o.slug })),
                     { title: t('register.intelligent.scopeOther'), desc: t('register.intelligent.scopeOtherHint'), value: 'other' }]"
    :grid-column="{ cols: '12', sm: '6' }"
    data-test="register-scope-choice"
    @update:selected-radio="scope = $event"
  />
</template>
