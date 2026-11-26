<script setup>
// Finalisation Lot 2 (ADR-907) — Fiche › Informations & emploi › « Fonctions » : the main position (contract) and the
// complementary functions (dated, permanent or temporary, suspendable, removable at a future date), their requirements
// listed per function, a tracking profile that differs from the main position (said, never applied silently), and
// the hours planned per function this month (the shift's hours, counted once).
import AppDateField from '@/components/app/AppDateField.vue'
import AppDialog from '@/components/app/AppDialog.vue'
import { useAppToast } from '@/composables/useAppToast'
import { $api } from '@/utils/api'
import { formatDate } from '@/utils/datetime'

const props = defineProps({ employeeId: { type: [String, Number], required: true } })
const { t } = useI18n()
const { toast } = useAppToast()
const data = ref(null)
const jobRoles = ref([])
const errText = e => Object.values(e?.data?.errors || {})[0]?.[0] || e?.data?.message || t('common.error')
const hm = m => `${Math.floor(m / 60)} h${m % 60 ? ` ${String(m % 60).padStart(2, '0')}` : ''}`
const stateTone = s => ({ active: 'success', ending: 'warning', scheduled: 'info', suspended: 'warning', ended: 'secondary' })[s] || 'secondary'
const load = async () => { data.value = await $api(`/workforce/employees/${props.employeeId}/functions`).catch(() => null) }
onMounted(async () => {
  await load()
  jobRoles.value = await $api('/workforce/job-roles').then(r => Array.isArray(r) ? r : (r?.data || [])).catch(() => [])
})
const today = () => new Date().toISOString().slice(0, 10)

const addOpen = ref(false)
const form = ref({})
const openAdd = () => { form.value = { job_role_id: null, starts_on: today(), ends_on: null, permanent: true, allowance: null, amendment_id: null, reason: '' }; addOpen.value = true }
const save = async () => {
  try {
    await $api(`/workforce/employees/${props.employeeId}/functions`, { method: 'POST', body: { ...form.value, ends_on: form.value.permanent ? null : form.value.ends_on } })
    addOpen.value = false
    toast(t('functions.added'), 'success')
    await load()
  }
  catch (e) { toast(errText(e), 'error') }
}
const tr = ref({ open: false, f: null, action: null, date: today(), reason: '' })
const openTr = (f, action) => { tr.value = { open: true, f, action, date: today(), reason: '' } }
const sendTr = async () => {
  try {
    await $api(`/workforce/functions/${tr.value.f.id}/${tr.value.action}`, { method: 'POST', body: { date: tr.value.date, reason: tr.value.reason } })
    tr.value.open = false
    toast(t(`functions.done.${tr.value.action}`), 'success')
    await load()
  }
  catch (e) { toast(errText(e), 'error') }
}
</script>

