<script setup>
// ADR-921 — Configuration automatique : ce que Leezr a découvert et préparé, ce qui est appliqué, ce qui se met à jour
// tout seul, ce que les sociétés ont personnalisé, et l'aperçu d'une nouvelle société. Les réglages détaillés restent
// accessibles à la demande (droits « métiers »).
import { useCatalogText } from '@/composables/useCatalogText'
import { formatDate } from '@/utils/datetime'
import JobdomainStartPreview from './_JobdomainStartPreview.vue'
import JobdomainReferenceConfig from './_JobdomainReferenceConfig.vue'

const props = defineProps({
  data: { type: Object, required: true },
  jobdomainId: { type: Number, required: true },
  markets: { type: Array, default: () => [] },
  plans: { type: Array, default: () => [] },
  canDetails: { type: Boolean, default: false },
  details: { type: Array, default: () => [] },
})

const { t } = useI18n()
const { moduleName } = useCatalogText()
const d = computed(() => props.data)
const STEP_TONE = { found: 'success', succeeded: 'success', prepared: 'success', kept: 'info', none: 'warning', skipped: 'secondary', unavailable: 'warning', failed: 'error' }
const STEP_ICON = { codes: 'tabler-barcode', conventions: 'tabler-scale', texts: 'tabler-file-text', modules: 'tabler-puzzle', presets: 'tabler-stack-2' }
const steps = computed(() => Object.entries(d.value.preparation?.steps || {}))

const stepLine = (k, s) => {
  if (k === 'codes') return (s.codes || []).join(', ') || t(`jobdomainAuto.reason.${s.reason || 'none'}`)
  if (k === 'conventions') return (s.found || []).map(c => `${c.name} (${c.idcc})`).join(', ') || t(`jobdomainAuto.reason.${s.reason || 'none'}`)
  if (k === 'texts') return s.status === 'succeeded' ? t('jobdomainAuto.textsDone', { c: s.conventions, a: s.articles, p: s.submitted }) : t(`jobdomainAuto.reason.${s.reason || 'none'}`)
  if (k === 'modules') return [...(s.start || []), ...(s.recommended || [])].map(m => moduleName(m, m)).join(', ')
  if (k === 'presets') return t('jobdomainAuto.presetsDone', { s: s.convention_snapshots, f: (s.trade_families || []).length, m: (s.missing_families || []).length })

  return ''
}

const conventions = computed(() => d.value.conventions.map(c => ({ value: c.id, title: c.name })))
</script>

