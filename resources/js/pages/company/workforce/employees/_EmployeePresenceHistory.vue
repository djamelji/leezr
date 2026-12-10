<script setup>
// ADR-962.74 (D1) — the person's presence incidents (lateness, early departures, missed clock-in/out…), READ ONLY, in
// the employee file. Same endpoint and same perimeter as the time cockpit (server-scoped : the reader's time perimeter,
// never their own incidents) ; the detail opens the existing PresenceIncidentDrawer. No new data, no new rule.
import PresenceIncidentDrawer from '@/components/workforce/PresenceIncidentDrawer.vue'
import { $api } from '@/utils/api'
import { formatDate, localIsoDate } from '@/utils/datetime'

const props = defineProps({ employeeId: { type: [Number, String], required: true } })
const { t } = useI18n()
const items = ref([])
const loading = ref(false)
const open = ref(false)
const current = ref(null)
const days = ref(90)
const LIMIT = 300 // the server's page size for presence incidents

const load = async () => {
  loading.value = true
  try {
    const from = localIsoDate(new Date(Date.now() - days.value * 86400000)) // ADR-893 : the local calendar day
    const r = await $api('/workforce/planning/presence-incidents', { query: { employee_id: props.employeeId, status: 'all', from } })

    items.value = r.incidents || []
  }
  catch { items.value = [] }
  finally { loading.value = false }
}

watch([() => props.employeeId, days], load, { immediate: true })

const tone = i => (['regularised', 'dismissed'].includes(i.status) ? 'success' : (i.status === 'confirmed' ? 'secondary' : 'warning'))
const summary = computed(() => {
  const late = items.value.filter(i => i.type === 'late_arrival')

  return { total: items.value.length, late: late.length, lateMinutes: late.reduce((s, i) => s + (i.minutes || 0), 0), unjustified: items.value.filter(i => i.qualification === 'unjustified').length }
})
const show = i => { current.value = i.id; open.value = true }
</script>

<template>
  <div data-test="person-presence-history">
    <div class="d-flex align-center justify-space-between flex-wrap gap-2 mb-3">
      <h6 class="text-subtitle-1 font-weight-medium">
        {{ t('presenceHistory.title') }}
      </h6>
      <AppSelect
        v-model="days"
        :items="[30, 90, 365].map(d => ({ value: d, title: t('presenceHistory.lastDays', { n: d }) }))"
        density="compact"
        style="inline-size: 170px;"
        data-test="person-presence-period"
      />
    </div>
    <div
      v-if="items.length"
      class="text-body-2 text-medium-emphasis mb-2"
      data-test="person-presence-summary"
    >
      {{ t('presenceHistory.summary', summary) }}
    </div>
    <!-- ChatGPT review : a truncated list is never presented as the whole history -->
    <VAlert
      v-if="items.length >= LIMIT"
      type="warning"
      variant="tonal"
      density="compact"
      class="mb-2"
      data-test="person-presence-truncated"
    >
      {{ t('presenceHistory.truncated', { n: LIMIT }) }}
    </VAlert>
    <VTable
      v-if="items.length"
      density="compact"
    >
      <thead>
        <tr>
          <th>{{ t('presenceHistory.date') }}</th>
          <th>{{ t('presenceHistory.type') }}</th>
          <th>{{ t('presenceHistory.minutes') }}</th>
          <th>{{ t('presenceHistory.status') }}</th>
          <th>{{ t('presenceHistory.qualification') }}</th>
          <th />
        </tr>
      </thead>
      <tbody>
        <tr
          v-for="i in items"
          :key="i.id"
          :data-test="`person-presence-row-${i.id}`"
        >
          <td class="text-no-wrap">
            {{ formatDate(i.date, { timeZone: 'UTC' }) }}
          </td>
          <td>{{ i.type_label }}</td>
          <td>{{ i.minutes ?? '—' }}</td>
          <td>
            <VChip
              size="x-small"
              label
              variant="tonal"
              :color="tone(i)"
            >
              {{ i.status_label }}
            </VChip>
          </td>
          <td>{{ i.qualification_label || '—' }}</td>
          <td class="text-end">
            <VBtn
              size="small"
              variant="text"
              @click="show(i)"
            >
              {{ t('presenceHistory.open') }}
            </VBtn>
          </td>
        </tr>
      </tbody>
    </VTable>
    <div
      v-else-if="!loading"
      class="text-body-2 text-medium-emphasis"
      data-test="person-presence-empty"
    >
      {{ t('presenceHistory.empty') }}
    </div>
    <PresenceIncidentDrawer
      v-model="open"
      :incident-id="current"
      @changed="load"
    />
  </div>
</template>
