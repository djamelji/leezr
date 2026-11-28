<script setup>
// ADR-919 — Platform › Conventions collectives : the SHARED legal referential (one source of truth) — each convention,
// where its correspondence comes from, its official texts, its categories and its provisions with their legal review.
// Country rules are prepared and reviewed in Markets › Règles ; JobDomains only LINK conventions (JobDomain › Conventions).
import AppPageHeader from '@/components/app/AppPageHeader.vue'
import AppStatusChip from '@/components/app/AppStatusChip.vue'
import { $platformApi } from '@/utils/platformApi'
import { useAppToast } from '@/composables/useAppToast'
import { usePlatformAuthStore } from '@/core/stores/platformAuth'
import MarketWorkforceDefaults from '../../markets/_MarketWorkforceDefaults.vue'

definePage({
  meta: {
    layout: 'platform',
    platform: true,
    module: 'platform.markets',
    anyPermission: ['view_workforce_referentials', 'view_markets', 'manage_markets', 'publish_market_rules'],
  },
})

const { t } = useI18n()
const { toast } = useAppToast()
const data = ref(null)
const failed = ref(false)

// ADR-919 — ONE subject : the shared legal referential of collective agreements (country rules live in Markets ›
// Règles, product lists in the code, readiness on each Market) — no tab, no copy
const tab = ref('conventions')

// Country rules have ONE home (Markets › Règles). An operator holding only the referentials right (no Market read) keeps
// his former read-only view here — nobody else sees a copy.
const auth = usePlatformAuthStore()
const canOpenMarkets = computed(() => ['view_markets', 'manage_markets', 'publish_market_rules'].some(p => auth.hasPermission(p)))
const country = ref(null)

onMounted(async () => {
  data.value = true
  if (!canOpenMarkets.value) country.value = await $platformApi('/workforce/referentials').catch(() => null)
})

// a value may nest lists / objects (wage tables, classifications) : summarised, never « [object Object] »
const fmtPart = x => (x === null || x === undefined ? '—' : typeof x === 'object' ? (Array.isArray(x) ? `${x.length} ${t('workforceRef.items')}` : JSON.stringify(x).slice(0, 60)) : x)
const fmtValue = v => (v ? Object.entries(v).map(([k, x]) => `${k}: ${fmtPart(x)}`).join(' · ') : '—')

// ADR-919 : a convention's provisions are folded (a convention can hold hundreds) ; to review first
const open = ref({})
const sortedRules = c => [...(c.rules || [])].sort((a, b) => (a.review_status === 'validated') - (b.review_status === 'validated'))

// ADR-918 (O7) — supervision of the shared legal referential : evidence, legal coverage, texts, runs, waiting decisions
const supervision = ref(null)
const importing = ref(null)

onMounted(async () => { supervision.value = await $platformApi('/rule-governance/automation').catch(() => ({ conventions: [], runs: [] })) })

const sup = id => (supervision.value?.conventions || []).find(c => c.id === id)
const coverageLine = c => Object.entries(c.coverage || {}).map(([k, v]) => `${t('conventionSupervision.family.' + k)} ${v.validated}/${v.total}`).join(' · ')

const importTexts = async c => {
  importing.value = c.id
  try {
    const r = await $platformApi(`/rule-governance/conventions/${c.id}/import-texts`, { method: 'POST' })

    toast(t('conventionSupervision.imported', { a: r.import?.articles ?? 0, p: r.extraction?.submitted ?? 0 }), 'success')
    supervision.value = await $platformApi('/rule-governance/automation')
  } catch (e) { toast(e?.data?.message || t('common.error'), 'error') } finally { importing.value = null }
}

// C1 (ADR-907) — convention rules : applied only once validated by a designated legal reviewer
const conventions = ref(null)

// ADR-919 — a shared referential is read by search and filter, details on demand (never one gigantic list)
const q = ref('')
const show = ref('all')

const shownConventions = computed(() => {
  const term = q.value.trim().toLowerCase()

  return (conventions.value?.conventions || [])
    .filter(c => !term || `${c.idcc} ${c.name}`.toLowerCase().includes(term))
    .filter(c => show.value === 'all'
      || (show.value === 'used' && c.companies > 0)
      || (show.value === 'review' && (c.rules || []).some(r => r.review_status !== 'validated')))
    .sort((a, b) => b.companies - a.companies)
})

