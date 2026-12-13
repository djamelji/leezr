<script setup>
// ADR-962.81 (D5a) — a disciplinary case : the facts it holds with their regulatory reading, its path, the dated
// convocation and the interview held (interview path), and its motivated exits (abandon before any engagement →
// facts released ; close without sanction → facts dismissed). Nothing is pronounced here (D5b). Errors appear only
// after a send attempt and leave as soon as the field is corrected (Modern Web Guidance).
// ADR-962.82 (D5b1) — the decision (versioned ; four eyes : another authorised person approves THAT version), what
// blocks pronouncing today (validated rules only, said in words), the pronouncement (simplified path : with its
// notification), the notification (admitted mode, letter, proof of sending), the receipt, the pieces, the antecedents.
import AppDrawer from '@/components/app/AppDrawer.vue'
import AppStatusChip from '@/components/app/AppStatusChip.vue'
import { $api } from '@/utils/api'
import { openApiFile } from '@/utils/pdf'
import { useAppToast } from '@/composables/useAppToast'
import { formatDate, formatDateTime, localIsoDate } from '@/utils/datetime'
import { useModuleHistory } from '@/composables/useModuleHistory'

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
const STATUS_TONE = { draft: 'info', abandoned: 'secondary', closed_without_sanction: 'secondary', pronounced: 'error' }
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

const { readOnly } = useModuleHistory() // P3-c : an archived module's history is read-only

const actions = computed(() => {
  const x = c.value
  if (!x || readOnly.value) return []
  const out = []
  const letters = (x.letters?.available || []).filter(p => (p === 'convocation' ? can.value.conduct : can.value.decide))
  if (letters.length) out.push('prepareLetter')
  if (x.status === 'draft') {
    const heard = x.path === 'simplified' || !!x.interview_held_on
    if (can.value.conduct && x.path === 'interview' && !x.convocation_sent_on) out.push('convoke')
    if (can.value.conduct && x.path === 'interview' && x.convocation_sent_on && !x.interview_held_on) out.push('interview')
    if (can.value.decide && heard) out.push('decide')
    if (can.value.decide && x.four_eyes && x.decision && !x.decision.approved && x.decision.decided_by !== can.value.me) out.push('approve')
    if (can.value.decide && x.decision && (x.path === 'interview' || can.value.notify)) out.push('pronounce')
    if (can.value.conduct && !x.convocation_sent_on) out.push('abandon')
    if (can.value.conduct) out.push('close')
  }
  if (x.sanction && can.value.notify) {
    if (x.sanction.status === 'pronounced') out.push('notify')
    if (x.sanction.status === 'notified' && !x.sanction.received_on) out.push('receipt')
  }
  if (x.sanction && x.sanction.status !== 'cancelled' && can.value.decide) out.push('cancelSanction')

  return out
})

const together = computed(() => action.value === 'pronounce' && c.value?.path === 'simplified')
const FILES = ['letter', 'send_proof', 'proof']

// ADR-962.83 — letters prepared from the document engine (proposals to review) : fields per purpose, preview, then
// usable at convocation / notification / cancellation instead of an uploaded file
const LETTER_FIELDS = { convocation: ['place', 'signatory_name', 'signatory_title', 'interview_on', 'interview_time', 'interview_place'],
  sanction: ['place', 'signatory_name', 'signatory_title', 'motivation'], cancellation: ['place', 'signatory_name', 'signatory_title', 'motivation'] }

const SIGNATURE_KEY = 'leezr.discipline.letter.signature' // place and signatory are remembered : never asked twice
const letterPurposes = computed(() => (c.value?.letters?.available || []).filter(p => (p === 'convocation' ? can.value.conduct : can.value.decide)))
const PURPOSE_OF = { convoke: 'convocation', notify: 'sanction', cancelSanction: 'cancellation' }

const prepared = computed(() => {
  const p = action.value === 'pronounce' ? (together.value ? 'sanction' : null) : PURPOSE_OF[action.value]

  return p ? c.value?.letters?.usable?.[p] || null : null
})

