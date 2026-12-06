<script setup>
// ADR-941 (ADR-937 P2-A) — « Préparer le départ » : four steps on the ADR-940 engine, adapted to the motif.
// 1 motif & dates · 2 what to regularise · 3 financial preparation (known / to compute in P2-B, never invented) · 4 summary.
// Sub-component of the person file — no definePage. The server re-checks everything (motif rules, notice, owner).
import AppStepper from '@core/components/AppStepper.vue'
import ExitSettlementTable from './_ExitSettlementTable.vue'
import ExitDocumentsPanel from './_ExitDocumentsPanel.vue'
import { $api } from '@/utils/api'
import { displayLocale } from '@/utils/datetime'

const props = defineProps({
  isDialogVisible: { type: Boolean, default: false },
  employeeId: { type: Number, default: null },
  // schedule | correct : the preparation (ADR-941) ; ADR-943 : the exit journey once recorded, opened at a step —
  // journey (the departure) | settlement (financial items) | documents (exit documents) | finalize
  mode: { type: String, default: 'schedule' },
  progress: { type: Object, default: null }, // ADR-943 : { situation, settlement (counts), documents (counts), followUps }
  departure: { type: Object, default: null },
  ownerSuccessors: { type: Array, default: null },
})
const emit = defineEmits(['update:isDialogVisible', 'saved', 'settlement-changed', 'change-departure'])
const { t } = useI18n()

const KINDS = ['resignation', 'dismissal', 'end_of_fixed_term', 'conventional_break', 'trial_period_end', 'retirement', 'other']
const blank = () => ({ end_kind: 'resignation', termination_date: '', reason: '', notified_at: '', interview_at: '', agreement_signed_at: '', homologation_at: '',
  notice_decision: null, cancel_future_shifts: false, access_policy: 'suspend_at_exit', access_until: '', owner_successor_user_id: null })
const form = ref(blank())
const step = ref(0)
const preview = ref(null)
const loading = ref(false)
const saving = ref(false)
const error = ref('')

const JOURNEY = { journey: 0, settlement: 1, documents: 2, finalize: 3 }
const isJourney = computed(() => props.mode in JOURNEY) // ADR-943 : one journey — departure → financial items → documents → finalisation
const items = computed(() => (isJourney.value ? ['departure', 'finance', 'documents', 'finalize'].map(k => ({ title: t(`departureAssistant.journey.short.${k}`) }))
  : ['motif', 'regularise', 'finance', 'summary'].map(k => ({ title: t(`departureAssistant.steps.${k}`) })))) // titles only : the four steps fit the dialog
const fields = computed(() => preview.value?.fields || {})
const fmt = d => (d ? new Date(`${d}T00:00:00`).toLocaleDateString(displayLocale()) : '—')
const dayAfter = d => { if (!d) return null; const x = new Date(`${d}T00:00:00`); x.setDate(x.getDate() + 1)

  return x.toISOString().slice(0, 10) }
const money = (cents, cur) => (cents == null ? '—' : new Intl.NumberFormat(displayLocale(), { style: 'currency', currency: cur || 'EUR' }).format(cents / 100))

watch(() => props.isDialogVisible, open => {
  if (!open) return
  error.value = ''
  step.value = isJourney.value ? JOURNEY[props.mode] : 0
  const d = props.departure || {}
  form.value = props.mode === 'correct'
    ? { ...blank(), ...Object.fromEntries(Object.entries({ ...d, ...(d.details || {}) }).filter(([k]) => k in blank()).map(([k, v]) => [k, v ?? ''])) }
    : blank()
  form.value.cancel_future_shifts = !!form.value.cancel_future_shifts
  load()
})

let timer = null
watch(() => [form.value.end_kind, form.value.termination_date, form.value.notified_at], () => { clearTimeout(timer); timer = setTimeout(load, 300) })

async function load() {
  if (!props.employeeId || isJourney.value) return
  loading.value = true
  try {
    const q = new URLSearchParams(Object.entries({ end_kind: form.value.end_kind, termination_date: form.value.termination_date, notified_at: form.value.notified_at }).filter(([, v]) => v))
    preview.value = await $api(`/workforce/employees/${props.employeeId}/departure/preview?${q}`)
    if (!form.value.termination_date && preview.value?.suggested_date) form.value.termination_date = preview.value.suggested_date // fixed-term end : the contract's date
  }
  catch { preview.value = null }
  finally { loading.value = false }
}

