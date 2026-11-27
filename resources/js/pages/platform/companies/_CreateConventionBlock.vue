<script setup>
// ADR-918.1 — Platform creation : the SAME convention step as the public signup (same lookup, same candidates, same rule).
// The operator records the convention THE CLIENT confirmed ; without that confirmation nothing is recorded (the client's
// Home asks for it). Sub-sector only when validated provisions depend on it. Other declared conventions go to establishments.
import { $api } from '@/utils/api'

const props = defineProps({
  jobdomainKey: { type: String, default: null },
  marketKey: { type: String, default: null },
  planKey: { type: String, default: null },
  siret: { type: String, default: '' },
})
const model = defineModel({ type: Object, default: () => ({ id: null, confirmed: false, scope: null }) })
const emit = defineEmits(['identity'])
const { t } = useI18n()
const lookup = ref(null)
const probe = ref(null)
const loading = ref(false)

const run = async () => {
  if (!props.jobdomainKey || !props.marketKey) return
  loading.value = true
  try {
    lookup.value = await $api('/register/lookup', { method: 'POST', body: { jobdomain_key: props.jobdomainKey, market_key: props.marketKey, siret: (props.siret || '').replace(/\D/g, '') || undefined } })
    if (lookup.value.identity) emit('identity', { ...lookup.value.identity, activity_code: lookup.value.activity_code })
    if (lookup.value.suggested && !model.value.id) model.value = { id: lookup.value.suggested, confirmed: false, scope: null, name: (lookup.value.candidates || []).find(c => c.id === lookup.value.suggested)?.name || null }
  } catch { lookup.value = null } finally { loading.value = false }
}
watch(() => [props.jobdomainKey, props.marketKey], run, { immediate: true })
// the preview follows the chosen convention AND sub-sector (the « to verify » count is the one the company will have)
watch(() => [model.value.id, model.value.scope], async ([id, scope]) => {
  probe.value = id ? await $api('/register/preview', { method: 'POST', body: { jobdomain_key: props.jobdomainKey, market_key: props.marketKey, plan_key: props.planKey || 'starter', convention_collective_id: id, convention_scope: scope || undefined } }).catch(() => null) : null
  if (scope && !(probe.value?.scope?.options || []).some(o => o.slug === scope)) model.value = { ...model.value, scope: null }
}, { immediate: true })

const candidates = computed(() => lookup.value?.candidates || [])
const chosen = computed(() => candidates.value.find(c => c.id === model.value.id))
const set = patch => { model.value = { ...model.value, ...patch } }
</script>

<template>
  <VCard
    variant="outlined"
    class="mt-6"
    data-test="create-convention"
  >
    <VCardItem
      :title="t('platformCompanyCreation.convention.title')"
      :subtitle="t('platformCompanyCreation.convention.hint')"
    >
      <template #append>
        <VBtn
          size="small"
          variant="tonal"
          :loading="loading"
          :disabled="!jobdomainKey"
          data-test="create-convention-lookup"
          @click="run"
        >
          {{ t('platformCompanyCreation.convention.lookup') }}
        </VBtn>
      </template>
    </VCardItem>
    <VCardText>
      <AppSelect
        :model-value="model.id"
        :items="[{ value: null, title: t('platformCompanyCreation.convention.none') }, ...candidates.map(c => ({ value: c.id, title: `${c.name} (IDCC ${c.idcc})` }))]"
        :label="t('platformCompanyCreation.convention.choice')"
        data-test="create-convention-select"
        @update:model-value="set({ id: $event, confirmed: false, name: candidates.find(c => c.id === $event)?.name || null })"
      />
      <p
        v-if="chosen"
        class="text-body-2 mt-2 mb-0"
      >
        {{ chosen.explanation }}
      </p>
      <AppSelect
        v-if="model.id && (probe?.scope?.options || []).length"
        :model-value="model.scope"
        :items="[{ value: null, title: t('platformCompanyCreation.convention.scopeUnknown') }, ...probe.scope.options.map(o => ({ value: o.slug, title: o.label.charAt(0).toUpperCase() + o.label.slice(1) }))]"
        :label="t('platformCompanyCreation.convention.scope')"
        class="mt-4"
        data-test="create-convention-scope"
        @update:model-value="set({ scope: $event })"
      />
      <VCheckbox
        v-if="model.id"
        :model-value="model.confirmed"
        :label="t('platformCompanyCreation.convention.confirmed')"
        hide-details
        class="mt-2"
        data-test="create-convention-confirmed"
        @update:model-value="set({ confirmed: !!$event })"
      />
      <VAlert
        v-if="model.id && !model.confirmed"
        type="info"
        variant="tonal"
        density="compact"
        class="mt-2"
      >
        {{ t('platformCompanyCreation.convention.notConfirmed') }}
      </VAlert>
      <VAlert
        v-if="(lookup?.establishments || []).length"
        type="info"
        variant="tonal"
        density="compact"
        class="mt-2"
      >
        {{ t('platformCompanyCreation.convention.establishments', { list: lookup.establishments.join(', ') }) }}
      </VAlert>
      <VAlert
        v-if="probe?.to_verify"
        type="warning"
        variant="tonal"
        density="compact"
        class="mt-2"
      >
        {{ t('register.intelligent.toVerify', { n: probe.to_verify }) }}
      </VAlert>
    </VCardText>
  </VCard>
</template>
