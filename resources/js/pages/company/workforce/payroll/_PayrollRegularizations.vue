<script setup>
import AppEmptyState from '@/components/app/AppEmptyState.vue'
// C3.1 (ADR-907) — corrections made AFTER validation, as payroll preparation sees them : the corrected day (its locked
// period stays untouched), the correction, who and why, and its PROCESSING status : to process → included in ONE later
// open period as a distinct adjustment, or dismissed with a reason (reopenable while that period is open). No amount
// is computed here. Stock components only (VDataTable, AppSegmented, AppStatusChip, AppSelect, AppTextarea, VDialog).
import AppStatusChip from '@/components/app/AppStatusChip.vue'
import AppSegmented from '@/components/app/AppSegmented.vue'
import { $api } from '@/utils/api'
import { useAppToast } from '@/composables/useAppToast'
import { useModuleHistory } from '@/composables/useModuleHistory'

const { readOnly } = useModuleHistory() // P3-b : an archived module's history is read-only

const { t, locale } = useI18n()
const { toast } = useAppToast()
const data = ref({ regularizations: [], counts: {} })
const loading = ref(false)
const filter = ref('to_process')
const errText = e => Object.values(e?.data?.errors || {})[0]?.[0] || e?.data?.message || t('common.error')
async function load() {
  loading.value = true
  try { data.value = await $api(`/workforce/payroll/regularizations${filter.value ? `?status=${filter.value}` : ''}`) }
  catch (e) { toast(errText(e), 'error') }
  finally { loading.value = false }
}
onMounted(load)
watch(filter, load)

const day = d => (d ? new Date(`${d}T12:00:00`).toLocaleDateString(locale.value, { day: 'numeric', month: 'short', year: 'numeric' }) : '—')
const hm = m => `${m > 0 ? '+' : '−'}${Math.floor(Math.abs(m) / 60)} h ${String(Math.abs(m) % 60).padStart(2, '0')}`
const filterItems = computed(() => [
  ...['to_process', 'included', 'dismissed'].map(v => ({ value: v, label: `${t(`payrollReg.status.${v}`)} (${data.value.counts?.[v] || 0})` })),
  { value: null, label: t('payrollReg.all') },
])
const TONE = { to_process: 'warning', included: 'success', dismissed: 'secondary' }
const headers = computed(() => [
  { title: t('payrollReg.columns.employee'), key: 'employee' },
  { title: t('payrollReg.columns.day'), key: 'date' },
  { title: t('payrollReg.columns.correction'), key: 'minutes' },
  { title: t('payrollReg.columns.status'), key: 'status' },
  { title: '', key: 'actions', sortable: false, align: 'end' },
])

const dialog = ref(null) // { mode: 'include'|'dismiss'|'reopen', row }
const form = ref({ payroll_run_id: null, note: '' })
const busy = ref(false)
function open(mode, row) { form.value = { payroll_run_id: row.eligible_runs?.[0]?.id ?? null, note: '' }; dialog.value = { mode, row } }
async function submit() {
  busy.value = true
  try {
    const { mode, row } = dialog.value
    await $api(`/workforce/payroll/regularizations/${row.id}/${mode}`, { method: 'POST', body: mode === 'include' ? form.value : { note: form.value.note } })
    toast(t(`payrollReg.done.${mode}`), 'success')
    dialog.value = null
    await load()
  }
  catch (e) { toast(errText(e), 'error') }
  finally { busy.value = false }
}
</script>