const shortened = computed(() => !!preview.value?.notice?.shortened)
const stepValid = computed(() => {
  const f = form.value
  if (step.value === 0) {
    const required = Object.entries(fields.value).filter(([, r]) => r).every(([k]) => !!f[k])

    return !!f.termination_date && !!f.reason.trim() && required && (!shortened.value || !!f.notice_decision)
      && (!props.ownerSuccessors || !!f.owner_successor_user_id)
  }
  if (step.value === 1) return f.access_policy !== 'keep_until' || !!f.access_until

  return true
})

const impactLines = computed(() => {
  const i = preview.value?.impacts
  if (!i) return []

  return [
    { key: 'shifts', n: i.shifts_after?.count || 0, icon: 'tabler-calendar-event' },
    { key: 'leave', n: i.leave_after?.count || 0, icon: 'tabler-beach' },
    { key: 'timesheets', n: i.timesheets_open || 0, icon: 'tabler-clock-check' },
    { key: 'punches', n: i.open_punches || 0, icon: 'tabler-fingerprint' },
    { key: 'amendments', n: i.open_amendments || 0, icon: 'tabler-file-pencil' },
    { key: 'drafts', n: i.draft_contracts || 0, icon: 'tabler-file-text' },
  ]
})
// ADR-943 — « Finaliser la sortie » : what is done and what remains ; the documents still to hand over are a follow-up
// obligation, never a condition of the HR situation (the departure applies at its date)
const checklist = computed(() => {
  const p = props.progress || {}
  const xs = p.settlement || {}
  const docs = p.documents || {}
  const open = (xs.not_computable || 0) + (xs.to_check || 0) + (xs.computed || 0)
  const former = p.situation?.situation === 'former'

  return [
    { key: 'departure', done: true, title: t('departureAssistant.journey.departure'), text: former ? t('departureAssistant.journey.applied', { date: fmt(props.departure?.termination_date) }) : t('departureAssistant.journey.scheduled', { date: fmt(dayAfter(props.departure?.termination_date)) }) },
    { key: 'finance', done: open === 0 && !(xs.to_transmit || 0), title: t('departureAssistant.journey.finance'),
      text: open || xs.to_transmit ? t('departureAssistant.journey.financeOpen', { open, transmit: xs.to_transmit || 0 }) : t('departureAssistant.journey.financeDone', { n: xs.transmitted || 0 }) },
    { key: 'documents', done: !!docs.total && docs.handed_over === docs.total, title: t('departureAssistant.journey.documents'),
      text: t('departureAssistant.journey.documentsLine', { handed: docs.handed_over || 0, total: docs.total || 0 }) },
    { key: 'access', done: true, title: t('departureAssistant.journey.access'),
      text: props.departure?.access_policy === 'keep_until' ? t('departureAssistant.summary.accessKept', { date: fmt(props.departure?.access_until) }) : t('departureAssistant.summary.accessClosed') },
    ...(p.followUps || []).map((f, i) => ({ key: `follow-${i}`, done: false, title: t('departureAssistant.journey.followUp'), text: f })),
  ]
})
const finalized = computed(() => checklist.value.every(c => c.done) && props.progress?.situation?.situation === 'former')
const pendingValidations = computed(() => (preview.value?.validations || []).filter(v => !v.done || v.key === 'final_pay'))

async function save() {
  saving.value = true
  error.value = ''
  try {
    const f = form.value
    const body = { end_kind: f.end_kind, termination_date: f.termination_date, reason: f.reason, notice_decision: f.notice_decision || undefined,
      cancel_future_shifts: f.cancel_future_shifts, access_policy: f.access_policy, access_until: f.access_policy === 'keep_until' ? f.access_until : undefined,
      owner_successor_user_id: f.owner_successor_user_id || undefined }
    for (const k of Object.keys(fields.value)) body[k] = f[k] || undefined
    await $api(`/workforce/employees/${props.employeeId}/departure`, { method: props.mode === 'correct' ? 'PUT' : 'POST', body })
    emit('update:isDialogVisible', false)
    emit('saved', props.mode)
  }
  catch (e) {
    error.value = Object.values(e?.data?.errors || {})[0]?.[0] || e?.data?.message || t('common.error')
  }
  finally { saving.value = false }
}
</script>

