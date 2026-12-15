<script setup>
// ADR-934.1 — the contract step of the « Embaucher » assistant : from the person's job function, the company chooses the
// contract type among those its smart contract covers (temporary work explained), gives only what that type needs
// (prefilled from the function), sees the document composed by Leezr, may personalise ITS template (the trade's
// reference stays untouched) and generates the contract. Existing endpoints only (contracts, smart contract, templates,
// generation) — no manual API call. A legally unvalidated template is said.
import { $api } from '@/utils/api'
import { useAppToast } from '@/composables/useAppToast'
import LzDocumentEditor from '@/components/document-editor/LzDocumentEditor.vue'
import { fieldCatalogue } from '@/components/document-editor/fieldCatalogue'

const props = defineProps({
  employeeId: { type: Number, required: true },
  jobRoleId: { type: Number, required: true },
  hireDate: { type: String, default: '' },
})

const emit = defineEmits(['done'])
const { t } = useI18n()
const { toast } = useAppToast()
const stage = ref('terms') // terms → document → generated
const smart = ref(null)
const type = ref(null)
const terms = ref({ start_date: props.hireDate, end_date: '', cdd_reason: '', time_basis: 'full_time', weekly_hours: 35, professional_category: '', classification_coefficient: '' })
const contractId = ref(null)
const doc = ref(null) // { html, smart }
const busy = ref(null)
const editing = ref(false)
const body = ref('')
const fields = ref([])
const bodyDoc = computed({ get: () => ({ body_html: body.value, header_html: '', footer_html: '' }), set: v => { body.value = v.body_html } })
const generated = ref(null)

onMounted(async () => {
  try {
    smart.value = await $api('/workforce/contract/smart/options', { query: { job_role_id: props.jobRoleId } })
    terms.value.professional_category = smart.value.profile?.category || ''
    terms.value.classification_coefficient = smart.value.profile?.coefficient || ''
    type.value = smart.value.options.find(o => o.available)?.type || null
  }
  catch (e) { toast(e?.data?.message || t('common.error'), 'error') }
})

const option = computed(() => smart.value?.options.find(o => o.type === type.value))
const needs = k => (option.value?.requires || []).includes(k)
const fixedTerm = computed(() => ['cdd', 'stage', 'alternance'].includes(type.value))

const termsMissing = computed(() => [
  !terms.value.start_date && 'contract.start_date',
  (needs('contract.end_date') || fixedTerm.value) && !terms.value.end_date && 'contract.end_date',
  needs('contract.cdd_reason') && !terms.value.cdd_reason?.trim() && 'contract.cdd_reason',
].filter(Boolean))

const label = k => t(`smartContract.var.${k.replace('.', '_')}`, k)

const field = k => { const l = label(k) 

  return l.charAt(0).toUpperCase() + l.slice(1) } // a form label starts with a capital

const prepare = async () => {
  busy.value = 'prepare'
  try {
    // a previous draft of this assistant is replaced (never two drafts for one hiring)
    if (contractId.value)
      await $api(`/workforce/employees/${props.employeeId}/contracts/${contractId.value}/cancel`, { method: 'POST', body: { reason: t('hireContract.replaced') } })

    const c = await $api(`/workforce/employees/${props.employeeId}/contracts`, { method: 'POST', body: {
      contract_type: type.value, work_model_key: 'horaire', start_date: terms.value.start_date, end_date: fixedTerm.value ? terms.value.end_date : null,
      cdd_reason: type.value === 'cdd' ? terms.value.cdd_reason : null, time_basis: terms.value.time_basis, weekly_hours: terms.value.weekly_hours,
      professional_category: terms.value.professional_category || null, classification_coefficient: terms.value.classification_coefficient || null,
    } })

    contractId.value = c.id
    await compose()
    stage.value = 'document'
  }
  catch (e) { toast(e?.data?.message || Object.values(e?.data?.errors || {}).flat().join(' · ') || t('common.error'), 'error') }
  finally { busy.value = null }
}

const compose = async () => {
  doc.value = await $api('/workforce/contract/smart/preview', { method: 'POST', body: { employee_id: props.employeeId, contract_type: type.value } })
}


