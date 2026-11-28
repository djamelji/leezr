<script setup>
// ADR-919 (JobDomain finishing) — JobDomain › Démarrage : what a NEW company of this trade automatically receives, for a
// country, an offer, a convention and its sub-sector. Same engine as signup and Platform creation (RegistrationPreview,
// ADR-918) : nothing is computed here, nothing is written. Unvalidated provisions are counted « à vérifier », never applied.
import { $platformApi } from '@/utils/platformApi'
import { useCatalogText } from '@/composables/useCatalogText'

const props = defineProps({
  jobdomainId: { type: Number, required: true },
  markets: { type: Array, default: () => [] },
  plans: { type: Array, default: () => [] },
  conventions: { type: Array, default: () => [] },
})
const { t } = useI18n()
const { moduleName } = useCatalogText()
const form = ref({ market_key: props.markets[0]?.key || 'FR', plan_key: props.plans[0] || 'starter', convention_collective_id: props.conventions[0]?.value ?? null, convention_scope: null })
const preview = ref(null)
const loading = ref(false)
const failed = ref(false)

const run = async () => {
  loading.value = true
  failed.value = false
  try {
    preview.value = await $platformApi(`/jobdomains/${props.jobdomainId}/start-preview`, { query: Object.fromEntries(Object.entries(form.value).filter(([, v]) => v !== null && v !== undefined && v !== '')) })
    if (form.value.convention_scope && !(preview.value?.scope?.options || []).some(o => o.slug === form.value.convention_scope)) form.value.convention_scope = null
  }
  catch { failed.value = true }
  finally { loading.value = false }
}
watch(form, run, { deep: true, immediate: true })
watch(() => props.conventions, v => { if (form.value.convention_collective_id == null && v.length) form.value.convention_collective_id = v[0].value })

const OFFER = { included: 'success', core: 'success', option: 'warning', not_included: 'secondary', with_dependency: 'info' }
</script>

<template>
  <VCard data-test="jd-start-preview">
    <VCardItem
      :title="t('jobdomainStart.title')"
      :subtitle="t('jobdomainStart.hint')"
    />
    <VCardText class="d-flex flex-wrap gap-3">
      <AppSelect
        v-model="form.market_key"
        :items="markets.map(m => ({ value: m.key, title: m.name }))"
        :label="t('jobdomainConventions.market')"
        style="max-inline-size: 180px;"
      />
      <AppSelect
        v-model="form.plan_key"
        :items="plans"
        :label="t('jobdomainStart.plan')"
        style="max-inline-size: 180px;"
      />
      <AppSelect
        v-model="form.convention_collective_id"
        :items="conventions"
        :label="t('jobdomainConventions.convention')"
        :no-data-text="t('jobdomainFunctions.noConvention')"
        clearable
        style="min-inline-size: 280px;"
        data-test="jd-start-convention"
      />
      <AppSelect
        v-if="(preview?.scope?.options || []).length"
        v-model="form.convention_scope"
        :items="[{ value: null, title: t('conventionChanges.setup.scopeUnknown') }, ...preview.scope.options.map(o => ({ value: o.slug, title: o.label }))]"
        :label="t('conventionChanges.setup.scope')"
        style="min-inline-size: 220px;"
      />
    </VCardText>
    <VProgressLinear
      v-if="loading"
      indeterminate
    />
    <VCardText v-if="failed">
      <VAlert
        type="error"
        variant="tonal"
        density="compact"
      >
        {{ t('jobdomainStart.failed') }}
      </VAlert>
    </VCardText>
    <VCardText v-else-if="preview">
      <VAlert
        v-if="preview.to_verify"
        type="warning"
        variant="tonal"
        density="compact"
        class="mb-4"
        data-test="jd-start-to-verify"
      >
        {{ t('jobdomainStart.toVerify', { n: preview.to_verify }) }}
      </VAlert>
      <VRow class="card-grid card-grid-sm">
        <VCol
          cols="12"
          md="6"
        >
          <div class="text-subtitle-2 mb-2">
            {{ t('jobdomainStart.modules') }}
          </div>
          <div class="d-flex flex-wrap gap-2">
            <VChip
              v-for="m in preview.modules"
              :key="m.key"
              size="small"
              label
              variant="tonal"
              :color="OFFER[m.offer] || 'secondary'"
            >
              {{ moduleName(m.key, m.name) }}
            </VChip>
          </div>
        </VCol>
        <VCol
          cols="12"
          md="6"
          data-test="jd-start-presets"
        >
          <div class="text-subtitle-2 mb-2">
            {{ t('jobdomainStart.presets') }}
          </div>
          <div
            v-if="(preview.preset_families || []).length"
            class="d-flex flex-wrap gap-2"
          >
            <VChip
              v-for="f in preview.preset_families"
              :key="f.family_key"
              size="small"
              label
              color="primary"
              variant="tonal"
            >
              {{ t(`jobdomainExperience.family.${f.kind}`) }} · {{ f.family_key }}
            </VChip>
          </div>
          <span
            v-else
            class="text-body-2 text-medium-emphasis"
          >{{ t('jobdomainStart.noPreset') }}</span>
        </VCol>
        <VCol
          cols="12"
          md="6"
          data-test="jd-start-functions"
        >
          <div class="text-subtitle-2 mb-2">
            {{ t('jobdomainStart.functions', { n: preview.functions.length }) }}
          </div>
          <span class="text-body-2">{{ preview.functions.length ? preview.functions.slice(0, 10).map(f => `${f.title} (${f.coefficient})`).join(', ') + (preview.functions.length > 10 ? '…' : '') : t('jobdomainFunctions.noneApplied') }}</span>
        </VCol>
        <VCol
          cols="12"
          md="6"
        >
          <div class="text-subtitle-2 mb-2">
            {{ t('jobdomainStart.leave', { n: preview.leave_types.length }) }}
          </div>
          <span class="text-body-2">{{ preview.leave_types.map(l => l.label).join(', ') || '—' }}</span>
        </VCol>
        <VCol
          cols="12"
          md="6"
        >
          <div class="text-subtitle-2 mb-2">
            {{ t('jobdomainStart.fields', { n: preview.fields.length, d: preview.documents.length }) }}
          </div>
          <span class="text-body-2">{{ [...preview.fields, ...preview.documents].slice(0, 12).join(', ') }}</span>
        </VCol>
        <VCol
          cols="12"
          md="6"
        >
          <div class="text-subtitle-2 mb-2">
            {{ t('jobdomainStart.contracts', { n: preview.contracts.length }) }}
          </div>
          <span class="text-body-2">{{ preview.contracts.join(', ') || '—' }}</span>
        </VCol>
      </VRow>
    </VCardText>
  </VCard>
</template>
