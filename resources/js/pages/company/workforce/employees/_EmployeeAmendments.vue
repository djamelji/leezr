<script setup>
// ADR-867 (Workforce 6.0 phase 1) — amendments of the principal contract + situation at a date.
// Real API (no simulation): GET /workforce/employees/{id}/amendments, POST …/contracts/{cid}/amendments,
// POST …/amendments/{aid}/submit|sign|cancel with expected_version (409 = changed by someone else meanwhile).
import AppDrawer from '@/components/app/AppDrawer.vue'
import AppStatusChip from '@/components/app/AppStatusChip.vue'
import { useCan } from '@/composables/useCan'
import { useAppToast } from '@/composables/useAppToast'
import { useEmployeesStore } from '@/modules/company/workforce/employees.store'
import { $api } from '@/utils/api'
import { displayLocale } from '@/utils/datetime'

const props = defineProps({
  employee: { type: Object, required: true },
})

const emit = defineEmits(['updated'])
const { t, locale } = useI18n()
const { can } = useCan()
const { toast } = useAppToast()
const employeesStore = useEmployeesStore()

const loading = ref(true)
const error = ref(false)
const date = ref(new Date().toISOString().slice(0, 10))
const data = ref({ situation: null, amendments: [] })
const busy = ref(null)

const canWrite = computed(() => can('workforce.contracts'))
const canComp = computed(() => can('workforce.compensation_manage'))
const canReadComp = computed(() => can('workforce.compensation_read'))
const currentContract = computed(() => (props.employee.contracts || []).find(c => c.is_current && ['active', 'suspended'].includes(c.status)))

const fmtDate = d => (d ? new Date(d).toLocaleDateString(displayLocale(locale.value)) : '—')
const money = c => (c == null ? '—' : new Intl.NumberFormat(displayLocale(locale.value), { style: 'currency', currency: 'EUR' }).format(c / 100))

const statusTone = s => ({ draft: 'secondary', to_sign: 'warning', signed: 'info', effective: 'success', cancelled: 'secondary' })[s] || 'secondary'

const fieldLabel = f => t(`amendments.fields.${f}`)

const formatValue = (field, v) => {
  if (v === null || v === undefined || v === '') return '—'
  if (['base_salary_cents', 'hourly_rate_cents', 'daily_rate_cents'].includes(field)) return money(v)
  if (field === 'weekly_hours') return `${Number(v)} h`
  if (field === 'end_date') return fmtDate(v)
  if (field === 'job_role_id') return employeesStore.jobRoles.find(r => r.id === v)?.title || `#${v}`
  if (field === 'work_model_key') return t(`amendments.workModels.${v}`)

  return String(v)
}

async function load() {
  loading.value = true
  error.value = false
  try {
    data.value = await $api(`/workforce/employees/${props.employee.id}/amendments`, { query: { date: date.value } })
  }
  catch { error.value = true }
  finally { loading.value = false }
}

onMounted(() => {
  load()
  if (!employeesStore.jobRoles.length) employeesStore.fetchJobRoles().catch(() => {})
})
watch(date, load)

// ── create ──
const drawer = ref(false)

const form = ref({ type: 'working_time', effective_date: '', weekly_hours: null, work_model_key: null, base_salary_cents: null, job_role_id: null, end_date: null, reason: '' })

const types = computed(() => ['working_time', 'compensation', 'position', 'dates', 'mixed']
  .filter(k => k !== 'compensation' || canComp.value)
  .map(k => ({ value: k, title: t(`amendments.types.${k}`) })))

const showField = f => ({
  weekly_hours: ['working_time', 'mixed'],
  work_model_key: ['working_time', 'mixed'],
  base_salary_cents: ['compensation', 'mixed'],
  job_role_id: ['position', 'mixed'],
  end_date: ['dates', 'mixed'],
})[f].includes(form.value.type) && (f !== 'base_salary_cents' || canComp.value)

const openCreate = () => {
  form.value = { type: 'working_time', effective_date: '', weekly_hours: null, work_model_key: null, base_salary_cents: null, job_role_id: null, end_date: null, reason: '' }
  drawer.value = true
}

const formErrors = ref({})

async function create() {
  formErrors.value = {}

  const changes = {}
  for (const f of ['weekly_hours', 'work_model_key', 'job_role_id', 'end_date'])
    if (showField(f) && form.value[f] !== null && form.value[f] !== '') changes[f] = form.value[f]
  if (showField('base_salary_cents') && form.value.base_salary_cents !== null && form.value.base_salary_cents !== '')
    changes.base_salary_cents = Math.round(Number(form.value.base_salary_cents) * 100)
  busy.value = 'create'
  try {
    await $api(`/workforce/employees/${props.employee.id}/contracts/${currentContract.value.id}/amendments`, {
      method: 'POST',
      body: { type: form.value.type, effective_date: form.value.effective_date, changes, reason: form.value.reason || null },
    })
    drawer.value = false
    toast(t('amendments.created'), 'success')
    await load()
  }
  catch (e) {
    const body = e?.data || e?.response?._data || {}

    formErrors.value = body.errors || { amendment: [body.message || t('common.error')] }
  }
  finally { busy.value = null }
}

