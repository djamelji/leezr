<script setup>
// ADR-930 (lot 7 of audit 923) — THE trade screen : activity (NAF) → convention → category / job → sub-sector / territory
// when they matter → everything Leezr will configure for a company, as the engines resolve it (rules : value, origin, date,
// legal state, effective control ; structure : modules, functions, leave types, documents, fields, contract templates).
// Only the choices that change the configuration are shown. A second convention can be compared. A legal reviewer opens
// the provision to verify from its row. Stock components only.
import ComplianceConfiguration from '@/components/workforce/ComplianceConfiguration.vue'
import { $platformApi } from '@/utils/platformApi'
import { useJobdomainActivities } from '@/composables/useJobdomainActivities'
import JobdomainActivities from './_JobdomainActivities.vue'
import ConventionLegal from './_ConventionLegal.vue'
import MarketRuleReviewDialog from './_MarketRuleReviewDialog.vue'

const props = defineProps({
  jobdomainId: { type: Number, required: true },
  canManage: { type: Boolean, default: false },
  canReview: { type: Boolean, default: false },
  canStructure: { type: Boolean, default: true },
  conventions: { type: Array, default: () => [] },
})
const { t } = useI18n()
const activities = useJobdomainActivities(computed(() => props.jobdomainId))
const pick = reactive({ convention: null, category: null, staff_group: null, driving_job: null, night_work: null, scope: null, territory: null, compare: null })
const ref1 = ref(null)
const ref2 = ref(null)
const structure = ref(null)
const loading = ref(false)
const review = ref(null)
const marketReview = ref(null)

// ADR-932 — the national configuration is shown at once ; the first activity of the trade is opened
onMounted(async () => {
  await activities.load()
  if (!activities.selected.value)
    activities.selected.value = (activities.data.value?.codes || []).find(c => c.in_trade)?.code || null
  load()
})

const current = computed(() => (activities.data.value?.codes || []).find(c => c.code === activities.selected.value))
// an observed dominant convention is preselected ; otherwise the user picks among the candidates (never guessed)
watch(current, c => { if (c?.dominant && !c.candidates.some(x => x.id === pick.convention)) pick.convention = c.dominant.id })
const provenance = c => [c.share !== null && c.share !== undefined ? t('jdConfig.prov.observed', { p: Math.round(c.share * 100) }) : null,
  c.official ? t('jdConfig.prov.official', { a: c.official.article || '—' }) : null, c.catalogue ? t('jdConfig.prov.catalogue') : null].filter(Boolean).join(' · ')
const conventionItems = computed(() => {
  const seen = new Map([[null, { value: null, title: t('jdConfig.national') }]])
  for (const c of current.value?.candidates || []) seen.set(c.id, { value: c.id, title: `IDCC ${c.idcc} — ${c.name}`, subtitle: provenance(c) })
  for (const c of activities.data.value?.main_conventions || []) if (!seen.has(c.id)) seen.set(c.id, { value: c.id, title: `IDCC ${c.idcc} — ${c.name}`, subtitle: t('jdConfig.prov.trade') })
  for (const c of [...props.conventions, ...(activities.data.value?.catalogue || [])]) if (!seen.has(c.id)) seen.set(c.id, { value: c.id, title: `IDCC ${c.idcc} — ${c.name}` })

  return [...seen.values()]
})

const params = id => Object.fromEntries(Object.entries({ market_key: 'FR', convention_id: id, category: pick.category, scope: pick.scope, staff_group: pick.staff_group,
  driving_job: pick.staff_group === 'roulant' ? pick.driving_job : null, night_work: pick.night_work, territory: pick.territory }).filter(([, v]) => v !== null && v !== undefined && v !== ''))
const load = async () => {
  loading.value = true
  try {
    ;[ref1.value, ref2.value, structure.value] = await Promise.all([
      $platformApi(`/jobdomains/${props.jobdomainId}/reference-configuration`, { query: params(pick.convention) }),
      pick.compare ? $platformApi(`/jobdomains/${props.jobdomainId}/reference-configuration`, { query: params(pick.compare) }) : null,
      props.canStructure ? $platformApi(`/jobdomains/${props.jobdomainId}/start-preview`, { query: { market_key: 'FR', convention_collective_id: pick.convention || undefined, convention_scope: pick.scope || undefined } }).catch(() => null) : null,
    ])
  }
  finally { loading.value = false }
}
watch(() => pick.convention, () => { pick.category = null; pick.scope = null; pick.territory = null })
watch(pick, load, { deep: true })

