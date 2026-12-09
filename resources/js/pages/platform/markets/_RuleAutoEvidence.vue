<script setup>
// ADR-960 — the automatic application of a rule version : validated by the system on its proofs, or an EXCEPTION with the
// proofs that failed (the former version keeps applying). Read-only.
const props = defineProps({ evidence: { type: Object, default: null } })
const { t } = useI18n()
const failed = computed(() => props.evidence?.outcome === 'exception' ? (props.evidence.failed || []) : [])
const detail = k => props.evidence?.checks?.[k]?.detail
</script>

<template>
  <div
    v-if="failed.length"
    class="text-caption text-warning text-wrap"
    data-test="rule-auto-exception"
  >
    {{ t('ruleAuto.exception') }} :
    <span
      v-for="(k, i) in failed"
      :key="k"
    >{{ i ? ' · ' : '' }}{{ t(`ruleAuto.check.${k}`) }}<template v-if="detail(k)"> ({{ detail(k) }})</template></span>
  </div>
</template>
