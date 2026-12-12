<script setup>
// Workforce finalisation Lot 1 (ADR-907) — Réglages › Suivi du temps › Prestations : the catalogue of acts / services,
// the types suggested by the JobDomain (names only, never a price), the DATED rates (company, position, person) and the
// exports of a period (variables of salaried people / services to settle for independents). One universal engine.
import AppDateField from '@/components/app/AppDateField.vue'
import AppDialog from '@/components/app/AppDialog.vue'
import { useAppToast } from '@/composables/useAppToast'
import { $api } from '@/utils/api'
import { formatDate } from '@/utils/datetime'

const { t, locale } = useI18n()
const { toast } = useAppToast()
const data = ref(null)
const jobRoles = ref([])
const people = ref([])
const errText = e => Object.values(e?.data?.errors || {})[0]?.[0] || e?.data?.message || t('common.error')
const money = (c, cur) => c == null ? '—' : (c / 100).toLocaleString(locale.value, { style: 'currency', currency: cur || data.value?.currency || 'EUR' })
const load = async () => {
  data.value = await $api('/workforce/acts/catalogue').catch(() => ({ types: [], rates: [], presets: [] }))
}
onMounted(async () => {
  await load()
  jobRoles.value = await $api('/workforce/job-roles').then(r => Array.isArray(r) ? r : (r?.data || [])).catch(() => [])
  people.value = await $api('/workforce/employees', { query: { per_page: 500 } }).then(r => Array.isArray(r) ? r : (r?.data || [])).catch(() => [])
})
const today = () => new Date().toISOString().slice(0, 10)
// ADR-966.17 — rates pay the worker : without the right to read pay, their amounts are withheld by the API
const masked = computed(() => !!data.value?.amounts_masked)
// ADR-966.18 — setting a rate is a pay decision : the action exists only for those who may (never a 403 in the normal path)
const rateRights = computed(() => data.value?.rights || { individual: false, collective: false })
const rateScopes = computed(() => ['company', 'job_role', 'employee'].filter(s => s === 'employee' ? rateRights.value.individual : rateRights.value.collective))
const rateAmount = r => masked.value ? t('acts.amountHidden') : money(r.amount_cents, r.currency)
const currentRate = typeId => (data.value?.rates || []).find(r => r.act_type_id === typeId && r.scope === 'company' && r.effective_from.slice(0, 10) <= today() && (!r.effective_to || r.effective_to.slice(0, 10) >= today()))
const scopeLabel = r => r.scope === 'company' ? t('acts.scope.company')
  : r.scope === 'job_role' ? `${t('acts.scope.job_role')} · ${jobRoles.value.find(j => j.id === r.scope_id)?.title || r.scope_id}`
    : `${t('acts.scope.employee')} · ${(p => p ? `${p.first_name} ${p.last_name}` : r.scope_id)(people.value.find(p => p.id === r.scope_id))}`
const typeName = id => data.value?.types?.find(x => x.id === id)?.name || id

// type
const typeOpen = ref(false)
const typeForm = ref({})
const openType = (ty = null) => { typeForm.value = ty ? { ...ty } : { name: '', unit: '', is_active: true }; typeOpen.value = true }
const saveType = async (preset = null) => {
  const body = preset ? { name: preset.name, unit: preset.unit, key: preset.key, preset: true } : typeForm.value
  try {
    await $api(body.id ? `/workforce/acts/types/${body.id}` : '/workforce/acts/types', { method: body.id ? 'PUT' : 'POST', body })
    typeOpen.value = false
    toast(t('acts.typeSaved'), 'success')
    await load()
  }
  catch (e) { toast(errText(e), 'error') }
}

// rate
const rateOpen = ref(false)
const rate = ref({})
const openRate = typeId => { rate.value = { act_type_id: typeId, scope: rateScopes.value[0], scope_id: null, amount: null, effective_from: today(), reason: '' }; rateOpen.value = true }
const saveRate = async () => {
  try {
    await $api('/workforce/acts/rates', { method: 'POST', body: rate.value })
    rateOpen.value = false
    toast(t('acts.rateSaved'), 'success')
    await load()
  }
  catch (e) { toast(errText(e), 'error') }
}

