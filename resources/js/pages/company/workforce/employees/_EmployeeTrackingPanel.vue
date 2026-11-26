<script setup>
// C2.3 (ADR-907) — how this person's time is tracked : effective mode, where it comes from, its dated history (past and
// scheduled), what the reader may do, the declarations, and — for a contract counted in days — the forfait counter and
// the workload reviews. One source (TimePolicyResolver on the server) ; nothing is decided here.
import AppDateField from '@/components/app/AppDateField.vue'
import AppDialog from '@/components/app/AppDialog.vue'
import { useAppToast } from '@/composables/useAppToast'
import { $api } from '@/utils/api'
import { formatDate } from '@/utils/datetime'

const props = defineProps({ employeeId: { type: [String, Number], required: true } })
const { t, locale } = useI18n()
const num = n => (n == null ? '—' : Number(n).toLocaleString(locale.value)) // 3,5 jours in French
const { toast } = useAppToast()

const data = ref(null)
const failed = ref(false)
const load = async () => {
  try { data.value = await $api(`/workforce/employees/${props.employeeId}/tracking`); failed.value = false }
  catch { failed.value = true }
}
onMounted(load)

const eff = computed(() => data.value?.effective || null)
const rights = computed(() => data.value?.rights || {})
const counter = computed(() => data.value?.counter || null)
const tracking = computed(() => eff.value?.tracking || 'clock')
const declarative = computed(() => ['hours', 'days'].includes(tracking.value))
const hm = m => (m == null ? '—' : `${Math.floor(m / 60)} h ${String(m % 60).padStart(2, '0')}`)
const origin = o => t(`tracking.origin.${o || 'builtin'}`)
const stateColor = s => ({ current: 'primary', scheduled: 'info', past: 'secondary' })[s] || 'secondary'
const statusColor = s => ({ approved: 'success', declared: 'warning', rejected: 'error' })[s] || 'secondary'
const errText = e => Object.values(e?.data?.errors || {})[0]?.[0] || e?.data?.message || t('common.error')

// ── an individual exception (dated, with a reason) : workforce.manage
const policies = ref([])
const excOpen = ref(false)
const exc = ref({ policy_id: null, effective_from: '', reason: '' })
const openException = async () => {
  if (!policies.value.length) policies.value = (await $api('/workforce/time-policies').catch(() => null))?.policies || []
  exc.value = { policy_id: null, effective_from: new Date(Date.now() + 864e5).toISOString().slice(0, 10), reason: '' }
  excOpen.value = true
}
const saveException = async () => {
  try {
    await $api('/workforce/time-policies/assign', { method: 'POST', body: { scope: 'employee', scope_id: Number(props.employeeId), ...exc.value } })
    excOpen.value = false
    toast(t('tracking.exceptionSaved'), 'success')
    await load()
  }
  catch (e) { toast(errText(e), 'error') }
}

// ── declare for this person (workforce.time_manage, never for oneself)
const decOpen = ref(false)
const dec = ref({})
const openDeclare = () => {
  dec.value = { date: new Date().toISOString().slice(0, 10), kind: 'worked', start_time: '08:00', end_time: '16:00', break_minutes: 30 }
  decOpen.value = true
}
const kinds = computed(() => (tracking.value === 'days' ? ['worked', 'half_am', 'half_pm', 'rest', 'absence'] : ['worked', 'rest', 'absence']))
const saveDeclare = async () => {
  const d = { date: dec.value.date, kind: dec.value.kind }
  if (tracking.value === 'hours' && dec.value.kind === 'worked') Object.assign(d, { start_time: dec.value.start_time, end_time: dec.value.end_time, break_minutes: Number(dec.value.break_minutes || 0) })
  try {
    await $api(`/workforce/employees/${props.employeeId}/day-declarations`, { method: 'POST', body: { days: [d] } })
    decOpen.value = false
    toast(t('tracking.declared'), 'success')
    await load()
  }
  catch (e) { toast(errText(e), 'error') }
}

