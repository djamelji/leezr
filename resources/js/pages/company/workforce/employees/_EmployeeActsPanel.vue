<script setup>
// Workforce finalisation Lot 1 (ADR-907) — Fiche › Temps & absences › « Statut, rémunération et prestations » : the four
// distinct dimensions of a person (status, contract regime, tracking, pay), and — when acts are tracked — the acts of
// the month with the actions the reader may take (declare for, approve / reject, rectify, cancel). Never oneself.
import AppDateField from '@/components/app/AppDateField.vue'
import AppDialog from '@/components/app/AppDialog.vue'
import { useAppToast } from '@/composables/useAppToast'
import { $api } from '@/utils/api'
import { formatDate } from '@/utils/datetime'

const props = defineProps({ employeeId: { type: [String, Number], required: true } })
const { t, locale } = useI18n()
const { toast } = useAppToast()
const data = ref(null)
const errText = e => Object.values(e?.data?.errors || {})[0]?.[0] || e?.data?.message || t('common.error')
const money = (c, cur) => c == null ? '—' : (c / 100).toLocaleString(locale.value, { style: 'currency', currency: cur || 'EUR' })
const qty = n => Number(n).toLocaleString(locale.value)
const statusColor = s => ({ approved: 'success', declared: 'warning', contested: 'error', rejected: 'error', cancelled: 'secondary', rectified: 'secondary' })[s] || 'secondary'
const load = async () => {
  data.value = await $api(`/workforce/employees/${props.employeeId}/acts`).catch(() => null)
}
onMounted(load)
const rights = computed(() => data.value?.rights || {})
// ADR-966.17 — without the right to read pay, the API withholds every amount and says so : « hidden », never « no rate »
const masked = computed(() => !!data.value?.amounts_masked)
const recordAmount = r => masked.value ? (r.priced ? t('acts.amountHidden') : t('acts.noRate')) : (r.unit_amount_cents == null ? t('acts.noRate') : money(r.total_cents, r.currency))
const typeTitle = ty => !ty.rate ? `${ty.name} · ${t('acts.noRate')}` : masked.value ? ty.name : `${ty.name} · ${money(ty.rate.amount_cents, ty.rate.currency)}`
const totals = computed(() => masked.value ? t('acts.amountHidden') : Object.entries(data.value?.summary?.total_by_currency || {}).map(([cur, c]) => money(c, cur)).join(' · ') || money(0))

// status
const stOpen = ref(false)
const st = ref({ worker_status: 'employee', reason: '', confirm_incoherence: false })
const openStatus = () => { st.value = { worker_status: data.value.worker_status, reason: '', confirm_incoherence: false }; stOpen.value = true }
const saveStatus = async () => {
  try {
    const r = await $api(`/workforce/employees/${props.employeeId}/worker-status`, { method: 'PUT', body: st.value })
    stOpen.value = false
    toast(r.warnings?.length ? t(`acts.statusWarnings.${r.warnings[0]}`) : t('acts.statusSaved'), r.warnings?.length ? 'warning' : 'success')
    await load()
  }
  catch (e) { toast(errText(e), 'error') }
}

// declare for
const decOpen = ref(false)
const dec = ref({})
const openDeclare = () => { dec.value = { act_type_id: data.value.types[0]?.id, date: new Date().toISOString().slice(0, 10), quantity: 1, reference: '', note: '' }; decOpen.value = true }
const saveDeclare = async () => {
  try {
    const r = await $api(`/workforce/employees/${props.employeeId}/acts`, { method: 'POST', body: dec.value })
    decOpen.value = false
    toast(r.possible_duplicate ? t('acts.possibleDuplicate') : t('acts.declared'), r.possible_duplicate ? 'warning' : 'success')
    await load()
  }
  catch (e) { toast(errText(e), 'error') }
}

// decisions
const act = ref({ open: false, mode: null, record: null, reason: '', quantity: null })
const openAct = (mode, record) => { act.value = { open: true, mode, record, reason: '', quantity: record.quantity } }
const decide = async (r, approve, reason = null) => {
  try {
    await $api(`/workforce/acts/${r.id}/decide`, { method: 'POST', body: { approve, reason, version: r.lock_version } })
    toast(approve ? t('acts.approved') : t('acts.rejected'), 'success')
    act.value.open = false
    await load()
  }
  catch (e) { toast(errText(e), 'error') }
}
const confirmAct = async () => {
  const { mode, record, reason, quantity } = act.value
  if (mode === 'reject') return decide(record, false, reason)
  try {
    if (mode === 'rectify') await $api(`/workforce/acts/${record.id}/rectify`, { method: 'POST', body: { quantity, reason } })
    else await $api(`/workforce/acts/${record.id}/cancel`, { method: 'POST', body: { reason } })
    act.value.open = false
    toast(t(`acts.done.${mode}`), 'success')
    await load()
  }
  catch (e) { toast(errText(e), 'error') }
}
</script>

