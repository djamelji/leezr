<script setup>
// W-CONTRACT-1 (ADR-647) — génération d'un contrat depuis la fiche collaborateur : choix d'un modèle
// compatible → aperçu (sans émission) → génération + archivage. Réutilise GenerateDocumentUseCase.
import { useContractStore } from '@/modules/company/workforce/contract.store'
import { useAppToast } from '@/composables/useAppToast'
import { $api } from '@/utils/api'

const props = defineProps({
  modelValue: { type: Boolean, required: true },
  employeeId: { type: [Number, String], required: true },
})
const emit = defineEmits(['update:modelValue', 'generated'])

const { t } = useI18n()
const { toast } = useAppToast()
const store = useContractStore()

const isOpen = computed({ get: () => props.modelValue, set: v => emit('update:modelValue', v) })

const templates = ref([])
const templateId = ref(null)
const loading = ref(false)
const previewUrl = ref('')   // URL blob du PDF d'aperçu (même pipeline que la génération)
const previewing = ref(false)
const generating = ref(false)
// ADR-783 (UX6.2) : identité employeur incomplète → message en ligne + lien vers le profil (rien n'est émis).
const identityError = ref(null)
const route = useRoute()
// ADR-785 : le lien profil garde la liste des champs (`missing`) et permet de revenir ici (`back`).
const fixLink = computed(() => identityError.value?.fix
  ? { ...identityError.value.fix, query: { ...(identityError.value.fix.query || {}), back: route.fullPath } }
  : null)

// ADR-962.32 : the parameter is `tpl`, never `t` — `t` is the translation function (shadowing it emptied the list and
// showed the raw template id)
const templateItems = computed(() => templates.value
  .filter(tpl => tpl.status === 'published')
  .map(tpl => ({ title: `${tpl.name} (${tpl.source === 'company' ? t('contractTpl.source.company') : t('contractTpl.source.platform')})`, value: tpl.id, raw: tpl })))

const revokePreview = () => { if (previewUrl.value) { URL.revokeObjectURL(previewUrl.value); previewUrl.value = '' } }

watch(isOpen, async v => {
  if (v) {
    identityError.value = null
    revokePreview()
    templateId.value = null
    loading.value = true
    try {
      templates.value = await store.fetchTemplates()
      // ADR-934 : the smart contract of the employee's job function comes first (the company's own published version of
      // it, else the trade's) ; W-CONTRACT-3 : otherwise the company's default template
      smart.value = await $api('/workforce/contract/smart', { query: { employee_id: props.employeeId } }).catch(() => null)
      if (smart.value?.template && !templates.value.some(x => x.id === smart.value.template.id))
        templates.value.push(smart.value.template)
      templateId.value = smart.value?.template?.id ?? templates.value.find(t => t.is_default && t.status === 'published')?.id ?? null
      chosenType.value = smart.value?.type || null
    } finally { loading.value = false }
  } else { revokePreview() }
})

const selectedTemplate = computed(() => templates.value.find(t => t.id === templateId.value))
// ADR-934 — the smart contract : the employee's function, the types its template covers (free choice), what is missing
const smart = ref(null)
const chosenType = ref(null)
const typeHtml = ref('')
const typeMissing = ref([])
const isSmart = computed(() => smart.value?.template && smart.value.template.id === templateId.value)
const previewType = async ty => {
  chosenType.value = ty
  typeHtml.value = ''
  try {
    const r = await $api('/workforce/contract/smart/preview', { method: 'POST', body: { employee_id: props.employeeId, contract_type: ty } })
    typeHtml.value = r.html
    typeMissing.value = r.smart.missing
  }
  catch (e) { toast(e?.data?.message || t('common.error'), 'error') }
}

// Aperçu PDF FIDÈLE (même pipeline que la génération, sans émission).
const runPreview = async () => {
  if (!templateId.value) return
  previewing.value = true
  try {
    // Signale d'abord les variables manquantes (léger).
    const info = await store.preview({ templateId: templateId.value, employeeId: props.employeeId })
    if (info.missing_variables?.length)
      toast(t('generateContract.missing', { vars: info.missing_variables.join(', ') }), 'warning')
    const blob = await store.previewPdf({ templateId: templateId.value, employeeId: props.employeeId })

    revokePreview()
    previewUrl.value = URL.createObjectURL(blob)
  } catch (e) { toast((e.data?.message || e.response?._data?.message) || t('common.error'), 'error') }
  finally { previewing.value = false }
}

const runGenerate = async () => {
  if (!selectedTemplate.value) return
  generating.value = true
  identityError.value = null
  try {
    await store.generate({ templateCode: selectedTemplate.value.code, employeeId: props.employeeId })
    toast(t('generateContract.generated'), 'success')
    emit('generated')
    isOpen.value = false
  } catch (e) {
    const body = e.data || e.response?._data || {}
    if (body.code === 'employer_identity_incomplete') identityError.value = body
    else toast(body.message || t('common.error'), 'error')
  }
  finally { generating.value = false }
}
</script>

