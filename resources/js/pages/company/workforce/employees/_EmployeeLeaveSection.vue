<script setup>
// ADR-640 (W-C) — congés du collaborateur (lazy). Réutilise les endpoints existants (scopés W-D).
import { $api } from '@/utils/api'
import { displayLocale, formatDate } from '@/utils/datetime'
import StatusChip from '@/core/components/StatusChip.vue'
import DeclareAbsenceDialog from '@/components/workforce/DeclareAbsenceDialog.vue'
import { useCan } from '@/composables/useCan'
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
      <VTable v-if="requests.length" density="compact">
        <thead><tr><th>{{ t('employeeFile.period') }}</th><th>{{ t('employeeFile.type') }}</th><th>{{ t('employeeFile.status') }}</th></tr></thead>
        <tbody>
          <tr v-for="r in requests" :key="r.id">
            <td>{{ formatDate(r.date_from) }} – {{ formatDate(r.date_to) }}</td>
            <td>{{ r.leave_type?.name || r.leave_type_name || '—' }}</td>
            <td><StatusChip domain="leave" :status="r.status" size="x-small" /></td>
          </tr>
        </tbody>
      </VTable>
      <div v-else class="text-center text-disabled py-4">{{ t('employeeFile.noLeave') }}</div>
      <div class="d-flex gap-2 mt-3 flex-wrap">
        <VBtn variant="text" size="small" data-test="person-seeall-leave" append-icon="tabler-arrow-right" @click="router.push({ path: '/company/workforce/leave', query: { employee: employeeId } })">{{ t('employeeFile.seeAll') }}</VBtn>
        <VBtn variant="text" size="small" prepend-icon="tabler-calendar" @click="router.push({ path: '/company/workforce/leave/calendar', query: { employee: employeeId } })">{{ t('employeeFile.openCalendar') }}</VBtn>
      </div>
    </template>
  </div>
</template>