// C2.1 — normalized categories published by the Platform (data with source)
const catFor = ref(null)
const catForm = ref({})
const catError = ref('')
async function saveCategory() {
  try {
    await $platformApi('/rule-governance/categories', { method: 'POST', body: catForm.value })
    catFor.value = null
    conventions.value = await $platformApi('/rule-governance/conventions')
  }
  catch (e) { catError.value = Object.values(e?.data?.errors || {})[0]?.[0] || e?.data?.message || t('common.error') }
}
watch(tab, async v => {
  if (v === 'conventions' && !conventions.value) {
    try { conventions.value = await $platformApi('/rule-governance/conventions') }
    catch { conventions.value = { conventions: [], legal_reviewers: 0, can_legal_review: false } }
  }
}, { immediate: true })

const reviewTone = s => ({ validated: 'success', to_review: 'warning' })[s] || 'secondary'
const reviewFor = ref(null)
const reviewForm = ref({ decision: 'validated', note: '' })
async function submitReview() {
  try {
    await $platformApi(`/rule-governance/conventions/${reviewFor.value.cc}/rules/${reviewFor.value.rule.id}/legal-review`, { method: 'POST', body: reviewForm.value })
    reviewFor.value = null
    conventions.value = await $platformApi('/rule-governance/conventions')
  }
  catch { /* surfaced by $platformApi */ }
}
</script>

