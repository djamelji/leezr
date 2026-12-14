<script setup>
import { formatDate } from '@/utils/datetime'
import { formatMoney } from '@/utils/money'
import { $platformApi } from '@/utils/platformApi'

// M-C.2 (2026-12-14) — this company's payment disputes, read only (view_billing) : no new financial engine, the claim
// write-off stays where it is decided. Mounted inside the record's « Financial control » panel : read when opened.
const props = defineProps({ companyId: { type: [Number, String], required: true } })

const { t, te } = useI18n()
const disputes = ref([])
const loading = ref(true)
const failed = ref(false)

const label = (kind, value) => (value && te(`platformCompanyDetail.disputes.${kind}.${value}`) ? t(`platformCompanyDetail.disputes.${kind}.${value}`) : t('platformCompanyDetail.disputes.unknown'))
const tone = d => (d.outcome === 'won' ? 'success' : d.outcome === 'lost' ? 'error' : d.outcome ? 'secondary' : 'warning')

onMounted(async () => {
  try { disputes.value = (await $platformApi('/billing/disputes', { params: { company_id: props.companyId } })).disputes || [] }
  catch { failed.value = true }
  finally { loading.value = false }
})
</script>

<template>
  <div data-test="company-disputes">
    <VProgressLinear
      v-if="loading"
      indeterminate
    />
    <VAlert
      v-else-if="failed"
      type="error"
      variant="tonal"
      density="compact"
    >
      {{ t('companyClosure.loadError') }}
    </VAlert>
    <p
      v-else-if="!disputes.length"
      class="text-body-2 text-medium-emphasis mb-0"
      data-test="company-disputes-none"
    >
      {{ t('platformCompanyDetail.disputes.none') }}
    </p>
    <VTable
      v-else
      density="compact"
    >
      <thead>
        <tr>
          <th>{{ t('platformCompanyDetail.disputes.openedAt') }}</th>
          <th class="text-end">
            {{ t('platformCompanyDetail.disputes.amount') }}
          </th>
          <th>{{ t('platformCompanyDetail.disputes.state') }}</th>
          <th>{{ t('platformCompanyDetail.disputes.evidenceDue') }}</th>
          <th class="text-end">
            {{ t('platformCompanyDetail.disputes.withdrawn') }}
          </th>
        </tr>
      </thead>
      <tbody>
        <tr
          v-for="d in disputes"
          :key="d.id"
          :data-test="`company-dispute-${d.id}`"
        >
          <td>{{ d.opened_at ? formatDate(d.opened_at) : '—' }}</td>
          <td class="text-end">
            {{ formatMoney(d.amount_cents, { currency: d.currency }) }}
          </td>
          <td>
            <VChip
              size="small"
              label
              :color="tone(d)"
            >
              {{ d.outcome ? label('outcome', d.outcome) : label('status', d.status) }}
            </VChip>
          </td>
          <td>{{ !d.outcome && d.evidence_due_by ? formatDate(d.evidence_due_by) : '—' }}</td>
          <td class="text-end">
            {{ formatMoney(d.withdrawn_cents - d.reinstated_cents, { currency: d.currency }) }}
          </td>
        </tr>
      </tbody>
    </VTable>
  </div>
</template>