const dims = computed(() => ref1.value?.dimensions || {})
const categories = computed(() => (ref1.value?.context?.categories || []).map(c => ({ value: c.key, title: c.label })))
const scopes = computed(() => (ref1.value?.context?.scopes || []).map(s => ({ value: s.slug, title: s.label })))
const opt = (key, values) => values.map(v => ({ value: v, title: t(`popc.values.${v}`, v) }))
const summary = computed(() => ref1.value?.summary)
// conventional leave days by population : « 4 j » or « ouvriers 1–2 j » (by seniority)
const leaveDays = d => {
  if (typeof d !== 'object')
    return `${d} j`
  const parts = Object.entries(d).map(([pop, tiers]) => {
    const n = [...new Set((tiers || []).map(x => x.days))]

    return `${pop === 'all' ? '' : `${pop} `}${n.join('–')} j`
  })

  return parts.join(' · ')
}

const openReview = r => {
  if (r.kind === 'convention')
    review.value = { conventionId: r.convention_id, ruleKey: r.rule_key }
  else marketReview.value = r // ADR-934 : a dialog on the row, never the technical Market page
}
</script>

<template>
  <!-- MF-4 : beside the studio rail, the activities sit above the configuration until the screen is wide (xl) -->
  <VRow data-test="jd-configurator">
    <VCol
      cols="12"
      xl="4"
    >
      <VCard>
        <VCardText>
          <JobdomainActivities
            :data="activities.data.value"
            :selected="activities.selected.value"
            :convention="pick.convention"
            :can-manage="canManage"
            :busy="activities.busy.value"
            :jobdomain-id="jobdomainId"
            @changed="activities.load"
            @select="c => activities.selected.value = c"
            @convention="id => pick.convention = id"
            @add="activities.add"
            @remove="activities.remove"
            @refresh="activities.refresh"
          />
        </VCardText>
      </VCard>
    </VCol>

    <VCol
      cols="12"
      xl="8"
    >
      <VCard class="mb-4">
        <VCardText>
          <div class="text-overline mb-2">
            {{ t('jdConfig.whom') }}
          </div>
          <VRow dense>
            <VCol
              cols="12"
              sm="6"
            >
              <AppAutocomplete
                v-model="pick.convention"
                :items="conventionItems"
                :label="t('jdConfig.convention')"
                data-test="jd-config-convention"
              >
                <template #item="{ props: ip, item }">
                  <VListItem
                    v-bind="ip"
                    :subtitle="item.raw.subtitle"
                  />
                </template>
              </AppAutocomplete>
            </VCol>
            <VCol
              v-if="categories.length"
              cols="12"
              sm="6"
            >
              <AppSelect
                v-model="pick.category"
                :items="[{ value: null, title: t('jdConfig.allCategories') }, ...categories]"
                :label="t('jdConfig.category')"
                data-test="jd-config-category"
              />
            </VCol>
            <VCol
              v-if="dims.staff_groups?.length"
              cols="12"
              sm="6"
            >
              <AppSelect
                v-model="pick.staff_group"
                :items="[{ value: null, title: t('jdConfig.unknown') }, ...opt('staff_group', ['roulant', 'sedentaire'])]"
                :label="t('popc.keys.staff_group')"
                data-test="jd-config-staff"
              />
            </VCol>
            <VCol
              v-if="pick.staff_group === 'roulant' && dims.driving_jobs?.length"
              cols="12"
              sm="6"
            >
              <AppSelect
                v-model="pick.driving_job"
                :items="[{ value: null, title: t('jdConfig.unknown') }, ...opt('driving_job', dims.driving_jobs)]"
                :label="t('popc.keys.driving_job')"
                data-test="jd-config-driving"
              />
            </VCol>
            <VCol
              v-if="scopes.length"
              cols="12"
              sm="6"
            >
              <AppSelect
                v-model="pick.scope"
                :items="[{ value: null, title: t('jdConfig.noScope') }, ...scopes]"
                :label="t('popc.keys.sub_sector')"
                data-test="jd-config-scope"
              />
            </VCol>
            <VCol
              v-if="dims.territories?.length"
              cols="12"
              sm="6"
            >
              <AppSelect
                v-model="pick.territory"
                :items="[{ value: null, title: t('jdConfig.mainland') }, ...dims.territories.map(x => ({ value: x.toUpperCase(), title: t(`jdConfig.territories.${x.toUpperCase()}`, x.toUpperCase()) }))]"
                :label="t('popc.keys.territory')"
                data-test="jd-config-territory"
              />
            </VCol>
            <VCol
              v-if="dims.night_work?.length"
              cols="12"
              sm="6"
            >
              <AppSelect
                v-model="pick.night_work"
                :items="[{ value: null, title: t('jdConfig.unknown') }, ...opt('night_work', ['contractual', 'none'])]"
                :label="t('popc.keys.night_work')"
                data-test="jd-config-night"
              />
            </VCol>
            <VCol
              cols="12"
              sm="6"
            >
              <AppSelect
                v-model="pick.compare"
                clearable
                :items="conventionItems.filter(c => c.value !== pick.convention && c.value !== null)"
                :label="t('jdConfig.compare')"
                data-test="jd-config-compare"
              />
            </VCol>
          </VRow>
        </VCardText>
      </VCard>

      <VAlert
        v-if="!pick.convention"
        type="info"
        variant="tonal"
        class="mb-4"
        data-test="jd-config-national"
      >
        {{ current && !current.candidates.length ? t('jdConfig.noCandidate', { code: current.code }) : t('jdConfig.nationalHint') }}
      </VAlert>
      <VProgressLinear
        v-if="loading && !ref1"
        indeterminate
      />
      <template v-else-if="ref1">
        <VRow>
          <VCol
            cols="12"
            :lg="ref2 ? 6 : 12"
          >
            <div
              v-if="ref2"
              class="text-subtitle-2 mb-2"
            >
              {{ ref1.context?.convention?.idcc ? `IDCC ${ref1.context.convention.idcc}` : t('jdConfig.national') }}
            </div>
            <ComplianceConfiguration
              :open-groups="[]"
              :data="ref1"
              :can-review="canReview"
              @review="openReview"
            />
          </VCol>
          <VCol
            v-if="ref2"
            cols="12"
            lg="6"
            data-test="jd-config-compared"
          >
            <div class="text-subtitle-2 mb-2">
              IDCC {{ ref2.context?.convention?.idcc }}
            </div>
            <ComplianceConfiguration
              :open-groups="[]"
              :data="ref2"
              :can-review="canReview"
              @review="openReview"
            />
          </VCol>
        </VRow>

        <VCard
          v-if="structure"
          class="mt-4"
          :title="t('jdConfig.structure')"
          :subtitle="t('jdConfig.structureHint')"
          data-test="jd-config-structure"
        >
          <VCardText>
            <div
              v-for="k in ['modules', 'functions', 'leave_types', 'documents', 'fields', 'contracts']"
              :key="k"
              class="mb-3"
            >
              <div class="text-body-2 font-weight-medium mb-1">
                {{ t(`jdConfig.struct.${k}`, { n: (structure[k] || []).length }) }}
              </div>
              <div class="d-flex flex-wrap gap-1">
                <VChip
                  v-for="(x, i) in (structure[k] || []).slice(0, 24)"
                  :key="i"
                  size="small"
                  variant="tonal"
                >
                  {{ typeof x === 'string' ? x : (x.name || x.title || x.label) }}{{ x.coefficient ? ` · ${x.coefficient}` : '' }}{{ x.days ? ` · ${leaveDays(x.days)}` : '' }}
                </VChip>
                <span
                  v-if="!(structure[k] || []).length"
                  class="text-caption text-medium-emphasis"
                >{{ t('jdConfig.none') }}</span>
              </div>
            </div>
          </VCardText>
        </VCard>
      </template>
    </VCol>

    <MarketRuleReviewDialog
      :model-value="!!marketReview"
      :market-key="marketReview?.market_key || 'FR'"
      :rule-key="marketReview?.rule_key"
      :reference="marketReview?.reference"
      :label="marketReview?.label"
      :can-review="canReview"
      @update:model-value="v => { if (!v) marketReview = null }"
      @reviewed="load"
    />
    <VNavigationDrawer
      :model-value="!!review"
      temporary
      location="end"
      width="720"
      data-test="jd-review-drawer"
      @update:model-value="v => { if (!v) review = null }"
    >
      <div class="pa-4">
        <div class="d-flex align-center mb-3">
          <span class="text-h6">{{ t('jdConfig.review') }}</span>
          <VSpacer />
          <IconBtn
            :aria-label="t('common.close')"
            @click="review = null"
          >
            <VIcon icon="tabler-x" />
          </IconBtn>
        </div>
        <ConventionLegal
          v-if="review"
          :ids="[review.conventionId]"
          :focus="review"
        />
      </div>
    </VNavigationDrawer>
  </VRow>
</template>
