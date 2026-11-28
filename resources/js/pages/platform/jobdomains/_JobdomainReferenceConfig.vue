<script setup>
// ADR-922 — Configuration fournie aux sociétés : the compliance configuration a company of this trade receives, for a
// convention, a professional category and a sub-sector — the operational parameters, not the texts.
import { $platformApi } from '@/utils/platformApi'
import ComplianceConfiguration from '@/components/workforce/ComplianceConfiguration.vue'

const props = defineProps({ jobdomainId: { type: Number, required: true }, conventions: { type: Array, default: () => [] } })
const { t } = useI18n()
const form = ref({ convention_id: props.conventions[0]?.value ?? null, category: null, scope: null })
const data = ref(null)

const load = async () => {
  data.value = null
  data.value = await $platformApi(`/jobdomains/${props.jobdomainId}/reference-configuration`, { query: Object.fromEntries(Object.entries(form.value).filter(([, v]) => v !== null && v !== '')) }).catch(() => ({ groups: {}, summary: { applied: 0, to_review: 0, to_decide: 0, guaranteed: false } }))
}

watch(form, load, { deep: true, immediate: true })
watch(() => props.conventions, v => { if (form.value.convention_id == null && v.length) form.value.convention_id = v[0].value })
</script>

<template>
  <VCard
    :title="t('complianceConfig.referenceTitle')"
    :subtitle="t('complianceConfig.referenceHint')"
    class="mb-6"
    data-test="jd-reference-config"
  >
    <VCardText class="d-flex flex-wrap gap-3">
      <AppSelect
        v-model="form.convention_id"
        :items="conventions"
        :label="t('jobdomainConventions.convention')"
        clearable
        style="min-inline-size: 280px;"
        data-test="jd-reference-convention"
      />
      <AppSelect
        v-if="(data?.context?.categories || []).length"
        v-model="form.category"
        :items="[{ value: null, title: t('ruleSources.allCategories') }, ...data.context.categories.map(c => ({ value: c.key, title: c.label }))]"
        :label="t('ruleSources.category')"
        style="min-inline-size: 220px;"
        data-test="jd-reference-category"
      />
      <AppSelect
        v-if="(data?.context?.scopes || []).length"
        v-model="form.scope"
        :items="[{ value: null, title: t('conventionChanges.setup.scopeUnknown') }, ...data.context.scopes.map(s => ({ value: s.slug, title: s.label }))]"
        :label="t('conventionChanges.setup.scope')"
        style="min-inline-size: 240px;"
      />
    </VCardText>
    <VCardText>
      <ComplianceConfiguration :data="data" />
    </VCardText>
  </VCard>
</template>