<template>
  <VDialog
    :model-value="isDialogVisible"
    max-width="920"
    :fullscreen="$vuetify.display.xs"
    scrollable
    @update:model-value="v => emit('update:isDialogVisible', v)"
  >
    <VCard data-test="departure-assistant">
      <VCardItem>
        <VCardTitle>{{ t(isJourney ? 'departureAssistant.journey.title' : (mode === 'correct' ? 'people.departure.change' : 'people.departure.prepare')) }}</VCardTitle>
        <template #append>
          <VBtn
            icon
            variant="text"
            size="small"
            :aria-label="t('common.close')"
            @click="emit('update:isDialogVisible', false)"
          >
            <VIcon icon="tabler-x" />
          </VBtn>
        </template>
      </VCardItem>
      <VCardText>
        <template v-if="true">
          <AppStepper
            v-if="!$vuetify.display.xs"
            v-model:current-step="step"
            :items="items"
            :is-active-step-valid="isJourney ? undefined : stepValid"
            class="mb-6"
            data-test="departure-stepper"
          />
          <div
            v-else
            class="mb-4"
            data-test="departure-step-compact"
          >
            <div class="text-caption text-medium-emphasis">
              {{ t('departureAssistant.stepOf', { n: step + 1, total: items.length }) }}
            </div>
            <div class="text-h6">
              {{ items[step].title }}
            </div>
            <VProgressLinear
              :model-value="((step + 1) / items.length) * 100"
              color="primary"
              rounded
              class="mt-2"
            />
          </div>
        </template>

        <!-- 1. Motif et dates -->
        <!-- ADR-943 : the exit journey (the departure is recorded) -->
        <template v-if="isJourney">
          <div
            v-if="step === 0"
            data-test="journey-step-departure"
          >
            <VList density="compact">
              <VListItem prepend-icon="tabler-calendar">
                <VListItemTitle class="text-wrap">
                  {{ t('departureAssistant.summary.kind', { kind: t(`departureAssistant.kind.${departure?.end_kind || 'other'}`) }) }}
                </VListItemTitle>
              </VListItem>
              <VListItem prepend-icon="tabler-calendar-check">
                <VListItemTitle class="text-wrap">
                  {{ t('departureAssistant.summary.dates', { last: fmt(departure?.termination_date), effect: fmt(dayAfter(departure?.termination_date)) }) }}
                </VListItemTitle>
              </VListItem>
              <VListItem
                v-if="departure?.notice?.required_end"
                prepend-icon="tabler-hourglass"
              >
                <VListItemTitle class="text-wrap">
                  {{ t('departureAssistant.journey.notice', { end: fmt(departure.notice.required_end), decision: departure.notice_decision ? t(`departureAssistant.journey.decision.${departure.notice_decision}`) : t('departureAssistant.journey.decision.worked') }) }}
                </VListItemTitle>
              </VListItem>
              <VListItem prepend-icon="tabler-key">
                <VListItemTitle class="text-wrap">
                  {{ departure?.access_policy === 'keep_until' ? t('departureAssistant.summary.accessKept', { date: fmt(departure.access_until) }) : t('departureAssistant.summary.accessClosed') }}
                </VListItemTitle>
              </VListItem>
            </VList>
            <VBtn
              v-if="progress?.canChange"
              variant="tonal"
              size="small"
              class="mt-2"
              data-test="journey-change-departure"
              @click="emit('change-departure')"
            >
              {{ t('people.departure.change') }}
            </VBtn>
          </div>
          <ExitSettlementTable
            v-else-if="step === 1"
            :employee-id="employeeId"
            @changed="emit('settlement-changed')"
          />
          <ExitDocumentsPanel
            v-else-if="step === 2"
            :employee-id="employeeId"
            @changed="emit('settlement-changed')"
          />
          <div
            v-else
            data-test="journey-step-finalize"
          >
            <VAlert
              :type="finalized ? 'success' : 'info'"
              variant="tonal"
              density="compact"
              class="mb-3"
              data-test="journey-final-state"
            >
              {{ finalized ? t('departureAssistant.journey.finalized') : t('departureAssistant.journey.remaining', { n: checklist.filter(c => !c.done).length }) }}
            </VAlert>
            <VList density="compact">
              <VListItem
                v-for="c in checklist"
                :key="c.key"
                :data-test="`journey-check-${c.key}`"
              >
                <template #prepend>
                  <VIcon
                    :icon="c.done ? 'tabler-circle-check' : 'tabler-circle-dashed'"
                    :color="c.done ? 'success' : 'warning'"
                  />
                </template>
                <VListItemTitle class="text-wrap">
                  {{ c.title }}
                </VListItemTitle>
                <VListItemSubtitle class="text-wrap">
                  {{ c.text }}
                </VListItemSubtitle>
              </VListItem>
            </VList>
            <p class="text-body-2 text-medium-emphasis mt-2">
              {{ t('departureAssistant.journey.followUpHint') }}
            </p>
          </div>
        </template>
        <template v-else>
        <div
          v-if="step === 0"
          data-test="departure-step-motif"
        >
          <AppSelect
            v-model="form.end_kind"
            :items="KINDS.map(k => ({ value: k, title: t(`departureAssistant.kind.${k}`) }))"
            :label="t('departureAssistant.kindLabel')"
            data-test="departure-kind"
          />
          <p class="text-body-2 text-medium-emphasis mt-1 mb-3">
            {{ t(`departureAssistant.kindHint.${form.end_kind}`) }}
          </p>
          <VRow>
            <VCol
              cols="12"
              sm="6"
            >
              <AppTextField
                v-model="form.termination_date"
                type="date"
                :label="t('people.departure.lastDay') + ' *'"
                data-test="departure-date"
              />
            </VCol>
            <VCol
              v-for="(required, field) in fields"
              :key="field"
              cols="12"
              sm="6"
            >
              <AppTextField
                v-model="form[field]"
                type="date"
                :label="t(`departureAssistant.field.${field}`) + (required ? ' *' : '')"
                :data-test="`departure-${field}`"
              />
            </VCol>
          </VRow>
          <VAlert
            v-if="preview?.notice && preview.notice.status !== 'unknown'"
            :type="shortened ? 'warning' : 'info'"
            variant="tonal"
            density="compact"
            class="mt-3"
            data-test="departure-notice"
          >
            {{ shortened ? t('departureAssistant.noticeShort', { date: fmt(preview.notice.required_end) }) : t('departureAssistant.noticeOk', { date: fmt(preview.notice.required_end) }) }}
          </VAlert>
          <AppSelect
            v-if="shortened"
            v-model="form.notice_decision"
            class="mt-3"
            :items="['gross_misconduct', 'waived_by_employer', 'agreed_by_both'].map(k => ({ value: k, title: t(`people.actions.noticeDecision.${k}`) }))"
            :label="t('people.actions.noticeDecisionLabel') + ' *'"
            data-test="departure-notice-decision"
          />
          <AppTextarea
            v-model="form.reason"
            class="mt-3"
            rows="2"
            :label="t('departureAssistant.reason') + ' *'"
            data-test="departure-reason"
          />
          <AppSelect
            v-if="ownerSuccessors"
            v-model="form.owner_successor_user_id"
            class="mt-3"
            :items="ownerSuccessors.map(m => ({ value: m.user_id, title: m.name }))"
            :label="t('people.departure.ownerSuccessor') + ' *'"
            :hint="t('people.departure.ownerSuccessorHint')"
            persistent-hint
            data-test="departure-owner-successor"
          />
        </div>

        <!-- 2. Éléments à régulariser -->
        <div
          v-else-if="step === 1"
          data-test="departure-step-regularise"
        >
          <p class="text-body-2 text-medium-emphasis mb-3">
            {{ t('departureAssistant.regulariseHint', { date: fmt(form.termination_date) }) }}
          </p>
          <VList density="compact">
            <VListItem
              v-for="line in impactLines"
              :key="line.key"
              :prepend-icon="line.icon"
              :data-test="`departure-impact-${line.key}`"
            >
              <VListItemTitle class="text-wrap">{{ t(`departureAssistant.impact.${line.key}`, { n: line.n }) }}</VListItemTitle>
              <template #append>
                <VChip
                  size="small"
                  :color="line.n ? 'warning' : 'success'"
                  variant="tonal"
                >
                  {{ line.n ? t('departureAssistant.toHandle') : t('departureAssistant.nothing') }}
                </VChip>
              </template>
            </VListItem>
          </VList>
          <VCheckbox
            v-if="preview?.impacts?.shifts_after?.count"
            v-model="form.cancel_future_shifts"
            :label="t('departureAssistant.cancelShifts')"
            data-test="departure-cancel-shifts"
          />
          <VAlert
            type="info"
            variant="tonal"
            density="compact"
            class="my-3"
          >
            {{ t('departureAssistant.keptForRegularisation') }}
          </VAlert>
          <template v-if="preview?.has_account">
            <AppSelect
              v-model="form.access_policy"
              :items="['suspend_at_exit', 'keep_until'].map(k => ({ value: k, title: t(`people.departure.access.${k}`) }))"
              :label="t('people.departure.accessLabel')"
              :hint="t('departureAssistant.accessHint')"
              persistent-hint
              data-test="departure-access"
            />
            <AppTextField
              v-if="form.access_policy === 'keep_until'"
              v-model="form.access_until"
              class="mt-3"
              type="date"
              :label="t('people.departure.accessUntilLabel') + ' *'"
              data-test="departure-access-until"
            />
          </template>
        </div>

        <!-- 3. Préparation financière (P2-A : éléments connus ; calculs en P2-B) -->
        <div
          v-else-if="step === 2"
          data-test="departure-step-finance"
        >
          <!-- ADR-942 : once the departure is recorded, the settlement itself (amounts, origin, state, actions) -->
          <ExitSettlementTable
            v-if="mode !== 'schedule'"
            :employee-id="employeeId"
            @changed="emit('settlement-changed')"
          />
          <template v-else>
          <VAlert
            type="info"
            variant="tonal"
            density="compact"
            class="mb-3"
          >
            {{ t('departureAssistant.settlementAfterSave') }}
          </VAlert>
          <h6 class="text-h6 mb-2">
            {{ t('departureAssistant.known') }}
          </h6>
          <VList density="compact">
            <VListItem
              v-for="k in preview?.finance?.known || []"
              :key="k.key"
              :data-test="`departure-known-${k.key}`"
            >
              <VListItemTitle>{{ t(`departureAssistant.knownItem.${k.key}`) }}</VListItemTitle>
              <VListItemSubtitle v-if="k.key === 'seniority'" class="text-wrap">
                {{ t('departureAssistant.seniority', { y: k.value.years, m: k.value.months }) }}
              </VListItemSubtitle>
              <VListItemSubtitle v-else-if="k.key === 'leave_balance'" class="text-wrap">
                {{ k.value.length ? k.value.map(b => `${b.type} : ${b.available_days} j`).join(' · ') : t('departureAssistant.noBalance') }}
              </VListItemSubtitle>
              <VListItemSubtitle v-else-if="k.key === 'pay_basis'" class="text-wrap">
                <span v-if="k.restricted">{{ t('departureAssistant.restricted') }}</span>
                <span v-else-if="!k.value">{{ t('departureAssistant.payUnknown') }}</span>
                <span v-else-if="k.value?.compensation_type === 'hourly'">{{ t('departureAssistant.hourly', { v: money(k.value.hourly_rate_cents, k.value.currency) }) }}</span>
                <span v-else>{{ t('departureAssistant.monthly', { v: money(k.value?.base_salary_cents, k.value?.currency) }) }}</span>
              </VListItemSubtitle>
            </VListItem>
          </VList>
          <h6 class="text-h6 mt-4 mb-2">
            {{ t('departureAssistant.toCompute') }}
          </h6>
          <VList density="compact">
            <VListItem
              v-for="k in preview?.finance?.to_compute || []"
              :key="k.key"
              :data-test="`departure-compute-${k.key}`"
            >
              <VListItemTitle class="text-wrap">{{ t(`departureAssistant.computeItem.${k.key}`) }}</VListItemTitle>
              <template #append>
                <VChip
                  size="small"
                  variant="tonal"
                >
                  {{ t('departureAssistant.later') }}
                </VChip>
              </template>
            </VListItem>
          </VList>
          </template>
        </div>

        <!-- 4. Récapitulatif et confirmation -->
        <div
          v-else
          data-test="departure-step-summary"
        >
          <VList density="compact">
            <VListItem prepend-icon="tabler-calendar">
              <VListItemTitle>{{ t('departureAssistant.summary.kind', { kind: t(`departureAssistant.kind.${form.end_kind}`) }) }}</VListItemTitle>
            </VListItem>
            <VListItem prepend-icon="tabler-calendar-check">
              <VListItemTitle>{{ t('departureAssistant.summary.dates', { last: fmt(form.termination_date), effect: fmt(dayAfter(form.termination_date)) }) }}</VListItemTitle>
            </VListItem>
            <VListItem prepend-icon="tabler-file-off">
              <VListItemTitle>{{ t('departureAssistant.summary.contract') }}</VListItemTitle>
            </VListItem>
            <VListItem
              v-if="preview?.has_account"
              prepend-icon="tabler-key"
            >
              <VListItemTitle>
                {{ form.access_policy === 'keep_until' ? t('departureAssistant.summary.accessKept', { date: fmt(form.access_until) }) : t('departureAssistant.summary.accessClosed') }}
              </VListItemTitle>
            </VListItem>
            <VListItem
              v-if="form.cancel_future_shifts"
              prepend-icon="tabler-calendar-x"
            >
              <VListItemTitle>{{ t('departureAssistant.summary.shifts') }}</VListItemTitle>
            </VListItem>
            <VListItem
              v-if="form.owner_successor_user_id"
              prepend-icon="tabler-crown"
            >
              <VListItemTitle>{{ t('departureAssistant.summary.owner', { name: ownerSuccessors?.find(m => m.user_id === form.owner_successor_user_id)?.name || '' }) }}</VListItemTitle>
            </VListItem>
          </VList>
          <h6 class="text-h6 mt-3 mb-2">
            {{ t('departureAssistant.pending') }}
          </h6>
          <VList
            density="compact"
            data-test="departure-validations"
          >
            <VListItem
              v-for="v in pendingValidations"
              :key="v.key"
              prepend-icon="tabler-alert-circle"
            >
              <VListItemTitle>{{ t(`departureAssistant.validation.${v.key}`) }}</VListItemTitle>
            </VListItem>
          </VList>
          <p class="text-body-2 text-medium-emphasis mt-2">
            {{ t('departureAssistant.summary.reversible') }}
          </p>
        </div>

        </template>
        <p
          v-if="error"
          class="text-error text-body-2 mt-3"
          data-test="departure-error"
        >
          {{ error }}
        </p>
      </VCardText>
      <VCardActions>
        <VBtn
          v-if="step > 0"
          variant="text"
          data-test="departure-back"
          @click="step--"
        >
          {{ t('common.back') }}
        </VBtn>
        <VSpacer />
        <VBtn
          v-if="isJourney && step < 3"
          color="primary"
          variant="tonal"
          data-test="journey-next"
          @click="step++"
        >
          {{ t('common.next') }}
        </VBtn>
        <VBtn
          v-if="isJourney"
          color="primary"
          data-test="departure-close"
          @click="emit('update:isDialogVisible', false)"
        >
          {{ t('common.close') }}
        </VBtn>
        <VBtn
          v-else-if="step < 3"
          color="primary"
          :disabled="!stepValid || loading"
          data-test="departure-next"
          @click="step++"
        >
          {{ t('common.next') }}
        </VBtn>
        <VBtn
          v-else
          color="error"
          :loading="saving"
          data-test="departure-confirm"
          @click="save"
        >
          {{ t(mode === 'correct' ? 'common.save' : 'people.departure.confirm') }}
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>
</template>
