<script setup>
// ADR-918 (O4) — what Leezr prepared, before anything is created : the convention (to confirm in one click when Leezr
// proposes it), the functions, absence types, documents, contracts and working-time highlights it brings, and what stays
// « to verify ». Optional paid modules are listed apart and never ticked : the offer below stays the client's choice.
import { useCatalogText } from '@/composables/useCatalogText'

const props = defineProps({
  preview: { type: Object, default: null },
  loading: { type: Boolean, default: false },
  proposed: { type: Object, default: null }, // the convention Leezr proposes (one), to confirm here
  selectedAddons: { type: Array, default: () => [] },
})

const { t } = useI18n()
const { moduleName } = useCatalogText()

// convention items that need an optional module the client has not ticked (yet) — said, never ticked for him
const missingOptions = computed(() => (props.preview?.needs_options || []).filter(o => !props.selectedAddons.includes(o.key)))

const confirmed = defineModel('confirmed', { type: Boolean, default: false })

// the server says what may be presented : never the Leezr base (theme, members, settings…), only what the trade brings
const included = computed(() => (props.preview?.modules || []).filter(m => m.offer === 'included' && m.presentable))
const optional = computed(() => (props.preview?.modules || []).filter(m => m.offer === 'paid_optional'))
const WORK = { daily_rest_min_hours: 'h', weekly_hours_max: 'h', min_duration_minutes: 'min' }
</script>

<template>
  <h4 class="text-h4 mb-1">
    {{ t('register.intelligent.preparedTitle') }}
  </h4>
  <p class="text-body-1 mb-6">
    {{ t('register.intelligent.preparedIntro') }}
  </p>

  <VProgressLinear
    v-if="loading && !preview"
    indeterminate
    class="mb-4"
  />

  <template v-if="preview">
    <VCard
      v-if="proposed"
      variant="outlined"
      class="mb-4"
      data-test="register-convention-proposed"
    >
      <VCardText class="d-flex flex-wrap align-center gap-4">
        <VAvatar
          color="primary"
          variant="tonal"
          rounded
        >
          <VIcon icon="tabler-scale" />
        </VAvatar>
        <div class="flex-grow-1">
          <div class="text-h6">
            {{ proposed.name }}
          </div>
          <div class="text-body-2">
            {{ proposed.explanation }}
          </div>
        </div>
        <VCheckbox
          v-model="confirmed"
          :label="t('register.intelligent.confirmMine')"
          hide-details
          data-test="register-convention-confirm"
        />
      </VCardText>
    </VCard>
    <VAlert
      v-else-if="!preview.convention"
      type="info"
      variant="tonal"
      class="mb-4"
    >
      {{ t('register.intelligent.noConvention') }}
    </VAlert>

    <VRow class="card-grid card-grid-sm">
      <VCol
        v-if="included.length || optional.length"
        cols="12"
        md="6"
      >
        <VCard variant="outlined">
          <VCardItem>
            <VCardTitle class="text-wrap">
              {{ t('register.intelligent.modules') }}
            </VCardTitle>
          </VCardItem>
          <VCardText>
            <div class="d-flex flex-wrap gap-2">
              <VChip
                v-for="m in included"
                :key="m.key"
                size="small"
                color="success"
                variant="tonal"
                prepend-icon="tabler-check"
              >
                {{ moduleName(m.key, m.name) }}
              </VChip>
            </div>
            <p
              v-if="optional.length"
              class="text-body-2 mt-3 mb-0"
            >
              {{ t('register.intelligent.optionalModules', { list: optional.map(m => moduleName(m.key, m.name)).join(', ') }) }}
            </p>
          </VCardText>
        </VCard>
      </VCol>
      <VCol
        v-if="preview.functions.length"
        cols="12"
        md="6"
      >
        <VCard
          variant="outlined"
          data-test="register-prepared-functions"
        >
          <VCardItem>
            <VCardTitle class="text-wrap">
              {{ t('register.intelligent.functions', { n: preview.functions.length }) }}
            </VCardTitle>
          </VCardItem>
          <VCardText class="d-flex flex-wrap gap-2">
            <VChip
              v-for="f in preview.functions"
              :key="f.title"
              size="small"
              variant="tonal"
            >
              {{ f.title }}<span class="text-disabled ms-1">· {{ f.coefficient }}</span>
            </VChip>
          </VCardText>
        </VCard>
      </VCol>
      <VCol
        v-if="preview.leave_types.length"
        cols="12"
        md="6"
      >
        <VCard variant="outlined">
          <VCardItem>
            <VCardTitle class="text-wrap">
              {{ t('register.intelligent.leaveTypes', { n: preview.leave_types.length }) }}
            </VCardTitle>
          </VCardItem>
          <VCardText class="text-body-2">
            {{ preview.leave_types.map(l => l.label).join(' · ') }}
          </VCardText>
        </VCard>
      </VCol>
      <VCol
        cols="12"
        md="6"
      >
        <VCard variant="outlined">
          <VCardItem>
            <VCardTitle class="text-wrap">
              {{ t('register.intelligent.documentsAndContracts') }}
            </VCardTitle>
          </VCardItem>
          <VCardText class="text-body-2">
            <div>{{ t('register.intelligent.documents', { n: preview.documents.length }) }}</div>
            <div>{{ t('register.intelligent.fields', { n: preview.fields.length }) }}</div>
            <!-- ADR-950.1 (B) : contract templates are only usable with the Contracts option — never announced as ready otherwise -->
            <div v-if="preview.contracts.length">
              {{ t(selectedAddons.includes('workforce_contract') ? 'register.intelligent.contracts' : 'register.intelligent.contractsWithOption', { list: preview.contracts.join(', ') }) }}
            </div>
            <div
              v-for="(w, k) in preview.work"
              :key="k"
            >
              <!--
                ADR-959 : a value the convention restates for a precise population (road crew, category…) is NOT applied until
                the population is specified — never announced as the company's value 
              -->
              <span
                v-if="w.flagged"
                class="text-warning"
                data-test="register-work-to-decide"
              >{{ t('register.intelligent.toDecideLine', { label: t('register.intelligent.workLabel.' + k) }) }}</span>
              <template v-else>
                {{ t('register.intelligent.work.' + k, { v: w.value ?? '—', u: WORK[k] }) }} — {{ t('register.intelligent.from.' + w.from) }}
              </template><span
                v-if="!w.verified && !w.flagged"
                class="text-warning"
                data-test="register-work-unverified"
              > · {{ t('register.intelligent.unverified') }}</span>
            </div>
          </VCardText>
        </VCard>
      </VCol>
    </VRow>

    <VAlert
      v-if="missingOptions.length"
      type="info"
      variant="tonal"
      class="mt-4"
      data-test="register-needs-options"
    >
      {{ t('register.intelligent.needsOptions', { list: missingOptions.map(o => moduleName(o.key, o.name)).join(', ') }) }}
    </VAlert>

    <VAlert
      v-if="preview.to_verify"
      type="warning"
      variant="tonal"
      class="mt-4"
      data-test="register-to-verify"
    >
      {{ t('register.intelligent.toVerify', { n: preview.to_verify }) }}
    </VAlert>
  </template>
</template>