const usePrepared = computed(() => !!prepared.value && form.value.use_prepared)
const previewHtml = ref('')
async function preview() {
  const purpose = form.value.purpose
  const missing = Object.fromEntries(LETTER_FIELDS[purpose].filter(k => !String(form.value[k] ?? '').trim()).map(k => [k, [t('discipline.errors.required')]]))

  errors.value = missing
  if (Object.keys(missing).length) return
  busy.value = true
  try {
    previewHtml.value = (await $api(`/workforce/discipline-cases/${c.value.id}/letters/preview`, { method: 'POST', body: Object.fromEntries(['purpose', ...LETTER_FIELDS[purpose]].map(k => [k, form.value[k]])) })).html
  }
  catch (e) {
    errors.value = e?.data?.errors || {}
    toast(e?.data?.message || t('common.error'), 'error')
  }
  finally { busy.value = false }
}

function choose(a) {
  action.value = a
  errors.value = {}
  form.value = { sent_on: today, mode: c.value?.notification_modes?.[0] || 'hand_delivery_receipt', interview_on: '', held_on: today, report: '', reason: '',
    sanction: c.value?.decision?.sanction || c.value?.planned_sanction || null, decision_text: c.value?.decision?.text || '', pronounced_on: today,
    received_on: today, letter: null, send_proof: null, proof: null, category: null, explanation: '',
    purpose: letterPurposes.value[0] || null, place: '', signatory_name: '', signatory_title: '', interview_time: '', interview_place: '', motivation: '', use_prepared: true,
    ...JSON.parse(localStorage.getItem(SIGNATURE_KEY) || '{}') }
  previewHtml.value = ''
}
watch(() => form.value.purpose, () => { previewHtml.value = '' })

// an error leaves as soon as its field is corrected
watch(form, v => {
  for (const k of Object.keys(errors.value)) if (FILES.includes(k) ? v[k] : String(v[k] ?? '').trim()) errors.value = { ...errors.value, [k]: undefined }
}, { deep: true })

const REQUIRED = { convoke: ['sent_on', 'mode', 'interview_on'], interview: ['held_on', 'report'], abandon: ['reason'], close: ['reason'],
  decide: ['sanction', 'decision_text'], approve: [], notify: ['mode', 'sent_on', 'letter'], receipt: ['received_on'], cancelSanction: ['category', 'explanation'], removeFact: ['fact_id', 'reason'] }