// personalise : the company's OWN version of the template (a copy of the trade's, or a new version of its own)
const personalise = async () => {
  busy.value = 'edit'
  try {
    const tpl = await $api(`/workforce/contract/templates/${doc.value.smart.template.id}`)

    body.value = tpl.body_html || ''
    if (!fields.value.length)
      fields.value = fieldCatalogue((await $api('/workforce/contract/templates/variables').catch(() => ({ data: [] }))).data, t)
    editing.value = true
  }
  catch (e) { toast(e?.data?.message || t('common.error'), 'error') }
  finally { busy.value = null }
}

const savePersonalisation = async () => {
  busy.value = 'save'
  try {
    const cur = doc.value.smart.template
    let own = cur.source === 'company'
      ? await $api(`/workforce/contract/templates/${cur.id}/version`, { method: 'POST' })
      : await $api(`/workforce/contract/templates/${cur.id}/duplicate`, { method: 'POST' })
    own = await $api(`/workforce/contract/templates/${own.id}`, { method: 'PUT', body: { name: own.name, body_html: body.value } })
    await $api(`/workforce/contract/templates/${own.id}/publish`, { method: 'POST' })
    editing.value = false
    await compose()
    toast(t('hireContract.personalised'), 'success')
  }
  catch (e) { toast(e?.data?.message || t('common.error'), 'error') }
  finally { busy.value = null }
}

const generate = async () => {
  busy.value = 'generate'
  try {
    generated.value = await $api('/workforce/contract/generate', { method: 'POST', body: { template_code: doc.value.smart.template.code, employee_id: props.employeeId } })
    stage.value = 'generated'
    emit('done', generated.value)
  }
  catch (e) { toast(e?.data?.message || t('common.error'), 'error') }
  finally { busy.value = null }
}
</script>

