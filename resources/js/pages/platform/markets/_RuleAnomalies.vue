<script setup>
// ADR-958 — read-only signals shown to the legal reviewer next to the rule they concern (nothing is corrected or validated)
defineProps({ items: { type: Array, default: () => [] } })

const { t } = useI18n()
</script>

<template>
  <VAlert
    v-for="(a, i) in items"
    :key="i"
    type="warning"
    variant="tonal"
    density="compact"
    class="text-caption mt-1"
    :data-test="`rule-anomaly-${a.type}`"
  >
    <div class="font-weight-medium">
      {{ t(`ruleAnomaly.type.${a.type}`) }} — {{ a.message }}
    </div>
    <div>{{ t('ruleAnomaly.references') }} : {{ a.references.join(' · ') }}</div>
    <div>{{ t('ruleAnomaly.check') }} : {{ a.check }}</div>
  </VAlert>
</template>
