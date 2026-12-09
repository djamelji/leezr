<script setup>
// ADR-640 (W-C) — congés du collaborateur (lazy). Réutilise les endpoints existants (scopés W-D).
import { $api } from '@/utils/api'
import { displayLocale, formatDate } from '@/utils/datetime'
import StatusChip from '@/core/components/StatusChip.vue'
import DeclareAbsenceDialog from '@/components/workforce/DeclareAbsenceDialog.vue'
import { useCan } from '@/composables/useCan'
import DecisionList from '@/components/workforce/DecisionList.vue'
import { useDecisionsStore } from '@/core/stores/decisions'
import { useAuthStore } from '@/core/stores/auth'
import { formatDays } from '@/utils/workUnits'
const props = defineProps({ employeeId: { type: [String, Number], required: true } })
const { t } = useI18n()
const router = useRouter()
const loading = ref(true)
const requests = ref([])
const balances = ref([])
// Lot 3 — declare an absence for this person from the file (leave approval right, perimeter checked by the server)
const declareOpen = ref(false)
const { can } = useCan()
const canDeclare = computed(() => can('workforce.leave_approve'))
const reload = async () => {
  try {
    const [r, b] = await Promise.all([
      $api(`/workforce/leaves?employee_id=${props.employeeId}&per_page=10`),
      $api(`/workforce/employees/${props.employeeId}/leave-balances`),
    ])
    requests.value = r.data ?? r ?? []
    balances.value = b?.balances ?? b ?? []
  } catch { /* scope / module handled */ } finally { loading.value = false }
}
onMounted(reload)

// ADR-962.19 (C-024 P4) — the requests waiting for a decision on THIS person, decided here : the rows of « À décider »
// (same endpoints, same rules, same perimeter) ; nothing shown without the right to decide.
const decisions = useDecisionsStore()
const { locale } = useI18n()
onMounted(() => decisions.ensure(useAuthStore().currentCompanyId))
const toDecide = computed(() => decisions.items.filter(i => i.type === 'leave' && Number(i.employee?.id) === Number(props.employeeId)))
watch(() => decisions.items.length, () => reload()) // a decision taken here : the history follows

// a partial absence says its hours ; a day count says the real duration
const hm = v => (v ? String(v).slice(0, 5) : '')
const when = r => {
  const same = String(r.date_from).slice(0, 10) === String(r.date_to).slice(0, 10)
  const dates = same ? formatDate(r.date_from) : `${formatDate(r.date_from)} – ${formatDate(r.date_to)}`

  return r.start_time ? `${dates} · ${hm(r.start_time)}–${hm(r.end_time)}` : dates
}
const duration = r => (r.days_count_hundredths ? formatDays(r.days_count_hundredths, t, locale.value) : '')
</script>
<template>
  <div>
    <div class="d-flex justify-end mb-2">
      <VBtn
        v-if="canDeclare"
        size="small"
        variant="tonal"
        prepend-icon="tabler-calendar-x"
        data-test="person-declare-absence"
        @click="declareOpen = true"
      >
        {{ t('absenceDialog.title') }}
      </VBtn>
    </div>
    <DeclareAbsenceDialog
      v-model="declareOpen"
      :employee-id="employeeId"
      @declared="reload"
    />
    <VSkeletonLoader v-if="loading" type="table-row@3" />
    <template v-else>
      <!-- ADR-823 : soldes réels (cache du registre), lisibles d'un coup d'œil -->
      <VRow v-if="balances.length" class="mb-2" data-test="person-leave-balances">
        <VCol v-for="(b, i) in balances" :key="i" cols="12" sm="6" md="4">
          <div class="pa-3 rounded border">
            <div class="text-caption text-medium-emphasis">{{ b.leave_type_name || b.type || b.code }}</div>
            <div class="text-h6">{{ ((b.available_hundredths ?? b.available ?? 0) / 100).toLocaleString(displayLocale(), { maximumFractionDigits: 2 }) }} {{ t('employeeFile.days') }}</div>
          </div>
        </VCol>
      </VRow>
      <!-- ADR-962.19 — to decide first (when the reader may decide), then the history ; a list that reads on a phone -->
      <div
        v-if="toDecide.length"
        class="mb-3"
        data-test="person-leave-to-decide"
      >
        <div class="text-overline text-medium-emphasis">
          {{ t('employeeFile.leaveToDecide') }}
        </div>
        <DecisionList
          :items="toDecide"
          test-id="person-leave-decisions"
        />
      </div>
      <VList
        v-if="requests.length"
        density="compact"
        class="pa-0"
        data-test="person-leave-history"
      >
        <VListItem
          v-for="r in requests"
          :key="r.id"
          class="px-0"
        >
          <VListItemTitle class="text-body-1">
            {{ r.leave_type?.name || r.leave_type_name || '—' }}
          </VListItemTitle>
          <VListItemSubtitle>
            {{ when(r) }}<span v-if="duration(r)"> · {{ duration(r) }}</span>
          </VListItemSubtitle>
          <template #append>
            <StatusChip
              domain="leave"
              :status="r.status"
              size="x-small"
            />
          </template>
        </VListItem>
      </VList>
      <div v-else class="text-center text-disabled py-4">{{ t('employeeFile.noLeave') }}</div>
      <div class="d-flex gap-2 mt-3 flex-wrap">
        <VBtn variant="text" size="small" data-test="person-seeall-leave" append-icon="tabler-arrow-right" @click="router.push({ path: '/company/workforce/leave', query: { employee: employeeId } })">{{ t('employeeFile.seeAll') }}</VBtn>
        <VBtn variant="text" size="small" prepend-icon="tabler-calendar" @click="router.push({ path: '/company/workforce/leave/calendar', query: { employee: employeeId } })">{{ t('employeeFile.openCalendar') }}</VBtn>
      </div>
    </template>
  </div>
</template>