<template>
  <div data-test="hire-contract">
    <VProgressLinear
      v-if="!smart"
      indeterminate
    />
    <template v-else-if="!smart.template">
      <VAlert
        type="warning"
        variant="tonal"
        data-test="hire-contract-none"
      >
        {{ t('hireContract.noTemplate', { f: smart.function.title }) }}
        <div class="mt-2">
          <VBtn
            size="small"
            color="primary"
            :to="`/company/people/employee-${employeeId}/contract?addContract=1`"
            data-test="hire-contract-direct"
          >
            {{ t('hireContract.enterDirectly') }}
          </VBtn>
        </div>
      </VAlert>
    </template>

    <!-- 1. type and the information this type needs -->
    <template v-else-if="stage === 'terms'">
      <div class="text-body-2 mb-2">
        {{ t('smartContract.function', { f: smart.function.title }) }} · {{ t(smart.template.personalised ? 'smartContract.ownTemplate' : 'smartContract.tradeTemplate', { n: smart.template.name, v: smart.template.version }) }}
      </div>
      <div class="text-overline">
        {{ t('smartContract.types') }}
      </div>
      <div class="d-flex flex-wrap gap-2 mb-1">
        <VChip
          v-for="o in smart.options"
          :key="o.type"
          :disabled="!o.available"
          :color="o.type === type ? 'primary' : undefined"
          :variant="o.type === type ? 'flat' : 'outlined'"
          label
          :data-test="`hire-type-${o.type}`"
          @click="o.available && (type = o.type)"
        >
          {{ t(`jdContract.type.${o.type}`) }}
        </VChip>
      </div>
      <p class="text-caption text-medium-emphasis">
        {{ t('smartContract.reason.interim_agency_employer') }}
      </p>
      <VRow
        v-if="type"
        dense
      >
        <VCol
          cols="12"
          sm="6"
        >
          <AppDateTimePicker
            v-model="terms.start_date"
            :label="`${field('contract.start_date')} *`"
            data-test="hire-start"
          />
        </VCol>
        <VCol
          v-if="fixedTerm"
          cols="12"
          sm="6"
        >
          <AppDateTimePicker
            v-model="terms.end_date"
            :label="`${field('contract.end_date')} *`"
            data-test="hire-end"
          />
        </VCol>
        <VCol
          v-if="type === 'cdd'"
          cols="12"
        >
          <AppTextField
            v-model="terms.cdd_reason"
            :label="`${field('contract.cdd_reason')} *`"
            :hint="t('smartContract.cddReasonHint')"
            persistent-hint
            data-test="hire-cdd-reason"
          />
        </VCol>
        <VCol
          cols="6"
          sm="3"
        >
          <AppSelect
            v-model="terms.time_basis"
            :items="[{ value: 'full_time', title: t('jdContract.fullTime') }, { value: 'part_time', title: t('jdContract.partTime') }]"
            :label="t('jdContract.workTime')"
          />
        </VCol>
        <VCol
          cols="6"
          sm="3"
        >
          <AppTextField
            v-model.number="terms.weekly_hours"
            type="number"
            :label="field('contract.weekly_hours')"
          />
        </VCol>
        <VCol
          cols="6"
          sm="3"
        >
          <AppTextField
            v-model="terms.professional_category"
            :label="field('contract.professional_category')"
          />
        </VCol>
        <VCol
          cols="6"
          sm="3"
        >
          <AppTextField
            v-model="terms.classification_coefficient"
            :label="field('contract.classification_coefficient')"
          />
        </VCol>
      </VRow>
      <VAlert
        v-if="type && termsMissing.length"
        type="info"
        variant="tonal"
        density="compact"
        class="mt-2"
      >
        {{ t('smartContract.missing', { list: termsMissing.map(label).join(', ') }) }}
      </VAlert>
      <div class="d-flex justify-end mt-4">
        <VBtn
          color="primary"
          :disabled="!type || termsMissing.length > 0"
          :loading="busy === 'prepare'"
          data-test="hire-contract-prepare"
          @click="prepare"
        >
          {{ t('hireContract.compose') }}
        </VBtn>
      </div>
    </template>

    <!-- 2. the document Leezr composed ; personalise the company's template ; generate -->
    <template v-else-if="stage === 'document'">
      <VAlert
        v-if="doc.smart.template.legal_status !== 'validated'"
        type="warning"
        variant="tonal"
        density="compact"
        class="mb-3"
      >
        {{ t('generateContract.notValidated') }}
      </VAlert>
      <VAlert
        v-if="doc.smart.missing.length"
        type="warning"
        variant="tonal"
        density="compact"
        class="mb-3"
        data-test="hire-contract-missing"
      >
        {{ t('smartContract.missing', { list: doc.smart.missing.map(label).join(', ') }) }}
      </VAlert>
      <template v-if="editing">
        <p class="text-caption text-medium-emphasis">
          {{ t('hireContract.editHint') }}
        </p>
        <div
          class="hire-contract__editor"
          data-test="hire-contract-editor"
        >
          <LzDocumentEditor
            v-model="bodyDoc"
            :fields="fields"
            :zones="false"
          />
        </div>
        <div class="d-flex justify-end gap-2 mt-3">
          <VBtn
            variant="text"
            @click="editing = false"
          >
            {{ t('common.cancel') }}
          </VBtn>
          <VBtn
            color="primary"
            :loading="busy === 'save'"
            data-test="hire-contract-save-template"
            @click="savePersonalisation"
          >
            {{ t('hireContract.saveTemplate') }}
          </VBtn>
        </div>
      </template>
      <template v-else>
        <!-- eslint-disable vue/no-v-html -- composed by the server : sanitised template, escaped variables -->
        <div
          class="border rounded pa-3 text-body-2"
          style="max-block-size: 360px; overflow: auto;"
          data-test="hire-contract-document"
          v-html="doc.html"
        />
        <!-- eslint-enable vue/no-v-html -->
        <div class="d-flex flex-wrap justify-space-between gap-2 mt-4">
          <div class="d-flex flex-wrap gap-2">
            <VBtn
              variant="text"
              @click="stage = 'terms'"
            >
              {{ t('hireContract.back') }}
            </VBtn>
            <VBtn
              variant="tonal"
              prepend-icon="tabler-pencil"
              :loading="busy === 'edit'"
              data-test="hire-contract-personalise"
              @click="personalise"
            >
              {{ t('hireContract.personalise') }}
            </VBtn>
          </div>
          <VBtn
            color="primary"
            prepend-icon="tabler-file-download"
            :disabled="!doc.smart.ready"
            :loading="busy === 'generate'"
            data-test="hire-contract-generate"
            @click="generate"
          >
            {{ t('generateContract.generate') }}
          </VBtn>
        </div>
      </template>
    </template>

    <VAlert
      v-else-if="stage === 'generated'"
      type="success"
      variant="tonal"
      data-test="hire-contract-generated"
    >
      {{ t('hireContract.generated') }}
    </VAlert>
  </div>
</template>

<style scoped>
.hire-contract__editor {
  overflow: hidden;
  border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));
  border-radius: 8px;
  block-size: 70vh;
}
</style>