<template>
  <VCard
    v-if="data && !data.schema_pending"
    class="mb-4"
    data-test="acts-panel"
  >
    <VCardText>
      <div class="d-flex flex-wrap align-center gap-2 mb-1">
        <span class="text-subtitle-1 font-weight-medium">{{ t('acts.panelTitle') }}</span>
        <VChip
          size="small"
          label
          :color="(data.effective_status || data.worker_status) === 'to_confirm' ? 'error' : (data.worker_status === 'employee' ? 'primary' : 'warning')"
          data-test="acts-worker-status"
        >
          {{ t(`acts.workerStatus.${data.effective_status || data.worker_status}`) }}
        </VChip>
        <VChip
          v-if="data.compensation_type"
          size="small"
          label
          data-test="acts-compensation"
        >
          {{ t(`employees.compensationTypes.${data.compensation_type}`) }}
        </VChip>
        <VChip
          size="small"
          label
          :color="data.acts_tracked ? 'info' : undefined"
          :variant="data.acts_tracked ? 'tonal' : 'outlined'"
          data-test="acts-tracked"
        >
          {{ data.acts_tracked ? t('acts.tracked') : t('acts.notTracked') }}
        </VChip>
        <VSpacer />
        <VBtn
          v-if="rights.set_status"
          size="small"
          variant="text"
          prepend-icon="tabler-user-cog"
          data-test="acts-status-edit"
          @click="openStatus"
        >
          {{ t('acts.changeStatus') }}
        </VBtn>
      </div>
      <div class="text-caption text-medium-emphasis">
        {{ t('acts.dimensionsHint') }}
      </div>
      <VAlert
        v-for="w in data.status_warnings"
        :key="w"
        type="warning"
        variant="tonal"
        density="compact"
        class="mt-2"
        :data-test="`acts-warning-${w}`"
      >
        {{ t(`acts.statusWarnings.${w}`) }}
      </VAlert>
    </VCardText>

    <template v-if="data.acts_tracked || data.records.length">
      <VDivider />
      <VCardText data-test="acts-records">
        <div class="d-flex flex-wrap align-center gap-2 mb-2">
          <span class="text-overline text-medium-emphasis">{{ t('acts.month', { from: formatDate(data.from), to: formatDate(data.to) }) }}</span>
          <VSpacer />
          <span class="text-body-2">{{ t('acts.approvedTotal') }} : <strong data-test="acts-total">{{ totals }}</strong></span>
          <VBtn
            v-if="rights.declare_for && data.acts_tracked && data.types.length"
            size="small"
            variant="tonal"
            prepend-icon="tabler-plus"
            data-test="acts-declare-for"
            @click="openDeclare"
          >
            {{ t('acts.declareFor') }}
          </VBtn>
        </div>
        <div
          v-if="data.summary.pending || data.summary.contested || data.summary.unpriced"
          class="text-caption text-warning mb-2"
        >
          {{ t('acts.pendingSummary', { pending: data.summary.pending, contested: data.summary.contested, unpriced: data.summary.unpriced }) }}
        </div>
        <div
          v-if="!data.records.length"
          class="text-body-2 text-medium-emphasis"
        >
          {{ t('acts.none') }}
        </div>
        <div
          v-for="r in data.records"
          :key="r.id"
          class="d-flex flex-wrap align-center gap-2 py-1"
          :data-test="`acts-record-${r.id}`"
        >
          <span class="text-body-2 font-weight-medium">{{ formatDate(r.date) }}</span>
          <span class="text-body-2">{{ qty(r.quantity) }} × {{ r.type?.name }}</span>
          <span class="text-body-2 text-medium-emphasis">{{ recordAmount(r) }}</span>
          <span
            v-if="r.reference"
            class="text-caption text-medium-emphasis"
          >{{ r.reference }}</span>
          <AppStatusChip
            :tone="statusColor(r.status)"
            :label="t(`acts.status.${r.status}`)"
          />
          <span
            v-if="r.decision_reason && ['contested', 'rejected', 'cancelled'].includes(r.status)"
            class="text-caption"
          >« {{ r.decision_reason }} »</span>
          <VSpacer />
          <template v-if="rights.decide && ['declared', 'contested'].includes(r.status)">
            <VBtn
              size="x-small"
              color="success"
              variant="tonal"
              :data-test="`acts-approve-${r.id}`"
              @click="decide(r, true)"
            >
              {{ t('acts.approve') }}
            </VBtn>
            <VBtn
              size="x-small"
              color="error"
              variant="text"
              :data-test="`acts-reject-${r.id}`"
              @click="openAct('reject', r)"
            >
              {{ t('acts.reject') }}
            </VBtn>
          </template>
          <VBtn
            v-if="rights.rectify && ['approved', 'contested', 'declared'].includes(r.status)"
            size="x-small"
            variant="text"
            :data-test="`acts-rectify-${r.id}`"
            @click="openAct('rectify', r)"
          >
            {{ t('acts.rectify') }}
          </VBtn>
          <VBtn
            v-if="rights.rectify && ['approved', 'declared', 'contested'].includes(r.status)"
            size="x-small"
            variant="text"
            color="secondary"
            :data-test="`acts-cancel-${r.id}`"
            @click="openAct('cancel', r)"
          >
            {{ t('acts.cancel') }}
          </VBtn>
        </div>
      </VCardText>
    </template>

    <AppDialog
      v-model="stOpen"
      :title="t('acts.changeStatus')"
      :subtitle="t('acts.statusHint')"
    >
      <AppSelect
        v-model="st.worker_status"
        :items="['employee', 'independent', 'contractor'].map(s => ({ value: s, title: t(`acts.workerStatus.${s}`) }))"
        :label="t('acts.workerStatusLabel')"
        class="mb-3"
        data-test="acts-status-select"
      />
      <AppTextField
        v-model="st.reason"
        :label="t('acts.reason')"
      />
      <VCheckbox
        v-if="data.status_warnings?.length || data.effective_status === 'to_confirm'"
        v-model="st.confirm_incoherence"
        :label="t('acts.confirmIncoherence')"
        density="compact"
        hide-details
        class="mt-2"
        data-test="acts-status-confirm"
      />
      <div class="d-flex justify-end gap-2 mt-4">
        <VBtn
          variant="outlined"
          @click="stOpen = false"
        >
          {{ t('common.cancel') }}
        </VBtn>
        <VBtn
          color="primary"
          data-test="acts-status-save"
          @click="saveStatus"
        >
          {{ t('common.save') }}
        </VBtn>
      </div>
    </AppDialog>

    <AppDialog
      v-model="decOpen"
      :title="t('acts.declareFor')"
      :subtitle="t('acts.declareForHint')"
    >
      <AppSelect
        v-model="dec.act_type_id"
        :items="data.types.map(ty => ({ value: ty.id, title: typeTitle(ty) }))"
        :label="t('acts.type')"
        class="mb-3"
        data-test="acts-declare-type"
      />
      <AppDateField
        v-model="dec.date"
        :max="new Date().toISOString().slice(0, 10)"
        :label="t('acts.date')"
        class="mb-3"
      />
      <AppTextField
        v-model="dec.quantity"
        type="number"
        step="0.5"
        :label="t('acts.quantity')"
        class="mb-3"
        data-test="acts-declare-quantity"
      />
      <AppTextField
        v-model="dec.reference"
        :label="t('acts.reference')"
        :hint="t('acts.referenceHint')"
        persistent-hint
        class="mb-3"
      />
      <div class="d-flex justify-end gap-2 mt-4">
        <VBtn
          variant="outlined"
          @click="decOpen = false"
        >
          {{ t('common.cancel') }}
        </VBtn>
        <VBtn
          color="primary"
          data-test="acts-declare-save"
          @click="saveDeclare"
        >
          {{ t('common.save') }}
        </VBtn>
      </div>
    </AppDialog>

    <AppDialog
      v-model="act.open"
      :title="act.mode ? t(`acts.dialog.${act.mode}`) : ''"
    >
      <AppTextField
        v-if="act.mode === 'rectify'"
        v-model="act.quantity"
        type="number"
        step="0.5"
        :label="t('acts.quantity')"
        class="mb-3"
        data-test="acts-rectify-quantity"
      />
      <AppTextField
        v-model="act.reason"
        :label="t('acts.reason')"
        data-test="acts-act-reason"
      />
      <div class="d-flex justify-end gap-2 mt-4">
        <VBtn
          variant="outlined"
          @click="act.open = false"
        >
          {{ t('common.cancel') }}
        </VBtn>
        <VBtn
          color="primary"
          data-test="acts-act-confirm"
          @click="confirmAct"
        >
          {{ t('common.confirm') }}
        </VBtn>
      </div>
    </AppDialog>
  </VCard>
</template>
