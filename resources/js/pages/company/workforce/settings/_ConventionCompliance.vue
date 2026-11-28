<script setup>
// ADR-922 — Votre configuration de conformité : what the company receives from its confirmed convention, as operational
// parameters applied by the planning, the time tracking, the absences, the contracts and the payroll — per category /
// establishment. Values follow the convention by themselves at their date ; what is not validated is said.
import { $api } from '@/utils/api'
import ComplianceConfiguration from '@/components/workforce/ComplianceConfiguration.vue'

const { t } = useI18n()
const data = ref(null)
const category = ref(null)
const establishment = ref(null)
const establishments = ref([])

const load = async () => {
  data.value = null
  data.value = await $api('/workforce/convention-setup/compliance', { query: { category: category.value || undefined, establishment_id: establishment.value || undefined } }).catch(() => null)
}

watch([category, establishment], load)
onMounted(async () => {
  await load()
  establishments.value = ((await $api('/workforce/convention-setup/rules').catch(() => null))?.establishments) || []
})
</script>

<template>
  <VCard
    variant="outlined"
    class="mb-6"
    :title="t('complianceConfig.companyTitle')"
    :subtitle="t('complianceConfig.companyHint')"
    data-test="company-compliance"
  >
    <VCardText class="d-flex flex-wrap gap-3">
      <AppSelect
        v-if="establishments.length"
        v-model="establishment"
        :items="[{ value: null, title: t('ruleSources.allEstablishments') }, ...establishments.map(e => ({ value: e.id, title: e.name }))]"
        :label="t('ruleSources.establishment')"
        style="min-inline-size: 220px;"
      />
      <AppSelect
        v-if="(data?.context?.categories || []).length"
        v-model="category"
        :items="[{ value: null, title: t('ruleSources.allCategories') }, ...data.context.categories.map(c => ({ value: c.key, title: c.label }))]"
        :label="t('ruleSources.category')"
        style="min-inline-size: 220px;"
        data-test="company-compliance-category"
      />
    </VCardText>
    <VCardText>
      <ComplianceConfiguration :data="data" />
    </VCardText>
  </VCard>
</template>
