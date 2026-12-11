<script setup>
import { billingLabel } from '@/utils/billingLabels'
/**
 * Platform billing — Anomalies & reconciliation (ADR-583/586). Read-only detection & investigation:
 * ledger↔documents reconciliation, anomalies (gaps, write-offs, VAT split, unreconciled payments),
 * and AR aging by due date. NO automatic financial correction — a gap stays visible, never masked.
 */
import { $api } from '@/utils/api'
import { formatMoney } from '@/utils/money'

const { t, te } = useI18n()
const bl = (kind, value) => billingLabel(t, te, kind, value) // ADR-962.47

const loading = ref(true)
const recon = ref(null)
const aging = ref(null)

async function load() {
  loading.value = true
  try {
    [recon.value, aging.value] = await Promise.all([
      $api('/platform/billing/reconciliation'),
      $api('/platform/billing/aging'),
    ])
  }
  catch { recon.value = null; aging.value = null }
  finally { loading.value = false }
}

const severityColor = s => ({ error: 'error', warning: 'warning', info: 'info' }[s] || 'secondary')
function money(cents, currency) { return formatMoney(cents, { currency: currency || 'EUR' }) }

// ADR-962.97 addendum — an operator closes a refund contradiction after checking the provider (note required)
const resolving = ref(null)
const resolveNote = ref('')
const resolveSaving = ref(false)

async function resolveContradiction() {
  if (!resolving.value || !resolveNote.value.trim()) return
  resolveSaving.value = true
  try {
    await $api(`/platform/billing/refunds/${resolving.value.refund_id}/resolve-contradiction`, { method: 'POST', body: { note: resolveNote.value.trim() } })
    resolving.value = null
    resolveNote.value = ''
    await load()
  }
  finally { resolveSaving.value = false }
}

// ADR-962.97 addendum 2 — money the provider returned is given back again with the SAME credit note (no second document)
const regularizing = ref(null)
async function regularize(a) {
  regularizing.value = a.refund_id
  try {
    await $api(`/platform/billing/refunds/${a.refund_id}/regularize`, { method: 'POST', body: { idempotency_key: `regularize-${a.refund_id}` } })
    await load()
  }
  catch { await load() }
  finally { regularizing.value = null }
}

onMounted(load)
</script>

