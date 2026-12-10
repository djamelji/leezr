<script setup>
// ADR-962.79 (D4) — declare a professional incident (manager on his reports, HR on anyone). The date of the facts and
// the date the employer learnt of them are distinct (the second is ENTERED, never deduced). What the employee is told is
// written apart from the internal description ; witnesses and non-communicable pieces are never shown to him.
// Composition of the stock (AppDrawer, App* fields, VFileInput) — no new component. Errors appear after a send attempt.
import AppDrawer from '@/components/app/AppDrawer.vue'
import { $api } from '@/utils/api'
import { useAppToast } from '@/composables/useAppToast'
import { localIsoDate } from '@/utils/datetime'

const props = defineProps({
  modelValue: { type: Boolean, default: false },
  employeeId: { type: [Number, String], required: true },
  employeeName: { type: String, default: '' },
})
const emit = defineEmits(['update:modelValue', 'declared'])
const { t } = useI18n()
const { toast } = useAppToast()
const CATEGORIES = ['customer', 'safety', 'equipment', 'conduct', 'instruction', 'other']
const today = localIsoDate(new Date())
const blank = () => ({ category: null, occurred_on: today, known_on: today, title: '', description: '', employee_summary: '', witnesses: '', files: [], communicable: false })
const form = ref(blank())
const errors = ref({})
const busy = ref(false)

watch(() => props.modelValue, v => { if (v) { form.value = blank(); errors.value = {} } })
// Modern Web Guidance (validate after interaction) — an error is shown after a send attempt and disappears as soon as
// its field is corrected (graceful recovery)
for (const k of ['category', 'occurred_on', 'known_on', 'title', 'description', 'employee_summary', 'files'])
  watch(() => form.value[k], () => { if (errors.value[k] || (k === 'files' && errors.value.documents)) errors.value = Object.fromEntries(Object.entries(errors.value).filter(([e]) => e !== k && !(k === 'files' && e === 'documents'))) })

async function send() {
  errors.value = {}
  const f = form.value
  const missing = {}
  for (const k of ['category', 'occurred_on', 'known_on', 'title', 'description', 'employee_summary'])
    if (!String(f[k] || '').trim()) missing[k] = [t('discipline.errors.required')]
  if (f.known_on && f.occurred_on && f.known_on < f.occurred_on) missing.known_on = [t('discipline.errors.knownBeforeFacts')]
  if (Object.keys(missing).length) { errors.value = missing; return }
  const body = new FormData()
  for (const k of ['category', 'occurred_on', 'known_on', 'title', 'description', 'employee_summary']) body.append(k, f[k])
  body.append('employee_id', props.employeeId)
  f.witnesses.split('\n').map(w => w.trim()).filter(Boolean).forEach((w, n) => body.append(`witnesses[${n}]`, w))
  const files = Array.isArray(f.files) ? f.files : (f.files ? [f.files] : [])
  files.forEach((file, n) => { body.append(`documents[${n}][file]`, file); body.append(`documents[${n}][communicable]`, f.communicable ? '1' : '0') })
  busy.value = true
  try {
    await $api('/workforce/work-incidents', { method: 'POST', body })
    toast(t('discipline.done.declared'), 'success')
    emit('update:modelValue', false)
    emit('declared')
  }
  catch (e) {
    errors.value = e?.data?.errors || {}
    toast(e?.data?.message || t('common.error'), 'error')
  }
  finally { busy.value = false }
}
</script>

<template>
  <AppDrawer
    :model-value="modelValue"
    :title="t('discipline.declare.title')"
    :subtitle="employeeName"
    :width="480"
    data-test="work-incident-declare-drawer"
    @update:model-value="v => emit('update:modelValue', v)"
  >
    <div class="d-flex flex-column gap-3">
      <AppSelect
        v-model="form.category"
        :items="CATEGORIES.map(c => ({ value: c, title: t(`discipline.category.${c}`) }))"
        :label="t('discipline.declare.category')"
        :error-messages="errors.category"
        data-test="wi-category"
      />
      <div class="d-flex gap-2">
        <AppTextField
          v-model="form.occurred_on"
          type="date"
          :max="today"
          :label="t('discipline.declare.occurredOn')"
          :error-messages="errors.occurred_on"
          data-test="wi-occurred-on"
        />
        <AppTextField
          v-model="form.known_on"
          type="date"
          :max="today"
          :label="t('discipline.declare.knownOn')"
          :error-messages="errors.known_on"
          data-test="wi-known-on"
        />
      </div>
      <div class="text-caption text-medium-emphasis">
        {{ t('discipline.declare.knownOnHint') }}
      </div>
      <AppTextField
        v-model="form.title"
        :label="t('discipline.declare.titleLabel')"
        maxlength="160"
        :error-messages="errors.title"
        data-test="wi-title"
      />
      <AppTextarea
        v-model="form.description"
        :label="t('discipline.declare.description')"
        :hint="t('discipline.declare.descriptionHint')"
        persistent-hint
        rows="3"
        :error-messages="errors.description"
        data-test="wi-description"
      />
      <AppTextarea
        v-model="form.employee_summary"
        :label="t('discipline.declare.employeeSummary')"
        :hint="t('discipline.declare.employeeSummaryHint')"
        persistent-hint
        rows="2"
        :error-messages="errors.employee_summary"
        data-test="wi-employee-summary"
      />
      <AppTextarea
        v-model="form.witnesses"
        :label="t('discipline.declare.witnesses')"
        :hint="t('discipline.declare.witnessesHint')"
        persistent-hint
        rows="2"
        data-test="wi-witnesses"
      />
      <VFileInput
        v-model="form.files"
        multiple
        :label="t('discipline.declare.files')"
        accept="application/pdf,image/jpeg,image/png"
        prepend-icon="tabler-paperclip"
        density="compact"
        :hint="t('discipline.declare.filesHint')"
        persistent-hint
        :error-messages="errors.documents"
        data-test="wi-files"
      />
      <VCheckbox
        v-model="form.communicable"
        density="compact"
        :label="t('discipline.declare.communicable')"
        data-test="wi-communicable"
      />
      <VAlert
        type="info"
        variant="tonal"
        density="compact"
      >
        {{ t('discipline.declare.notice') }}
      </VAlert>
      <div class="app-drawer-actions d-flex gap-2">
        <VBtn
          variant="text"
          @click="emit('update:modelValue', false)"
        >
          {{ t('common.cancel') }}
        </VBtn>
        <VBtn
          color="primary"
          :loading="busy"
          data-test="wi-send"
          @click="send"
        >
          {{ t('discipline.declare.send') }}
        </VBtn>
      </div>
    </div>
  </AppDrawer>
</template>
