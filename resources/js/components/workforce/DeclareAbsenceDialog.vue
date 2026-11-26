<script setup>
// Finalisation Lot 3 (ADR-907) — ONE dialog to declare an absence for a person, from the person file and from the
// Absences page (the planning, the HR view and Temps & pointages go through the « Journée » panel : same engine,
// WorkDayService::declareAbsence). Full day, a range of full days, or hours ; a type without balance ; a reason ; an
// optional supporting document (fail-closed antivirus : the server says when it cannot receive it).
import AppDateField from '@/components/app/AppDateField.vue'
import AppDialog from '@/components/app/AppDialog.vue'
import { useAppToast } from '@/composables/useAppToast'
import { $api } from '@/utils/api'

const props = defineProps({
  modelValue: { type: Boolean, default: false },
  employeeId: { type: [Number, String], default: null }, // null = chosen in the dialog (Absences page)
})
const emit = defineEmits(['update:modelValue', 'declared'])
const open = computed({ get: () => props.modelValue, set: v => emit('update:modelValue', v) })
const { t } = useI18n()
const { toast } = useAppToast()
const today = () => new Date().toISOString().slice(0, 10)
const people = ref([])
const types = ref([])
const busy = ref(false)
const file = ref(null)
const form = ref({})
const errText = e => Object.values(e?.data?.errors || {})[0]?.[0] || e?.data?.message || t('common.error')
const reset = () => { form.value = { employee_id: props.employeeId ? Number(props.employeeId) : null, mode: 'day', date: today(), date_to: today(), from: '', to: '', leave_type_id: null, reason: '' }; file.value = null }
const loadTypes = async () => {
  if (!form.value.employee_id || !form.value.date) return
  const day = await $api(`/workforce/employees/${form.value.employee_id}/workday`, { query: { date: form.value.date } }).catch(() => null)
  types.value = day?.absence_types || []
  if (!types.value.some(x => x.id === form.value.leave_type_id)) form.value.leave_type_id = types.value[0]?.id ?? null
}
watch(open, async v => {
  if (!v) return
  reset()
  if (!props.employeeId && !people.value.length)
    people.value = await $api('/workforce/employees', { query: { per_page: 500 } }).then(r => Array.isArray(r) ? r : (r?.data || [])).catch(() => [])
  await loadTypes()
})
watch(() => [form.value.employee_id, form.value.date], loadTypes)

const selectedType = computed(() => types.value.find(x => x.id === form.value.leave_type_id) || null)
// C (ADR-909) — hours on a type that does not accept them : explained, never converted ; the types that do are proposed
const acceptsHours = x => !x?.durations || (x.durations.includes('partial') && !['days', 'half_days'].includes(x.counting_unit))
const hoursConflict = computed(() => form.value.mode === 'hours' && selectedType.value && !acceptsHours(selectedType.value))
// ADR-910 R3 (GA-23) — only types REALLY counted in hours / minutes are suggested (never maternity for one hour)
const hoursTypes = computed(() => types.value.filter(x => acceptsHours(x) && ['minutes', 'hours'].includes(x.counting_unit)))
const fileLabel = computed(() => t(selectedType.value?.justification === 'required' ? 'absenceDialog.fileExpected' : 'absenceDialog.file'))
const submit = async () => {
  busy.value = true
  try {
    const f = form.value
    const body = { date: f.date, leave_type_id: f.leave_type_id, reason: f.reason,
      ...(f.mode === 'hours' ? { from: f.from, to: f.to } : {}), ...(f.mode === 'range' ? { date_to: f.date_to } : {}) }
    const r = await $api(`/workforce/employees/${f.employee_id}/workday/absence`, { method: 'POST', body })
    let note = r.pending_validation ? t('absenceDialog.pendingValidation') : t('absenceDialog.declared') // ADR-910 R2 : the type's validator decides
    if (file.value) {
      const fd = new FormData()
      fd.append('file', Array.isArray(file.value) ? file.value[0] : file.value)
      try { await $api(`/workforce/absences/${r.leave_request_id}/justification`, { method: 'POST', body: fd }); note = t('absenceDialog.declaredJustified') }
      catch (e) { toast(errText(e), 'warning') }
    }
    toast(note, 'success')
    if (r.outside_planning) toast(t('absenceDialog.outsidePlanning'), 'warning') // ADR-910 R3 (GA-27)
    emit('declared', { leaveRequestId: r.leave_request_id, employeeId: f.employee_id })
    open.value = false
  }
  catch (e) { toast(errText(e), 'error') }
  finally { busy.value = false }
}
</script>

