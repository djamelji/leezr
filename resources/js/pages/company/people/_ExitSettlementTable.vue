<script setup>
// ADR-942 (ADR-937 P2-B) — the end-of-contract settlement : Élément | Montant brut | Origine | État | Action.
// Amounts only with the compensation permission (the server sends none otherwise) ; validation and transmission to the
// pre-payroll only with the payroll validation right ; every input is reasoned and kept. Gross only : never a net.
// Sub-component — no definePage.
import { $api } from '@/utils/api'
import { displayLocale } from '@/utils/datetime'
import { useAppToast } from '@/composables/useAppToast'

const props = defineProps({ employeeId: { type: Number, required: true } })
const emit = defineEmits(['changed'])
const { t, te } = useI18n()
const { toast } = useAppToast()

const data = ref(null)
const can = ref({})
const loading = ref(false)
const busy = ref('')
const open = ref(null) // detail of one item
const inputDialog = ref({ open: false, key: '', value: '', values: '', reason: '', label: '' })
const reopenDialog = ref({ open: false, key: '', reason: '' })

// what an HR person can enter for a missing datum (never a rule : rules are validated by the Leezr legal reviewer)
const INPUT_FOR = { reference_monthly_pay: 'reference_monthly_pay', leave_reference_gross: 'leave_reference_gross', maintained_pay: 'maintained_pay',
  total_gross_paid: 'total_gross_paid', agreed_indemnity: 'agreed_indemnity', fixed_term_exception: 'fixed_term_exception',

  // ADR-943
  proration_method: 'proration_method', leave_reference_gross_previous: 'leave_reference_gross_previous', notice_requester: 'notice_requester',
  suspensions_in_amount: 'suspensions_in_amount', compensatory_rest_taken_minutes: 'compensatory_rest_taken_minutes', hourly_rate: 'hourly_rate' }

const EXCEPTIONS = ['none', 'refused_cdi', 'followed_by_cdi', 'seasonal_or_usage', 'student_holidays', 'early_end_employee_misconduct_force_majeure']


// ADR-943 : the inputs an item is computed from — an entered one can be corrected (reasoned, history kept) until validation
const ITEM_INPUTS = { paid_leave_indemnity: ['leave_reference_gross', 'leave_reference_gross_previous', 'maintained_pay'], exit_month_proration: ['proration_method'],
  notice_indemnity: ['proration_method', 'notice_requester'], dismissal_indemnity: ['reference_monthly_pay', 'suspensions_in_amount'], end_of_fixed_term_indemnity: ['fixed_term_exception', 'total_gross_paid'],
  conventional_break_indemnity: ['agreed_indemnity'], compensatory_rest: ['compensatory_rest_taken_minutes', 'hourly_rate'] }

const correctable = item => (can.value.edit && item.state !== 'validated' ? (ITEM_INPUTS[item.key] || []).filter(k => data.value?.inputs?.[k]) : [])
const ENUM_INPUTS = { proration_method: ['calendar_days', 'working_days', 'workable_days'], notice_requester: ['employer', 'employee'], suspensions_in_amount: ['exclude', 'include'] }
const STATE_COLOR = { computed: 'info', validated: 'success', to_check: 'warning', not_computable: 'error', in_payroll: 'secondary', not_due: 'default' }

const money = c => (c == null ? '—' : new Intl.NumberFormat(displayLocale(), { style: 'currency', currency: 'EUR' }).format(c / 100))
const label = (group, k) => (te(`exitSettlement.${group}.${k}`) ? t(`exitSettlement.${group}.${k}`) : k)
const missingLabel = m => (m.startsWith('rule:') ? t('exitSettlement.missing.rule', { rule: label('rule', m.slice(5)) }) : label('missing', m))