<template>
  <VCard
    v-if="data && !data.schema_pending"
    variant="outlined"
    class="mt-6"
    data-test="functions-panel"
  >
    <VCardText>
      <div class="d-flex flex-wrap align-center gap-2 mb-2">
        <span class="text-subtitle-1 font-weight-medium">{{ t('functions.title') }}</span>
        <VSpacer />
        <VBtn
          v-if="data.rights?.manage"
          size="small"
          variant="tonal"
          prepend-icon="tabler-plus"
          data-test="functions-add"
          @click="openAdd"
        >
          {{ t('functions.add') }}
        </VBtn>
      </div>
      <div class="text-body-2 mb-2">
        {{ t('functions.main') }} : <strong data-test="functions-main">{{ data.main?.title || t('functions.noMain') }}</strong>
      </div>
      <div
        v-if="!data.functions.length"
        class="text-body-2 text-medium-emphasis"
      >
        {{ t('functions.none') }}
      </div>
      <div
        v-for="f in data.functions"
        :key="f.id"
        class="d-flex flex-wrap align-center gap-2 py-1"
        :data-test="`functions-item-${f.job_role_id}`"
      >
        <span class="text-body-2 font-weight-medium">{{ f.title }}</span>
        <AppStatusChip
          :tone="stateTone(f.state)"
          :label="t(`functions.state.${f.state}`)"
        />
        <span class="text-caption text-medium-emphasis">
          {{ formatDate(f.starts_on) }} → {{ f.ends_on ? formatDate(f.ends_on) : t('functions.permanent') }}
          <template v-if="f.allowance_cents"> · {{ t('functions.allowance') }} {{ (f.allowance_cents / 100).toLocaleString() }} {{ f.currency }}</template>
          <template v-if="f.amendment_id"> · {{ t('functions.amendmentRef', { id: f.amendment_id }) }}</template>
        </span>
        <VSpacer />
        <template v-if="data.rights?.manage && f.state !== 'ended'">
          <VBtn
            v-if="f.status === 'active'"
            size="x-small"
            variant="text"
            :data-test="`functions-suspend-${f.job_role_id}`"
            @click="openTr(f, 'suspend')"
          >
            {{ t('functions.suspend') }}
          </VBtn>
          <VBtn
            v-if="f.status === 'suspended'"
            size="x-small"
            variant="text"
            :data-test="`functions-resume-${f.job_role_id}`"
            @click="openTr(f, 'resume')"
          >
            {{ t('functions.resume') }}
          </VBtn>
          <VBtn
            size="x-small"
            variant="text"
            color="error"
            :data-test="`functions-end-${f.job_role_id}`"
            @click="openTr(f, 'end')"
          >
            {{ t('functions.end') }}
          </VBtn>
        </template>
      </div>
      <VAlert
        v-for="c in data.profile_conflicts"
        :key="c.job_role_id"
        type="info"
        variant="tonal"
        density="compact"
        class="mt-2"
        data-test="functions-profile-conflict"
      >
        {{ t('functions.profileConflict', { title: c.title }) }}
      </VAlert>
      <div
        v-if="data.planned_by_function?.length"
        class="mt-3"
        data-test="functions-planned"
      >
        <div class="text-overline text-medium-emphasis">
          {{ t('functions.plannedTitle') }}
        </div>
        <span
          v-for="p in data.planned_by_function"
          :key="p.job_role_id || 0"
          class="text-body-2 me-4"
        >{{ p.title || t('functions.noFunction') }} : <strong>{{ hm(p.minutes) }}</strong></span>
      </div>
      <div
        v-if="data.requirements?.length > 1"
        class="mt-3 text-caption text-medium-emphasis"
        data-test="functions-requirements"
      >
        {{ t('functions.requirements') }} :
        <span
          v-for="r in data.requirements"
          :key="r.job_role_id"
          class="me-3"
        >{{ r.title }} ({{ r.count }})</span>
      </div>
    </VCardText>

    <AppDialog
      v-model="addOpen"
      :title="t('functions.add')"
      :subtitle="t('functions.addHint')"
    >
      <AppSelect
        v-model="form.job_role_id"
        :items="jobRoles.filter(j => j.id !== data.main?.job_role_id).map(j => ({ value: j.id, title: j.title }))"
        :label="t('functions.function')"
        class="mb-3"
        data-test="functions-role"
      />
      <AppDateField
        v-model="form.starts_on"
        :label="t('functions.from')"
        class="mb-3"
      />
      <VSwitch
        v-model="form.permanent"
        :label="t('functions.permanentLabel')"
        density="compact"
      />
      <AppDateField
        v-if="!form.permanent"
        v-model="form.ends_on"
        :min="form.starts_on"
        :label="t('functions.to')"
        class="mb-3"
      />
      <AppTextField
        v-model="form.allowance"
        type="number"
        step="0.01"
        :label="t('functions.allowanceLabel')"
        class="mb-3"
      />
      <AppSelect
        v-if="data.amendments?.length"
        v-model="form.amendment_id"
        :items="[{ value: null, title: t('functions.noAmendment') }, ...data.amendments.map(a => ({ value: a.id, title: t('functions.amendmentRef', { id: a.id }) + ' · ' + formatDate(a.effective_date) }))]"
        :label="t('functions.amendment')"
        class="mb-3"
      />
      <AppTextField
        v-model="form.reason"
        :label="t('functions.reason')"
      />
      <div class="d-flex justify-end gap-2 mt-4">
        <VBtn
          variant="outlined"
          @click="addOpen = false"
        >
          {{ t('common.cancel') }}
        </VBtn>
        <VBtn
          color="primary"
          data-test="functions-save"
          @click="save"
        >
          {{ t('common.save') }}
        </VBtn>
      </div>
    </AppDialog>

    <AppDialog
      v-model="tr.open"
      :title="tr.action ? t(`functions.${tr.action}`) : ''"
    >
      <AppDateField
        v-if="tr.action === 'end'"
        v-model="tr.date"
        :label="t('functions.endDate')"
        class="mb-3"
        data-test="functions-end-date"
      />
      <AppTextField
        v-model="tr.reason"
        :label="t('functions.reason')"
        data-test="functions-tr-reason"
      />
      <div class="d-flex justify-end gap-2 mt-4">
        <VBtn
          variant="outlined"
          @click="tr.open = false"
        >
          {{ t('common.cancel') }}
        </VBtn>
        <VBtn
          color="primary"
          data-test="functions-tr-confirm"
          @click="sendTr"
        >
          {{ t('common.confirm') }}
        </VBtn>
      </div>
    </AppDialog>
  </VCard>
</template>
