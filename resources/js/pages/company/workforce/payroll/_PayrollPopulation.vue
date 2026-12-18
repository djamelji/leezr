<script setup>
// ADR-910 R0 / R1.1 — WHO the period must cover and where each person stands (computed, excluded on evidence, awaiting
// approval, missing, blocked), with what to do. An exclusion is a situation the server demonstrates (or a documented
// circuit approved by another person) ; hours no validated rule values wait for a decision on their quantity and the
// amount stays « incomplete ». The consequences of an export are shown here, a partial export never closes the period.
import { useAppToast } from '@/composables/useAppToast'
import { useCan } from '@/composables/useCan'
import { needsHoursDecision as hasHoursToDecide } from '@/modules/company/workforce/payrollReadiness'
import { $api } from '@/utils/api'
import CountingPanel from './_CountingPanel.vue'

// ADR-912 (U5) — `section` : the part of the guided preparation shown at this step (people = ① Effectif,
// time = ② Temps actions, export = ⑤ partial export) ; 'all' keeps the historical single block.
const props = defineProps({ run: { type: Object, required: true }, section: { type: String, default: 'all' } })
const emit = defineEmits(['changed', 'loaded', 'goto'])
const show = part => props.section === 'all' || props.section === part
const router = useRouter()

// ADR-912 (U5, UX-05) — each cause of a missing / blocked person leads to ITS correction (the target screen keeps its
// own rights and rules) ; excluding is never the way out : it is the last entry of the row menu, with evidence.
const TIME = ['timesheet_has_errors', 'zero_worked_minutes', 'zero_worked_days', 'presence_to_qualify', 'time_missing_to_qualify']
const COUNTING = ['counting_unverifiable', 'counting_unknown', 'counting_changed', 'part_time_hours_beyond_contract', 'work_model_overtime_not_qualified']
const PAY = ['missing_compensation', 'compensation_gap', 'zero_base_salary', 'worker_status_to_confirm', 'not_salaried', 'acts_pending', 'acts_currency_mismatch']
const CONTRACT = ['invalid_weekly_hours', 'work_model_unknown', 'work_model_tracking_unsupported', 'work_model_compensation_mismatch', 'regime_changed_in_period', 'no_contract']
const ABSENCE = ['absence_document_missing', 'absence_authorization_undecided', 'presence_unjustified_absence']
const fixOf = p => {
  if (p.pending_sheets?.length || hasHoursToDecide(p)) return null
  const types = (p.reasons || []).map(r => r.type)
  const person = tab => ({ name: 'company-people-person-ref', params: { personRef: `employee-${p.employee_id}`, tab } })
  const target = (key, to) => canOpen(to) ? { key, to } : null
  if (types.some(x => TIME.includes(x)) && canWrite('workforce.time_manage')) return target('time', { name: 'company-workforce-time', params: { tab: 'entries' }, query: { employee: p.employee_id, return: router.currentRoute.value.fullPath } })
  if (types.some(x => PAY.includes(x)) && canWrite('workforce.compensation_manage')) return target('pay', person('profile'))
  if (types.some(x => CONTRACT.includes(x)) && canWrite('workforce.manage')) return target('contract', person('documents'))
  if (types.some(x => ABSENCE.includes(x)) && (canWrite('workforce.leave_manage') || canWrite('workforce.leave_approve'))) return target('absence', { name: 'company-workforce-leave', params: { tab: 'files' }, query: { employee_id: p.employee_id, return: router.currentRoute.value.fullPath } })

  return null
}
const runFix = f => router.push(f.to)
const { t, locale } = useI18n()
const { toast } = useAppToast()
const { canOpen, canWrite } = useCan()
const data = ref(null)
const stale = computed(() => data.value?.staleness?.stale || props.run.staleness?.stale)
const sheetRights = { draft: 'timesheet_submit', submitted: 'timesheet_approve', approved: 'time_approve', rejected: 'time_manage' }
const sheetTarget = sheet => `/company/workforce/time/${sheet.id}`
const canResolve = sheet => sheet.id && canOpen(sheetTarget(sheet)) && (sheet.status === 'submitted'
  ? sheet.can_approve && (canWrite('workforce.timesheet_approve') || canWrite('workforce.timesheet_approve_team'))
  : canWrite(`workforce.${sheetRights[sheet.status]}`))
