<script setup>
// ADR-962.81 (D5a) — open a disciplinary case from the facts chosen in the registry : the path (simplified only for a
// measure of the company scale that admits no interview ; interview otherwise), the planned measure, the internal
// grounds. The server reserves the facts atomically ; a refusal is said in words. Errors only after a send attempt,
// removed as soon as the field is corrected (Modern Web Guidance).
import AppDrawer from '@/components/app/AppDrawer.vue'
import { $api } from '@/utils/api'
import { useAppToast } from '@/composables/useAppToast'
import { formatDate } from '@/utils/datetime'

const props = defineProps({
  modelValue: { type: Boolean, default: false },
  employeeId: { type: [Number, String], required: true },
  facts: { type: Array, default: () => [] },
  scale: { type: Array, default: () => [] },
})

const emit = defineEmits(['update:modelValue', 'opened'])
const { t } = useI18n()
const { toast } = useAppToast()
const form = ref({ path: null, planned_sanction: null, summary: '' })
const errors = ref({})
const busy = ref(false)
const day = d => formatDate(d, { timeZone: 'UTC' })

watch(() => props.modelValue, open => { if (open) { form.value = { path: null, planned_sanction: null, summary: '' }; errors.value = {} } })
watch(form, v => {
  for (const k of Object.keys(errors.value)) if (String(v[k] ?? '').trim()) errors.value = { ...errors.value, [k]: undefined }
}, { deep: true })

const planned = computed(() => props.scale.find(s => s.code === form.value.planned_sanction))
const sanctionItems = computed(() => props.scale.map(s => ({ value: s.code, title: s.label, props: { subtitle: t(`discipline.cases.interviewNeed.${s.interview}`) } })))

const pathItems = computed(() => ['simplified', 'interview'].map(v => ({
  value: v,
  title: t(`discipline.cases.path.${v}`),
  props: { disabled: v === 'simplified' && planned.value && planned.value.interview !== 'optional' },
})))

watch(planned, p => { if (p && p.interview !== 'optional' && form.value.path === 'simplified') form.value.path = 'interview' })

async function send() {
  const e = {}
  if (!form.value.path) e.path = [t('discipline.errors.required')]
  if (form.value.path === 'simplified' && !form.value.planned_sanction) e.planned_sanction = [t('discipline.cases.simplifiedNeedsSanction')]
  if (!form.value.summary.trim()) e.summary = [t('discipline.errors.required')]
  errors.value = e
  if (Object.keys(e).length) return
  busy.value = true
  try {
    const r = await $api('/workforce/discipline-cases', { method: 'POST', body: { employee_id: Number(props.employeeId), fact_ids: props.facts.map(f => f.id), ...form.value } })

    toast(t('discipline.cases.done.opened'), 'success')
    emit('update:modelValue', false)
    emit('opened', r.case)
  }
  catch (err) {
    errors.value = err?.data?.errors || {}
    toast(err?.data?.message || Object.values(err?.data?.errors || {})[0]?.[0] || t('common.error'), 'error')
  }
  finally { busy.value = false }
}
</script>

<template>
  <AppDrawer
    :model-value="modelValue"
    :title="t('discipline.cases.openTitle')"
    :subtitle="t('discipline.cases.openSubtitle', { n: facts.length })"
    data-test="discipline-case-open-drawer"
    @update:model-value="v => emit('update:modelValue', v)"
  >
    <div class="d-flex flex-column gap-3">
      <div>
        <div
          v-for="f in facts"
          :key="f.id"
          class="text-body-2"
        >
          {{ f.nature_label }} · {{ day(f.occurred_on) }}
        </div>
      </div>
      <VAlert
        v-if="!scale.length"
        type="warning"
        variant="tonal"
        density="compact"
        :text="t('discipline.cases.noScale')"
        data-test="dc-no-scale"
      />
      <AppSelect
        v-model="form.planned_sanction"
        :items="sanctionItems"
        :label="t('discipline.cases.plannedLabel')"
        clearable
        :error-messages="errors.planned_sanction"
        data-test="dc-planned"
      />
      <AppSelect
        v-model="form.path"
        :items="pathItems"
        :label="t('discipline.cases.pathLabel')"
        :hint="planned && planned.interview !== 'optional' ? t('discipline.cases.interviewForced') : ''"
        persistent-hint
        :error-messages="errors.path"
        data-test="dc-path"
      />
      <AppTextarea
        v-model="form.summary"
        rows="3"
        :label="t('discipline.cases.summaryLabel')"
        :error-messages="errors.summary"
        data-test="dc-summary"
      />
      <VAlert
        type="info"
        variant="tonal"
        density="compact"
        :text="t('discipline.cases.reserveNotice')"
      />
      <div class="d-flex gap-2">
        <VBtn
          variant="text"
          @click="emit('update:modelValue', false)"
        >
          {{ t('common.cancel') }}
        </VBtn>
        <VBtn
          color="primary"
          :loading="busy"
          data-test="dc-open-send"
          @click="send"
        >
          {{ t('discipline.cases.openAction') }}
        </VBtn>
      </div>
    </div>
  </AppDrawer>
</template>