<template>
  <AppDialog
    v-model="open"
    :title="t('absenceDialog.title')"
    :subtitle="t('absenceDialog.subtitle')"
  >
    <AppAutocomplete
      v-if="!employeeId"
      v-model="form.employee_id"
      :items="people.map(p => ({ value: p.id, title: `${p.first_name} ${p.last_name}` }))"
      :label="t('absenceDialog.employee')"
      class="mb-3"
      data-test="absence-dialog-employee"
    />
    <!-- ADR-910 R3 (GA-23) — full width, each choice its share : the labels never overlap -->
    <VBtnToggle
      v-model="form.mode"
      mandatory
      divided
      variant="outlined"
      color="primary"
      class="mb-3 w-100"
      data-test="absence-dialog-mode"
    >
      <VBtn
        value="day"
        class="flex-1-1"
      >
        {{ t('absenceDialog.day') }}
      </VBtn>
      <VBtn
        value="range"
        class="flex-1-1"
      >
        {{ t('absenceDialog.range') }}
      </VBtn>
      <VBtn
        value="hours"
        class="flex-1-1"
      >
        {{ t('absenceDialog.hours') }}
      </VBtn>
    </VBtnToggle>
    <VRow dense>
      <VCol :cols="form.mode === 'range' ? 6 : 12">
        <AppDateField
          v-model="form.date"
          :label="form.mode === 'range' ? t('absenceDialog.from') : t('absenceDialog.date')"
          data-test="absence-dialog-date"
        />
      </VCol>
      <VCol
        v-if="form.mode === 'range'"
        cols="6"
      >
        <AppDateField
          v-model="form.date_to"
          :min="form.date"
          :label="t('absenceDialog.to')"
          data-test="absence-dialog-date-to"
        />
      </VCol>
      <template v-if="form.mode === 'hours'">
        <VCol cols="6">
          <AppTextField
            v-model="form.from"
            type="time"
            :label="t('absenceDialog.fromTime')"
            data-test="absence-dialog-from"
          />
        </VCol>
        <VCol cols="6">
          <AppTextField
            v-model="form.to"
            type="time"
            :label="t('absenceDialog.toTime')"
            data-test="absence-dialog-to"
          />
        </VCol>
      </template>
    </VRow>
    <AppSelect
      v-model="form.leave_type_id"
      :items="types.map(x => ({ value: x.id, title: x.name }))"
      :label="t('absenceDialog.type')"
      :no-data-text="t('absenceDialog.noType')"
      class="my-3"
      data-test="absence-dialog-type"
    />
    <VAlert
      v-if="hoursConflict"
      type="warning"
      variant="tonal"
      density="compact"
      class="mb-3"
      data-test="absence-dialog-hours-conflict"
    >
      {{ t('absenceDialog.hoursConflict', { type: selectedType.name }) }}
      <div
        v-if="hoursTypes.length"
        class="d-flex flex-wrap gap-2 mt-2"
      >
        <VBtn
          v-for="x in hoursTypes"
          :key="x.id"
          size="x-small"
          variant="tonal"
          :data-test="`absence-dialog-suggest-${x.id}`"
          @click="form.leave_type_id = x.id"
        >
          {{ x.name }}
        </VBtn>
      </div>
      <div v-else>
        {{ t('absenceDialog.noHoursType') }}
      </div>
    </VAlert>
    <!-- Finalisation 2 — the type's policy, applied at once (the file is opened whatever the document's state) -->
    <div
      v-if="selectedType?.justification"
      class="text-caption mb-3"
      :class="selectedType.justification === 'required' ? 'text-warning' : 'text-medium-emphasis'"
      data-test="absence-dialog-policy"
    >
      {{ t(`absenceDialog.policy.${selectedType.justification}`, { hours: selectedType.delay_hours ?? '—' }) }}
    </div>
    <AppTextField
      v-model="form.reason"
      :label="t('absenceDialog.reason')"
      class="mb-3"
      data-test="absence-dialog-reason"
    />
    <VFileInput
      v-model="file"
      :label="fileLabel"
      accept="application/pdf,image/jpeg,image/png"
      prepend-icon="tabler-paperclip"
      density="compact"
      :hint="t('absenceDialog.fileHint')"
      persistent-hint
      data-test="absence-dialog-file"
    />
    <div class="d-flex justify-end gap-2 mt-4">
      <VBtn
        variant="outlined"
        @click="open = false"
      >
        {{ t('common.cancel') }}
      </VBtn>
      <VBtn
        color="primary"
        :loading="busy"
        :disabled="!form.employee_id || !form.leave_type_id || hoursConflict || (form.reason || '').trim().length < 3"
        data-test="absence-dialog-save"
        @click="submit"
      >
        {{ t('absenceDialog.save') }}
      </VBtn>
    </div>
  </AppDialog>
</template>