<template>
  <div data-test="workforce-referentials">
    <AppPageHeader
      :eyebrow="t('workforceRef.eyebrow')"
      :title="t('workforceRef.title')"
      :description="t('workforceRef.subtitle')"
    />

    <VAlert
      v-if="failed"
      type="error"
      variant="tonal"
    >
      {{ t('workforceRef.failed') }}
    </VAlert>
    <VSkeletonLoader
      v-else-if="!data"
      type="card"
    />
    <template v-else>
      <!-- C1 — convention rules and their legal review status -->
      <VCard
        v-if="country"
        class="mb-6"
        :title="t('workforceRef.countryRules')"
        :subtitle="t('workforceRef.countryRulesHint')"
        data-test="ref-country-rules"
      >
        <VTable density="compact">
          <tbody>
            <tr
              v-for="r in country.rules"
              :key="`${r.market_key}-${r.domain}-${r.rule_key}`"
            >
              <td>{{ r.market_key }}</td>
              <td><code>{{ r.rule_key }}</code></td>
              <td>{{ fmtValue(r.value) }}</td>
              <td>{{ r.review_status === 'validated' ? t('ruleReview.validated') : t('ruleReview.to_review') }}</td>
            </tr>
          </tbody>
        </VTable>
        <VCardText>
          <MarketWorkforceDefaults
            v-for="m in country.markets.filter(x => x.is_active)"
            :key="m.key"
            :market-key="m.key"
          />
        </VCardText>
      </VCard>
      <VCard
        v-if="tab === 'conventions'"
        :title="t('workforceRefC1.title')"
        :subtitle="t('workforceRefC1.hint')"
        data-test="ref-conventions"
      >
        <VCardText v-if="conventions && !conventions.legal_reviewers">
          <VAlert
            type="warning"
            variant="tonal"
            density="compact"
          >
            {{ t('marketRules.noReviewer') }}
          </VAlert>
        </VCardText>
        <VSkeletonLoader
          v-if="!conventions"
          type="list-item-two-line"
        />
        <VCardText
          v-else-if="!conventions.conventions.length"
          class="text-medium-emphasis"
        >
          {{ t('workforceRefC1.empty') }}
        </VCardText>
        <VCardText
          v-if="conventions && conventions.conventions.length"
          class="d-flex flex-wrap gap-4"
        >
          <AppTextField
            v-model="q"
            :placeholder="t('workforceRef.search')"
            prepend-inner-icon="tabler-search"
            clearable
            style="max-inline-size: 320px;"
            data-test="ref-cc-search"
          />
          <AppSelect
            v-model="show"
            :items="['all', 'used', 'review'].map(v => ({ value: v, title: t(`workforceRef.show.${v}`) }))"
            style="max-inline-size: 260px;"
            data-test="ref-cc-filter"
          />
        </VCardText>
        <VList
          v-if="conventions && conventions.conventions.length"
          density="compact"
        >
          <template
            v-for="c in shownConventions"
            :key="c.id"
          >
            <VListSubheader>{{ c.idcc }} · {{ c.name }} · {{ c.market_key }} · {{ t('workforceRefC1.companies', { n: c.companies }) }}</VListSubheader>
            <!-- ADR-918/919 : where its correspondence comes from, its official texts, the decisions waiting in companies -->
            <div
              v-if="sup(c.id)"
              class="px-4 pb-2 d-flex align-center flex-wrap gap-2 text-caption"
              :data-test="`ref-cc-supervision-${c.id}`"
            >
              <span>{{ sup(c.id).evidence ? t('conventionSupervision.basis.' + sup(c.id).evidence.basis, { codes: (sup(c.id).evidence.codes || []).length, date: sup(c.id).evidence.as_of || '' }) : t('conventionSupervision.noEvidence') }}</span>
              <span>· {{ sup(c.id).articles ? t('conventionSupervision.articles', { r: sup(c.id).articles_read, n: sup(c.id).articles }) : t('conventionSupervision.noTexts') }}</span>
              <span v-if="sup(c.id).waiting_company_decisions">· {{ t('conventionSupervision.waiting', { n: sup(c.id).waiting_company_decisions }) }}</span>
              <VBtn
                v-platform-can="'manage_markets'"
                size="x-small"
                variant="text"
                prepend-icon="tabler-download"
                :disabled="!supervision?.texts_available || !sup(c.id).source_url"
                :loading="importing === c.id"
                @click="importTexts(c)"
              >
                {{ t('conventionSupervision.import') }}
              </VBtn>
            </div>
            <!-- C2.1 — normalized categories of this convention (data with source) -->
            <div
              class="px-4 pb-2 d-flex align-center flex-wrap gap-2"
              :data-test="`ref-cc-categories-${c.id}`"
            >
              <span class="text-caption text-medium-emphasis">{{ t('c21.platform.categories') }} :</span>
              <AppStatusChip
                v-for="k in c.categories"
                :key="k.id"
                :tone="k.archived_at ? 'secondary' : 'info'"
                :label="`${k.label} (${k.key})`"
                size="x-small"
              />
              <span
                v-if="!c.categories?.length"
                class="text-caption text-medium-emphasis"
              >{{ t('c21.platform.noCategory') }}</span>
              <VBtn
                size="x-small"
                variant="text"
                prepend-icon="tabler-plus"
                :data-test="`ref-cc-category-add-${c.id}`"
                @click="catError = ''; catFor = c; catForm = { market_key: c.market_key, convention_collective_id: c.id, key: '', label: '', source: '', reference: '' }"
              >
                {{ t('c21.platform.addCategory') }}
              </VBtn>
            </div>
            <div class="px-4 pb-2">
              <VBtn
                v-if="(c.rules || []).length"
                size="x-small"
                variant="tonal"
                :prepend-icon="open[c.id] ? 'tabler-chevron-up' : 'tabler-chevron-down'"
                :data-test="`ref-cc-toggle-${c.id}`"
                @click="open[c.id] = !open[c.id]"
              >
                {{ t(open[c.id] ? 'workforceRef.hideRules' : 'workforceRef.showRules', { n: c.rules.length, v: c.rules.filter(r => r.review_status === 'validated').length }) }}
              </VBtn>
            </div>
            <VListItem
              v-for="r in (open[c.id] ? sortedRules(c) : [])"
              :key="r.id"
              lines="two"
              :data-test="`ref-cc-rule-${r.id}`"
            >
              <VListItemTitle class="text-wrap">
                <code>{{ r.rule_key }}</code> · {{ fmtValue(r.value) }}
                <span class="text-caption text-medium-emphasis">· {{ r.population_key ? r.population_key : t('c21.everyone') }}<template v-if="r.annex"> · {{ r.annex }}</template></span>
              </VListItemTitle>
              <VListItemSubtitle class="text-wrap">
                {{ r.domain }}<template v-if="r.reference">
                  · {{ r.reference }}
                </template><template v-if="r.legal_reviewed_by_name">
                  · {{ t('marketRules.reviewedBy', { who: r.legal_reviewed_by_name, date: (r.legal_reviewed_at || '').slice(0, 10) }) }}
                </template>
                <div
                  v-if="r.extraction"
                  class="text-caption mt-1"
                  :data-test="`ref-cc-excerpt-${r.id}`"
                >
                  <!-- ADR-916/918 : the reviewer reads the exact official excerpt -->
                  « {{ (r.extraction.excerpt || '').slice(0, 400) }}{{ (r.extraction.excerpt || '').length > 400 ? '…' : '' }} »
                  · {{ t('conventionSupervision.confidence', { c: Math.round((r.extraction.confidence || 0) * 100) }) }}<template v-if="r.extraction.note">
                    · {{ r.extraction.note }}
                  </template>
                </div>
              </VListItemSubtitle>
              <template #append>
                <div class="d-flex align-center gap-1">
                  <AppStatusChip
                    :tone="reviewTone(r.review_status)"
                    :label="t(`ruleReview.${r.review_status}`)"
                  />
                  <AppStatusChip
                    :tone="r.applied ? 'success' : 'secondary'"
                    :label="r.applied ? t('workforceRefC1.applied') : t('workforceRefC1.notApplied')"
                  />
                  <VBtn
                    v-if="conventions.can_legal_review && r.review_status !== 'validated'"
                    size="x-small"
                    variant="tonal"
                    color="success"
                    @click="reviewFor = { cc: c.id, rule: r }; reviewForm = { decision: 'validated', note: '' }"
                  >
                    {{ t('marketRules.legalReview') }}
                  </VBtn>
                </div>
              </template>
            </VListItem>
          </template>
        </VList>
        <VCardText
          v-if="(supervision?.runs || []).length"
          class="text-caption"
          data-test="ref-conventions-runs"
        >
          <div class="text-subtitle-2 mb-1">
            {{ t('conventionSupervision.runs') }}
          </div>
          <div
            v-for="r in supervision.runs.slice(0, 5)"
            :key="r.id"
          >
            #{{ r.id }} · {{ r.source }} · {{ r.status }} · {{ (r.started_at || '').slice(0, 16).replace('T', ' ') }}<span v-if="r.error"> · {{ r.error }}</span>
          </div>
        </VCardText>
      </VCard>
      <!-- C2.1 — publish a normalized category -->
      <VDialog
        :model-value="!!catFor"
        max-width="520"
        @update:model-value="v => !v && (catFor = null)"
      >
        <VCard :title="t('c21.platform.addCategoryTitle', { cc: catFor?.name || '' })">
          <VCardText class="d-flex flex-column gap-3">
            <AppTextField
              v-model="catForm.label"
              :label="t('c21.platform.label')"
              data-test="ref-cat-label"
            />
            <AppTextField
              v-model="catForm.key"
              :label="t('c21.platform.key')"
              :hint="t('c21.platform.keyHint')"
              persistent-hint
              data-test="ref-cat-key"
            />
            <AppTextField
              v-model="catForm.source"
              :label="t('c21.platform.source')"
              data-test="ref-cat-source"
            />
            <AppTextField
              v-model="catForm.reference"
              :label="t('c21.platform.reference')"
            />
            <VAlert
              v-if="catError"
              type="error"
              variant="tonal"
              density="compact"
            >
              {{ catError }}
            </VAlert>
          </VCardText>
          <VCardActions>
            <VSpacer />
            <VBtn
              variant="text"
              @click="catFor = null"
            >
              {{ t('common.cancel') }}
            </VBtn>
            <VBtn
              color="primary"
              :disabled="!catForm.label || !catForm.key || (catForm.source || '').length < 3"
              data-test="ref-cat-submit"
              @click="saveCategory"
            >
              {{ t('common.save') }}
            </VBtn>
          </VCardActions>
        </VCard>
      </VDialog>
      <VDialog
        :model-value="!!reviewFor"
        max-width="520"
        @update:model-value="v => !v && (reviewFor = null)"
      >
        <VCard :title="t('marketRules.legalReviewTitle')">
          <VCardText class="d-flex flex-column gap-3">
            <VRadioGroup
              v-model="reviewForm.decision"
              inline
            >
              <VRadio
                value="validated"
                :label="t('marketRules.decision.validated')"
              />
              <VRadio
                value="changes_requested"
                :label="t('marketRules.decision.changes_requested')"
              />
            </VRadioGroup>
            <AppTextarea
              v-model="reviewForm.note"
              rows="3"
              :label="t('marketRules.reviewNote')"
              :hint="t('marketRules.reviewNoteHint')"
              persistent-hint
            />
          </VCardText>
          <VCardActions>
            <VSpacer />
            <VBtn
              variant="text"
              @click="reviewFor = null"
            >
              {{ t('common.cancel') }}
            </VBtn>
            <VBtn
              color="primary"
              :disabled="reviewForm.note.trim().length < 10"
              @click="submitReview"
            >
              {{ t('marketRules.legalReview') }}
            </VBtn>
          </VCardActions>
        </VCard>
      </VDialog>
    </template>
  </div>
</template>