const sheetStep = { draft: 'submit', submitted: 'approve', approved: 'lock' }
const review = ref(null)
const sheetBusy = ref(false)
const confirmSheet = async () => {
  const sheet = review.value?.sheet
  if (!sheet || !canResolve(sheet) || !sheetStep[sheet.status] || sheetBusy.value)
    return
  sheetBusy.value = true
  try {
    await $api(`/workforce/timesheets/${sheet.id}/${sheetStep[sheet.status]}`, { method: 'POST', body: {} })
    review.value = null
    toast(t('payrollPopulation.sheetUpdated'), 'success')
    await load()
    emit('changed')
  }
  catch (e) {
    toast(e?.data?.message || t('common.error'), 'error')
    await load()
    review.value = null
  }
  finally { sheetBusy.value = false }
}
const needsCounting = person => person.reasons?.some(reason => COUNTING.includes(reason.type))
const showCounting = computed(() => show('people') && canWrite('workforce.payroll_prepare') && !!props.run.period_start && !!props.run.period_end)
const busy = ref(false)
const excl = ref({ open: false, person: null, reason: null, note: '', reference: '' })
const hours = ref({ open: false, person: null, decision: null, note: '' })
const open = computed(() => ['draft', 'computed'].includes(props.run.status))
const STATES = ['calculated', 'excluded', 'pending_exclusion', 'missing', 'blocked']
const COLORS = { calculated: 'success', excluded: 'secondary', pending_exclusion: 'info', missing: 'error', blocked: 'warning' }
const showExclusions = ref(false)
const toFix = computed(() => (data.value?.people || []).filter(p =>
  p.state === 'excluded' ? showExclusions.value : p.state !== 'calculated' || p.amount_status === 'incomplete'))
const ready = computed(() => (data.value?.people || []).filter(p => p.state === 'calculated'))
const nextHours = computed(() => toFix.value.find(hasHoursToDecide))
const h = m => `${Math.floor(m / 60)} h${m % 60 ? String(m % 60).padStart(2, '0') : ''}`

const loadFailed = ref(false)
const load = async () => {
  loadFailed.value = false
  const runId = props.run.id
  const result = await $api(`/workforce/payroll/${runId}/population`).catch(() => null)
  if (runId !== props.run.id) return
  data.value = result
  loadFailed.value = !result
  emit('loaded', data.value)
}

watch(() => [props.run.id, props.run.status, props.run.updated_at], load, { immediate: true })

const act = async (url, body, method = 'POST') => {
  busy.value = true
  try {
    const r = await $api(`/workforce/payroll/${props.run.id}/${url}`, { method, body })
    if (r?.message) toast(r.message, 'success')
    data.value = r?.counts ? r : data.value
    emit('loaded', data.value)
    emit('changed')

    return true
  }
  catch (e) { toast(e?.data?.message || t('common.error'), 'error') }
  finally { busy.value = false }
}

const openExclude = p => { excl.value = { open: true, person: p, reason: null, note: '', reference: '' } }

const confirmExclude = async () => {
  const x = excl.value
  if (await act('exclusions', { employee_id: x.person.employee_id, reason: x.reason, note: x.note, reference: x.reference || null })) excl.value.open = false
}

const openHours = p => { hours.value = { open: true, person: p, decision: null, note: '' } }
const decideNext = () => {
  if (open.value && !busy.value && !stale.value && nextHours.value && canWrite('workforce.payroll_validate'))
    openHours(nextHours.value)
}

defineExpose({ decideNext })

const confirmHours = async () => {
  const x = hours.value
  if (await act('hours-decisions', { employee_id: x.person.employee_id, minutes: x.person.hours_not_valued.minutes, decision: x.decision, note: x.note })) hours.value.open = false
}

