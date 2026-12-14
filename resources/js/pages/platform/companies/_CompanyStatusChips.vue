<script setup>
import { useI18n } from 'vue-i18n'

// M-C.2 (2026-12-14) — the Company record's header states where the company stands : commercial state, operational
// state, contract closure with its recovery deadline (P4, frozen when the contract ended). Read from the lifecycle the
// record already loaded (view_companies) : nothing is requested here.
const props = defineProps({ life: { type: Object, default: null } })
const { t, locale } = useI18n()

const STATE_COLOR = { active: 'success', trial: 'info', 'pending_payment': 'warning', 'payment_overdue': 'error', 'cancellation_scheduled': 'warning', ended: 'secondary', none: 'secondary' }
const date = d => (d ? new Date(d).toLocaleDateString(locale.value, { day: 'numeric', month: 'long', year: 'numeric' }) : '—')
</script>

<template>
  <div
    v-if="props.life"
    class="d-flex flex-wrap gap-2"
    data-test="company-status-chips"
  >
    <VChip
      :color="STATE_COLOR[props.life.commercial.state]"
      label
      size="small"
      data-testid="lifecycle-commercial"
    >
      {{ t('platformLifecycle.commercial') }} : {{ t(`companyClosure.states.${props.life.commercial.state}`) }}
    </VChip>
    <VChip
      :color="props.life.operational.state === 'suspended' ? 'error' : 'success'"
      label
      size="small"
      data-testid="lifecycle-operational"
    >
      {{ t('platformLifecycle.operational') }} : {{ t(`platformLifecycle.operationalStates.${props.life.operational.state}`) }}
    </VChip>
    <VChip
      v-if="props.life.closure"
      :color="props.life.closure.phase === 'closed' ? 'secondary' : 'warning'"
      label
      size="small"
      data-testid="lifecycle-closure"
    >
      {{ t(`platformLifecycle.closure.${props.life.closure.phase}`, { date: date(props.life.closure.recovery_until), days: props.life.closure.days_left }) }}
    </VChip>
  </div>
</template>
