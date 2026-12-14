<script setup>
import { $platformApi } from '@/utils/platformApi'
import { formatMoney } from '@/utils/money'

// ADR-845 (Leezr 4.2 M8) — Platform supervision of a company's end of relationship : commercial / operational state,
// open obligations. ADR-982 (P2-b) : the data extractions are followed in the company's Extractions tab (linked).
// M-C.2 : the Company record reads the lifecycle once (header chips + this card) and passes it ; alone, the card loads it
const props = defineProps({
  companyId: { type: [Number, String], required: true },
  lifecycle: { type: Object, default: undefined },
})

const { t } = useI18n()

const own = ref(null)
const life = computed(() => (props.lifecycle !== undefined ? props.lifecycle : own.value))
const error = ref('')

const load = async () => {
  try { own.value = await $platformApi(`/companies/${props.companyId}/lifecycle`); error.value = '' }
  catch { error.value = t('companyClosure.loadError') }
}

onMounted(() => { if (props.lifecycle === undefined) load() })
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
          <!-- M-C.2 : commercial / operational / closure chips sit in the record's header -->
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
