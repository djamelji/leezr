<script setup>
// ADR-910 R3 (GA-09) — the queue of absence files for HR and managers : documents to review, late, expected, refused,
// authorizations not decided. Each line opens THE absence file (documents, review, complement, authorization,
// extension, stoppage / AT-MP, history) — no detour through a day panel. The deadlines task says when it does not run.
import AbsenceFileDrawer from '@/components/workforce/AbsenceFileDrawer.vue'
import { $api } from '@/utils/api'

const { t, locale } = useI18n()
const STATES = ['to_review', 'late', 'expected', 'refused', 'undecided']
const COLORS = { to_review: 'primary', late: 'error', expected: 'warning', refused: 'error', undecided: 'secondary' }
const route = useRoute()
// ADR-962.27 : a row of « À traiter » opens the queue on its state (`?state=to_review|undecided`)
const state = ref(STATES.includes(route.query.state) ? route.query.state : null)
const data = ref(null)
const loading = ref(false)
const fileOpen = ref(false)
const fileId = ref(null)

const load = async () => {
  loading.value = true
  data.value = await $api('/workforce/absences', { query: state.value ? { state: state.value } : {} }).catch(() => null)
  loading.value = false
}

watch(state, load, { immediate: true })

const open = id => { fileId.value = id; fileOpen.value = true }
const dt = v => (v ? new Date(v).toLocaleDateString(locale.value, { day: 'numeric', month: 'short' }) : '')
const dtt = v => (v ? new Date(v).toLocaleString(locale.value, { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }) : '')
const period = r => (r.date_from === r.date_to ? dt(r.date_from) : `${dt(r.date_from)} → ${dt(r.date_to)}`) + (r.start_time ? ` · ${r.start_time}–${r.end_time}` : '')

const headers = computed(() => [
  { title: t('absenceQueue.columns.employee'), key: 'employee' },
  { title: t('absenceQueue.columns.absence'), key: 'type', sortable: false },
  { title: t('absenceQueue.columns.document'), key: 'justification', sortable: false },
  { title: t('absenceQueue.columns.authorization'), key: 'authorization', sortable: false },
  { title: '', key: 'actions', sortable: false, align: 'end' },
])

defineExpose({ load })
</script>

<template>
  <div data-test="absence-queue">
    <VAlert
      v-if="data && data.scanner_ready === false"
      type="error"
      variant="tonal"
      density="compact"
      class="mb-4"
      data-test="absence-queue-scanner"
    >
      {{ t('absenceQueue.scannerOff') }}
    </VAlert>
    <VAlert
      v-if="data && !data.automation.running"
      type="warning"
      variant="tonal"
      density="compact"
      class="mb-4"
      data-test="absence-queue-automation"
    >
      {{ data.automation.last_run_at ? t('absenceQueue.automationLate', { at: dtt(data.automation.last_run_at) }) : t('absenceQueue.automationNever') }}
    </VAlert>
    <div class="d-flex flex-wrap gap-2 mb-4">
      <VChip
        color="primary"
        :variant="state === null ? 'flat' : 'tonal'"
        label
        data-test="absence-queue-all"
        @click="state = null"
      >
        {{ t('absenceQueue.all') }}
      </VChip>
      <VChip
        v-for="s in STATES"
        :key="s"
        :color="COLORS[s]"
        :variant="state === s ? 'flat' : 'tonal'"
        label
        :data-test="`absence-queue-filter-${s}`"
        @click="state = s"
      >
        {{ t(`absenceQueue.states.${s}`) }} · {{ data?.counts?.[s] ?? 0 }}
      </VChip>
    </div>
    <VCard>
      <VDataTable
        :headers="headers"
        :items="data?.rows || []"
        :loading="loading"
        :no-data-text="t('absenceQueue.empty')"
        density="comfortable"
        items-per-page="25"
      >
        <template #item.type="{ item }">
          <div class="font-weight-medium">
            {{ item.type }}
          </div>
          <div class="text-caption text-medium-emphasis">
            {{ period(item) }}
          </div>
        </template>
        <template #item.justification="{ item }">
          <VChip
            size="small"
            label
            :color="item.justification === 'late' || item.justification === 'refused' || item.overdue ? 'error' : item.justification === 'submitted' ? 'primary' : undefined"
          >
            {{ t(`absenceQueue.justification.${item.justification}`) }}
          </VChip>
          <div
            v-if="item.due && ['expected', 'late', 'refused'].includes(item.justification)"
            class="text-caption text-medium-emphasis"
          >
            {{ t('absenceQueue.due', { at: dtt(item.due) }) }}
          </div>
        </template>
        <template #item.authorization="{ item }">
          <span class="text-body-2">{{ t(`absenceQueue.authorization.${item.authorization || 'none'}`) }}</span>
        </template>
        <template #item.actions="{ item }">
          <VBtn
            size="small"
            variant="tonal"
            :data-test="`absence-queue-open-${item.id}`"
            @click="open(item.id)"
          >
            {{ t('absenceQueue.open') }}
          </VBtn>
        </template>
      </VDataTable>
    </VCard>
    <AbsenceFileDrawer
      v-model="fileOpen"
      :leave-id="fileId"
      @changed="load"
    />
  </div>
</template>
