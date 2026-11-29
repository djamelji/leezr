<script setup>
// ADR-934 — « Contrat type » of a job function, opened in the JobDomain : ONE smart template (common clauses + conditional
// clauses per contract type), edited with the existing contract editor and variable palette, previewed for several
// situations, saved as a draft, versioned and published through the existing Platform template service. The contract
// types offered are those its conditional clauses cover ; temporary work is never composed here (the agency is the
// employer). Publication is technical : the legal status of the template stays « example, not validated » until decided.
import ContractEditor from '@/pages/company/workforce/contract/_ContractEditor.vue'
import { $platformApi } from '@/utils/platformApi'
import { useAppToast } from '@/composables/useAppToast'

const props = defineProps({
  modelValue: { type: Boolean, default: false },
  jobdomainId: { type: Number, required: true },
  fn: { type: Object, default: null }, // { key, title }
  canManage: { type: Boolean, default: false },
  canReview: { type: Boolean, default: false }, // ADR-934.2 : the designated legal reviewer
})
const emit = defineEmits(['update:modelValue', 'changed'])
const { t, te } = useI18n()
const { toast } = useAppToast()
const TYPES = ['cdi', 'cdd', 'stage', 'alternance']
const SYNTAX = '{{#if contract.contract_type == cdd}} … {{else}} … {{/if}}   ·   {{ employee.full_name }}'
const REQUIRABLE = ['contract.end_date', 'contract.cdd_reason', 'contract.probation_end_date', 'contract.weekly_hours', 'contract.professional_category', 'contract.classification_coefficient', 'compensation.base_salary_formatted']
const tpl = ref(null)
const form = ref({ name: '', body_html: '', contract_types: [], requires: {} })
const variables = ref([])
const editor = ref(null)
const busy = ref(null)
const situation = ref({ 'contract.contract_type': 'cdi', 'contract.part_time': '', 'contract.cdd_reason': 'Accroissement temporaire d\'activité' })
const previewHtml = ref('')
const isOpen = computed({ get: () => props.modelValue, set: v => emit('update:modelValue', v) })
const editable = computed(() => props.canManage && tpl.value && tpl.value.status !== 'published')

const load = async () => {
  tpl.value = null
  previewHtml.value = ''
  busy.value = 'load'
  try {
    // read it ; a trade manager creates it (common base + conditional clauses) when the function has none
    tpl.value = await $platformApi(`/jobdomains/${props.jobdomainId}/functions/${props.fn.key}/contract`).catch(e => {
      if (e?.status === 404 || e?.response?.status === 404)
        return props.canManage ? $platformApi(`/jobdomains/${props.jobdomainId}/functions/${props.fn.key}/contract`, { method: 'POST' }) : null
      throw e
    })
    if (tpl.value)
      form.value = { name: tpl.value.name, body_html: tpl.value.body_html || '', contract_types: [...(tpl.value.contract_types || [])], requires: { ...(tpl.value.requires || {}) } }
    variables.value = props.canManage ? ((await $platformApi('/contract-templates/variables').catch(() => ({ data: [] }))).data ?? []) : []
  }
  catch (e) { toast(e?.data?.message || t('common.error'), 'error') }
  finally { busy.value = null }
}
// ADR-934.2 — the review circuit : draft → submitted (in_review) → validated by the reviewer → published
const legal = computed(() => tpl.value?.legal_status)
const submit = () => act('submit', async () => {
  if (editable.value)
    await $platformApi(`/contract-templates/${tpl.value.id}`, { method: 'PUT', body: form.value })
  tpl.value = { ...tpl.value, ...(await $platformApi(`/contract-templates/${tpl.value.id}/legal-status`, { method: 'POST', body: { legal_status: 'in_review' } })) }
}, t('jdContract.submitted'))
const review = ref({ decision: 'validated', note: '', source_checked: false })
const decide = () => act('review', async () => {
  tpl.value = { ...tpl.value, ...(await $platformApi(`/contract-templates/${tpl.value.id}/legal-review`, { method: 'POST', body: review.value })) }
  review.value = { decision: 'validated', note: '', source_checked: false }
}, t('legalReview.recorded'))
watch(isOpen, v => { if (v && props.fn) load() })