<template>
  <!-- ADR-783 (UX6.2) : dialogue commun (titre, fermer, pied d'actions stable) -->
  <AppDialog
    v-model="isOpen"
    :title="t('generateContract.title')"
    :subtitle="t('generateContract.hint')"
    :max-width="720"
  >
    <VAlert
      v-if="identityError"
      type="warning"
      variant="tonal"
      class="mb-4"
      data-test="contract-identity-incomplete"
    >
      {{ t('generateContract.identityIncomplete') }}
      <div class="mt-2">
        <VBtn
          size="small"
          variant="flat"
          color="warning"
          :to="fixLink"
          @click="isOpen = false"
        >
          {{ t('generateContract.completeProfile') }}
        </VBtn>
      </div>
    </VAlert>

    <VCard
      v-if="smart"
      variant="outlined"
      class="mb-4"
      data-test="smart-contract"
    >
      <VCardText>
        <div class="text-body-2">
          <template v-if="smart.function">
            {{ t('smartContract.function', { f: smart.function.title }) }}
          </template>
          <span
            v-else
            class="text-warning"
          >{{ t('smartContract.noFunction') }}</span>
          <template v-if="smart.template">
            · {{ t(smart.template.personalised ? 'smartContract.ownTemplate' : 'smartContract.tradeTemplate', { n: smart.template.name, v: smart.template.version }) }}
          </template>
          <span
            v-else-if="smart.function"
            class="text-warning"
          > · {{ t('smartContract.noTemplate') }}</span>
        </div>
        <div
          v-if="smart.template?.platform_newer"
          class="text-caption text-info"
        >
          {{ t('smartContract.platformNewer') }}
        </div>
        <div class="text-overline mt-2">
          {{ t('smartContract.types') }}
        </div>
        <div class="d-flex flex-wrap gap-2">
          <VChip
            v-for="o in smart.options"
            :key="o.type"
            :disabled="!o.available"
            :color="o.type === chosenType ? 'primary' : undefined"
            :variant="o.type === chosenType ? 'flat' : 'outlined'"
            label
            :title="o.reason ? t(`smartContract.reason.${o.reason}`) : ''"
            :data-test="`smart-type-${o.type}`"
            @click="o.available && previewType(o.type)"
          >
            {{ t(`jdContract.type.${o.type}`) }}{{ o.type === smart.type ? ` · ${t('smartContract.recorded')}` : '' }}
          </VChip>
        </div>
        <div
          v-if="smart.options.find(o => o.type === 'interim')"
          class="text-caption text-medium-emphasis mt-1"
        >
          {{ t('smartContract.reason.interim_agency_employer') }}
        </div>
        <VAlert
          v-if="(smart.missing || []).length"
          type="warning"
          variant="tonal"
          density="compact"
          class="mt-3"
          data-test="smart-missing"
        >
          {{ t('smartContract.missing', { list: smart.missing.map(k => t(`smartContract.var.${k.replace('.', '_')}`, k)).join(', ') }) }}
        </VAlert>
        <div
          v-if="chosenType && chosenType !== smart.type"
          class="text-caption mt-2"
          data-test="smart-other-type"
        >
          {{ t('smartContract.otherType', { type: t(`jdContract.type.${chosenType}`), recorded: t(`jdContract.type.${smart.type}`) }) }}
          <template v-if="typeMissing.length">
            {{ t('smartContract.missing', { list: typeMissing.map(k => t(`smartContract.var.${k.replace('.', '_')}`, k)).join(', ') }) }}
          </template>
        </div>
        <!-- eslint-disable vue/no-v-html -- server-composed : sanitised template, escaped variables -->
        <div
          v-if="typeHtml"
          class="border rounded pa-3 mt-3 text-body-2"
          style="max-block-size: 320px; overflow: auto;"
          data-test="smart-preview-html"
          v-html="typeHtml"
        />
        <!-- eslint-enable vue/no-v-html -->
      </VCardText>
    </VCard>

    <AppSelect
      v-model="templateId"
      :items="templateItems"
      :loading="loading"
      :label="t('generateContract.chooseTemplate')"
      class="mb-3"
    />

    <!-- ADR-934.7 : say WHY nothing is offered (no published template, the function's one not published yet) -->
    <VAlert
      v-if="!loading && !templateItems.length"
      type="info"
      variant="tonal"
      class="mb-3"
      data-test="generate-contract-none"
    >
      {{ smart?.function?.title ? t('generateContract.noneForFunction', { f: smart.function.title }) : t('generateContract.none') }}
      <RouterLink
        :to="{ name: 'company-documents-tab', params: { tab: 'templates' } }"
        class="d-block mt-1"
      >
        {{ t('generateContract.openTemplates') }}
      </RouterLink>
    </VAlert>

    <VAlert
      v-if="selectedTemplate && selectedTemplate.legal_status !== 'validated'"
      type="warning"
      variant="tonal"
      density="compact"
      class="mb-3"
    >
      {{ t('generateContract.notValidated') }}
    </VAlert>

    <VBtn
      v-if="templateId"
      variant="tonal"
      size="small"
      prepend-icon="tabler-file-type-pdf"
      :loading="previewing"
      class="mb-3"
      @click="runPreview"
    >
      {{ t('generateContract.preview') }}
    </VBtn>

    <!-- Aperçu PDF FIDÈLE (même pipeline que la génération) — jamais un document émis ni signé -->
    <div v-if="previewUrl">
      <div class="text-caption text-medium-emphasis mb-2">
        {{ t('generateContract.previewBadge') }}
      </div>
      <iframe
        :src="previewUrl"
        title="apercu-contrat"
        style="inline-size: 100%; block-size: 360px; border: 1px solid rgba(var(--v-border-color), var(--v-border-opacity));"
      />
    </div>

    <template #actions>
      <VBtn
        variant="outlined"
        color="secondary"
        @click="isOpen = false"
      >
        {{ t('common.cancel') }}
      </VBtn>
      <VBtn
        color="primary"
        prepend-icon="tabler-file-download"
        :loading="generating"
        :disabled="!templateId || (isSmart && (smart.missing || []).length > 0)"
        data-test="contract-generate"
        @click="runGenerate"
      >
        {{ t('generateContract.generate') }}
      </VBtn>
    </template>
  </AppDialog>
</template>