// a partial export : the calculated people only, labelled « partial n / expected », downloaded as a file
const partialExport = async () => {
  busy.value = true
  try {
    const r = await $api(`/workforce/payroll/${props.run.id}/partial-export`, { method: 'POST', body: { employee_ids: ready.value.map(p => p.employee_id) } })
    const x = r.partial_export
    const blob = new Blob([JSON.stringify(x, null, 2)], { type: 'application/json' })
    const a = Object.assign(document.createElement('a'), { href: URL.createObjectURL(blob), download: `pre-paie-${props.run.id}-partiel-${x.ref}.json` })
    a.click()
    URL.revokeObjectURL(a.href)
    toast(t('payrollPopulation.partialDone', { ref: x.ref, n: x.covers, expected: x.expected }), 'success')
    data.value = r
    emit('loaded', r)
  }
  catch (e) { toast(e?.data?.message || t('common.error'), 'error') }
  finally { busy.value = false }
}

const d = v => new Date(`${v}T12:00:00`).toLocaleDateString(locale.value, { day: 'numeric', month: 'short' })
const reasonText = r => {
  if (r.type === 'part_time_hours_beyond_contract')
    return r.minutes_beyond_contract > 0 ? t('payrollPopulation.partTimeGap', { hours: h(r.minutes_beyond_contract) }) : t('payroll.anomalies.types.part_time_hours_beyond_contract')

  return r.uncovered?.length ? t('payrollPopulation.uncovered', { ranges: r.uncovered.map(u => (u.from === u.to ? d(u.from) : `${d(u.from)} → ${d(u.to)}`)).join(', ') }) : r.message
}

// A payroll officer can prepare a targeted handoff without changing rules or sending personal data.
const handoff = ref(null)
const prepareHandoff = async p => {
  const request = { id: p.employee_id, name: p.name, weeks: [], loading: false, failed: false }
  const lines = (p.reasons || []).map(reasonText)
  if (needsCounting(p)) lines.push(t('payrollPopulation.countingReview'))
  if (hasHoursToDecide(p)) lines.push(t('payrollPopulation.hoursHandoff'))
  if (p.state === 'pending_exclusion') lines.push(t('payrollPopulation.otherApprover'))
  for (const sheet of p.pending_sheets || []) lines.push(t(`payrollPopulation.sheetHandoff.${sheet.status}`))
  request.message = [t('payrollPopulation.requestTitle', { id: props.run.id, name: p.name, from: props.run.period_start.slice(0, 10), to: props.run.period_end.slice(0, 10) }), ...lines].filter(Boolean).join('\n')
  handoff.value = request
  if (!needsCounting(p) || !p.can_review_counting) return
  handoff.value.loading = true
  try {
    const detail = await $api(`/workforce/employees/${p.employee_id}/counting`, {
      query: { from: props.run.period_start.slice(0, 10), to: props.run.period_end.slice(0, 10) },
    })
    if (handoff.value?.id !== p.employee_id) return
    handoff.value.weeks = detail.weeks
    const reasons = detail.reasons.map(reason => t(`counting.reasons.${reason}`, reason))
    if (reasons.length) handoff.value.message += `\n${reasons.join(' · ')}`
  }
  catch { if (handoff.value?.id === p.employee_id) handoff.value.failed = true }
  finally { if (handoff.value?.id === p.employee_id) handoff.value.loading = false }
}
const copyRequest = async () => {
  try {
    await navigator.clipboard.writeText(handoff.value.message)
    toast(t('payrollPopulation.copied'), 'success')
  }
  catch { toast(t('payrollPopulation.copyManually'), 'warning') }
}
</script>