const OPTIONAL = { notify: ['send_proof'], receipt: ['proof'], cancelSanction: ['letter'] }
const URL = { cancelSanction: 'cancel-sanction', prepareLetter: 'letters', removeFact: 'remove-fact' }
async function send() {
  const a = action.value
  let keys = a === 'pronounce' ? (together.value ? ['pronounced_on', 'mode', 'sent_on', 'letter'] : ['pronounced_on'])
    : a === 'prepareLetter' ? ['purpose', ...LETTER_FIELDS[form.value.purpose] || []] : REQUIRED[a]
  if (usePrepared.value) keys = keys.filter(k => k !== 'letter')
  const missing = Object.fromEntries(keys.filter(k => (FILES.includes(k) ? !form.value[k] : !String(form.value[k] ?? '').trim())).map(k => [k, [t('discipline.errors.required')]]))

  errors.value = missing
  if (Object.keys(missing).length) return
  const all = [...keys, ...(OPTIONAL[a] || []).filter(k => !(usePrepared.value && k === 'letter')), ...(together.value ? ['send_proof'] : [])]
  const extra = usePrepared.value ? { prepared_letter_id: prepared.value.id } : {}
  let body
  if (all.some(k => FILES.includes(k))) { // pieces : multipart
    body = new FormData()
    for (const k of all) {
      const v = Array.isArray(form.value[k]) ? form.value[k][0] : form.value[k]
      if (v) body.append(k, v)
    }
    for (const [k, v] of Object.entries(extra)) body.append(k, v)
  }
  else {
    const version = a === 'approve' ? { decision_version: c.value.decision.version } : { expected_version: a === 'cancelSanction' ? c.value.sanction.lock_version : c.value.lock_version }

    body = { ...Object.fromEntries(all.filter(k => form.value[k] !== null).map(k => [k, form.value[k]])), ...(a === 'prepareLetter' ? {} : version), ...extra }
  }

  busy.value = true
  try {
    const r = await $api(`/workforce/discipline-cases/${c.value.id}/${URL[a] || a}`, { method: 'POST', body })

    c.value = r.case
    if (a === 'prepareLetter') localStorage.setItem(SIGNATURE_KEY, JSON.stringify({ place: form.value.place, signatory_name: form.value.signatory_name, signatory_title: form.value.signatory_title }))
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
        <AppStatusChip
          v-if="c.automatic"
          tone="info"
          :label="t('discipline.automation.origin', { version: c.automatic.rule_version })"
          data-test="dc-automatic"
        />
        <span
          v-if="c.planned_label"
          class="text-body-2"
        >{{ t('discipline.cases.planned') }} : {{ c.planned_label }}</span>
      </div>
      <VAlert
        v-if="c.other_open_cases"
        type="info"
        variant="tonal"
        density="compact"
        :text="t('discipline.cases.otherOpen', { n: c.other_open_cases })"
        data-test="dc-other-open"
      />
      <!-- the sanction, once pronounced -->
      <VAlert
        v-if="c.sanction"
        type="error"
        variant="tonal"
        :title="`${c.sanction.label} — ${c.sanction.status_label}`"
        data-test="dc-sanction"
      >
        <div>{{ t('discipline.cases.pronouncedOn', { date: day(c.sanction.pronounced_on) }) }}</div>
        <div v-if="c.sanction.notified_on">
          {{ t('discipline.cases.notifiedOn', { date: day(c.sanction.notified_on), mode: t(`discipline.notificationMode.${c.sanction.notification_mode}`) }) }}
        </div>
        <div v-if="c.sanction.received_on">
          {{ t('discipline.cases.receivedOn', { date: day(c.sanction.received_on) }) }}
        </div>
        <div
          v-if="c.sanction.status === 'cancelled'"
          class="mt-1"
          data-test="dc-cancelled"
        >
          {{ t('discipline.cases.cancelledOn', { date: formatDateTime(c.sanction.cancelled_at), category: c.sanction.cancel_category_label }) }}
          <div class="text-body-2">
            {{ c.sanction.cancel_reason }}
          </div>
        </div>
      </VAlert>
      <!-- what blocks pronouncing today : validated rules only, said in words -->
      <VAlert
        v-else-if="c.readiness && c.decision"
        :type="c.readiness.blocking.length ? 'warning' : 'success'"
        variant="tonal"
        :title="c.readiness.blocking.length ? t('discipline.cases.blockedTitle') : t('discipline.cases.readyTitle')"
        data-test="dc-readiness"
      >
        <ul
          v-if="c.readiness.blocking.length"
          class="ps-4"
        >
          <li
            v-for="(b, n) in c.readiness.blocking_labels"
            :key="n"
          >
            {{ b }}
          </li>
        </ul>
        <div v-if="c.readiness.earliest">
          {{ t('discipline.cases.window', { from: day(c.readiness.earliest), to: day(c.readiness.latest) }) }}
        </div>
      </VAlert>
      <div
        v-if="c.decision"
        data-test="dc-decision"
      >
        <div class="text-subtitle-2 mb-1">
          {{ t('discipline.cases.decisionTitle', { label: c.decision.label }) }}
        </div>
        <div class="text-body-2">
          {{ c.decision.text }}
        </div>
        <div
          v-if="c.four_eyes"
          class="text-caption text-medium-emphasis mt-1"
          data-test="dc-approval"
        >
          {{ c.decision.approved ? t('discipline.cases.approved') : t('discipline.cases.awaitingApproval') }}
        </div>
      </div>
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
          <div class="d-flex align-center gap-1">
            <AppStatusChip
              :tone="FACT_TONE[f.state]"
              :label="f.state_label"
            />
            <VBtn
              v-if="!readOnly && c.status === 'draft' && can.conduct && f.case_id === c.id"
              size="small"
              variant="text"
              color="secondary"
              :data-test="`dc-remove-fact-${f.id}`"
              @click="choose('removeFact'); form.fact_id = f.id"
            >
              {{ t('discipline.cases.removeFact') }}
            </VBtn>
          </div>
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
          :disabled="busy"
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
        <template v-if="action === 'prepareLetter'">
          <AppSelect
            v-model="form.purpose"
            :items="letterPurposes.map(v => ({ value: v, title: t(`discipline.cases.letterPurpose.${v}`) }))"
            :label="t('discipline.cases.letterPurposeLabel')"
            :error-messages="errors.purpose"
            data-test="dc-letter-purpose"
          />
          <VAlert
            type="info"
            variant="tonal"
            density="compact"
            :text="t('discipline.cases.letterModelNotice')"
          />
          <template v-if="form.purpose === 'convocation'">
            <AppTextField
              v-model="form.interview_on"
              type="date"
              :min="today"
              :label="t('discipline.cases.interviewOn')"
              :error-messages="errors.interview_on"
              data-test="dc-letter-interview-on"
            />
            <AppTextField
              v-model="form.interview_time"
              type="time"
              :label="t('discipline.cases.interviewTime')"
              :error-messages="errors.interview_time"
              data-test="dc-letter-interview-time"
            />
            <AppTextField
              v-model="form.interview_place"
              :label="t('discipline.cases.interviewPlace')"
              :error-messages="errors.interview_place"
              data-test="dc-letter-interview-place"
            />
          </template>
          <AppTextarea
            v-else
            v-model="form.motivation"
            rows="4"
            :label="t('discipline.cases.letterMotivation')"
            :hint="t('discipline.cases.letterMotivationHint')"
            persistent-hint
            :error-messages="errors.motivation"
            data-test="dc-letter-motivation"
          />
          <AppTextField
            v-model="form.place"
            :label="t('discipline.cases.letterPlace')"
            :error-messages="errors.place"
            data-test="dc-letter-place"
          />
          <AppTextField
            v-model="form.signatory_name"
            :label="t('discipline.cases.signatoryName')"
            :error-messages="errors.signatory_name"
            data-test="dc-letter-signatory-name"
          />
          <AppTextField
            v-model="form.signatory_title"
            :label="t('discipline.cases.signatoryTitle')"
            :error-messages="errors.signatory_title"
            data-test="dc-letter-signatory-title"
          />
          <VBtn
            variant="tonal"
            :loading="busy"
            prepend-icon="tabler-eye"
            data-test="dc-letter-preview"
            @click="preview"
          >
            {{ t('discipline.cases.letterPreview') }}
          </VBtn>
        </template>
        <template v-else-if="action === 'convoke'">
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
          <VCheckbox
            v-if="prepared"
            v-model="form.use_prepared"
            :label="t('discipline.cases.usePrepared', { name: prepared.name })"
            density="compact"
            hide-details
            data-test="dc-use-prepared"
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
        <template v-else-if="action === 'decide'">
          <AppSelect
            v-model="form.sanction"
            :items="(c.scale || []).map(s => ({ value: s.code, title: s.label }))"
            :label="t('discipline.cases.decisionMeasure')"
            :error-messages="errors.sanction"
            data-test="dc-decision-sanction"
          />
          <AppTextarea
            v-model="form.decision_text"
            rows="4"
            :label="t('discipline.cases.decisionText')"
            :error-messages="errors.decision_text"
            data-test="dc-decision-text"
          />
          <div
            v-if="c.four_eyes && c.decision"
            class="text-caption text-medium-emphasis"
          >
            {{ t('discipline.cases.changeVoids') }}
          </div>
        </template>
        <div
          v-else-if="action === 'approve'"
          class="text-body-2"
        >
          {{ t('discipline.cases.approveText', { label: c.decision.label }) }}
        </div>
        <template v-else-if="action === 'cancelSanction'">
          <AppSelect
            v-model="form.category"
            :items="c.cancel_categories || []"
            :label="t('discipline.cases.cancelCategory')"
            :error-messages="errors.category"
            data-test="dc-cancel-category"
          />
          <AppTextarea
            v-model="form.explanation"
            rows="3"
            :label="t('discipline.cases.cancelExplanation')"
            :error-messages="errors.explanation"
            data-test="dc-cancel-explanation"
          />
          <VCheckbox
            v-if="prepared"
            v-model="form.use_prepared"
            :label="t('discipline.cases.usePrepared', { name: prepared.name })"
            density="compact"
            hide-details
            data-test="dc-use-prepared"
          />
          <VFileInput
            v-if="!usePrepared"
            v-model="form.letter"
            accept="application/pdf"
            :label="t('discipline.cases.cancelLetter')"
            :error-messages="errors.letter"
            prepend-icon=""
            prepend-inner-icon="tabler-file-text"
            data-test="dc-cancel-letter"
          />
          <VAlert
            type="warning"
            variant="tonal"
            density="compact"
            :text="t('discipline.cases.cancelNotice')"
          />
        </template>
        <template v-else-if="['pronounce', 'notify', 'receipt'].includes(action)">
          <AppTextField
            v-if="action === 'pronounce'"
            v-model="form.pronounced_on"
            type="date"
            :max="today"
            :label="t('discipline.cases.pronouncedOnLabel')"
            :error-messages="errors.pronounced_on"
            data-test="dc-pronounced-on"
          />
          <template v-if="action === 'notify' || together">
            <AppSelect
              v-model="form.mode"
              :items="(c.notification_modes || []).map(v => ({ value: v, title: t(`discipline.notificationMode.${v}`) }))"
              :label="t('discipline.cases.notifyMode')"
              :error-messages="errors.mode"
              data-test="dc-notify-mode"
            />
            <AppTextField
              v-model="form.sent_on"
              type="date"
              :max="today"
              :label="t('discipline.cases.notifySentOn')"
              :error-messages="errors.sent_on"
              data-test="dc-notify-sent-on"
            />
            <VCheckbox
              v-if="prepared"
              v-model="form.use_prepared"
              :label="t('discipline.cases.usePrepared', { name: prepared.name })"
              density="compact"
              hide-details
              data-test="dc-use-prepared"
            />
            <VFileInput
              v-if="!usePrepared"
              v-model="form.letter"
              accept="application/pdf"
              :label="t('discipline.cases.letter')"
              :error-messages="errors.letter"
              prepend-icon=""
              prepend-inner-icon="tabler-file-text"
              data-test="dc-letter"
            />
            <VFileInput
              v-model="form.send_proof"
              accept="application/pdf,image/png,image/jpeg"
              :label="t('discipline.cases.sendProof')"
              :error-messages="errors.send_proof"
              prepend-icon=""
              prepend-inner-icon="tabler-receipt"
              data-test="dc-send-proof"
            />
          </template>
          <template v-if="action === 'receipt'">
            <AppTextField
              v-model="form.received_on"
              type="date"
              :max="today"
              :label="t('discipline.cases.receivedOnLabel')"
              :error-messages="errors.received_on"
              data-test="dc-received-on"
            />
            <VFileInput
              v-model="form.proof"
              accept="application/pdf,image/png,image/jpeg"
              :label="t('discipline.cases.receiptProof')"
              :error-messages="errors.proof"
              prepend-icon=""
              prepend-inner-icon="tabler-receipt"
              data-test="dc-receipt-proof"
            />
          </template>
          <VAlert
            v-if="action === 'pronounce'"
            type="warning"
            variant="tonal"
            density="compact"
            :text="t(together ? 'discipline.cases.pronounceTogether' : 'discipline.cases.pronounceNotice')"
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

      <div v-if="c.documents?.length">
        <div class="text-subtitle-2 mb-1">
          {{ t('discipline.cases.pieces') }}
        </div>
        <div
          v-for="d in c.documents"
          :key="d.id"
          class="text-body-2"
        >
          <a
            href="#"
            :data-test="`dc-doc-${d.kind}`"
            @click.prevent="openApiFile(`/workforce/discipline-cases/${c.id}/documents/${d.id}`).catch(() => {})"
          >{{ t(`discipline.cases.pieceKind.${d.kind}`) }} — {{ d.name }}</a>
        </div>
      </div>
      <div data-test="dc-antecedents">
        <div class="text-subtitle-2 mb-1">
          {{ t('discipline.cases.antecedents') }}
        </div>
        <div
          v-if="!c.antecedents?.length"
          class="text-body-2 text-medium-emphasis"
        >
          {{ t('discipline.cases.noAntecedent') }}
        </div>
        <div
          v-for="a in c.antecedents"
          :key="a.id"
          class="text-body-2"
        >
          {{ a.label }} · {{ day(a.pronounced_on) }} —
          <span class="text-medium-emphasis">{{ a.invocable === null ? t('discipline.cases.invocableUncertified') : (a.invocable ? t('discipline.cases.invocable') : t('discipline.cases.notInvocable')) }}</span>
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
    <!-- the letter preview : the exact HTML the engine renders, sandboxed (no script) — as the exit documents -->
    <VDialog
      :model-value="!!previewHtml"
      max-width="860"
      @update:model-value="v => { if (!v) previewHtml = '' }"
    >
      <VCard :title="t('discipline.cases.letterPreview')">
        <VCardText>
          <iframe
            :srcdoc="previewHtml"
            sandbox=""
            :title="t('discipline.cases.letterPreview')"
            class="w-100 border rounded"
            style="block-size: 65vh;"
            data-test="dc-letter-frame"
          />
        </VCardText>
        <VCardActions>
          <VSpacer />
          <VBtn @click="previewHtml = ''">
            {{ t('common.close') }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>
  </AppDrawer>
</template>
