<script setup>
// PRODUCT-UX-2 / LOT C1 — Honest capability disclaimer.
// The payroll engine computes real gross→net figures but on explicitly
// non-exhaustive, indicative scales (WorkforcePayrollRuleSeeder marks them
// "⚠️ INDICATIF — NON EXHAUSTIF"). Leezr transmits NO declaration to the
// social bodies (DSN gateway defaults to null + submit kill-switch).
// This banner must never let a user believe amounts are certified payroll
// or that a declaration has been officially filed.
defineProps({
  // Compact variant for the period list header (shorter text).
  dense: { type: Boolean, default: false },
})
</script>

<template>
  <VAlert
    type="info"
    variant="tonal"
    :density="dense ? 'compact' : 'comfortable'"
    class="mb-6"
    border="start"
  >
    <template #prepend>
      <VIcon icon="tabler-info-circle" />
    </template>
    <!-- ADR-962.33 (C-055, C-056) — one line : the two facts that matter (indicative amounts, nothing transmitted) -->
    <div
      class="text-body-2"
      data-test="payroll-disclaimer"
    >
      <template v-if="dense">
        {{ $t('payroll.disclaimer.short') }}
      </template>
      <template v-else>
        <strong>{{ $t('payroll.disclaimer.title') }}</strong> — {{ $t('payroll.disclaimer.body') }}
      </template>
    </div>
  </VAlert>
</template>