<template>
  <div data-test="billing-reconciliation-tab">
    <VAlert type="info" variant="tonal" density="compact" class="mb-4">
      {{ t('platformBilling.reconciliation.intro') }}
    </VAlert>

    <VSkeletonLoader v-if="loading" type="table" />

    <template v-else>
      <!-- Per-currency reconciliation (ledger vs documents) -->
      <VCard class="mb-4" data-test="reconciliation-summary">
        <VCardItem><VCardTitle>{{ t('platformBilling.reconciliation.summaryTitle') }}</VCardTitle></VCardItem>
        <VDivider />
        <VTable density="compact">
          <thead>
            <tr>
              <th>{{ t('platformBilling.reconciliation.currency') }}</th>
              <th class="text-end">{{ t('platformBilling.reconciliation.ledgerAr') }}</th>
              <th class="text-end">{{ t('platformBilling.reconciliation.invoicesOutstanding') }}</th>
              <th class="text-end">{{ t('platformBilling.reconciliation.gap') }}</th>
              <th class="text-end">{{ t('platformBilling.reconciliation.ledgerCash') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="c in recon?.by_currency || []" :key="c.currency">
              <td>{{ c.currency }}</td>
              <td class="text-end">{{ money(c.ledger_ar, c.currency) }}</td>
              <td class="text-end">{{ money(c.invoices_outstanding, c.currency) }}</td>
              <td class="text-end" :class="c.gap_ar_vs_invoices === 0 ? 'text-success' : 'text-error'">{{ money(c.gap_ar_vs_invoices, c.currency) }}</td>
              <td class="text-end">{{ money(c.ledger_cash, c.currency) }}</td>
            </tr>
          </tbody>
        </VTable>
      </VCard>

      <!-- Anomalies -->
      <VCard class="mb-4" data-test="reconciliation-anomalies">
        <VCardItem>
          <VCardTitle class="d-flex align-center justify-space-between">
            <span>{{ t('platformBilling.reconciliation.anomaliesTitle') }}</span>
            <VChip size="small" :color="(recon?.anomalies?.length || 0) > 0 ? 'warning' : 'success'" variant="tonal">
              {{ recon?.anomalies?.length || 0 }}
            </VChip>
          </VCardTitle>
        </VCardItem>
        <VDivider />
        <VTable v-if="(recon?.anomalies?.length || 0) > 0" density="compact">
          <thead>
            <tr>
              <th>{{ t('platformBilling.reconciliation.severity') }}</th>
              <th>{{ t('platformBilling.reconciliation.type') }}</th>
              <th>{{ t('platformBilling.reconciliation.currency') }}</th>
              <th class="text-end">{{ t('platformBilling.reconciliation.amount') }}</th>
              <th>{{ t('platformBilling.reconciliation.detail') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="(a, i) in recon.anomalies" :key="i" :data-test="`anomaly-${a.type}`">
              <td><VChip size="x-small" :color="severityColor(a.severity)" variant="tonal">{{ bl('severity', a.severity) }}</VChip></td>
              <td :title="a.type">{{ bl('anomaly', a.type) }}</td>
              <td>{{ a.currency || '—' }}</td>
              <td class="text-end">{{ a.gap_cents != null ? money(a.gap_cents, a.currency) : (a.amount_cents != null ? money(a.amount_cents, a.currency) : (a.amount_due_cents != null ? money(a.amount_due_cents, a.currency) : '—')) }}</td>
              <td class="text-caption">
                {{ a.detail }}
                <template v-if="a.invoice_id"> · <RouterLink :to="{ name: 'platform-billing-invoices-id', params: { id: a.invoice_id } }">#{{ a.number || a.invoice_id }}</RouterLink></template>
                <VBtn v-if="a.type === 'refund_reversed'" size="x-small" variant="tonal" color="warning" class="ms-2" :loading="regularizing === a.refund_id" :data-test="`regularize-refund-${a.refund_id}`" @click="regularize(a)">
                  {{ t('platformBilling.reconciliation.regularize') }}
                </VBtn>
                <VBtn v-if="a.type === 'refund_contradiction'" size="x-small" variant="tonal" color="primary" class="ms-2" :data-test="`resolve-refund-${a.refund_id}`" @click="resolving = a">
                  {{ t('platformBilling.reconciliation.resolve') }}
                </VBtn>
              </td>
            </tr>
          </tbody>
        </VTable>
        <VCardText v-else class="text-success">{{ t('platformBilling.reconciliation.noAnomalies') }}</VCardText>
      </VCard>

      <!-- AR aging -->
      <VCard data-test="reconciliation-aging">
        <VCardItem><VCardTitle>{{ t('platformBilling.reconciliation.agingTitle', { date: aging?.as_of }) }}</VCardTitle></VCardItem>
        <VDivider />
        <VTable density="compact">
          <thead>
            <tr>
              <th>{{ t('platformBilling.reconciliation.currency') }}</th>
              <th class="text-end">{{ t('platformBilling.reconciliation.notDue') }}</th>
              <th class="text-end">0–30</th>
              <th class="text-end">31–60</th>
              <th class="text-end">61–90</th>
              <th class="text-end">90+</th>
              <th class="text-end">{{ t('platformBilling.reconciliation.netRecoverable') }}</th>
              <th class="text-end">{{ t('platformBilling.reconciliation.writtenOff') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="c in aging?.by_currency || []" :key="c.currency">
              <td>{{ c.currency }}</td>
              <td class="text-end">{{ money(c.buckets.not_due, c.currency) }}</td>
              <td class="text-end">{{ money(c.buckets.d0_30, c.currency) }}</td>
              <td class="text-end">{{ money(c.buckets.d31_60, c.currency) }}</td>
              <td class="text-end">{{ money(c.buckets.d61_90, c.currency) }}</td>
              <td class="text-end text-error">{{ money(c.buckets.d90_plus, c.currency) }}</td>
              <td class="text-end text-primary" :data-test="`aging-net-${c.currency}`">{{ money(c.net_recoverable_cents, c.currency) }}</td>
              <td class="text-end text-warning">{{ money(c.written_off_cents, c.currency) }}</td>
            </tr>
          </tbody>
        </VTable>
      </VCard>
    </template>

    <VDialog :model-value="!!resolving" max-width="520" @update:model-value="v => { if (!v) resolving = null }">
      <VCard :title="t('platformBilling.reconciliation.resolveTitle')">
        <VCardText>
          <p class="text-body-2 mb-4">{{ resolving?.detail }}</p>
          <AppTextarea v-model="resolveNote" :label="t('platformBilling.reconciliation.resolveNote')" rows="3" counter="500" maxlength="500" />
        </VCardText>
        <VCardActions>
          <VSpacer />
          <VBtn variant="tonal" color="secondary" @click="resolving = null">{{ t('common.cancel') }}</VBtn>
          <VBtn color="primary" :loading="resolveSaving" :disabled="!resolveNote.trim()" @click="resolveContradiction">{{ t('platformBilling.reconciliation.resolveConfirm') }}</VBtn>
        </VCardActions>
      </VCard>
    </VDialog>
  </div>
</template>