<template>
  <div data-test="jd-automatic">
    <!-- ADR-922 : the configuration really provided to companies comes first -->
    <JobdomainReferenceConfig
      :jobdomain-id="jobdomainId"
      :conventions="conventions"
    />
    <VRow class="card-grid card-grid-md">
      <VCol
        cols="12"
        lg="6"
      >
        <VCard
          :title="t('jobdomainAuto.discovered')"
          :subtitle="t('jobdomainAuto.discoveredHint')"
          data-test="jd-auto-discovered"
        >
          <VList
            v-if="steps.length"
            density="compact"
          >
            <VListItem
              v-for="[k, s] in steps"
              :key="k"
              :prepend-icon="STEP_ICON[k]"
              lines="two"
            >
              <VListItemTitle>
                {{ t(`jobdomainAuto.step.${k}`) }}
                <VChip
                  size="x-small"
                  label
                  variant="tonal"
                  :color="STEP_TONE[s.status] || 'secondary'"
                  class="ms-2"
                >
                  {{ t(`jobdomainAuto.stepStatus.${s.status}`) }}
                </VChip>
              </VListItemTitle>
              <VListItemSubtitle class="text-wrap">
                {{ stepLine(k, s) }}
              </VListItemSubtitle>
            </VListItem>
          </VList>
          <VCardText
            v-else
            class="text-medium-emphasis"
          >
            {{ t('jobdomainAuto.notPrepared') }}
          </VCardText>
        </VCard>
      </VCol>
      <VCol
        cols="12"
        lg="6"
      >
        <VCard
          :title="t('jobdomainAuto.appliedTitle')"
          :subtitle="t('jobdomainAuto.appliedHint')"
          class="mb-6"
          data-test="jd-auto-applied"
        >
          <VCardText class="d-flex flex-column gap-3">
            <div>
              <div class="text-caption text-medium-emphasis">
                {{ t('jobdomainAuto.startModules') }}
              </div>
              <div class="d-flex flex-wrap gap-1 mt-1">
                <VChip
                  v-for="m in [...d.modules.start, ...d.modules.recommended]"
                  :key="m"
                  size="small"
                  label
                  :color="d.modules.start.includes(m) ? 'success' : 'info'"
                  variant="tonal"
                >
                  {{ moduleName(m, m) }}
                </VChip>
              </div>
            </div>
            <div>
              <div class="text-caption text-medium-emphasis">
                {{ t('jobdomainAuto.presetsApplied') }}
              </div>
              <div class="d-flex flex-wrap gap-1 mt-1">
                <VChip
                  v-for="p in d.presets"
                  :key="`${p.kind}-${p.family_key}-${p.conditional}`"
                  size="small"
                  label
                  variant="tonal"
                  :color="p.published ? (p.conditional ? 'primary' : 'success') : 'warning'"
                >
                  {{ t(`jobdomainExperience.family.${p.kind}`) }}<template v-if="p.conditional">
                    · {{ t('jobdomainAuto.variant') }}
                  </template>
                </VChip>
              </div>
            </div>
          </VCardText>
        </VCard>
        <VCard
          :title="t('jobdomainAuto.updatesTitle')"
          :subtitle="t('jobdomainAuto.updatesHint')"
          data-test="jd-auto-updates"
        >
          <VCardText>
            <VAlert
              v-if="d.automation && !d.automation.automatic"
              :type="d.automation.state === 'failing' ? 'error' : 'warning'"
              variant="tonal"
              density="compact"
              class="mb-4"
              data-test="jd-auto-updates-inactive"
            >
              {{ t(`jobdomainAuto.automation.${d.automation.state}`, { date: d.automation.last_success_at ? formatDate(d.automation.last_success_at.slice(0, 10)) : '—', h: d.automation.max_age_hours }) }}
            </VAlert>
            <div class="d-flex flex-wrap gap-6">
              <div
                v-for="k in ['applied', 'upcoming', 'awaiting_review', 'customised_proposals', 'incompatible']"
                :key="k"
              >
                <div
                  class="text-h5"
                  :class="k === 'incompatible' && d.updates[k] ? 'text-error' : ''"
                >
                  {{ d.updates[k] }}
                </div>
                <div class="text-caption">
                  {{ t(`jobdomainAuto.updates.${k}`) }}
                </div>
              </div>
            </div>
            <div class="text-body-2 mt-4">
              {{ t('jobdomainAuto.customising', { n: d.companies.customising, total: d.companies.total }) }}
            </div>
          </VCardText>
        </VCard>
      </VCol>
    </VRow>

    <JobdomainStartPreview
      class="mt-6"
      :jobdomain-id="jobdomainId"
      :markets="markets"
      :plans="plans"
      :conventions="conventions"
    />

    <VCard
      v-if="canDetails"
      class="mt-6"
      :title="t('jobdomainAuto.detailsTitle')"
      :subtitle="t('jobdomainAuto.detailsHint')"
      data-test="jd-auto-details"
    >
      <VCardText class="d-flex flex-wrap gap-2">
        <VChip
          v-for="s in details"
          :key="s.key"
          :prepend-icon="s.icon"
          :to="{ name: 'platform-jobdomains-id-tab', params: { id: jobdomainId, tab: s.key } }"
          label
          variant="tonal"
          :data-test="`jd-detail-${s.key}`"
        >
          {{ t(`jobdomainSimple.section.${s.key}`) }}
        </VChip>
      </VCardText>
    </VCard>
  </div>
</template>
