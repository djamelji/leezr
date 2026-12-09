<script setup>
// ADR-640 (W-C) — shifts à venir du collaborateur (lazy).
// W-HR-UX-5 (P4) — action CONTEXTUELLE : programmer (et publier) un créneau pour CE collaborateur
// directement depuis sa fiche, sans aller chercher la création dans la grille planning.
import { $api } from '@/utils/api'
import { formatDate, wallHm } from '@/utils/datetime'
import StatusChip from '@/core/components/StatusChip.vue'
import { useAppToast } from '@/composables/useAppToast'

const props = defineProps({
  employeeId: { type: [String, Number], required: true },
  canManage: { type: Boolean, default: false },
  employeeName: { type: String, default: '' },
})
const { t } = useI18n()
const router = useRouter()
const { toast } = useAppToast()
const loading = ref(true)
const hm = w => (w ? wallHm(w) : '') // P0 présence : shift times are wall clock, shown as served
const shifts = ref([])
const leaves = ref([])
const absenceOn = s => {
  const d = String(s.date).slice(0, 10)
  const l = leaves.value.find(x => String(x.date_from).slice(0, 10) <= d && String(x.date_to).slice(0, 10) >= d)

  return l ? (l.start_time ? 'partial' : 'full') : null
}

const load = async () => {
  loading.value = true
  try {
    // ADR-823 : les créneaux À VENIR d'abord (la liste montrait les plus anciens, février compris)
    const d = await $api(`/workforce/planning/shifts?employee_id=${props.employeeId}&per_page=10&from=${new Date().toISOString().slice(0, 10)}`)
    shifts.value = d.data ?? d ?? []
    // ADR-910 R3 (GA-26) — a shift covered by an approved absence says so (it stayed « Publié » with no mark)
    const lv = await $api('/workforce/leaves', { query: { employee_id: props.employeeId, from: new Date().toISOString().slice(0, 10), per_page: 50 } }).catch(() => null)
    leaves.value = (lv?.data ?? lv ?? []).filter(l => ['approved', 'consumed'].includes(l.status))
  } catch { /* */ } finally { loading.value = false }
}
onMounted(load)

// ── Création contextuelle d'un créneau ───────────────────────
const dialog = ref(false)
const saving = ref(false)
const form = ref({ date: '', start: '09:00', end: '17:00', publish: true })

const openCreate = () => {
  form.value = { date: new Date(Date.now() + 86400000).toISOString().slice(0, 10), start: '09:00', end: '17:00', publish: true }
  dialog.value = true
}

const submit = async () => {
  saving.value = true
  try {
    const created = await $api('/workforce/planning/shifts', {
      method: 'POST',
      body: {
        employee_id: Number(props.employeeId),
        date: form.value.date,
        start_at: `${form.value.date}T${form.value.start}:00`,
        end_at: `${form.value.date}T${form.value.end}:00`,
        timezone: Intl.DateTimeFormat().resolvedOptions().timeZone,
      },
    })
    const shiftId = created?.id ?? created?.data?.id
    if (form.value.publish && shiftId)
      await $api('/workforce/planning/shifts/publish', { method: 'POST', body: { shift_ids: [shiftId] } })

    toast(t('employeeFile.shiftCreated'), 'success')
    dialog.value = false
    await load()
  } catch (e) {
    toast(e?.data?.message || t('common.error'), 'error')
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <div>
    <div v-if="canManage" class="d-flex justify-end mb-3">
      <VBtn size="small" color="primary" prepend-icon="tabler-calendar-plus" data-test="fiche-shift-add" @click="openCreate">
        {{ t('employeeFile.scheduleShift') }}
      </VBtn>
    </div>

    <VSkeletonLoader v-if="loading" type="table-row@3" />
    <template v-else>
      <VList v-if="shifts.length" density="compact" class="py-0" data-test="person-shifts">
        <VListItem v-for="s in shifts" :key="s.id" class="px-0">
          <template #prepend>
            <VAvatar color="primary" variant="tonal" rounded size="36" class="me-3">
              <VIcon icon="tabler-calendar-event" size="20" />
            </VAvatar>
          </template>
          <VListItemTitle class="text-capitalize">{{ formatDate(s.date) }}</VListItemTitle>
          <VListItemSubtitle>{{ s.start_at ? `${hm(s.start_at)} – ${hm(s.end_at)}` : '—' }}<span v-if="s.work_location?.name"> · {{ s.work_location.name }}</span></VListItemSubtitle>
          <template #append>
            <VChip
              v-if="absenceOn(s)"
              size="x-small"
              color="warning"
              label
              class="me-2"
              :data-test="`person-shift-absence-${s.id}`"
            >
              {{ t(`employeeFile.absence.${absenceOn(s)}`) }}
            </VChip>
            <StatusChip domain="shift" :status="s.status" size="x-small" />
          </template>
        </VListItem>
      </VList>
      <div v-else class="text-center text-disabled py-4">{{ t('employeeFile.noUpcomingShift') }}</div>
      <VBtn class="mt-3" variant="text" size="small" data-test="person-seeall-planning" append-icon="tabler-arrow-right" @click="router.push({ path: '/company/workforce/planning', query: employeeName ? { search: employeeName } : {} })">{{ t('employeeFile.seeAll') }}</VBtn>
    </template>

    <!-- Dialog : programmer un créneau pour ce collaborateur -->
    <VDialog v-model="dialog" max-width="460">
      <VCard>
        <VCardItem><VCardTitle>{{ t('employeeFile.scheduleShift') }}</VCardTitle></VCardItem>
        <VDivider />
        <VCardText>
          <AppDateField
            v-model="form.date"
            :label="t('employeeFile.date') + ' *'"
            data-test="fiche-shift-date"
            class="mb-3"
          />
          <VRow>
            <VCol cols="6">
              <AppTextField v-model="form.start" type="time" :label="t('employeeFile.start') + ' *'" data-test="fiche-shift-start" />
            </VCol>
            <VCol cols="6">
              <AppTextField v-model="form.end" type="time" :label="t('employeeFile.end') + ' *'" data-test="fiche-shift-end" />
            </VCol>
          </VRow>
          <VCheckbox v-model="form.publish" :label="t('employeeFile.publishNow')" density="compact" class="mt-1" />
        </VCardText>
        <VDivider />
        <VCardText class="d-flex justify-end gap-2">
          <VBtn variant="outlined" color="secondary" @click="dialog = false">{{ t('common.cancel') }}</VBtn>
          <VBtn color="primary" :loading="saving" :disabled="!form.date || !form.start || !form.end" data-test="fiche-shift-submit" @click="submit">
            {{ t('common.save') }}
          </VBtn>
        </VCardText>
      </VCard>
    </VDialog>
  </div>
</template>