// ── transitions ──
async function act(a, action, body = {}) {
  busy.value = `${action}-${a.id}`
  try {
    await $api(`/workforce/employees/${props.employee.id}/amendments/${a.id}/${action}`, { method: 'POST', body: { expected_version: a.version, ...body } })
    toast(t(`amendments.done.${action}`), 'success')
    await load()
    emit('updated')
  }
  catch (e) {
    const status = e?.statusCode || e?.response?.status
    if (status === 409) toast(t('amendments.conflict'), 'warning')
    else toast(e?.data?.message || e?.response?._data?.message || t('common.error'), 'error')
    await load()
  }
  finally { busy.value = null }
}

const cancelTarget = ref(null)
const cancelReason = ref('')

const situationRows = computed(() => {
  const s = data.value.situation
  if (!s) return []
  const keys = ['weekly_hours', 'work_model_key', 'job_role_id', 'end_date']
  if (canReadComp.value) keys.push('base_salary_cents')

  return keys.map(k => ({ key: k, value: formatValue(k, s.values[k]), origin: s.origins[k] }))
})

const originLabel = o => (o?.startsWith('amendment:') ? t('amendments.originAmendment', { id: o.split(':')[1] }) : t('amendments.originContract'))
</script>

<template>
  <VCard
    class="lzr-card lzr-card--flat mt-4"
    data-test="amendments"
  >
    <VCardItem>
      <VCardTitle>{{ t('amendments.title') }}</VCardTitle>
      <VCardSubtitle>{{ t('amendments.subtitle') }}</VCardSubtitle>
      <template #append>
        <VBtn
          v-if="canWrite && currentContract"
          color="primary"
          variant="tonal"
          size="small"
          prepend-icon="tabler-file-plus"
          data-test="amendment-new"
          @click="openCreate"
        >
          {{ t('amendments.new') }}
        </VBtn>
      </template>
    </VCardItem>

    <VCardText v-if="loading">
      <VSkeletonLoader type="list-item-two-line@3" />
    </VCardText>
    <VCardText v-else-if="error">
      <VAlert
        type="error"
        variant="tonal"
        density="compact"
      >
        {{ t('common.error') }}
        <template #append>
          <VBtn
            size="small"
            variant="text"
            @click="load"
          >
            {{ t('common.retry') }}
          </VBtn>
        </template>
      </VAlert>
    </VCardText>
    <template v-else>
      <!-- Situation at a date -->
      <VCardText data-test="amendments-situation">
        <div class="d-flex flex-wrap align-center gap-3 mb-3">
          <span class="text-body-1 font-weight-medium">{{ t('amendments.situationAt') }}</span>
          <AppTextField
            v-model="date"
            type="date"
            density="compact"
            style="max-inline-size: 180px;"
            :aria-label="t('amendments.situationAt')"
            data-test="amendments-date"
          />
        </div>
        <div
          v-if="!data.situation"
          class="text-body-2 text-medium-emphasis"
        >
          {{ t('amendments.noContractAtDate') }}
        </div>
        <VTable
          v-else
          density="compact"
        >
          <tbody>
            <tr
              v-for="r in situationRows"
              :key="r.key"
            >
              <td class="text-medium-emphasis">
                {{ fieldLabel(r.key) }}
              </td>
              <td class="font-weight-medium">
                {{ r.value }}
              </td>
              <td class="text-caption text-medium-emphasis text-end">
                {{ originLabel(r.origin) }}
              </td>
            </tr>
          </tbody>
        </VTable>
      </VCardText>

      <VDivider />

      <!-- Amendments -->
      <VList
        v-if="data.amendments.length"
        lines="two"
        data-test="amendments-list"
      >
        <VListItem
          v-for="a in data.amendments"
          :key="a.id"
          :data-test="`amendment-${a.id}`"
        >
          <VListItemTitle class="d-flex flex-wrap align-center gap-2">
            {{ t(`amendments.types.${a.type}`) }} · {{ t('amendments.effective', { date: fmtDate(a.effective_date) }) }}
            <AppStatusChip
              :tone="statusTone(a.status)"
              :label="t(`amendments.status.${a.status}`)"
            />
          </VListItemTitle>
          <VListItemSubtitle>
            <span
              v-for="(c, i) in a.changes"
              :key="i"
            >
              <template v-if="i">· </template>{{ fieldLabel(c.field) }} : <template v-if="c.masked">{{ t('amendments.masked') }}</template><template v-else>{{ formatValue(c.field, c.before) }} → {{ formatValue(c.field, c.after) }}</template>
            </span>
            <span v-if="a.cancel_reason"> · {{ a.cancel_reason }}</span>
          </VListItemSubtitle>
          <template
            v-if="canWrite"
            #append
          >
            <div class="d-flex gap-1">
              <VBtn
                v-if="a.status === 'draft'"
                size="small"
                variant="tonal"
                :loading="busy === `submit-${a.id}`"
                :data-test="`amendment-submit-${a.id}`"
                @click="act(a, 'submit')"
              >
                {{ t('amendments.actions.submit') }}
              </VBtn>
              <VBtn
                v-if="a.status === 'to_sign'"
                size="small"
                color="primary"
                variant="tonal"
                :loading="busy === `sign-${a.id}`"
                :data-test="`amendment-sign-${a.id}`"
                @click="act(a, 'sign')"
              >
                {{ t('amendments.actions.sign') }}
              </VBtn>
              <VBtn
                v-if="['draft', 'to_sign', 'signed'].includes(a.status)"
                size="small"
                variant="text"
                color="error"
                :data-test="`amendment-cancel-${a.id}`"
                @click="cancelTarget = a; cancelReason = ''"
              >
                {{ t('amendments.actions.cancel') }}
              </VBtn>
            </div>
          </template>
        </VListItem>
      </VList>
      <VCardText
        v-else
        class="text-body-2 text-medium-emphasis"
      >
        {{ t('amendments.empty') }}
      </VCardText>
    </template>

    <!-- Create -->
    <AppDrawer
      v-model="drawer"
      :title="t('amendments.new')"
      :subtitle="t('amendments.newHint')"
    >
      <div class="d-flex flex-column gap-4">
        <AppSelect
          v-model="form.type"
          :items="types"
          :label="t('amendments.type')"
          data-test="amendment-type"
        />
        <AppTextField
          v-model="form.effective_date"
          type="date"
          :label="t('amendments.effectiveDate')"
          :error-messages="formErrors.effective_date"
          data-test="amendment-date"
        />
        <AppTextField
          v-if="showField('weekly_hours')"
          v-model.number="form.weekly_hours"
          type="number"
          min="0"
          max="99"
          :label="t('amendments.fields.weekly_hours')"
          data-test="amendment-hours"
        />
        <AppSelect
          v-if="showField('work_model_key')"
          v-model="form.work_model_key"
          :items="['horaire', 'forfait_jours', 'forfait_heures'].map(v => ({ value: v, title: t(`amendments.workModels.${v}`) }))"
          :label="t('amendments.fields.work_model_key')"
          clearable
        />
        <AppTextField
          v-if="showField('base_salary_cents')"
          v-model="form.base_salary_cents"
          type="number"
          min="0"
          :label="t('amendments.salaryEuros')"
          data-test="amendment-salary"
        />
        <AppSelect
          v-if="showField('job_role_id')"
          v-model="form.job_role_id"
          :items="employeesStore.jobRoles.map(r => ({ value: r.id, title: r.title }))"
          :label="t('amendments.fields.job_role_id')"
          clearable
        />
        <AppTextField
          v-if="showField('end_date')"
          v-model="form.end_date"
          type="date"
          :label="t('amendments.fields.end_date')"
        />
        <AppTextarea
          v-model="form.reason"
          rows="2"
          :label="t('amendments.reason')"
        />
        <VAlert
          v-if="formErrors.changes || formErrors.amendment || formErrors.contract"
          type="error"
          variant="tonal"
          density="compact"
        >
          {{ (formErrors.changes || formErrors.amendment || formErrors.contract)[0] }}
        </VAlert>
        <div class="d-flex gap-2">
          <VBtn
            color="primary"
            :loading="busy === 'create'"
            :disabled="!form.effective_date"
            data-test="amendment-create"
            @click="create"
          >
            {{ t('amendments.create') }}
          </VBtn>
          <VBtn
            variant="text"
            @click="drawer = false"
          >
            {{ t('common.cancel') }}
          </VBtn>
        </div>
      </div>
    </AppDrawer>

    <!-- Cancel (needs a reason) -->
    <VDialog
      :model-value="!!cancelTarget"
      max-width="460"
      @update:model-value="v => !v && (cancelTarget = null)"
    >
      <VCard :title="t('amendments.cancelTitle')">
        <VCardText>
          <AppTextarea
            v-model="cancelReason"
            rows="2"
            :label="t('amendments.reason')"
            data-test="amendment-cancel-reason"
          />
        </VCardText>
        <VCardActions>
          <VSpacer />
          <VBtn
            variant="text"
            @click="cancelTarget = null"
          >
            {{ t('common.cancel') }}
          </VBtn>
          <VBtn
            color="error"
            :disabled="cancelReason.trim().length < 3"
            data-test="amendment-cancel-confirm"
            @click="act(cancelTarget, 'cancel', { reason: cancelReason }); cancelTarget = null"
          >
            {{ t('amendments.actions.cancel') }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>
  </VCard>
</template>