<template>
  <VAlert v-if="loadFailed" type="error" variant="tonal" class="mb-4">
    {{ t('payrollPopulation.loadFailed') }}
    <VBtn variant="text" @click="load">{{ t('common.retry') }}</VBtn>
  </VAlert>
  <VCard
    v-if="data"
    class="mb-4"
    data-test="payroll-population"
  >
    <VCardItem>
      <VCardTitle>{{ t('payrollPopulation.title') }}</VCardTitle>
      <VCardSubtitle class="text-wrap">
        {{ t('payrollPopulation.subtitle') }}
      </VCardSubtitle>
    </VCardItem>
    <VCardText>
      <div
        v-if="show('people')"
        class="d-flex flex-wrap gap-2 mb-3"
      >
        <VChip
          label
          data-test="pop-expected"
        >
          {{ t('payrollPopulation.expected', { n: data.counts.expected }) }}
        </VChip>
        <VChip
          v-for="s in STATES"
          :key="s"
          :color="COLORS[s]"
          label
          variant="tonal"
          :data-test="`pop-${s}`"
        >
          {{ t(`payrollPopulation.states.${s}`, { n: data.counts[s] }) }}
        </VChip>
      </div>
      <VAlert
        v-if="show('people')"
        :type="data.complete && !stale ? 'success' : 'warning'"
        variant="tonal"
        density="compact"
        class="mb-3"
        data-test="pop-verdict"
      >
        {{ stale ? t('payrollPopulation.refreshHint') : data.complete ? t('payrollPopulation.complete') : t('payrollPopulation.incomplete') }}
      </VAlert>
      <div
        v-if="open"
        class="d-flex flex-wrap gap-2 mb-3"
      >
        <VBtn
          v-if="show('time') && data.can_generate_missing && canWrite('workforce.payroll_prepare')"
          size="small"
          variant="tonal"
          :loading="busy"
          data-test="pop-generate"
          @click="act('prepare-timesheets')"
        >
          <VIcon
            start
            icon="tabler-file-plus"
          />{{ t('payrollPopulation.generate') }}
        </VBtn>
        <VBtn
          v-if="show('export') && run.status === 'computed' && !stale && ready.length && !data.complete && canWrite('workforce.payroll_export')"
          size="small"
          variant="tonal"
          color="secondary"
          :loading="busy"
          :title="t('payrollPopulation.partialHint')"
          data-test="pop-partial"
          @click="partialExport"
        >
          <VIcon
            start
            icon="tabler-file-export"
          />{{ t('payrollPopulation.partial', { n: ready.length, expected: data.counts.expected }) }}
        </VBtn>
        <VBtn
          v-if="show('time') && data.can_lock_approved && canWrite('workforce.payroll_prepare') && canWrite('workforce.time_approve')"
          size="small"
          variant="tonal"
          :loading="busy"
          data-test="pop-lock"
          @click="act('lock-timesheets')"
        >
          <VIcon
            start
            icon="tabler-lock"
          />{{ t('payrollPopulation.lock') }}
        </VBtn>
      </div>
      <VAlert
        v-if="show('people') && (data.counts.excluded || data.consequences?.hours_not_valued_minutes)"
        type="info"
        variant="tonal"
        density="compact"
        class="mb-3"
        data-test="pop-consequences"
      >
        {{ t('payrollPopulation.consequences', { lines: data.consequences.lines, expected: data.consequences.expected, excluded: data.consequences.excluded }) }}
        <span v-if="data.consequences.hours_not_valued_minutes">
          {{ t('payrollPopulation.consequencesHours', { hours: h(data.consequences.hours_not_valued_minutes) }) }}
        </span>
      </VAlert>
      <CountingPanel
        v-if="showCounting"
        :from="run.period_start.slice(0, 10)"
        :to="run.period_end.slice(0, 10)"
      />
      <VBtn
        v-if="show('people') && data.counts.excluded"
        size="small"
        class="mb-2"
        variant="text"
        :aria-expanded="showExclusions"
        :prepend-icon="showExclusions ? 'tabler-chevron-up' : 'tabler-chevron-down'"
        data-test="pop-toggle-exclusions"
        @click="showExclusions = !showExclusions"
      >
        {{ t('payrollPopulation.reviewExclusions', { n: data.counts.excluded }) }}
      </VBtn>
      <VList
        v-if="show('people') && toFix.length"
        density="compact"
        class="border rounded"
        data-test="pop-people"
      >
        <VListItem
          v-for="p in toFix"
          :key="p.employee_id"
          :data-test="`pop-person-${p.employee_id}`"
        >
          <VListItemTitle class="d-flex flex-wrap align-center gap-2">
            <span class="font-weight-medium">{{ p.name }}</span>
            <VChip
              size="x-small"
              :color="COLORS[p.state]"
              label
            >
              {{ t(`payrollPopulation.stateLabels.${p.state}`) }}
            </VChip>
          </VListItemTitle>
          <div class="text-body-2 text-medium-emphasis text-wrap">
            <template v-if="['excluded', 'pending_exclusion'].includes(p.state)">
              {{ t(`payrollPopulation.reasons.${p.exclusion.reason}`) }} — {{ p.exclusion.note }}
              <span v-if="p.exclusion.reference"> · {{ t('payrollPopulation.reference') }} : {{ p.exclusion.reference }}</span>
              <span v-if="p.exclusion.evidence?.leave_request_ids?.length"> · {{ t('payrollPopulation.evidenceLeaves', { n: p.exclusion.evidence.leave_request_ids.length }) }}</span>
              <div v-if="p.needs_other_approver">{{ t('payrollPopulation.otherApprover') }}</div>
              <div v-if="p.exclusion.problem">
                {{ p.exclusion.problem }}
              </div>
            </template>
            <template v-else>
              <div
                v-for="(r, i) in stale ? [] : p.reasons"
                :key="i"
              >
                {{ reasonText(r) }}
              </div>
              <div v-for="(sheet, index) in p.pending_sheets" :key="sheet.id ?? index">
                <VBtn
                  v-if="canResolve(sheet)"
                  size="small"
                  variant="text"
                  :to="sheetStep[sheet.status] ? undefined : sheetTarget(sheet)"
                  @click="sheetStep[sheet.status] && (review = { sheet, name: p.name })"
                  :data-test="`pop-sheet-${sheet.id}`"
                >
                  {{ t(`payrollPopulation.sheetAction.${sheet.status}`) }} · {{ d(sheet.from) }} – {{ d(sheet.to) }}
                </VBtn>
                <span v-else>{{ t(`payrollPopulation.sheetHandoff.${sheet.status}`) }}</span>
              </div>
              <template v-if="open && !stale && !p.pending_sheets?.length && ['missing', 'blocked'].includes(p.state)">
                <span v-if="hasHoursToDecide(p) && !canWrite('workforce.payroll_validate')">{{ t('payrollPopulation.hoursHandoff') }}</span>
                <span v-else-if="needsCounting(p)">{{ t('payrollPopulation.countingReview') }}</span>
                <span v-else-if="!hasHoursToDecide(p) && !fixOf(p)">{{ t('payrollPopulation.reviewHint') }}</span>
              </template>
            </template>
            <div
              v-if="p.hours_not_valued"
              :data-test="`pop-hours-${p.employee_id}`"
            >
              {{ t('payrollPopulation.hoursNotValued', { hours: h(p.hours_not_valued.minutes) }) }}
              <div v-if="p.hours_not_valued.previous_minutes != null" class="text-warning">
                {{ t('payrollPopulation.previousDecision', { hours: h(p.hours_not_valued.previous_minutes) }) }}
              </div>
              <template v-else-if="p.hours_not_valued.decision && !hasHoursToDecide(p)">
                — {{ t(`payrollPopulation.hoursDecisions.${p.hours_not_valued.decision.decision}`) }}
              </template>
            </div>
          </div>
            <div v-if="open && !stale && ['missing', 'blocked', 'pending_exclusion'].includes(p.state)" class="d-flex flex-wrap gap-1 mt-1">
              <VBtn
                v-if="needsCounting(p) || (!fixOf(p) && !p.pending_sheets?.some(canResolve) && !(hasHoursToDecide(p) && canWrite('workforce.payroll_validate')))"
                size="small"
                variant="tonal"
                :data-test="`pop-handoff-${p.employee_id}`"
                @click="prepareHandoff(p)"
              >
                {{ t(needsCounting(p) && p.can_review_counting ? 'payrollPopulation.reviewCounting' : 'payrollPopulation.prepareRequest') }}
              </VBtn>
            </div>
          <template #append>
            <!-- ADR-912 (U5) — the correction of THIS cause first -->
            <VBtn
              v-if="open && !stale && ['missing', 'blocked'].includes(p.state) && fixOf(p)"
              size="small"
              variant="text"
              color="primary"
              :data-test="`pop-fix-${p.employee_id}`"
              @click="runFix(fixOf(p))"
            >
              {{ t(`payrollPopulation.fix.${fixOf(p).key}`) }}
            </VBtn>
            <VBtn
              v-if="open && !stale && hasHoursToDecide(p) && canWrite('workforce.payroll_validate')"
              size="small"
              variant="text"
              :data-test="`pop-hours-decide-${p.employee_id}`"
              @click="openHours(p)"
            >
              {{ t('payrollPopulation.decideHours') }}
            </VBtn>
            <VBtn
              v-if="open && p.state === 'pending_exclusion' && !p.needs_other_approver && canWrite('workforce.payroll_validate')"
              size="small"
              variant="text"
              color="primary"
              :data-test="`pop-approve-${p.employee_id}`"
              @click="act(`exclusions/${p.employee_id}/approve`)"
            >
              {{ t('payrollPopulation.approve') }}
            </VBtn>
            <VBtn
              v-if="open && ['excluded', 'pending_exclusion'].includes(p.state) && p.exclusion.by && canWrite('workforce.payroll_validate')"
              size="small"
              variant="text"
              @click="act(`exclusions/${p.employee_id}`, undefined, 'DELETE')"
            >
              {{ t('payrollPopulation.unexclude') }}
            </VBtn>
            <!-- ADR-912 (U5, UX-05) — excluding is the LAST entry, behind ⋯, and always with evidence (R1.1 unchanged) -->
            <IconBtn
              v-if="open && p.state === 'missing' && canWrite('workforce.payroll_validate')"
              size="small"
              :aria-label="t('payrollPopulation.moreActions', { name: p.name })"
              :data-test="`pop-more-${p.employee_id}`"
            >
              <VIcon icon="tabler-dots-vertical" />
              <VMenu activator="parent">
                <VList density="compact">
                  <VListItem
                    prepend-icon="tabler-user-minus"
                    :title="t('payrollPopulation.excludeWithEvidence')"
                    :data-test="`pop-exclude-${p.employee_id}`"
                    @click="openExclude(p)"
                  />
                </VList>
              </VMenu>
            </IconBtn>
          </template>
        </VListItem>
      </VList>
    </VCardText>
    <VDialog :model-value="!!review" max-width="510" :persistent="sheetBusy" @update:model-value="review = null">
      <VCard v-if="review" :title="review.name" data-test="pop-review-sheet">
        <VCardText>
          <p>{{ t('payrollPopulation.sheetSummary', { from: d(review.sheet.from), to: d(review.sheet.to), hours: h(review.sheet.worked_minutes), n: review.sheet.anomalies }) }}</p>
          <VAlert v-if="!review.sheet.worked_minutes" type="warning" variant="tonal" class="mb-2">{{ t('payrollPopulation.noTime') }}</VAlert>
          <VBtn :to="sheetTarget(review.sheet)" variant="text">{{ t('payrollPopulation.inspectSheet') }}</VBtn>
        </VCardText>
        <VCardActions class="flex-wrap">
          <VBtn :disabled="sheetBusy" @click="review = null">{{ t('common.cancel') }}</VBtn>
          <VSpacer />
          <VBtn color="primary" :loading="sheetBusy" data-test="pop-confirm-sheet" @click="confirmSheet">
            {{ t(`payrollPopulation.confirmSheet.${review.sheet.status}`) }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>
    <VDialog :model-value="!!handoff" max-width="720" @update:model-value="handoff = null">
      <VCard v-if="handoff" :title="handoff.name" data-test="pop-request">
        <VCardText>
          <VProgressLinear v-if="handoff.loading" indeterminate />
          <VAlert v-if="handoff.failed" type="warning" variant="tonal">{{ t('payrollPopulation.weekError') }}</VAlert>
          <template v-if="handoff.weeks.length">
            <p class="mb-2">{{ t('payrollPopulation.weekExplanation') }}</p>
            <VTable density="compact" class="mb-4">
              <thead>
                <tr>
                  <th>{{ t('payrollPopulation.referenceWeek') }}</th>
                  <th>{{ t('payrollPopulation.inPeriod') }}</th>
                  <th>{{ t('counting.cols.status') }}</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="week in handoff.weeks" :key="week.from">
                  <td>{{ d(week.from) }} – {{ d(week.to) }}</td>
                  <td>{{ h(week.worked_minutes) }}</td>
                  <td>{{ week.reasons.map(reason => t(`counting.reasons.${reason}`, reason)).join(' · ') || t(`counting.status.${week.status}`) }}</td>
                </tr>
              </tbody>
            </VTable>
          </template>
          <VTextarea :model-value="handoff.message" readonly auto-grow :label="t('payrollPopulation.requestLabel')" />
        </VCardText>
        <VCardActions>
          <VBtn @click="handoff = null">{{ t('common.close') }}</VBtn>
          <VSpacer />
          <VBtn color="primary" :disabled="handoff.loading" @click="copyRequest">{{ t('payrollPopulation.copyRequest') }}</VBtn>
        </VCardActions>
      </VCard>
    </VDialog>
    <VDialog
      v-model="excl.open"
      max-width="520"
    >
      <VCard>
        <VCardTitle>{{ t('payrollPopulation.excludeTitle', { name: excl.person?.name }) }}</VCardTitle>
        <VCardText>
          <p class="text-body-2 mb-3">
            {{ t('payrollPopulation.excludeHint') }}
          </p>
          <AppSelect
            v-model="excl.reason"
            :items="data.reasons.map(r => ({ value: r, title: t(`payrollPopulation.reasons.${r}`) }))"
            :label="t('payrollPopulation.reason')"
            class="mb-3"
            data-test="pop-exclude-reason"
          />
          <AppTextField
            v-if="excl.reason === 'other_payroll_circuit'"
            v-model="excl.reference"
            :label="t('payrollPopulation.reference')"
            :hint="t('payrollPopulation.referenceHint')"
            persistent-hint
            class="mb-3"
            data-test="pop-exclude-reference"
          />
          <AppTextField
            v-model="excl.note"
            :label="t('payrollPopulation.note')"
            data-test="pop-exclude-note"
          />
          <p class="text-caption text-medium-emphasis mt-3 mb-0">
            {{ t('payrollPopulation.notExclusions') }}
          </p>
        </VCardText>
        <VCardActions>
          <VSpacer />
          <VBtn
            variant="text"
            @click="excl.open = false"
          >
            {{ t('common.cancel') }}
          </VBtn>
          <VBtn
            color="primary"
            :loading="busy"
            :disabled="!excl.reason || excl.note.trim().length < 5 || (excl.reason === 'other_payroll_circuit' && !excl.reference.trim())"
            data-test="pop-exclude-confirm"
            @click="confirmExclude"
          >
            {{ t('payrollPopulation.exclude') }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>
    <VDialog
      v-model="hours.open"
      max-width="520"
    >
      <VCard>
        <VCardTitle class="text-wrap">
          {{ t('payrollPopulation.hoursTitle', { name: hours.person?.name, hours: h(hours.person?.hours_not_valued?.minutes || 0) }) }}
        </VCardTitle>
        <VCardText>
          <p class="text-body-2 mb-3">
            {{ t('payrollPopulation.hoursHint') }}
          </p>
          <VRadioGroup
            v-model="hours.decision"
            data-test="pop-hours-decision"
          >
            <VRadio
              v-for="dd in data.hours_decisions"
              :key="dd"
              :value="dd"
              :label="t(`payrollPopulation.hoursDecisions.${dd}`)"
            />
          </VRadioGroup>
          <AppTextField
            v-model="hours.note"
            :label="t('payrollPopulation.note')"
            data-test="pop-hours-note"
          />
        </VCardText>
        <VCardActions>
          <VSpacer />
          <VBtn
            variant="text"
            @click="hours.open = false"
          >
            {{ t('common.cancel') }}
          </VBtn>
          <VBtn
            color="primary"
            :loading="busy"
            :disabled="!hours.decision || hours.note.trim().length < 5"
            data-test="pop-hours-confirm"
            @click="confirmHours"
          >
            {{ t('common.confirm') }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>
  </VCard>
</template>
