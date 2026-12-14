<script setup>
import { displayLocale } from '@/utils/datetime'
// C5 (ADR-909, B) — what a period closing WOULD do (carry-over, expiry, debts, blocked people) BEFORE anything happens.
// Read only : the closing itself is refused while the applicable rules (reference period, carry-over / expiry) are not
// validated ; nothing is ever removed on a guess.
import { $api } from '@/utils/api'

const { t } = useI18n()
const year = ref(new Date().getFullYear())
const data = ref(null)
const load = async () => { data.value = await $api('/workforce/leaves/closing-preview', { query: { year: year.value } }).catch(() => null) }
watch(year, load, { immediate: true })
const d = v => (v / 100).toLocaleString(displayLocale(), { maximumFractionDigits: 2 })
const lost = computed(() => (data.value?.rows || []).filter(r => r.expired > 0))
</script>

<template>
  <VCard
    class="mt-4"
    data-test="leave-closing-preview"
  >
    <VCardItem>
      <VCardTitle>{{ t('leaveClosing.title') }}</VCardTitle>
      <template #append>
        <AppSelect
          v-model="year"
          :items="[year - 1, year, year + 1].map(y => ({ value: y, title: String(y) }))"
          density="compact"
          style="inline-size: 110px;"
        />
      </template>
    </VCardItem>
    <VCardText v-if="data">
      <VAlert
        :type="data.gate.status === 'applicable' ? 'info' : 'warning'"
        variant="tonal"
        density="compact"
        class="mb-3"
        data-test="leave-closing-gate"
      >
        <template v-if="data.gate.status === 'applicable'">
          {{ t('leaveClosing.applicable') }}
        </template>
        <template v-else>
          {{ t('leaveClosing.blocked') }}
          <ul class="ms-4">
            <li
              v-for="l in data.gate.labels"
              :key="l"
            >
              {{ l }}
            </li>
          </ul>
        </template>
      </VAlert>
      <div
        v-if="data.hypothetical"
        class="text-body-2 font-weight-medium mb-1"
        data-test="leave-closing-hypothetical"
      >
        {{ t('leaveClosing.hypothetical') }}
      </div>
      <div
        v-if="lost.length"
        class="text-body-2 mb-2"
        :class="data.hypothetical ? 'text-medium-emphasis' : 'text-error'"
        data-test="leave-closing-loss"
      >
        {{ t(data.hypothetical ? 'leaveClosing.lossHypothetical' : 'leaveClosing.loss', { n: lost.length, days: d(lost.reduce((a, r) => a + r.expired, 0)) }) }}
      </div>
      <VTable density="compact">
        <thead>
          <tr>
            <th>{{ t('leaveClosing.person') }}</th>
            <th>{{ t('leaveClosing.type') }}</th>
            <th class="text-end">
              {{ t('leaveClosing.available') }}
            </th>
            <th class="text-end">
              {{ t('leaveClosing.carried') }}
            </th>
            <th class="text-end">
              {{ t(data.hypothetical ? 'leaveClosing.expiredHypothetical' : 'leaveClosing.expired') }}
            </th>
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="r in data.rows"
            :key="`${r.employee_id}-${r.type}`"
          >
            <td>{{ r.name }}</td>
            <td>
              {{ r.type_name || r.type }}
              <!-- M-D.2 : an agreement type is closed by the Company's stated end of period, not by a hypothesis -->
              <VChip v-if="r.basis === 'company_policy'" size="x-small" color="primary" variant="tonal" class="ms-1" :data-test="`closing-basis-${r.type}`">
                {{ t('leaveClosing.companyPolicy') }}
              </VChip>
            </td>
            <td class="text-end">
              {{ d(r.available) }}
            </td>
            <td class="text-end">
              {{ d(r.carried) }}
            </td>
            <td
              class="text-end"
              :class="r.expired > 0 ? 'text-error' : ''"
            >
              {{ d(r.expired) }}
            </td>
          </tr>
          <tr
            v-for="r in data.blocked"
            :key="`b-${r.employee_id}-${r.type}`"
          >
            <td>{{ r.name }}</td>
            <td>{{ r.type_name || r.type }}</td>
            <td
              colspan="3"
              class="text-warning"
            >
              {{ t('leaveClosing.pending') }}
            </td>
          </tr>
        </tbody>
      </VTable>
      <div
        v-if="data.skipped_types.length"
        class="text-caption text-medium-emphasis mt-2"
      >
        {{ t('leaveClosing.skipped', { types: data.skipped_types.join(', ') }) }}
      </div>
    </VCardText>
  </VCard>
</template>