// export
const exp = ref({ from: new Date(new Date().getFullYear(), new Date().getMonth(), 1).toISOString().slice(0, 10), to: today() })
const download = async kind => {
  try {
    const res = await $api.raw('/workforce/acts/export', { query: { ...exp.value, kind }, responseType: 'blob' })
    const a = document.createElement('a')
    a.href = URL.createObjectURL(res._data)
    a.download = `${kind === 'payroll' ? 'variables-actes' : 'prestations-a-regler'}-${exp.value.from}-${exp.value.to}.csv`
    a.click()
  }
  catch (e) { toast(errText(e), 'error') }
}
</script>

<template>
  <VCard
    v-if="!data?.schema_pending"
    class="mt-6"
    data-test="acts-settings"
  >
    <VCardItem>
      <VCardTitle>{{ t('acts.title') }}</VCardTitle>
      <VCardSubtitle class="text-wrap">
        {{ t('acts.subtitle') }}
      </VCardSubtitle>
      <template #append>
        <VBtn
          size="small"
          prepend-icon="tabler-plus"
          data-test="acts-type-add"
          @click="openType()"
        >
          {{ t('acts.addType') }}
        </VBtn>
      </template>
    </VCardItem>
    <VCardText v-if="data">
      <div
        v-if="data.presets?.length"
        class="d-flex flex-wrap align-center gap-2 mb-4"
        data-test="acts-presets"
      >
        <span class="text-body-2 text-medium-emphasis">{{ t('acts.presets') }}</span>
        <VChip
          v-for="p in data.presets"
          :key="p.key"
          size="small"
          prepend-icon="tabler-plus"
          :data-test="`acts-preset-${p.key}`"
          @click="saveType(p)"
        >
          {{ p.name }}
        </VChip>
      </div>
      <div
        v-if="!data.types.length"
        class="text-body-2 text-medium-emphasis"
      >
        {{ t('acts.noType') }}
      </div>
      <VTable
        v-else
        density="compact"
        data-test="acts-types"
      >
        <thead>
          <tr>
            <th>{{ t('acts.type') }}</th>
            <th>{{ t('acts.unit') }}</th>
            <th>{{ t('acts.companyRate') }}</th>
            <th />
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="ty in data.types"
            :key="ty.id"
            :data-test="`acts-type-${ty.key}`"
          >
            <td>
              {{ ty.name }}
              <VChip
                v-if="!ty.is_active"
                size="x-small"
                class="ms-1"
              >
                {{ t('acts.inactive') }}
              </VChip>
            </td>
            <td>{{ ty.unit || '—' }}</td>
            <td>{{ currentRate(ty.id) ? rateAmount(currentRate(ty.id)) : t('acts.noRate') }}</td>
            <td class="text-end text-no-wrap">
              <VBtn
                v-if="rateScopes.length"
                size="small"
                variant="text"
                :data-test="`acts-rate-add-${ty.key}`"
                @click="openRate(ty.id)"
              >
                {{ t('acts.addRate') }}
              </VBtn>
              <IconBtn
                :aria-label="t('common.edit')"
                @click="openType(ty)"
              >
                <VIcon icon="tabler-pencil" />
              </IconBtn>
            </td>
          </tr>
        </tbody>
      </VTable>

      <!-- dated rates : history kept, never rewritten -->
      <div
        v-if="data.rates.length"
        class="mt-4"
      >
        <div class="text-overline text-medium-emphasis">
          {{ t('acts.ratesHistory') }}
        </div>
        <div
          v-for="r in data.rates"
          :key="r.id"
          class="text-body-2 d-flex flex-wrap gap-x-3"
          :data-test="`acts-rate-${r.id}`"
        >
          <strong>{{ typeName(r.act_type_id) }}</strong>
          <span>{{ scopeLabel(r) }}</span>
          <span>{{ rateAmount(r) }}</span>
          <span class="text-medium-emphasis">{{ formatDate(r.effective_from) }} → {{ r.effective_to ? formatDate(r.effective_to) : t('acts.open') }}</span>
        </div>
      </div>

      <!-- exports of a period -->
      <VDivider class="my-4" />
      <div class="text-overline text-medium-emphasis mb-2">
        {{ t('acts.export') }}
      </div>
      <div class="d-flex flex-wrap align-center gap-3">
        <AppDateField
          v-model="exp.from"
          :label="t('acts.from')"
          style="inline-size: 170px;"
        />
        <AppDateField
          v-model="exp.to"
          :label="t('acts.to')"
          style="inline-size: 170px;"
        />
        <VBtn
          variant="tonal"
          prepend-icon="tabler-file-spreadsheet"
          data-test="acts-export-payroll"
          @click="download('payroll')"
        >
          {{ t('acts.exportPayroll') }}
        </VBtn>
        <VBtn
          variant="tonal"
          color="secondary"
          prepend-icon="tabler-receipt"
          data-test="acts-export-settlement"
          @click="download('settlement')"
        >
          {{ t('acts.exportSettlement') }}
        </VBtn>
      </div>
      <div class="text-caption text-medium-emphasis mt-1">
        {{ t('acts.exportHint') }}
      </div>
    </VCardText>

    <AppDialog
      v-model="typeOpen"
      :title="typeForm.id ? t('acts.editType') : t('acts.addType')"
    >
      <AppTextField
        v-model="typeForm.name"
        :label="t('acts.type')"
        class="mb-3"
        data-test="acts-type-name"
      />
      <AppTextField
        v-model="typeForm.unit"
        :label="t('acts.unit')"
        class="mb-3"
        data-test="acts-type-unit"
      />
      <VSwitch
        v-if="typeForm.id"
        v-model="typeForm.is_active"
        :label="t('acts.active')"
      />
      <div class="d-flex justify-end gap-2 mt-4">
        <VBtn
          variant="outlined"
          @click="typeOpen = false"
        >
          {{ t('common.cancel') }}
        </VBtn>
        <VBtn
          color="primary"
          data-test="acts-type-save"
          @click="saveType()"
        >
          {{ t('common.save') }}
        </VBtn>
      </div>
    </AppDialog>

    <AppDialog
      v-model="rateOpen"
      :title="t('acts.addRate')"
      :subtitle="t('acts.rateHint')"
    >
      <AppSelect
        v-model="rate.scope"
        :items="rateScopes.map(s => ({ value: s, title: t(`acts.scope.${s}`) }))"
        :label="t('acts.scopeLabel')"
        class="mb-3"
        data-test="acts-rate-scope"
      />
      <AppSelect
        v-if="rate.scope === 'job_role'"
        v-model="rate.scope_id"
        :items="jobRoles.map(j => ({ value: j.id, title: j.title }))"
        :label="t('acts.scope.job_role')"
        class="mb-3"
      />
      <AppAutocomplete
        v-if="rate.scope === 'employee'"
        v-model="rate.scope_id"
        :items="people.map(p => ({ value: p.id, title: `${p.first_name} ${p.last_name}` }))"
        :label="t('acts.scope.employee')"
        class="mb-3"
      />
      <AppTextField
        v-model="rate.amount"
        type="number"
        step="0.01"
        :label="t('acts.amount', { currency: data?.currency || 'EUR' })"
        class="mb-3"
        data-test="acts-rate-amount"
      />
      <AppDateField
        v-model="rate.effective_from"
        :label="t('acts.from')"
        class="mb-3"
      />
      <AppTextField
        v-model="rate.reason"
        :label="t('acts.reason')"
      />
      <div class="d-flex justify-end gap-2 mt-4">
        <VBtn
          variant="outlined"
          @click="rateOpen = false"
        >
          {{ t('common.cancel') }}
        </VBtn>
        <VBtn
          color="primary"
          data-test="acts-rate-save"
          @click="saveRate"
        >
          {{ t('common.save') }}
        </VBtn>
      </div>
    </AppDialog>
  </VCard>
</template>