async function load() {
  loading.value = true
  try {
    const r = await $api(`/workforce/employees/${props.employeeId}/exit-settlement`)

    data.value = r.settlement
    can.value = r.can || {}
    if (!r.settlement && r.can?.edit) await act('compute', () => $api(`/workforce/employees/${props.employeeId}/exit-settlement/compute`, { method: 'POST' }), true)
  }
  finally { loading.value = false }
}
async function act(name, fn, silent = false) {
  busy.value = name
  try {
    const r = await fn()

    data.value = r.settlement
    can.value = r.can || can.value
    if (!silent) toast(t(`exitSettlement.done.${name.split(':')[0]}`), 'success')
    emit('changed')
    
    return r
  }
  catch (e) { toast(Object.values(e?.data?.errors || {})[0]?.[0] || e?.data?.message || t('common.error'), 'error') }
  finally { busy.value = '' }
}
const recompute = () => act('compute', () => $api(`/workforce/employees/${props.employeeId}/exit-settlement/compute`, { method: 'POST' }))

// ADR-944 : an amount resting on a method no validated rule sets is validated only after an explicit manual verification
const manualDialog = ref({ open: false, key: '', checked: false })
const isManual = item => !!item?.justification?.manual_check
const postValidate = (key, confirmed) => act(`validate:${key}`, () => $api(`/workforce/employees/${props.employeeId}/exit-settlement/items/${key}/validate`, { method: 'POST', body: confirmed ? { manual_check_confirmed: true } : {} }))

const validate = key => {
  const item = (data.value?.items || []).find(i => i.key === key)
  if (isManual(item)) { manualDialog.value = { open: true, key, checked: false } 

    return }
  postValidate(key, false)
}

const confirmManual = async () => {
  const r = await postValidate(manualDialog.value.key, true)
  if (r) manualDialog.value.open = false
}

const rec = computed(() => data.value?.reconciliation || null)
const transmit = () => act('transmit', () => $api(`/workforce/employees/${props.employeeId}/exit-settlement/transmit`, { method: 'POST' }))
const openInput = key => { inputDialog.value = { open: true, key, value: '', values: '', reason: '', label: '' } }

const submitInput = async () => {
  const d = inputDialog.value
  let value = d.value
  if (d.key === 'reference_monthly_pay') value = d.values.split(/[\s;]+/).filter(Boolean).map(v => Math.round(parseFloat(v.replace(',', '.')) * 100))
  else if (d.key === 'compensatory_rest_taken_minutes') value = Math.round(parseFloat(String(d.value).replace(',', '.')) * 60) // hours entered, minutes stored
  else if (d.key !== 'fixed_term_exception' && !ENUM_INPUTS[d.key]) value = Math.round(parseFloat(String(d.value).replace(',', '.')) * 100)
  const r = await act('input', () => $api(`/workforce/employees/${props.employeeId}/exit-settlement/inputs`, { method: 'POST', body: { key: d.key, value, reason: d.reason, label: d.label || undefined } }))
  if (r) d.open = false
}

const submitReopen = async () => {
  const d = reopenDialog.value
  const r = await act('reopen', () => $api(`/workforce/employees/${props.employeeId}/exit-settlement/items/${d.key}/reopen`, { method: 'POST', body: { reason: d.reason } }))
  if (r) d.open = false
}

const inputsFor = item => (item.missing || []).map(m => INPUT_FOR[m]).filter(Boolean)
const validatable = item => can.value.validate && ['computed', 'to_check', 'not_due'].includes(item.state) && item.gross_cents != null && !(item.missing || []).length
const origin = item => [item.origin?.reference, item.origin?.conventional, item.origin?.data ? label('data', item.origin.data) : null].filter(Boolean).join(' · ')
const segmentLine = s => (s.whole_month ? `${s.from} → ${s.to} : ${money(s.cents)}` : `${s.from} → ${s.to} : ${s.days}/${s.month_days} → ${money(s.cents)}`)

onMounted(load)
watch(() => props.employeeId, load)
defineExpose({ reload: load })
</script>

