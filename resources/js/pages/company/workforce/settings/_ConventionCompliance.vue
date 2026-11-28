<script setup>
// ADR-931 (lot 8) — « Votre configuration » : ONE list of what the company has, as the engines resolve it from its trade
// and its confirmed convention (value, origin, date, legal state, control), with its own setting on the same row when it
// has one (kept while lawful ; said when it is no longer compliant ; « revert » to follow the recommendation again).
// Replaces the former two lists (compliance configuration + « Vos règles et leur origine »). Stock components only.
import { $api } from '@/utils/api'
import { useAppToast } from '@/composables/useAppToast'
import ComplianceConfiguration from '@/components/workforce/ComplianceConfiguration.vue'

const props = defineProps({ canManage: { type: Boolean, default: false } })
const { t } = useI18n()
const { toast } = useAppToast()
const data = ref(null)
const category = ref(null)
const establishment = ref(null)
const reverting = ref(null)

const load = async () => {
  data.value = await $api('/workforce/convention-setup/compliance', { query: { category: category.value || undefined, establishment_id: establishment.value || undefined } }).catch(() => null)
}
watch([category, establishment], load)
onMounted(load)

const show = v => (v === true ? t('common.yes') : v === false ? t('common.no') : (v && typeof v === 'object' ? (v.amount ?? JSON.stringify(v)) : (v ?? '—')))
const revert = async key => {
  reverting.value = key
  try {
    await $api(`/workforce/convention-setup/rules/${key}/revert`, { method: 'POST' })
    toast(t('ruleSources.reverted'), 'success')
    await load()
  }
  catch (e) { toast(e?.data?.message || t('common.error'), 'error') }
  finally { reverting.value = null }
}
</script>

<template>
  <VCard
    variant="outlined"
    class="mb-6"
    :title="t('companyConfig.title')"
    :subtitle="t('companyConfig.hint')"
    data-test="company-compliance"
  >
    <VCardText class="d-flex flex-wrap gap-3">
      <AppSelect
        v-if="(data?.establishments || []).length"
        v-model="establishment"
        :items="[{ value: null, title: t('ruleSources.allEstablishments') }, ...data.establishments.map(e => ({ value: e.id, title: e.name }))]"
        :label="t('ruleSources.establishment')"
        style="min-inline-size: 220px;"
      />
      <AppSelect
        v-if="(data?.categories || []).length"
        v-model="category"
        :items="[{ value: null, title: t('ruleSources.allCategories') }, ...data.categories.map(c => ({ value: c.key, title: c.label }))]"
        :label="t('ruleSources.category')"
        style="min-inline-size: 220px;"
        data-test="company-compliance-category"
      />
      <VChip
        v-if="data?.summary?.customised"
        size="small"
        variant="tonal"
        color="warning"
        class="align-self-center"
        data-test="company-config-customised"
      >
        {{ t('companyConfig.customised', { n: data.summary.customised }) }}
      </VChip>
      <VChip
        v-if="data?.summary?.not_compliant"
        size="small"
        variant="tonal"
        color="error"
        class="align-self-center"
      >
        {{ t('companyConfig.notCompliant', { n: data.summary.not_compliant }) }}
      </VChip>
    </VCardText>
    <VCardText>
      <ComplianceConfiguration :data="data">
        <template #actions="{ p }">
          <div
            v-if="p.customisation"
            class="mt-1"
            :data-test="`company-config-own-${p.key}`"
          >
            <VChip
              v-if="!p.customisation.compliant"
              size="x-small"
              label
              color="error"
              variant="tonal"
              class="me-1"
            >
              {{ t('ruleSources.notCompliant') }}
            </VChip>
            <VChip
              v-if="p.customisation.pending_review"
              size="x-small"
              label
              color="info"
              variant="tonal"
              class="me-1"
            >
              {{ t('ruleSources.pending') }}
            </VChip>
            <div
              v-if="p.customisation.recommended !== null && p.customisation.recommended !== undefined"
              class="text-caption text-medium-emphasis"
            >
              {{ t('ruleSources.recommended', { v: show(p.customisation.recommended) }) }}
            </div>
            <VBtn
              v-if="props.canManage && p.customisation.revertible"
              size="x-small"
              variant="text"
              class="px-0"
              :loading="reverting === p.key"
              :data-test="`rule-source-revert-${p.key}`"
              @click="revert(p.key)"
            >
              {{ t('ruleSources.revert') }}
            </VBtn>
          </div>
        </template>
      </ComplianceConfiguration>
    </VCardText>
  </VCard>
</template>
