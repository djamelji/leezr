<script setup>
// ADR-910 R0 / R1.1 — WHO the period must cover and where each person stands (computed, excluded on evidence, awaiting
// approval, missing, blocked), with what to do. An exclusion is a situation the server demonstrates (or a documented
// circuit approved by another person) ; hours no validated rule values wait for a decision on their quantity and the
// amount stays « incomplete ». The consequences of an export are shown here, a partial export never closes the period.
import { useAppToast } from '@/composables/useAppToast'
import { useCan } from '@/composables/useCan'
import { $api } from '@/utils/api'

// ADR-912 (U5) — `section` : the part of the guided preparation shown at this step (people = ① Effectif,
// time = ② Temps actions, export = ⑤ partial export) ; 'all' keeps the historical single block.
const props = defineProps({ run: { type: Object, required: true }, section: { type: String, default: 'all' } })
const emit = defineEmits(['changed', 'loaded', 'goto'])
const show = part => props.section === 'all' || props.section === part
const router = useRouter()

// ADR-912 (U5, UX-05) — each cause of a missing / blocked person leads to ITS correction (the target screen keeps its
// own rights and rules) ; excluding is never the way out : it is the last entry of the row menu, with evidence.
const TIME = ['missing_timesheet', 'not_prepared', 'timesheet_has_errors', 'zero_worked_minutes', 'zero_worked_days', 'presence_to_qualify', 'overtime_unqualified', 'counting_unverifiable', 'counting_unknown', 'counting_changed', 'week_across_periods', 'part_time_hours_beyond_contract', 'work_model_overtime_not_qualified']
const PAY = ['missing_compensation', 'compensation_gap', 'zero_base_salary', 'worker_status_to_confirm', 'not_salaried', 'acts_pending', 'acts_currency_mismatch']
const CONTRACT = ['invalid_weekly_hours', 'work_model_unknown', 'work_model_tracking_unsupported', 'work_model_compensation_mismatch', 'regime_changed_in_period', 'no_contract']
const ABSENCE = ['absence_document_missing', 'absence_authorization_undecided', 'presence_unjustified_absence']
const fixOf = p => {
  const types = (p.reasons || []).map(r => r.type)
  if (types.some(x => TIME.includes(x))) return { key: 'time', to: { name: 'company-workforce-time', params: { tab: 'timesheets' } } }
  if (types.some(x => PAY.includes(x)) && can('workforce.view')) return { key: 'pay', to: { name: 'company-people-person-ref', params: { personRef: `employee-${p.employee_id}`, tab: 'profile' } } }
  if (types.some(x => CONTRACT.includes(x)) && can('workforce.view')) return { key: 'contract', to: { name: 'company-people-person-ref', params: { personRef: `employee-${p.employee_id}`, tab: 'documents' } } }
  if (types.some(x => ABSENCE.includes(x)) && (can('workforce.leave_manage') || can('workforce.leave_approve'))) return { key: 'absence', to: { name: 'company-workforce-leave', params: { tab: 'files' } } }

  return null
}
const runFix = f => router.push(f.to)
const { t, locale } = useI18n()
const { toast } = useAppToast()
const { can, canWrite } = useCan()
const data = ref(null)
const busy = ref(false)
const excl = ref({ open: false, person: null, reason: null, note: '', reference: '' })
const hours = ref({ open: false, person: null, decision: null, note: '' })
const open = computed(() => ['draft', 'computed'].includes(props.run.status))
const STATES = ['calculated', 'excluded', 'pending_exclusion', 'missing', 'blocked']
const COLORS = { calculated: 'success', excluded: 'secondary', pending_exclusion: 'info', missing: 'error', blocked: 'warning' }
const toFix = computed(() => (data.value?.people || []).filter(p => p.state !== 'calculated' || p.amount_status === 'incomplete'))
const ready = computed(() => (data.value?.people || []).filter(p => p.state === 'calculated'))
const hasHoursToDecide = p => p.hours_not_valued && (!p.hours_not_valued.decision || p.state === 'blocked')
const h = m => `${Math.floor(m / 60)} h${m % 60 ? String(m % 60).padStart(2, '0') : ''}`

const load = async () => {
  data.value = await $api(`/workforce/payroll/${props.run.id}/population`).catch(() => null)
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

const confirmHours = async () => {
  const x = hours.value
  if (await act('hours-decisions', { employee_id: x.person.employee_id, decision: x.decision, note: x.note })) hours.value.open = false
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
const reasonText = r => (r.uncovered?.length ? t('payrollPopulation.uncovered', { ranges: r.uncovered.map(u => (u.from === u.to ? d(u.from) : `${d(u.from)} → ${d(u.to)}`)).join(', ') }) : r.message)
</script>

<template>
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
        :type="data.complete ? 'success' : 'warning'"
        variant="tonal"
        density="compact"
        class="mb-3"
        data-test="pop-verdict"
      >
        {{ data.complete ? t('payrollPopulation.complete') : t('payrollPopulation.incomplete') }}
      </VAlert>
      <div
        v-if="open"
        class="d-flex flex-wrap gap-2 mb-3"
      >
        <VBtn
          v-if="show('time') && canWrite('workforce.payroll_prepare')"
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
          v-if="show('export') && run.status === 'computed' && ready.length && !data.complete && canWrite('workforce.payroll_export')"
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
          v-if="show('time') && canWrite('workforce.time_approve')"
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
              <div v-if="p.exclusion.problem">
                {{ p.exclusion.problem }}
              </div>
            </template>
            <template v-else>
              <div
                v-for="(r, i) in p.reasons"
                :key="i"
              >
                {{ reasonText(r) }}
              </div>
            </template>
            <div
              v-if="p.hours_not_valued"
              :data-test="`pop-hours-${p.employee_id}`"
            >
              {{ t('payrollPopulation.hoursNotValued', { hours: h(p.hours_not_valued.minutes) }) }}
              <template v-if="p.hours_not_valued.decision">
                — {{ t(`payrollPopulation.hoursDecisions.${p.hours_not_valued.decision.decision}`) }}
              </template>
            </div>
          </div>
          <template #append>
            <!-- ADR-912 (U5) — the correction of THIS cause first -->
            <VBtn
              v-if="open && ['missing', 'blocked'].includes(p.state) && fixOf(p)"
              size="small"
              variant="text"
              color="primary"
              :data-test="`pop-fix-${p.employee_id}`"
              @click="runFix(fixOf(p))"
            >
              {{ t(`payrollPopulation.fix.${fixOf(p).key}`) }}
            </VBtn>
            <VBtn
              v-if="open && hasHoursToDecide(p) && canWrite('workforce.payroll_validate')"
              size="small"
              variant="text"
              :data-test="`pop-hours-decide-${p.employee_id}`"
              @click="openHours(p)"
            >
              {{ t('payrollPopulation.decideHours') }}
            </VBtn>
            <VBtn
              v-if="open && p.state === 'pending_exclusion' && canWrite('workforce.payroll_validate')"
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