<template>
  <div data-test="exit-settlement">
    <VAlert
      type="warning"
      variant="tonal"
      density="compact"
      class="mb-3"
    >
      {{ t('exitSettlement.notFinal') }}
    </VAlert>
    <VAlert
      v-if="data && !can.see_amounts"
      type="info"
      variant="tonal"
      density="compact"
      class="mb-3"
      data-test="exit-settlement-restricted"
    >
      {{ t('exitSettlement.restricted') }}
    </VAlert>
    <VProgressLinear
      v-if="loading"
      indeterminate
      class="mb-2"
    />
    <!-- phone : one block per item (the five columns do not fit) -->
    <VList
      v-if="data && $vuetify.display.xs"
      density="compact"
      class="pa-0"
    >
      <VListItem
        v-for="item in data.items"
        :key="item.key"
        class="px-0 border-b"
        :data-test="`exit-item-${item.key}`"
      >
        <div class="d-flex align-start gap-2">
          <div class="flex-grow-1 text-body-2 text-wrap">
            {{ label('item', item.key) }}
          </div>
          <VChip
            class="flex-shrink-0 me-1"
            size="small"
            :color="STATE_COLOR[item.state]"
            variant="tonal"
            :data-test="`exit-state-${item.key}`"
          >
            {{ label('state', item.state) }}
          </VChip>
        </div>
        <div class="d-flex align-center justify-space-between mt-1">
          <span class="text-body-2 font-weight-medium">{{ can.see_amounts ? money(item.gross_cents) : '•••' }}</span>
          <span>
            <VBtn
              v-for="k in (can.edit ? inputsFor(item) : [])"
              :key="k"
              size="x-small"
              variant="tonal"
              class="ms-1"
              @click="openInput(k)"
            >{{ t('exitSettlement.enter') }}</VBtn>
            <VBtn
              v-if="validatable(item)"
              size="x-small"
              color="success"
              variant="tonal"
              class="ms-1"
              @click="validate(item.key)"
            >{{ t('exitSettlement.validate') }}</VBtn>
          </span>
        </div>
        <div
          v-if="item.missing?.length"
          class="text-caption text-error text-wrap"
        >
          {{ item.missing.map(missingLabel).join(' · ') }}
        </div>
        <div
          v-if="item.origin?.reference"
          class="text-caption text-medium-emphasis text-wrap"
        >
          {{ item.origin.reference }}
          <VChip
            v-if="item.origin?.demo"
            size="x-small"
            color="warning"
            variant="tonal"
          >
            {{ t('exitSettlement.demo') }}
          </VChip>
        </div>
      </VListItem>
    </VList>
    <VTable
      v-else-if="data"
      density="compact"
      class="exit-settlement-table"
    >
      <thead>
        <tr>
          <th>{{ t('exitSettlement.col.item') }}</th>
          <th class="text-end">
            {{ t('exitSettlement.col.gross') }}
          </th>
          <th class="d-none d-md-table-cell">
            {{ t('exitSettlement.col.origin') }}
          </th>
          <th>{{ t('exitSettlement.col.state') }}</th>
          <th class="text-end">
            {{ t('exitSettlement.col.action') }}
          </th>
        </tr>
      </thead>
      <tbody>
        <template
          v-for="item in data.items"
          :key="item.key"
        >
          <tr :data-test="`exit-item-${item.key}`">
            <td class="text-wrap py-2">
              {{ label('item', item.key) }}
              <div
                v-if="item.missing?.length"
                class="text-caption text-error"
              >
                {{ item.missing.map(missingLabel).join(' · ') }}
              </div>
              <div
                v-if="item.stale"
                class="text-caption text-warning"
              >
                {{ t('exitSettlement.stale') }}
              </div>
              <div
                v-if="item.payroll"
                class="text-caption text-medium-emphasis"
              >
                {{ t('exitSettlement.transmittedTo', { from: item.payroll.period?.[0], to: item.payroll.period?.[1] }) }}
              </div>
            </td>
            <td class="text-end text-no-wrap">
              {{ can.see_amounts ? money(item.gross_cents) : '•••' }}
            </td>
            <td
              class="d-none d-md-table-cell text-caption text-wrap"
              style="max-inline-size: 260px;"
            >
              {{ origin(item) }}
              <VChip
                v-if="item.origin?.demo"
                size="x-small"
                color="warning"
                variant="tonal"
                class="mt-1"
                data-test="exit-demo-rule"
              >
                {{ t('exitSettlement.demo') }}
              </VChip>
              <VChip
                v-if="isManual(item)"
                size="x-small"
                color="warning"
                variant="tonal"
                class="mt-1"
                prepend-icon="tabler-hand-stop"
                :data-test="`exit-manual-check-${item.key}`"
              >
                {{ t('exitSettlement.manualCheck') }}
              </VChip>
            </td>
            <td class="text-no-wrap">
              <VChip
                size="small"
                :color="STATE_COLOR[item.state]"
                variant="tonal"
                :data-test="`exit-state-${item.key}`"
              >
                {{ label('state', item.state) }}
              </VChip>
            </td>
            <td class="text-end text-no-wrap">
              <VBtn
                size="small"
                variant="text"
                icon
                :aria-label="t('exitSettlement.detail')"
                :data-test="`exit-detail-${item.key}`"
                @click="open = open === item.key ? null : item.key"
              >
                <VIcon icon="tabler-info-circle" />
              </VBtn>
              <VBtn
                v-for="k in (can.edit ? inputsFor(item) : [])"
                :key="k"
                size="small"
                variant="tonal"
                class="ms-1"
                :data-test="`exit-input-${k}`"
                @click="openInput(k)"
              >
                {{ t('exitSettlement.enter') }}
              </VBtn>
              <VBtn
                v-if="validatable(item)"
                size="small"
                color="success"
                variant="tonal"
                class="ms-1"
                :loading="busy === `validate:${item.key}`"
                :data-test="`exit-validate-${item.key}`"
                @click="validate(item.key)"
              >
                {{ t('exitSettlement.validate') }}
              </VBtn>
              <VBtn
                v-if="can.validate && item.state === 'validated' && !(item.payroll && item.payroll.run_status !== 'draft' && item.payroll.run_status !== 'computed')"
                size="small"
                variant="text"
                class="ms-1"
                :data-test="`exit-reopen-${item.key}`"
                @click="reopenDialog = { open: true, key: item.key, reason: '' }"
              >
                {{ t('exitSettlement.reopen') }}
              </VBtn>
            </td>
          </tr>
          <tr
            v-if="open === item.key"
            :data-test="`exit-justification-${item.key}`"
          >
            <td
              colspan="5"
              class="text-caption py-2 bg-surface-variant"
            >
              <div v-if="item.origin?.reference">
                {{ t('exitSettlement.ruleLine', { ref: item.origin.reference, status: label('ruleStatus', item.origin.rule_status) }) }}
              </div>
              <div v-if="item.justification?.formula && can.see_amounts">
                {{ t('exitSettlement.formula') }} : <code>{{ item.justification.formula }}</code>
              </div>
              <div v-if="item.justification?.seniority_months != null">
                {{ t('exitSettlement.seniority', { m: item.justification.seniority_months, end: item.justification.seniority_end || '' }) }}
              </div>
              <div v-if="item.justification?.reference?.retained && can.see_amounts">
                {{ t('exitSettlement.reference', { avg: money(item.justification.reference.average_cents), n: item.justification.reference.average_months, third: money(item.justification.reference.third_cents), kept: label('retained', item.justification.reference.retained) }) }}
              </div>
              <div v-if="item.justification?.retained && !item.justification?.reference">
                {{ t('exitSettlement.retained', { what: label('retained', item.justification.retained) }) }}
              </div>
              <div v-if="item.justification?.days_paid != null">
                {{ t('exitSettlement.daysLine', { days: item.justification.days_paid, total: item.justification.days_period, method: label('option', item.justification.method) }) }}
              </div>
              <div v-if="item.justification?.segments?.length && can.see_amounts">
                {{ t('exitSettlement.segments') }} :
                <span
                  v-for="(sg, i) in item.justification.segments"
                  :key="i"
                  class="d-block"
                >{{ sg.period ? t('exitSettlement.periodsLine', { period: label('period', sg.period), gross: money(sg.gross?.cents), tenth: money(sg.tenth_cents) }) : segmentLine(sg) }}</span>
              </div>
              <div v-if="item.justification?.suspension_days">
                {{ t('exitSettlement.suspensions', { days: item.justification.suspension_days, list: (item.justification.suspensions || []).map(p => `${p.from} → ${p.to}`).join(', ') }) }}
              </div>
              <div v-if="item.justification?.reason">
                {{ t('exitSettlement.reasonLine', { reason: label('reason', item.justification.reason) }) }}
              </div>
              <div
                v-if="correctable(item).length"
                class="mt-1"
              >
                {{ t('exitSettlement.correctInputs') }} :
                <VBtn
                  v-for="k in correctable(item)"
                  :key="k"
                  size="x-small"
                  variant="tonal"
                  class="ms-1"
                  :data-test="`exit-correct-${k}`"
                  @click="openInput(k)"
                >
                  {{ label('input', k) }}
                </VBtn>
              </div>
              <div
                v-for="(h, i) in item.history || []"
                :key="i"
              >
                {{ label('history', h.action) }} — {{ h.at ? new Date(h.at).toLocaleString(displayLocale()) : '' }}<span v-if="h.reason"> — {{ h.reason }}</span>
              </div>
            </td>
          </tr>
        </template>
      </tbody>
    </VTable>

    <div
      v-if="data"
      class="d-flex flex-wrap align-center gap-3 mt-3"
    >
      <div
        v-if="can.see_amounts"
        data-test="exit-total"
      >
        <div class="text-body-1 font-weight-medium">
          {{ t('exitSettlement.provisionalTotal', { amount: money(data.provisional_total_cents) }) }}
        </div>
        <div class="text-caption text-medium-emphasis">
          {{ t('exitSettlement.grossOnly') }}
        </div>
      </div>
      <VSpacer />
      <VBtn
        v-if="can.edit"
        variant="text"
        :loading="busy === 'compute'"
        data-test="exit-recompute"
        @click="recompute"
      >
        {{ t('exitSettlement.recompute') }}
      </VBtn>
      <VBtn
        v-if="can.validate && data.counts.to_transmit"
        color="primary"
        :loading="busy === 'transmit'"
        data-test="exit-transmit"
        @click="transmit"
      >
        {{ t('exitSettlement.transmit', { n: data.counts.to_transmit }) }}
      </VBtn>
    </div>

    <!-- ADR-944 : how the two totals are made — each amount counted once -->
    <VCard
      v-if="can.see_amounts && rec"
      variant="outlined"
      class="mt-3"
      data-test="exit-reconciliation"
    >
      <VCardText class="pa-3">
        <div class="text-body-2 font-weight-medium mb-1">
          {{ t('exitSettlement.reconciliation.title') }}
        </div>
        <VTable density="compact">
          <tbody>
            <tr v-if="rec.pre_payroll_month_cents != null">
              <td>{{ t('exitSettlement.reconciliation.prePayrollMonth') }}</td>
              <td class="text-end text-no-wrap">
                {{ money(rec.pre_payroll_month_cents) }}
              </td>
            </tr>
            <tr v-if="rec.regularisation_cents != null">
              <td>{{ t('exitSettlement.reconciliation.regularisation') }}</td>
              <td class="text-end text-no-wrap">
                {{ money(rec.regularisation_cents) }}
              </td>
            </tr>
            <tr v-if="rec.month_due_cents != null">
              <td class="text-medium-emphasis">
                {{ t('exitSettlement.reconciliation.monthDue') }}
              </td>
              <td class="text-end text-no-wrap text-medium-emphasis">
                {{ money(rec.month_due_cents) }}
              </td>
            </tr>
            <tr
              v-for="i in rec.indemnities"
              :key="i.key"
            >
              <td>{{ label('item', i.key) }}</td>
              <td class="text-end text-no-wrap">
                {{ money(i.cents) }}
              </td>
            </tr>
            <tr data-test="exit-rec-exit-sums">
              <td class="font-weight-medium">
                {{ t('exitSettlement.reconciliation.exitSums') }}
              </td>
              <td class="text-end text-no-wrap font-weight-medium">
                {{ money(rec.exit_sums_cents) }}
              </td>
            </tr>
            <tr data-test="exit-rec-transmitted">
              <td>{{ t('exitSettlement.reconciliation.transmitted') }}</td>
              <td class="text-end text-no-wrap">
                {{ money(rec.transmitted_cents) }}
              </td>
            </tr>
            <tr data-test="exit-rec-paid-basis">
              <td class="font-weight-medium">
                {{ t('exitSettlement.reconciliation.paidBasis') }}
              </td>
              <td class="text-end text-no-wrap font-weight-medium">
                {{ money(rec.paid_basis_cents) }}
              </td>
            </tr>
          </tbody>
        </VTable>
        <div class="text-caption text-medium-emphasis mt-1 text-wrap">
          {{ t('exitSettlement.reconciliation.hint') }}
        </div>
      </VCardText>
    </VCard>

    <VDialog
      v-model="manualDialog.open"
      max-width="460"
    >
      <VCard :title="t('exitSettlement.manualCheck')">
        <VCardText>
          <p class="text-body-2">
            {{ t('exitSettlement.manualCheckHint') }}
          </p>
          <VCheckbox
            v-model="manualDialog.checked"
            :label="t('exitSettlement.manualCheckConfirm')"
            data-test="exit-manual-confirm"
          />
        </VCardText>
        <VCardActions>
          <VSpacer />
          <VBtn
            variant="text"
            @click="manualDialog.open = false"
          >
            {{ t('common.cancel') }}
          </VBtn>
          <VBtn
            color="success"
            :disabled="!manualDialog.checked"
            :loading="busy === `validate:${manualDialog.key}`"
            data-test="exit-manual-validate"
            @click="confirmManual"
          >
            {{ t('exitSettlement.validate') }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <!-- framed input : value + reason, kept with its author and history -->
    <VDialog
      v-model="inputDialog.open"
      max-width="460"
    >
      <VCard :title="label('input', inputDialog.key)">
        <VCardText>
          <p class="text-body-2 text-medium-emphasis">
            {{ label('inputHint', inputDialog.key) }}
          </p>
          <AppSelect
            v-if="inputDialog.key === 'fixed_term_exception'"
            v-model="inputDialog.value"
            :items="EXCEPTIONS.map(k => ({ value: k, title: label('exception', k) }))"
            :label="label('input', inputDialog.key)"
            data-test="exit-input-value"
          />
          <AppSelect
            v-else-if="ENUM_INPUTS[inputDialog.key]"
            v-model="inputDialog.value"
            :items="ENUM_INPUTS[inputDialog.key].map(k => ({ value: k, title: label('option', k) }))"
            :label="label('input', inputDialog.key)"
            data-test="exit-input-value"
          />
          <AppTextarea
            v-else-if="inputDialog.key === 'reference_monthly_pay'"
            v-model="inputDialog.values"
            rows="3"
            :label="t('exitSettlement.monthlyList')"
            data-test="exit-input-values"
          />
          <AppTextField
            v-else
            v-model="inputDialog.value"
            type="number"
            :label="inputDialog.key === 'compensatory_rest_taken_minutes' ? t('exitSettlement.hours') : t('exitSettlement.amountEuros')"
            data-test="exit-input-value"
          />
          <AppTextarea
            v-model="inputDialog.reason"
            class="mt-3"
            rows="2"
            :label="t('exitSettlement.inputReason') + ' *'"
            data-test="exit-input-reason"
          />
        </VCardText>
        <VCardActions>
          <VSpacer />
          <VBtn
            variant="text"
            @click="inputDialog.open = false"
          >
            {{ t('common.cancel') }}
          </VBtn>
          <VBtn
            color="primary"
            :disabled="inputDialog.reason.trim().length < 5 || (inputDialog.value === '' && !inputDialog.values)"
            :loading="busy === 'input'"
            data-test="exit-input-save"
            @click="submitInput"
          >
            {{ t('common.save') }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <VDialog
      v-model="reopenDialog.open"
      max-width="440"
    >
      <VCard :title="t('exitSettlement.reopen')">
        <VCardText>
          <p class="text-body-2 text-medium-emphasis">
            {{ t('exitSettlement.reopenHint') }}
          </p>
          <AppTextarea
            v-model="reopenDialog.reason"
            rows="2"
            :label="t('exitSettlement.inputReason') + ' *'"
            data-test="exit-reopen-reason"
          />
        </VCardText>
        <VCardActions>
          <VSpacer />
          <VBtn
            variant="text"
            @click="reopenDialog.open = false"
          >
            {{ t('common.cancel') }}
          </VBtn>
          <VBtn
            color="warning"
            :disabled="reopenDialog.reason.trim().length < 5"
            :loading="busy === 'reopen'"
            data-test="exit-reopen-save"
            @click="submitReopen"
          >
            {{ t('exitSettlement.reopen') }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>
  </div>
</template>
