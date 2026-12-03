<script setup>
// ADR-934 — « Aperçu Company » : what a company created NOW in this trade receives, computed by the same services as the
// signup (start preview) : modules (included / options), the menus they open, the job functions and their smart contract
// (types available), fields, documents, conventional leave, working parameters, and what stays to verify. Each block
// leads to the space that configures it, on the same page.
import { $platformApi } from '@/utils/platformApi'
import { useCatalogText } from '@/composables/useCatalogText'

const props = defineProps({ jobdomainId: { type: Number, required: true } })
const emit = defineEmits(['go', 'close'])
const { t, te } = useI18n()
const p = ref(null)
const error = ref(null)
onMounted(async () => {
  try { p.value = await $platformApi(`/jobdomains/${props.jobdomainId}/start-preview`, { query: { market_key: 'FR' } }) }
  catch (e) { error.value = e?.data?.message || t('common.error') }
})
// labels the screen knows (documents, working parameters) rather than raw catalogue keys
const docTitle = (code, i) => (te(`documents.type.${code}`) ? t(`documents.type.${code}`) : (p.value?.documents || [])[i] || code)
const paramTitle = k => [`complianceConfig.param.${k}`, `hrSettings.rules.${k}`, `workingTime.f.${k}`].map(x => (te(x) ? t(x) : null)).find(Boolean) || k
const menuTitle = m => (te(`nav.company.${m.key}`) ? t(`nav.company.${m.key}`) : (te(m.title) ? t(m.title) : m.title))
const { moduleName } = useCatalogText()
// the trade's offer apart from the platform's base (theme, members, settings… : every company has them)
const included = computed(() => (p.value?.modules || []).filter(m => m.offer === 'included' && !m.core))
const base = computed(() => (p.value?.modules || []).filter(m => m.core))
const options = computed(() => (p.value?.modules || []).filter(m => m.offer !== 'included'))
</script>

