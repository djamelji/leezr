<script setup>
// ADR-962.81 (D5a) — a disciplinary case : the facts it holds with their regulatory reading, its path, the dated
// convocation and the interview held (interview path), and its motivated exits (abandon before any engagement →
// facts released ; close without sanction → facts dismissed). Nothing is pronounced here (D5b). Errors appear only
// after a send attempt and leave as soon as the field is corrected (Modern Web Guidance).
import AppDrawer from '@/components/app/AppDrawer.vue'
import AppStatusChip from '@/components/app/AppStatusChip.vue'
import { $api } from '@/utils/api'
import { useAppToast } from '@/composables/useAppToast'
import { formatDate, formatDateTime, localIsoDate } from '@/utils/datetime'

const props = defineProps({
  modelValue: { type: Boolean, default: false },
  caseId: { type: Number, default: null },
})

const emit = defineEmits(['update:modelValue', 'changed'])
const { t } = useI18n()
const { toast } = useAppToast()
const c = ref(null)
const can = ref({})
const action = ref(null)
const form = ref({})
const errors = ref({})
const busy = ref(false)
const STATUS_TONE = { draft: 'info', abandoned: 'secondary', closed_without_sanction: 'secondary' }
const FACT_TONE = { eligible: 'warning', reserved: 'primary', sanctioned: 'error', time_barred: 'secondary', invalidated: 'secondary', dismissed: 'secondary' }
const day = d => formatDate(d, { timeZone: 'UTC' })
const today = localIsoDate(new Date())

async function load() {
  if (!props.caseId) return
  try {
    const r = await $api(`/workforce/discipline-cases/${props.caseId}`)

    c.value = r.case
    can.value = r.can || {}
  }
  catch { c.value = null }
}
watch(() => [props.modelValue, props.caseId], ([open]) => { if (open) { action.value = null; errors.value = {}; load() } }, { immediate: true })

const actions = computed(() => {
  if (!c.value || c.value.status !== 'draft' || !can.value.conduct) return []
  const out = []
  if (c.value.path === 'interview' && !c.value.convocation_sent_on) out.push('convoke')
  if (c.value.path === 'interview' && c.value.convocation_sent_on && !c.value.interview_held_on) out.push('interview')
  if (!c.value.convocation_sent_on) out.push('abandon')
  out.push('close')

  return out
})

function choose(a) {
  action.value = a
  errors.value = {}
  form.value = { sent_on: today, mode: 'hand_delivery_receipt', interview_on: '', held_on: today, report: '', reason: '' }
}

// an error leaves as soon as its field is corrected
watch(form, v => {
  for (const k of Object.keys(errors.value)) if (String(v[k] ?? '').trim()) errors.value = { ...errors.value, [k]: undefined }
}, { deep: true })

const REQUIRED = { convoke: ['sent_on', 'mode', 'interview_on'], interview: ['held_on', 'report'], abandon: ['reason'], close: ['reason'] }
async function send() {
  const a = action.value
  const missing = Object.fromEntries(REQUIRED[a].filter(k => !String(form.value[k] ?? '').trim()).map(k => [k, [t('discipline.errors.required')]]))

  errors.value = missing
  if (Object.keys(missing).length) return
  const body = { ...Object.fromEntries(REQUIRED[a].map(k => [k, form.value[k]])), expected_version: c.value.lock_version }

  busy.value = true
  try {
    const r = await $api(`/workforce/discipline-cases/${c.value.id}/${a}`, { method: 'POST', body })

    c.value = r.case
    action.value = null
    toast(t(`discipline.cases.done.${a}`), 'success')
    emit('changed')
  }
  catch (e) {
    errors.value = e?.data?.errors || {}
    toast(e?.data?.message || t('common.error'), 'error')
  }
  finally { busy.value = false }
}

const regulatory = f => (f.regulatory?.status === 'unavailable'
  ? t('discipline.regulatory.unavailable')
  : t(`discipline.regulatory.${f.regulatory.status}`, { date: day(f.regulatory.deadline) }))
</script>

