<script setup>
// ADR-919 — on the Market (the source of the country rules) : whether Workforce can be offered in this country (the same
// rule as activation) and the absence types a company of this country starts with (defined by the product, read only).
// Moved here from the former « Référentiels Workforce » tabs — one place per subject.
import { $platformApi } from '@/utils/platformApi'

const props = defineProps({ marketKey: { type: String, required: true } })
const { t } = useI18n()
const data = ref(null)

onMounted(async () => { data.value = await $platformApi('/workforce/referentials').catch(() => null) })

const market = computed(() => (data.value?.markets || []).find(m => m.key === props.marketKey))
const leave = computed(() => data.value?.leave_types?.[props.marketKey] || { types: [], not_configured: true })
const days = h => (h === null || h === undefined ? '—' : `${(h / 100).toLocaleString(undefined, { maximumFractionDigits: 2 })} j`)
</script>

<template>
  <VCard
    v-if="data"
    class="mb-6"
    data-test="market-workforce-defaults"
  >
    <VCardItem
      :title="t('marketWorkforce.title')"
      :subtitle="t('marketWorkforce.hint')"
    >
      <template #append>
        <VChip
          size="small"
          label
          :color="market?.workforce_validated ? 'success' : 'warning'"
          variant="tonal"
        >
          {{ market?.workforce_validated ? t('marketWorkforce.ready') : t('marketWorkforce.notReady') }}
        </VChip>
      </template>
    </VCardItem>
    <VCardText>
      <p
        v-if="leave.not_configured"
        class="text-body-2 text-medium-emphasis mb-0"
      >
        {{ t('marketWorkforce.noLeave') }}
      </p>
      <VTable
        v-else
        density="compact"
      >
        <thead>
          <tr>
            <th>{{ t('marketWorkforce.leaveType') }}</th>
            <th>{{ t('marketWorkforce.entitlement') }}</th>
            <th>{{ t('marketWorkforce.paid') }}</th>
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="l in leave.types"
            :key="l.code"
          >
            <td>{{ l.name }}</td>
            <td>{{ days(l.annual_entitlement_hundredths) }}</td>
            <td>{{ l.is_paid ? t('marketWorkforce.yes') : t('marketWorkforce.no') }}</td>
          </tr>
        </tbody>
      </VTable>
    </VCardText>
  </VCard>
</template>