// ── workload review (person counted in days)
const revOpen = ref(false)
const rev = ref({})
const openReview = () => {
  rev.value = { review_date: new Date().toISOString().slice(0, 10), workload: 'adapted', rest_respected: true, balance_ok: true, notes: '', actions: '' }
  revOpen.value = true
}
const saveReview = async () => {
  try {
    await $api(`/workforce/employees/${props.employeeId}/workload-reviews`, { method: 'POST', body: rev.value })
    revOpen.value = false
    toast(t('tracking.reviewSaved'), 'success')
    await load()
  }
  catch (e) { toast(errText(e), 'error') }
}
</script>

<template>
  <VCard
    variant="outlined"
    class="mb-4"
    data-test="tracking-panel"
  >
    <VCardText v-if="failed">
      <VAlert
        type="error"
        variant="tonal"
        density="compact"
      >
        {{ t('common.error') }}
      </VAlert>
    </VCardText>
    <VCardText v-else-if="!data">
      <VSkeletonLoader type="list-item-two-line" />
    </VCardText>
    <template v-else>
      <VCardText>
        <div class="d-flex flex-wrap align-center gap-2 mb-1">
          <span class="text-subtitle-1 font-weight-medium">{{ t('tracking.title') }}</span>
          <VChip
            size="small"
            label
            color="primary"
            data-test="tracking-mode"
          >
            {{ t(`tracking.mode.${tracking}`) }}
          </VChip>
          <VChip
            size="small"
            label
            :color="eff.counting === 'days' ? 'info' : eff.counting === 'unknown' ? 'warning' : 'secondary'"
            data-test="tracking-counting"
          >
            {{ t(`tracking.counting.${eff.counting}`) }}
          </VChip>
        </div>
        <div class="text-body-2 text-medium-emphasis">
          {{ t('tracking.originLine', { policy: eff.name || t('tracking.builtin'), origin: origin(eff.origin) }) }}<template v-if="eff.work_model">
            · {{ t('tracking.regime', { regime: t(`tracking.workModel.${eff.work_model}`) }) }}
          </template>
        </div>
        <VAlert
          v-for="w in [...(eff.warnings || []), ...(eff.conflicts || [])]"
          :key="w"
          type="warning"
          variant="tonal"
          density="compact"
          class="mt-2"
          :data-test="`tracking-warning-${w}`"
        >
          {{ t(`tracking.warnings.${w}`) }}
        </VAlert>
        <VAlert
          v-if="!data.schema_ready"
          type="info"
          variant="tonal"
          density="compact"
          class="mt-2"
        >
          {{ t('tracking.schemaPending') }}
        </VAlert>

        <!-- what the reader may do (RBAC) -->
        <div
          class="d-flex flex-wrap gap-1 mt-3"
          data-test="tracking-rights"
        >
          <VChip
            v-for="r in ['declare_for', 'approve', 'set_exception', 'review']"
            :key="r"
            size="x-small"
            label
            :color="rights[r] ? 'success' : undefined"
            :variant="rights[r] ? 'tonal' : 'outlined'"
            :prepend-icon="rights[r] ? 'tabler-check' : 'tabler-minus'"
          >
            {{ t(`tracking.rights.${r}`) }}
          </VChip>
        </div>

        <div class="d-flex flex-wrap gap-2 mt-3">
          <VBtn
            v-if="rights.set_exception"
            size="small"
            variant="tonal"
            prepend-icon="tabler-calendar-event"
            data-test="tracking-exception"
            @click="openException"
          >
            {{ t('tracking.setException') }}
          </VBtn>
          <VBtn
            v-if="rights.declare_for && declarative && data.schema_ready"
            size="small"
            variant="tonal"
            prepend-icon="tabler-pencil"
            data-test="tracking-declare-for"
            @click="openDeclare"
          >
            {{ t('tracking.declareFor') }}
          </VBtn>
        </div>
      </VCardText>
      <VDivider />

      <!-- dated history : past, current, scheduled -->
      <VCardText data-test="tracking-history">
        <div class="text-overline text-medium-emphasis mb-2">
          {{ t('tracking.history') }}
        </div>
        <div
          v-for="(s, i) in data.history"
          :key="i"
          class="d-flex flex-wrap align-center gap-2 mb-1 text-body-2"
          :data-test="`tracking-history-${s.state}`"
        >
          <VChip
            size="x-small"
            label
            :color="stateColor(s.state)"
          >
            {{ t(`tracking.state.${s.state}`) }}
          </VChip>
          <span class="font-weight-medium">{{ formatDate(s.from) }} → {{ s.to ? formatDate(s.to) : t('tracking.open') }}</span>
          <span>{{ t(`tracking.mode.${s.tracking}`) }} · {{ t(`tracking.counting.${s.counting}`) }} · {{ s.work_model ? t('tracking.regime', { regime: t(`tracking.workModel.${s.work_model}`) }) : t('tracking.noContract') }}</span>
          <span class="text-medium-emphasis">· {{ s.policy || t('tracking.builtin') }} ({{ origin(s.origin) }})</span>
        </div>
      </VCardText>

      <!-- forfait counter (contract counted in days) -->
      <template v-if="counter">
        <VDivider />
        <VCardText data-test="tracking-counter">
          <div class="text-overline text-medium-emphasis mb-2">
            {{ counter.reference === 'contract' ? t('tracking.counterTitleContract') : t('tracking.counterTitle', { year: counter.year }) }}
          </div>
          <div class="d-flex flex-wrap gap-4 text-body-2">
            <span>{{ t('tracking.cap') }} : <strong>{{ counter.cap ?? t('tracking.capMissing') }}</strong></span>
            <span>{{ t('tracking.worked') }} : <strong>{{ num(counter.worked_days) }}</strong></span>
            <span v-if="counter.remaining_days !== null">{{ t('tracking.remaining') }} : <strong>{{ num(counter.remaining_days) }}</strong></span>
            <span>{{ t('tracking.pending') }} : {{ num(counter.pending_days) }}</span>
            <span>{{ t('tracking.leave') }} : {{ counter.leave_days }}</span>
          </div>
          <VAlert
            v-if="counter.over_cap"
            type="error"
            variant="tonal"
            density="compact"
            class="mt-2"
          >
            {{ t('tracking.overCap') }}
          </VAlert>
          <VAlert
            v-if="counter.conflicts.length"
            type="warning"
            variant="tonal"
            density="compact"
            class="mt-2"
          >
            {{ t('tracking.conflicts', { dates: counter.conflicts.map(formatDate).join(', ') }) }}
          </VAlert>
          <div
            v-if="counter.eligibility?.status === 'unverifiable'"
            class="text-caption text-warning mt-1"
            data-test="tracking-counter-unverifiable"
          >
            {{ t('tracking.eligibilityUnverifiable') }}
          </div>
          <div
            v-else-if="counter.eligibility?.review && counter.eligibility.review !== 'validated'"
            class="text-caption text-medium-emphasis mt-1"
          >
            {{ t('tracking.eligibilityToReview') }}
          </div>
          <div
            class="text-caption text-medium-emphasis mt-1"
            data-test="tracking-counter-reference"
          >
            {{ counter.reference === 'contract' ? t('tracking.referenceContract', { from: formatDate(counter.cap_period.from), to: formatDate(counter.cap_period.to) }) : t('tracking.referenceNote') }}
          </div>
          <!-- Lot 4 — workload follow-up : last review, frequency from the Market (never invented), alerts -->
          <div
            v-if="counter.review"
            class="text-caption mt-1"
            data-test="tracking-counter-review"
          >
            {{ counter.review.last_date ? t('tracking.lastReview', { date: formatDate(counter.review.last_date) }) : t('tracking.noReviewYet') }} ·
            {{ counter.review.determinable ? (counter.review.next_due ? t('tracking.nextReview', { date: formatDate(counter.review.next_due) }) : t('tracking.nextReviewAfterFirst')) : t('tracking.reviewFrequencyUnknown') }}
          </div>
          <VAlert
            v-for="a in counter.review?.alerts || []"
            :key="a"
            type="warning"
            variant="tonal"
            density="compact"
            class="mt-2"
            :data-test="`tracking-review-alert-${a}`"
          >
            {{ t(`tracking.reviewAlerts.${a}`) }}
          </VAlert>
        </VCardText>
      </template>

      <!-- Lot 4 — hours package : contractual volume and period, hours worked, overrun (a finding to qualify) -->
      <template v-if="data.hours_counter">
        <VDivider />
        <VCardText data-test="tracking-hours-counter">
          <div class="text-overline text-medium-emphasis mb-2">
            {{ t('tracking.hoursCounterTitle', { from: formatDate(data.hours_counter.from), to: formatDate(data.hours_counter.to) }) }}
          </div>
          <div
            v-if="data.hours_counter.computable"
            class="d-flex flex-wrap gap-4 text-body-2"
          >
            <span>{{ t('tracking.hoursVolume') }} : <strong>{{ data.hours_counter.volume_hours }} h / {{ t(`tracking.period.${data.hours_counter.period}`) }}</strong></span>
            <span>{{ t('tracking.hoursWorked') }} : <strong>{{ hm(data.hours_counter.worked_minutes) }}</strong></span>
            <span v-if="data.hours_counter.remaining_minutes > 0">{{ t('tracking.remaining') }} : {{ hm(data.hours_counter.remaining_minutes) }}</span>
          </div>
          <div
            v-else
            class="text-body-2 text-medium-emphasis"
          >
            {{ t('tracking.hoursVolumeMissing') }}
          </div>
          <VAlert
            v-if="data.hours_counter.overrun_minutes > 0"
            type="warning"
            variant="tonal"
            density="compact"
            class="mt-2"
            data-test="tracking-hours-overrun"
          >
            {{ t('tracking.hoursOverrun', { duration: hm(data.hours_counter.overrun_minutes) }) }}
          </VAlert>
        </VCardText>
      </template>

      <!-- workload reviews (person counted in days) -->
      <template v-if="data.reviews">
        <VDivider />
        <VCardText data-test="tracking-reviews">
          <div class="d-flex align-center mb-2">
            <span class="text-overline text-medium-emphasis">{{ t('tracking.reviews') }}</span>
            <VSpacer />
            <VBtn
              v-if="rights.review"
              size="x-small"
              variant="tonal"
              prepend-icon="tabler-plus"
              data-test="tracking-review-add"
              @click="openReview"
            >
              {{ t('tracking.addReview') }}
            </VBtn>
          </div>
          <div
            v-if="!data.reviews.length"
            class="text-body-2 text-medium-emphasis"
          >
            {{ t('tracking.noReview') }}
          </div>
          <div
            v-for="r in data.reviews"
            :key="r.id"
            class="text-body-2 mb-1"
          >
            <strong>{{ formatDate(r.review_date) }}</strong> · {{ t(`tracking.workload.${r.workload}`) }} ·
            {{ r.rest_respected ? t('tracking.restOk') : t('tracking.restKo') }} · {{ r.balance_ok ? t('tracking.balanceOk') : t('tracking.balanceKo') }}<template v-if="r.reviewer">
              · {{ r.reviewer }}
            </template>
            <div
              v-if="r.actions"
              class="text-caption text-medium-emphasis"
            >
              {{ t('tracking.actions') }} : {{ r.actions }}
            </div>
          </div>
        </VCardText>
      </template>

      <!-- declarations (mode B) -->
      <template v-if="data.declarations.length">
        <VDivider />
        <VCardText data-test="tracking-declarations">
          <div class="text-overline text-medium-emphasis mb-2">
            {{ t('tracking.declarations') }}
          </div>
          <div
            v-for="d in data.declarations.slice(0, 10)"
            :key="d.id"
            class="d-flex flex-wrap align-center gap-2 text-body-2 mb-1"
          >
            <span class="font-weight-medium">{{ formatDate(d.date) }}</span>
            <span>{{ t(`tracking.kind.${d.kind}`) }}</span>
            <span v-if="d.worked_minutes">{{ d.start_time }}–{{ d.end_time }} · {{ hm(d.worked_minutes) }}</span>
            <VChip
              size="x-small"
              label
              :color="statusColor(d.status)"
            >
              {{ t(`tracking.status.${d.status}`) }}
            </VChip>
            <span
              v-if="d.declared_by"
              class="text-caption text-medium-emphasis"
            >{{ t('tracking.byOther') }}</span>
          </div>
        </VCardText>
      </template>
    </template>

    <AppDialog
      v-model="excOpen"
      :title="t('tracking.setException')"
      :subtitle="t('tracking.exceptionHint')"
    >
      <AppSelect
        v-model="exc.policy_id"
        :items="[{ title: t('tracking.inherit'), value: null }, ...policies.map(p => ({ title: `${p.name} (${t(`timePolicy.modes.${p.mode}`)})`, value: p.id }))]"
        :label="t('tracking.policy')"
        class="mb-3"
        data-test="tracking-exception-policy"
      />
      <AppDateField
        v-model="exc.effective_from"
        :min="new Date().toISOString().slice(0, 10)"
        :label="t('tracking.from')"
        class="mb-3"
        data-test="tracking-exception-from"
      />
      <AppTextField
        v-model="exc.reason"
        :label="t('tracking.reason')"
        data-test="tracking-exception-reason"
      />
      <div class="d-flex justify-end gap-2 mt-4">
        <VBtn
          variant="outlined"
          @click="excOpen = false"
        >
          {{ t('common.cancel') }}
        </VBtn>
        <VBtn
          color="primary"
          data-test="tracking-exception-save"
          @click="saveException"
        >
          {{ t('common.save') }}
        </VBtn>
      </div>
    </AppDialog>

    <AppDialog
      v-model="decOpen"
      :title="t('tracking.declareFor')"
      :subtitle="t('tracking.declareForHint')"
    >
      <AppDateField
        v-model="dec.date"
        :max="new Date().toISOString().slice(0, 10)"
        :label="t('tracking.date')"
        class="mb-3"
      />
      <AppSelect
        v-model="dec.kind"
        :items="kinds.map(k => ({ title: t(`tracking.kind.${k}`), value: k }))"
        :label="t('tracking.dayKind')"
        class="mb-3"
        data-test="tracking-declare-kind"
      />
      <VRow v-if="tracking === 'hours' && dec.kind === 'worked'">
        <VCol cols="4">
          <AppTextField
            v-model="dec.start_time"
            :label="t('tracking.start')"
            placeholder="08:00"
            data-test="tracking-declare-start"
          />
        </VCol>
        <VCol cols="4">
          <AppTextField
            v-model="dec.end_time"
            :label="t('tracking.end')"
            placeholder="16:00"
            data-test="tracking-declare-end"
          />
        </VCol>
        <VCol cols="4">
          <AppTextField
            v-model="dec.break_minutes"
            type="number"
            :label="t('tracking.breakMin')"
            data-test="tracking-declare-break"
          />
        </VCol>
      </VRow>
      <div class="d-flex justify-end gap-2 mt-4">
        <VBtn
          variant="outlined"
          @click="decOpen = false"
        >
          {{ t('common.cancel') }}
        </VBtn>
        <VBtn
          color="primary"
          data-test="tracking-declare-save"
          @click="saveDeclare"
        >
          {{ t('common.save') }}
        </VBtn>
      </div>
    </AppDialog>

    <AppDialog
      v-model="revOpen"
      :title="t('tracking.addReview')"
      :subtitle="t('tracking.reviewHint')"
    >
      <AppDateField
        v-model="rev.review_date"
        :max="new Date().toISOString().slice(0, 10)"
        :label="t('tracking.reviewDate')"
        class="mb-3"
      />
      <AppSelect
        v-model="rev.workload"
        :items="['adapted', 'heavy', 'excessive'].map(w => ({ title: t(`tracking.workload.${w}`), value: w }))"
        :label="t('tracking.workloadLabel')"
        class="mb-3"
        data-test="tracking-review-workload"
      />
      <VCheckbox
        v-model="rev.rest_respected"
        density="compact"
        hide-details
        :label="t('tracking.restRespected')"
      />
      <VCheckbox
        v-model="rev.balance_ok"
        density="compact"
        hide-details
        :label="t('tracking.balance')"
      />
      <AppTextarea
        v-model="rev.actions"
        rows="2"
        :label="t('tracking.actions')"
        class="mt-2"
      />
      <div class="d-flex justify-end gap-2 mt-4">
        <VBtn
          variant="outlined"
          @click="revOpen = false"
        >
          {{ t('common.cancel') }}
        </VBtn>
        <VBtn
          color="primary"
          data-test="tracking-review-save"
          @click="saveReview"
        >
          {{ t('common.save') }}
        </VBtn>
      </div>
    </AppDialog>
  </VCard>
</template>