<template>
  <AppDrawer
    :model-value="modelValue"
    :title="c ? t('discipline.cases.titleOf', { name: c.employee.name }) : ''"
    :subtitle="c ? c.path_label : ''"
    data-test="discipline-case-drawer"
    @update:model-value="v => emit('update:modelValue', v)"
  >
    <div
      v-if="c"
      class="d-flex flex-column gap-4"
    >
      <div class="d-flex flex-wrap align-center gap-2">
        <AppStatusChip
          :tone="STATUS_TONE[c.status]"
          :label="c.status_label"
          data-test="dc-status"
        />
        <span
          v-if="c.planned_label"
          class="text-body-2"
        >{{ t('discipline.cases.planned') }} : {{ c.planned_label }}</span>
      </div>
      <VAlert
        type="info"
        variant="tonal"
        density="compact"
        :text="t('discipline.cases.noPronouncement')"
      />
      <div>
        <div class="text-subtitle-2 mb-1">
          {{ t('discipline.cases.summary') }}
        </div>
        <div class="text-body-2">
          {{ c.summary }}
        </div>
      </div>

      <div>
        <div class="text-subtitle-2 mb-1">
          {{ t('discipline.cases.facts') }}
        </div>
        <div
          v-for="f in c.facts"
          :key="f.id"
          class="d-flex flex-wrap align-center justify-space-between gap-2 py-1"
          :data-test="`dc-fact-${f.id}`"
        >
          <div>
            <div class="text-body-2">
              {{ f.nature_label }} · {{ day(f.occurred_on) }}
            </div>
            <div class="text-caption text-medium-emphasis">
              {{ t('discipline.knownShort', { date: day(f.known_on) }) }} · {{ regulatory(f) }}
            </div>
          </div>
          <AppStatusChip
            :tone="FACT_TONE[f.state]"
            :label="f.state_label"
          />
        </div>
      </div>

      <div v-if="c.convocation_sent_on">
        <div class="text-subtitle-2 mb-1">
          {{ t('discipline.cases.convocation') }}
        </div>
        <div class="text-body-2">
          {{ t('discipline.cases.convocationLine', { sent: day(c.convocation_sent_on), interview: day(c.interview_on) }) }}
        </div>
        <div
          v-if="c.interview_held_on"
          class="text-body-2 mt-1"
          data-test="dc-interview-held"
        >
          {{ t('discipline.cases.interviewHeld', { date: day(c.interview_held_on) }) }} — {{ c.interview_report }}
        </div>
      </div>

      <VAlert
        v-if="c.close_reason"
        type="info"
        variant="tonal"
        :title="c.status_label"
        :text="c.close_reason"
      />

      <!-- actions -->
      <div
        v-if="actions.length"
        class="d-flex flex-wrap gap-2"
      >
        <VBtn
          v-for="a in actions"
          :key="a"
          size="small"
          :variant="action === a ? 'flat' : 'tonal'"
          :color="['abandon', 'close'].includes(a) ? 'secondary' : 'primary'"
          :data-test="`dc-action-${a}`"
          @click="choose(a)"
        >
          {{ t(`discipline.cases.action.${a}`) }}
        </VBtn>
      </div>
      <div
        v-if="action"
        class="d-flex flex-column gap-3"
        data-test="dc-form"
      >
        <template v-if="action === 'convoke'">
          <AppTextField
            v-model="form.sent_on"
            type="date"
            :max="today"
            :label="t('discipline.cases.sentOn')"
            :error-messages="errors.sent_on"
            data-test="dc-sent-on"
          />
          <AppSelect
            v-model="form.mode"
            :items="['hand_delivery_receipt', 'registered_mail'].map(v => ({ value: v, title: t(`discipline.notificationMode.${v}`) }))"
            :label="t('discipline.cases.mode')"
            :error-messages="errors.mode"
            data-test="dc-mode"
          />
          <AppTextField
            v-model="form.interview_on"
            type="date"
            :min="form.sent_on"
            :label="t('discipline.cases.interviewOn')"
            :error-messages="errors.interview_on"
            data-test="dc-interview-on"
          />
        </template>
        <template v-else-if="action === 'interview'">
          <AppTextField
            v-model="form.held_on"
            type="date"
            :max="today"
            :label="t('discipline.cases.heldOn')"
            :error-messages="errors.held_on"
            data-test="dc-held-on"
          />
          <AppTextarea
            v-model="form.report"
            rows="3"
            :label="t('discipline.cases.report')"
            :error-messages="errors.report"
            data-test="dc-report"
          />
        </template>
        <AppTextarea
          v-else
          v-model="form.reason"
          rows="2"
          :label="t(`discipline.cases.reason.${action}`)"
          :hint="t(`discipline.cases.effect.${action}`)"
          persistent-hint
          :error-messages="errors.reason"
          data-test="dc-reason"
        />
        <div class="d-flex gap-2">
          <VBtn
            variant="text"
            @click="action = null"
          >
            {{ t('common.cancel') }}
          </VBtn>
          <VBtn
            color="primary"
            :loading="busy"
            data-test="dc-send"
            @click="send"
          >
            {{ t('common.save') }}
          </VBtn>
        </div>
      </div>

      <div>
        <div class="text-subtitle-2 mb-1">
          {{ t('discipline.history') }}
        </div>
        <VTimeline
          density="compact"
          side="end"
          truncate-line="both"
        >
          <VTimelineItem
            v-for="(e, n) in c.events"
            :key="n"
            dot-color="primary"
            size="x-small"
          >
            <div class="text-body-2">
              {{ e.event_label }}
            </div>
            <div
              v-if="e.reason"
              class="text-caption"
            >
              « {{ e.reason }} »
            </div>
            <div class="text-caption text-medium-emphasis">
              {{ formatDateTime(e.at) }}
            </div>
          </VTimelineItem>
        </VTimeline>
      </div>
    </div>
  </AppDrawer>
</template>