<template>
  <div data-test="payroll-regularizations">
    <VAlert
      type="info"
      variant="tonal"
      density="compact"
      class="mb-4"
    >
      {{ t('payrollReg.intro') }}
    </VAlert>
    <!-- C3.1-UX : stock segmented control (ADR-855) instead of a divided VBtnToggle that overlapped and truncated its
         labels ; wraps on a narrow screen rather than clipping -->
    <div
      class="payroll-reg-filters mb-4"
      data-test="payroll-reg-filters"
    >
      <AppSegmented
        v-model="filter"
        :items="filterItems"
        :aria-label="t('payrollReg.filterLabel')"
      />
    </div>
    <VCard>
      <VDataTable
        :headers="headers"
        :items="data.regularizations"
        :loading="loading"
        :items-per-page="25"
      >
        <template #item.employee="{ item }">
          <div class="font-weight-medium">
            {{ item.employee.name }}
          </div>
          <div class="text-caption text-medium-emphasis">
            {{ t('payrollReg.byOn', { who: item.author || '—', date: day(item.booked_on) }) }}
          </div>
        </template>
        <template #item.date="{ item }">
          <div>{{ day(item.date) }}</div>
          <div
            v-if="item.corrected_period"
            class="text-caption text-medium-emphasis"
          >
            {{ t('payrollReg.lockedPeriod', { from: day(item.corrected_period.period_start), to: day(item.corrected_period.period_end), status: t(`payrollReg.periodStatus.${item.corrected_period.status}`, item.corrected_period.status) }) }}
          </div>
        </template>
        <template #item.minutes="{ item }">
          <div class="font-weight-medium">
            {{ hm(item.minutes) }} <span class="text-caption">({{ item.from }}–{{ item.to }})</span>
          </div>
          <div class="text-caption text-medium-emphasis">
            « {{ item.reason }} »
          </div>
        </template>
        <template #item.status="{ item }">
          <AppStatusChip
            :tone="TONE[item.status]"
            :label="t(`payrollReg.status.${item.status}`)"
            :data-test="`payroll-reg-status-${item.id}`"
          />
          <div
            v-if="item.payroll_run"
            class="text-caption text-medium-emphasis"
          >
            {{ t('payrollReg.inRun', { from: day(item.payroll_run.period_start), to: day(item.payroll_run.period_end) }) }}
          </div>
          <div
            v-if="item.processed_by"
            class="text-caption text-medium-emphasis"
          >
            {{ item.processed_by }}<template v-if="item.processing_note">
              · « {{ item.processing_note }} »
            </template>
          </div>
        </template>
        <template #item.actions="{ item }">
          <template v-if="readOnly" />
          <template v-else-if="item.status === 'to_process'">
            <VBtn
              size="small"
              variant="tonal"
              color="primary"
              class="me-1"
              :disabled="!item.eligible_runs.length"
              :data-test="`payroll-reg-include-${item.id}`"
              @click="open('include', item)"
            >
              {{ t('payrollReg.include') }}
            </VBtn>
            <VBtn
              size="small"
              variant="text"
              :data-test="`payroll-reg-dismiss-${item.id}`"
              @click="open('dismiss', item)"
            >
              {{ t('payrollReg.dismiss') }}
            </VBtn>
          </template>
          <VBtn
            v-else-if="!item.payroll_run || ['draft', 'computed'].includes(item.payroll_run.status)"
            size="small"
            variant="text"
            :data-test="`payroll-reg-reopen-${item.id}`"
            @click="open('reopen', item)"
          >
            {{ t('payrollReg.reopen') }}
          </VBtn>
        </template>
        <template #no-data>
          <AppEmptyState
            compact
            :title="t('payrollReg.empty')"
          />
        </template>
      </VDataTable>
    </VCard>

    <VDialog
      :model-value="!!dialog"
      max-width="480"
      @update:model-value="v => !v && (dialog = null)"
    >
      <VCard
        v-if="dialog"
        :title="t(`payrollReg.dialog.${dialog.mode}`)"
      >
        <VCardText class="d-flex flex-column gap-3">
          <div class="text-body-2">
            {{ dialog.row.employee.name }} · {{ day(dialog.row.date) }} · {{ hm(dialog.row.minutes) }}
          </div>
          <AppSelect
            v-if="dialog.mode === 'include'"
            v-model="form.payroll_run_id"
            :items="dialog.row.eligible_runs.map(r => ({ value: r.id, title: `${day(r.period_start)} → ${day(r.period_end)}` }))"
            :label="t('payrollReg.targetRun')"
            :hint="t('payrollReg.targetRunHint')"
            persistent-hint
            data-test="payroll-reg-run"
          />
          <AppTextarea
            v-model="form.note"
            rows="2"
            :label="t('payrollReg.note')"
            data-test="payroll-reg-note"
          />
        </VCardText>
        <VCardActions>
          <VSpacer />
          <VBtn
            variant="text"
            @click="dialog = null"
          >
            {{ t('common.cancel') }}
          </VBtn>
          <VBtn
            color="primary"
            :loading="busy"
            :disabled="dialog.mode === 'include' ? !form.payroll_run_id : form.note.trim().length < 3"
            data-test="payroll-reg-confirm"
            @click="submit"
          >
            {{ t('common.confirm') }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>
  </div>
</template>

<style scoped>
.payroll-reg-filters { max-inline-size: 100%; }
.payroll-reg-filters :deep(.app-seg) { flex-wrap: wrap; max-inline-size: 100%; }
</style>
