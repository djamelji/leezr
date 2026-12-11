<script setup>
import { $platformApi } from '@/utils/platformApi'
import { formatDate } from '@/utils/datetime'
import { formatMoney } from '@/utils/money'

// ADR-962.50 (F3) — « Prochaine échéance » : when the next billing happens, for how much, how it will be settled, its
// state with the exact reason, the last attempt and the next action. Read-only, from the data Leezr holds
// (GET /billing/companies/{id}/next-due, view_billing). Without the right the request is refused and the card stays
// hidden : financial details are not widened to view_companies.
const props = defineProps({ companyId: { type: Number, required: true } })

const { t, te } = useI18n()
const data = ref(null)

const load = async () => {
  try { data.value = await $platformApi(`/billing/companies/${props.companyId}/next-due`) }
  catch { data.value = null }
}

onMounted(load)
defineExpose({ reload: load })

const STATE_COLOR = { ok: 'success', debit_scheduled: 'info', payment_processing: 'info', awaiting_payment: 'info', awaiting_approval: 'info', retry_planned: 'warning', awaiting_customer: 'warning', no_payment_method: 'warning', blocked: 'error', suspended: 'error' } // eslint-disable-line camelcase -- server state keys
const PAYMENT_COLOR = { succeeded: 'success', failed: 'error', pending: 'info', refunded: 'secondary' }

const label = (group, key) => (key && te(`nextDue.${group}.${key}`) ? t(`nextDue.${group}.${key}`) : key || '—')
const money = cents => formatMoney(cents ?? 0, { currency: data.value?.currency })

const settlement = computed(() => {
  const s = data.value?.settlement
  if (!s) return '—'
  const parts = []
  if (s.wallet_first) parts.push(t('nextDue.settlement.wallet', { amount: money(s.wallet_balance_cents) }))
  if (s.scheduled_debit_date) parts.push(t('nextDue.settlement.sepaOn', { date: formatDate(s.scheduled_debit_date) }))
  else if (s.method) parts.push(s.method.label || label('method', s.method.method_key))
  if (!parts.length) return t('nextDue.settlement.none')

  return parts.join(t('nextDue.settlement.then'))
})
</script>

<template>
  <VCard
    v-if="data && data.has_subscription"
    flat
    border
    class="mb-4"
    data-test="company-next-due"
  >
    <VCardItem
      :title="t('nextDue.title')"
      :subtitle="t('nextDue.hint')"
    >
      <template #prepend>
        <VIcon icon="tabler-calendar-event" />
      </template>
      <template #append>
        <VChip
          size="small"
          label
          :color="STATE_COLOR[data.state] || 'secondary'"
          data-test="company-next-due-state"
        >
          {{ label('state', data.state) }}
        </VChip>
      </template>
    </VCardItem>

    <VCardText>
      <VRow>
        <VCol
          cols="12"
          sm="6"
          md="3"
        >
          <div class="text-body-2 text-disabled mb-1">
            {{ label('kind', data.kind) }}
          </div>
          <div
            class="text-body-1 font-weight-medium"
            data-test="company-next-due-date"
          >
            {{ data.due_date ? formatDate(data.due_date) : '—' }}
          </div>
        </VCol>
        <VCol
          cols="12"
          sm="6"
          md="3"
        >
          <div class="text-body-2 text-disabled mb-1">
            {{ t('nextDue.amount') }}
          </div>
          <div
            class="text-body-1 font-weight-medium"
            data-test="company-next-due-amount"
          >
            <template v-if="data.amount_excl_tax_cents !== null">
              {{ money(data.amount_excl_tax_cents) }} {{ t('nextDue.exclTax') }} / {{ label('interval', data.interval) }}
            </template>
            <template v-else>
              {{ t('nextDue.noPrice') }}
            </template>
          </div>
          <div
            v-if="data.addons_cents"
            class="text-caption text-disabled"
          >
            {{ t('nextDue.includingOptions', { amount: money(data.addons_cents) }) }}
          </div>
          <div
            v-if="data.projection?.total_cents != null"
            class="text-caption text-disabled"
            data-test="company-next-due-ttc"
          >
            {{ t('nextDue.ttcBreakdown', { total: money(data.projection.total_cents), wallet: money(data.projection.wallet_credit_cents), due: money(data.projection.amount_due_cents) }) }}
          </div>
          <div
            v-if="data.projection?.plan_change"
            class="text-caption text-info"
          >
            {{ t('nextDue.planChangeIncluded', { plan: data.projection.plan_change.to_plan }) }}
          </div>
          <div
            v-if="data.amount_excl_tax_cents !== null && !data.price_proven"
            class="text-caption text-warning"
          >
            {{ t('nextDue.priceNotProven') }}
          </div>
        </VCol>
        <VCol
          cols="12"
          sm="6"
          md="3"
        >
          <div class="text-body-2 text-disabled mb-1">
            {{ t('nextDue.settlementLabel') }}
          </div>
          <div
            class="text-body-1"
            data-test="company-next-due-settlement"
          >
            {{ settlement }}
          </div>
        </VCol>
        <VCol
          cols="12"
          sm="6"
          md="3"
        >
          <div class="text-body-2 text-disabled mb-1">
            {{ t('nextDue.nextActionLabel') }}
          </div>
          <div
            class="text-body-1"
            data-test="company-next-due-action"
          >
            {{ label('action', data.next_action) }}
            <span v-if="data.next_action_at">· {{ formatDate(data.next_action_at) }}</span>
          </div>
        </VCol>
      </VRow>

      <VAlert
        v-if="data.reason"
        :type="['blocked', 'suspended'].includes(data.state) ? 'error' : 'warning'"
        variant="tonal"
        density="compact"
        class="mt-4"
        data-test="company-next-due-reason"
      >
        {{ label('reason', data.reason) }}
      </VAlert>

      <div
        v-if="data.last_attempt"
        class="d-flex flex-wrap align-center gap-2 mt-4 text-body-2"
        data-test="company-next-due-last"
      >
        <span class="text-disabled">{{ t('nextDue.lastAttempt') }}</span>
        <span>{{ formatDate(data.last_attempt.at) }}</span>
        <VChip
          size="x-small"
          label
          :color="PAYMENT_COLOR[data.last_attempt.status] || 'secondary'"
        >
          {{ label('payment', data.last_attempt.status) }}
        </VChip>
        <span>{{ money(data.last_attempt.amount_cents) }}</span>
        <RouterLink
          v-if="data.last_attempt.invoice_id"
          :to="{ name: 'platform-billing-invoices-id', params: { id: data.last_attempt.invoice_id } }"
        >
          {{ data.last_attempt.invoice_number || `#${data.last_attempt.invoice_id}` }}
        </RouterLink>
        <code
          v-if="data.last_attempt.reference"
          class="text-caption"
          :title="t('nextDue.reference')"
        >{{ data.last_attempt.reference }}</code>
      </div>
    </VCardText>
  </VCard>
</template>