<template>
  <div
    class="pa-4"
    data-test="jd-company-preview"
  >
    <div class="d-flex align-center mb-1">
      <span class="text-h6">{{ t('jdSpace.preview') }}</span>
      <VSpacer />
      <IconBtn
        :aria-label="t('common.close')"
        @click="emit('close')"
      >
        <VIcon icon="tabler-x" />
      </IconBtn>
    </div>
    <p class="text-caption text-medium-emphasis">
      {{ t('jdPreview.hint') }}
    </p>
    <VProgressLinear
      v-if="!p && !error"
      indeterminate
    />
    <VAlert
      v-if="error"
      type="error"
      variant="tonal"
    >
      {{ error }}
    </VAlert>
    <template v-if="p">
      <!-- modules and menus -->
      <div class="d-flex align-center mt-4 mb-1">
        <span class="text-subtitle-1 font-weight-medium">{{ t('jdPreview.modules', { n: included.length }) }}</span>
        <VSpacer />
        <VBtn
          size="x-small"
          variant="text"
          @click="emit('go', 'modules')"
        >
          {{ t('jdPreview.configure') }}
        </VBtn>
      </div>
      <div class="d-flex flex-wrap gap-1">
        <VChip
          v-for="m in included"
          :key="m.key"
          size="small"
          color="primary"
          variant="tonal"
          label
        >
          {{ moduleName(m.key, m.name) }}
        </VChip>
      </div>
      <div
        v-if="base.length"
        class="text-caption text-medium-emphasis mt-1"
      >
        {{ t('jdPreview.base', { list: base.map(m => moduleName(m.key, m.name)).join(', ') }) }}
      </div>
      <div
        v-if="options.length"
        class="text-caption text-medium-emphasis mt-1"
      >
        {{ t('jdPreview.options', { list: options.map(m => `${moduleName(m.key, m.name)} (${t(`jdPreview.offer.${m.offer}`, m.offer)})`).join(', ') }) }}
      </div>
      <div class="text-body-2 font-weight-medium mt-3">
        {{ t('jdPreview.menus', { n: (p.menus || []).length }) }}
      </div>
      <div
        class="d-flex flex-wrap gap-1"
        data-test="jd-preview-menus"
      >
        <VChip
          v-for="m in p.menus || []"
          :key="m.key"
          size="x-small"
          label
        >
          {{ menuTitle(m) }}
        </VChip>
      </div>

      <!-- functions and their smart contract -->
      <div class="d-flex align-center mt-5 mb-1">
        <span class="text-subtitle-1 font-weight-medium">{{ t('jdPreview.functions', { n: (p.job_functions || []).length }) }}</span>
        <VSpacer />
        <VBtn
          size="x-small"
          variant="text"
          @click="emit('go', 'functions')"
        >
          {{ t('jdPreview.configure') }}
        </VBtn>
      </div>
      <VList
        density="compact"
        class="pa-0"
        data-test="jd-preview-functions"
      >
        <VListItem
          v-for="f in p.job_functions || []"
          :key="f.key"
          class="px-0"
        >
          <VListItemTitle>{{ f.title }}<span class="text-caption text-medium-emphasis">{{ f.category ? ` · ${te(`jdFunctions.category.${f.category}`) ? t(`jdFunctions.category.${f.category}`) : f.category}` : '' }}{{ f.coefficient ? ` ${f.coefficient}` : '' }}</span></VListItemTitle>
          <VListItemSubtitle class="text-wrap">
            <template v-if="f.contract">
              {{ t('jdPreview.contract', { name: f.contract.name, v: f.contract.version, types: f.contract.contract_types.map(x => x.toUpperCase()).join(', ') }) }}
            </template>
            <span
              v-else
              class="text-warning"
            >{{ t('jdFunctions.noContract') }}</span>
            <template v-if="f.requirements.length">
              · {{ t('jdPreview.requirements', { n: f.requirements.length }) }}
            </template>
          </VListItemSubtitle>
        </VListItem>
        <VListItem
          v-if="!(p.job_functions || []).length"
          class="px-0"
        >
          <VListItemSubtitle>{{ t('jdFunctions.none') }}</VListItemSubtitle>
        </VListItem>
      </VList>

      <!-- file -->
      <div class="d-flex align-center mt-5 mb-1">
        <span class="text-subtitle-1 font-weight-medium">{{ t('jdPreview.file') }}</span>
        <VSpacer />
        <VBtn
          size="x-small"
          variant="text"
          @click="emit('go', 'file')"
        >
          {{ t('jdPreview.configure') }}
        </VBtn>
      </div>
      <div class="text-body-2">
        {{ t('jdPreview.documents', { n: p.documents.length }) }} <span class="text-caption text-medium-emphasis">{{ (p.document_codes || []).length ? p.document_codes.map(docTitle).join(', ') : p.documents.join(', ') }}</span>
      </div>
      <div class="text-body-2">
        {{ t('jdPreview.fields', { n: p.fields.length }) }}
      </div>

      <!-- working rules -->
      <div class="d-flex align-center mt-5 mb-1">
        <span class="text-subtitle-1 font-weight-medium">{{ t('jdPreview.rules') }}</span>
        <VSpacer />
        <VBtn
          size="x-small"
          variant="text"
          @click="emit('go', 'rules')"
        >
          {{ t('jdPreview.configure') }}
        </VBtn>
      </div>
      <div class="text-body-2">
        {{ p.convention ? t('jdPreview.convention', { name: p.convention.name, idcc: p.convention.idcc }) : t('jdPreview.noConvention') }}
      </div>
      <div class="text-body-2">
        {{ t('jdPreview.leave', { n: p.leave_types.length }) }}
      </div>
      <div
        v-for="(w, k) in p.work"
        :key="k"
        class="text-caption"
      >
        {{ paramTitle(k) }} : {{ w.value }} — {{ w.verified ? t('jdPreview.verified') : t('jdPreview.toVerify') }}
      </div>
      <VAlert
        v-if="p.to_verify"
        type="warning"
        variant="tonal"
        density="compact"
        class="mt-2"
      >
        {{ t('jdPreview.toVerifyCount', { n: p.to_verify }) }}
      </VAlert>
    </template>
  </div>
</template>
