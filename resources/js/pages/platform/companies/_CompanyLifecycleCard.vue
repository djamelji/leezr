<script setup>
import { $platformApi } from '@/utils/platformApi'
import { formatMoney } from '@/utils/money'

// ADR-845 (Leezr 4.2 M8) — Platform supervision of a company's end of relationship : commercial / operational state,
// open obligations. ADR-982 (P2-b) : the data extractions are followed in the company's Extractions tab (linked).
const props = defineProps({ companyId: { type: [Number, String], required: true } })
const { t, locale } = useI18n()

// P4 (D-P4-1) — the recovery deadline is shown explicitly, as it was frozen when the contract ended
const date = d => (d ? new Date(d).toLocaleDateString(locale.value, { day: 'numeric', month: 'long', year: 'numeric' }) : '—')
const life = ref(null)
const error = ref('')

const STATE_COLOR = { active: 'success', trial: 'info', 'pending_payment': 'warning', 'payment_overdue': 'error', 'cancellation_scheduled': 'warning', ended: 'secondary', none: 'secondary' }

const load = async () => {
  try { life.value = await $platformApi(`/companies/${props.companyId}/lifecycle`); error.value = '' }
  catch { error.value = t('companyClosure.loadError') }
}

onMounted(load)
</script>

<template>
  <VCard
    class="mb-6"
    data-testid="company-lifecycle"
  >
    <VCardItem>
      <VCardTitle>{{ t('platformLifecycle.title') }}</VCardTitle>
      <VCardSubtitle class="text-wrap">
        {{ t('platformLifecycle.hint') }}
      </VCardSubtitle>
    </VCardItem>
    <VCardText>
      <VAlert
        v-if="error"
        type="error"
        variant="tonal"
        class="mb-3"
      >
        {{ error }}
      </VAlert>
      <template v-if="life">
        <div class="d-flex flex-wrap gap-2 mb-4">
          <VChip
            :color="STATE_COLOR[life.commercial.state]"
            label
            data-testid="lifecycle-commercial"
          >
            {{ t('platformLifecycle.commercial') }} : {{ t(`companyClosure.states.${life.commercial.state}`) }}
          </VChip>
          <VChip
            :color="life.operational.state === 'suspended' ? 'error' : 'success'"
            label
            data-testid="lifecycle-operational"
          >
            {{ t('platformLifecycle.operational') }} : {{ t(`platformLifecycle.operationalStates.${life.operational.state}`) }}
          </VChip>
          <VChip
            v-if="life.closure"
            :color="life.closure.phase === 'closed' ? 'secondary' : 'warning'"
            label
            data-testid="lifecycle-closure"
          >
            {{ t(`platformLifecycle.closure.${life.closure.phase}`, { date: date(life.closure.recovery_until), days: life.closure.days_left }) }}
          </VChip>
          <VChip
            label
            color="secondary"
          >
            {{ t('platformLifecycle.retention') }} : {{ life.data.retention_policy ? t('platformLifecycle.retentionDefined') : t('platformLifecycle.retentionUndefined') }}
          </VChip>
        </div>
        <div
          class="text-body-2 mb-4"
          data-testid="lifecycle-obligations"
        >
          {{ t('platformLifecycle.obligations', { n: life.obligations.unpaid_invoices, amount: formatMoney(life.obligations.unpaid_amount_cents), p: life.obligations.payroll_runs_open }) }}
          <span v-if="life.commercial.period_end"> · {{ t('platformLifecycle.periodEnd', { date: life.commercial.period_end }) }}</span>
        </div>
        <!-- ADR-982 (P2-b) : the extractions — follow, approve, withdraw, exceptional request — live in the Extractions tab -->
        <VBtn
          variant="tonal"
          prepend-icon="tabler-database-export"
          :to="{ name: 'platform-companies-id', params: { id: companyId, tab: 'extractions' } }"
          data-testid="lifecycle-extractions-link"
        >
          {{ t('platformLifecycle.extractions') }}
        </VBtn>
      </template>
    </VCardText>
  </VCard>
</template>