const act = async (key, fn, ok) => {
  busy.value = key
  try {
    await fn()
    if (ok)
      toast(ok, 'success')
    emit('changed')
  }
  catch (e) { toast(e?.data?.message || t('common.error'), 'error') }
  finally { busy.value = null }
}
const save = () => act('save', async () => {
  tpl.value = { ...tpl.value, ...(await $platformApi(`/contract-templates/${tpl.value.id}`, { method: 'PUT', body: form.value })) }
}, t('jdContract.saved'))
const publish = () => act('publish', async () => {
  tpl.value = { ...tpl.value, ...(await $platformApi(`/contract-templates/${tpl.value.id}/publish`, { method: 'POST' })) }
}, t('jdContract.published'))
const newVersion = () => act('version', async () => {
  const v = await $platformApi(`/contract-templates/${tpl.value.id}/version`, { method: 'POST' })
  tpl.value = { ...v, body_html: form.value.body_html }
}, t('jdContract.versioned'))
const preview = () => act('preview', async () => {
  const r = await $platformApi('/contract-templates/preview-pdf', { method: 'POST', body: { template_id: tpl.value.id, body_html: form.value.body_html, situation: situation.value, format: 'html' } })
  previewHtml.value = r.html
})
const insertVar = key => editor.value?.insertAtCursor?.(`{{ ${key} }}`)
const insertClause = type => editor.value?.insertAtCursor?.(`{{#if contract.contract_type == ${type}}} … {{/if}}`)
const toggleRequire = (type, key) => {
  const cur = new Set(form.value.requires[type] || [])
  cur.has(key) ? cur.delete(key) : cur.add(key)
  form.value.requires = { ...form.value.requires, [type]: [...cur] }
}
</script>

