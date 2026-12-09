<script setup>
// ADR-958.1 — what validating this rule unlocks (declared map, kept true by an invariant) ; no consumer = coverage unknown
const props = defineProps({ consumers: { type: Array, default: () => [] }, priority: { type: Number, default: null } })

const { t } = useI18n()
const features = computed(() => [...new Set(props.consumers.map(c => c.feature))])
</script>

<template>
  <span class="d-inline-flex align-center gap-1 flex-wrap">
    <VChip
      size="x-small"
      label
      :color="priority === 1 ? 'error' : priority === 2 ? 'warning' : priority ? undefined : 'secondary'"
      data-test="rule-priority"
    >
      {{ priority ? t(`ruleConsumers.priority.${priority}`) : t('ruleConsumers.unknown') }}
    </VChip>
    <span
      v-if="features.length"
      class="text-caption text-medium-emphasis"
    >{{ t('ruleConsumers.unlocks') }} : {{ features.map(f => t(`ruleConsumers.feature.${f}`)).join(', ') }}</span>
  </span>
</template>