<template>
  <VDialog
    v-model="isOpen"
    fullscreen
    scrollable
  >
    <VCard data-test="jd-contract-dialog">
      <VToolbar
        density="comfortable"
        color="surface"
      >
        <VToolbarTitle>
          {{ t('jdContract.title', { fn: fn?.title }) }}
          <VChip
            v-if="tpl"
            size="small"
            label
            class="ms-2"
            :color="tpl.status === 'published' ? 'success' : 'warning'"
            variant="tonal"
            data-test="jd-contract-status"
          >
            v{{ tpl.version }} · {{ t(`jdContract.status.${tpl.status}`) }}
          </VChip>
          <VChip
            v-if="tpl"
            size="small"
            label
            class="ms-1"
            variant="tonal"
          >
            {{ t(`jdContract.legal.${tpl.legal_status}`, tpl.legal_status) }}
          </VChip>
        </VToolbarTitle>
        <VSpacer />
        <VBtn
          v-if="editable"
          variant="tonal"
          class="me-2"
          :loading="busy === 'save'"
          data-test="jd-contract-save"
          @click="save"
        >
          {{ t('jdContract.saveDraft') }}
        </VBtn>
        <VBtn
          v-if="canManage && tpl && tpl.status === 'published'"
          variant="tonal"
          class="me-2"
          :loading="busy === 'version'"
          data-test="jd-contract-version"
          @click="newVersion"
        >
          {{ t('jdContract.newVersion') }}
        </VBtn>
        <VBtn
          v-if="editable && legal === 'example_unvalidated'"
          variant="tonal"
          color="info"
          class="me-2"
          :loading="busy === 'submit'"
          data-test="jd-contract-submit"
          @click="submit"
        >
          {{ t('jdContract.submit') }}
        </VBtn>
        <VBtn
          v-if="editable"
          color="primary"
          class="me-2"
          :disabled="legal !== 'validated'"
          :title="legal !== 'validated' ? t('jdContract.publishNeedsValidation') : ''"
          :loading="busy === 'publish'"
          data-test="jd-contract-publish"
          @click="publish"
        >
          {{ t('jdContract.publish') }}
        </VBtn>
        <IconBtn
          :aria-label="t('common.close')"
          @click="isOpen = false"
        >
          <VIcon icon="tabler-x" />
        </IconBtn>
      </VToolbar>
      <VProgressLinear
        v-if="busy === 'load'"
        indeterminate
      />
      <VCardText v-if="tpl">
        <VRow>
          <VCol
            cols="12"
            lg="7"
          >
            <AppTextField
              v-model="form.name"
              :label="t('jdContract.name')"
              :disabled="!editable"
              class="mb-4"
            />
            <div class="text-overline">
              {{ t('jdContract.types') }}
            </div>
            <div class="d-flex flex-wrap gap-4 mb-2">
              <VCheckbox
                v-for="ty in TYPES"
                :key="ty"
                v-model="form.contract_types"
                :value="ty"
                :label="t(`jdContract.type.${ty}`)"
                :disabled="!editable"
                density="compact"
                hide-details
                :data-test="`jd-contract-type-${ty}`"
              />
            </div>
            <VAlert
              type="info"
              variant="tonal"
              density="compact"
              class="mb-4"
              data-test="jd-contract-interim"
            >
              {{ t('jdContract.interim') }}
            </VAlert>
            <div
              v-if="editable"
              class="d-flex flex-wrap gap-2 mb-2"
            >
              <VBtn
                v-for="ty in form.contract_types"
                :key="ty"
                size="small"
                variant="tonal"
                prepend-icon="tabler-git-branch"
                @click="insertClause(ty)"
              >
                {{ t('jdContract.clauseFor', { type: t(`jdContract.type.${ty}`) }) }}
              </VBtn>
              <VMenu>
                <template #activator="{ props: mp }">
                  <VBtn
                    size="small"
                    variant="tonal"
                    prepend-icon="tabler-braces"
                    v-bind="mp"
                  >
                    {{ t('jdContract.variable') }}
                  </VBtn>
                </template>
                <VList
                  density="compact"
                  max-height="360"
                >
                  <VListItem
                    v-for="v in variables"
                    :key="v.key"
                    :title="v.label || v.key"
                    :subtitle="v.key"
                    @click="insertVar(v.key)"
                  />
                </VList>
              </VMenu>
            </div>
            <p class="text-caption text-medium-emphasis mb-1">
              {{ t('jdContract.syntax') }}
            </p>
            <code
              class="text-caption d-block mb-3"
              v-text="SYNTAX"
            />
            <ContractEditor
              ref="editor"
              v-model="form.body_html"
              data-test="jd-contract-editor"
            />
          </VCol>
          <VCol
            cols="12"
            lg="5"
          >
            <!-- ADR-934.2 : where the template is in its review circuit, and the reviewer's decision -->
            <VCard
              variant="outlined"
              class="mb-4"
              data-test="jd-contract-review"
            >
              <VCardItem :title="t('jdContract.reviewTitle')" />
              <VCardText>
                <VAlert
                  :type="legal === 'validated' ? 'success' : (legal === 'in_review' ? 'info' : 'warning')"
                  variant="tonal"
                  density="compact"
                  class="mb-2"
                >
                  {{ t(`jdContract.reviewState.${legal}`, legal) }}
                </VAlert>
                <div
                  v-if="tpl.legal_review"
                  class="text-caption mb-2"
                >
                  {{ t('legalReview.trail', { at: (tpl.legal_review.at || '').slice(0, 10), by: tpl.legal_review.by_name || '—', d: t(`marketRules.decision.${tpl.legal_review.decision}`), note: tpl.legal_review.note || '' }) }}{{ tpl.legal_review.source_checked ? ` · ${t('legalReview.checked')}` : '' }}
                </div>
                <template v-if="canReview && legal === 'in_review'">
                  <VRadioGroup
                    v-model="review.decision"
                    inline
                  >
                    <VRadio
                      value="validated"
                      :label="t('marketRules.decision.validated')"
                    />
                    <VRadio
                      value="changes_requested"
                      :label="t('marketRules.decision.changes_requested')"
                    />
                  </VRadioGroup>
                  <AppTextarea
                    v-model="review.note"
                    rows="2"
                    :label="t('marketRules.reviewNote')"
                    data-test="jd-contract-review-note"
                  />
                  <VCheckbox
                    v-if="review.decision === 'validated'"
                    v-model="review.source_checked"
                    density="compact"
                    :label="t('jdContract.reviewChecked')"
                    data-test="jd-contract-review-checked"
                  />
                  <VBtn
                    color="primary"
                    size="small"
                    :disabled="review.note.trim().length < 10 || (review.decision === 'validated' && !review.source_checked)"
                    :loading="busy === 'review'"
                    data-test="jd-contract-review-confirm"
                    @click="decide"
                  >
                    {{ t('marketRules.legalReview') }}
                  </VBtn>
                </template>
              </VCardText>
            </VCard>
            <VCard
              variant="outlined"
              class="mb-4"
            >
              <VCardItem :title="t('jdContract.requiresTitle')" />
              <VCardText>
                <div
                  v-for="ty in form.contract_types"
                  :key="ty"
                  class="mb-3"
                >
                  <div class="text-body-2 font-weight-medium mb-1">
                    {{ t(`jdContract.type.${ty}`) }}
                  </div>
                  <div class="d-flex flex-wrap gap-1">
                    <VChip
                      v-for="k in REQUIRABLE"
                      :key="k"
                      size="small"
                      label
                      :variant="(form.requires[ty] || []).includes(k) ? 'flat' : 'outlined'"
                      :color="(form.requires[ty] || []).includes(k) ? 'primary' : undefined"
                      :disabled="!editable"
                      :data-test="`jd-contract-require-${ty}-${k}`"
                      @click="toggleRequire(ty, k)"
                    >
                      {{ te(`smartContract.var.${k.replace('.', '_')}`) ? t(`smartContract.var.${k.replace('.', '_')}`) : k }}
                    </VChip>
                  </div>
                </div>
              </VCardText>
            </VCard>
            <VCard variant="outlined">
              <VCardItem :title="t('jdContract.previewTitle')" />
              <VCardText>
                <VRow dense>
                  <VCol cols="6">
                    <AppSelect
                      v-model="situation['contract.contract_type']"
                      :items="(form.contract_types.length ? form.contract_types : TYPES).map(x => ({ value: x, title: t(`jdContract.type.${x}`) }))"
                      :label="t('jdContract.situationType')"
                      data-test="jd-contract-situation-type"
                    />
                  </VCol>
                  <VCol cols="6">
                    <AppSelect
                      v-model="situation['contract.part_time']"
                      :items="[{ value: '', title: t('jdContract.fullTime') }, { value: 'oui', title: t('jdContract.partTime') }]"
                      :label="t('jdContract.workTime')"
                    />
                  </VCol>
                </VRow>
                <VBtn
                  size="small"
                  class="mt-2"
                  :loading="busy === 'preview'"
                  data-test="jd-contract-preview"
                  @click="preview"
                >
                  {{ t('jdContract.preview') }}
                </VBtn>
                <!-- eslint-disable vue/no-v-html -- server-rendered and sanitised (HtmlSanitizer + escaped variables) -->
                <div
                  v-if="previewHtml"
                  class="border rounded pa-3 mt-3 text-body-2"
                  style="max-block-size: 520px; overflow: auto;"
                  data-test="jd-contract-preview-html"
                  v-html="previewHtml"
                />
                <!-- eslint-enable vue/no-v-html -->
              </VCardText>
            </VCard>
          </VCol>
        </VRow>
      </VCardText>
    </VCard>
  </VDialog>
</template>
