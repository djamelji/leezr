<script setup>
// ADR-919 (JobDomain finishing) — the SHARED legal referential of collective agreements, read in the work context :
// JobDomain › Conventions shows the conventions relevant to that trade (discovered for it, or chosen by its companies).
// Same data, same endpoints, same rights as before : texts import (manage_markets), categories (manage_markets |
// publish_market_rules), legal review (designated reviewer, review_market_rules_legal). Nothing is copied.
import AppStatusChip from '@/components/app/AppStatusChip.vue'
import RuleAnomalies from '../markets/_RuleAnomalies.vue'
import RuleAutoEvidence from '../markets/_RuleAutoEvidence.vue'
import RuleConsumers from '../markets/_RuleConsumers.vue'
import { $platformApi } from '@/utils/platformApi'
import { useAppToast } from '@/composables/useAppToast'
import { usePlatformAuthStore } from '@/core/stores/platformAuth'

// ADR-930 : `focus` opens one convention on one provision (the reviewer comes from the configurator's row)
const props = defineProps({ ids: { type: Array, default: null }, focus: { type: Object, default: null } })
const { t, te } = useI18n()
const { toast } = useAppToast()
const auth = usePlatformAuthStore()
const canEditReferential = computed(() => ['manage_markets', 'publish_market_rules'].some(p => auth.hasPermission(p)))

// a value may nest lists / objects (wage tables, classifications) : summarised, never « [object Object] »
const fmtPart = x => (x === null || x === undefined ? '—' : typeof x === 'object' ? (Array.isArray(x) ? `${x.length} ${t('workforceRef.items')}` : JSON.stringify(x).slice(0, 60)) : x)
const fmtValue = v => (v ? Object.entries(v).map(([k, x]) => `${k}: ${fmtPart(x)}`).join(' · ') : '—')

// ADR-919 : a convention's provisions are folded (a convention can hold hundreds) ; to review first
const open = ref({})
const ruleQ = ref({})
watch(() => props.focus, f => { if (f?.conventionId) { open.value[f.conventionId] = true; ruleQ.value[f.conventionId] = f.ruleKey || '' } }, { immediate: true })
const limit = ref({})

const sortedRules = c => [...(c.rules || [])]
  .filter(r => !ruleQ.value[c.id] || `${r.rule_key} ${r.reference || ''}`.toLowerCase().includes(ruleQ.value[c.id].toLowerCase()))
  .filter(r => show.value !== 'anomalies' || r.anomalies?.length)
  // to review first ; ADR-958 : among them, those carrying an anomaly first
  .sort((a, b) => ((a.review_status === 'validated') - (b.review_status === 'validated')) || ((a.priority ?? 9) - (b.priority ?? 9))
    || ((b.anomalies?.length ? 1 : 0) - (a.anomalies?.length ? 1 : 0)))

const shownRules = c => sortedRules(c).slice(0, limit.value[c.id] || 25)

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
    .filter(c => !props.ids || props.ids.includes(c.id) || c.id === props.focus?.conventionId) // ADR-949 : the agreement opened from the search
    .filter(c => !term || `${c.idcc} ${c.name}`.toLowerCase().includes(term))
    .filter(c => show.value === 'all'
      || (show.value === 'used' && c.companies > 0)
      || (show.value === 'review' && (c.rules || []).some(r => r.review_status !== 'validated'))
      || (show.value === 'anomalies' && (c.rules || []).some(r => r.anomalies?.length)))
    .sort((a, b) => b.companies - a.companies)
})

const outsideFocus = computed(() => !!(props.focus?.conventionId && props.ids && !props.ids.includes(props.focus.conventionId)))
// ADR-949 — opened from the global search (?convention=) : the list is narrowed to that agreement, already unfolded
watch([() => props.focus?.conventionId, () => conventions.value], ([cid, list]) => {
  const c = cid && (list?.conventions || []).find(x => x.id === cid)
  if (c && !q.value) q.value = String(c.idcc)
}, { immediate: true })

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
onMounted(async () => {
  try { conventions.value = await $platformApi('/rule-governance/conventions') }
  catch { conventions.value = { conventions: [], legal_reviewers: 0, can_legal_review: false } }
})

const ruleLabel = r => {
  const k = { overtime_premium: 'overtime_scale' }[r.rule_key] || r.rule_key
  for (const key of [`complianceConfig.param.${k}`, `hrSettings.rules.${k}`, `workingTime.f.${k}`])
    if (te(key))
      return t(key)

  return r.rule_key
}
const reviewTone = s => ({ validated: 'success', to_review: 'warning' })[s] || 'secondary'
const reviewFor = ref(null)
const reviewForm = ref({ decision: 'validated', note: '', source_checked: false })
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
  <VCard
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
    <!-- ADR-949 — an agreement opened from the search outside this trade's conventions : readable, never suggested as applicable -->
    <VCardText v-if="outsideFocus">
      <VAlert
        type="info"
        variant="tonal"
        density="compact"
        data-test="ref-cc-outside-trade"
      >
        {{ t('regulatoryNav.outsideTrade') }}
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
        :items="['all', 'used', 'review', 'anomalies'].map(v => ({ value: v, title: t(`workforceRef.show.${v}`) }))"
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
            v-if="canEditReferential"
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
        <div
          v-if="open[c.id]"
          class="px-4 pb-2"
        >
          <AppTextField
            v-model="ruleQ[c.id]"
            density="compact"
            :placeholder="t('workforceRef.searchRule')"
            prepend-inner-icon="tabler-search"
            clearable
            style="max-inline-size: 320px;"
            :data-test="`ref-cc-rule-search-${c.id}`"
          />
        </div>
        <VListItem
          v-for="r in (open[c.id] ? shownRules(c) : [])"
          :key="r.id"
          lines="two"
          :data-test="`ref-cc-rule-${r.id}`"
        >
          <VListItemTitle class="text-wrap">
            <span class="font-weight-medium">{{ ruleLabel(r) }}</span> <code class="text-caption">{{ r.rule_key }}</code> · {{ fmtValue(r.value) }}
            <span class="text-caption text-medium-emphasis">· {{ r.population_key ? r.population_key : t('c21.everyone') }}<template v-if="r.annex"> · {{ r.annex }}</template></span>
            <div>
              <RuleConsumers
                :consumers="r.consumers"
                :priority="r.priority"
              />
            </div>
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
              <!-- ADR-916/918 : the reviewer reads the exact official excerpt ; ADR-933 : with its article, dates and link -->
              <div
                v-if="r.extraction.article"
                :data-test="`ref-cc-article-${r.id}`"
              >
                {{ t('legalReview.article', { n: r.extraction.article.num || '—', text: r.extraction.article.text, from: r.extraction.article.from || '—' }) }}<template v-if="r.extraction.article.until">
                  · {{ t('legalReview.until', { d: r.extraction.article.until }) }}
                </template>
                <a
                  v-if="r.extraction.article.url"
                  :href="r.extraction.article.url"
                  target="_blank"
                  rel="noopener"
                >Légifrance</a>
              </div>
              « {{ (r.extraction.excerpt || '').slice(0, 400) }}{{ (r.extraction.excerpt || '').length > 400 ? '…' : '' }} »
              · {{ t('conventionSupervision.confidence', { c: Math.round((r.extraction.confidence || 0) * 100) }) }}<template v-if="r.extraction.note">
                · {{ r.extraction.note }}
              </template>
            </div>
            <div
              v-if="r.history?.length"
              class="text-caption mt-1"
              :data-test="`ref-cc-history-${r.id}`"
            >
              <div
                v-for="(h, i) in r.history"
                :key="i"
              >
                {{ t('legalReview.trail', { at: (h.at || '').slice(0, 10), by: h.by || '—', d: t(`marketRules.decision.${h.decision}`), note: h.note || '' }) }}{{ h.source_checked ? ` · ${t('legalReview.checked')}` : '' }}
              </div>
            </div>
            <RuleAnomalies
              :items="r.anomalies"
              :data-test="`ref-cc-anomalies-${r.id}`"
            />
            <RuleAutoEvidence :evidence="r.review_evidence" />
          </VListItemSubtitle>
          <template #append>
            <div class="d-flex align-center gap-1">
              <AppStatusChip
                :tone="reviewTone(r.review_status)"
                :label="r.review_status === 'validated' && r.review_origin === 'automatic' ? t('ruleAuto.validated') : t(`ruleReview.${r.review_status}`)"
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
                @click="reviewFor = { cc: c.id, rule: r }; reviewForm = { decision: 'validated', note: '', source_checked: false }"
              >
                {{ t('marketRules.legalReview') }}
              </VBtn>
            </div>
          </template>
        </VListItem>
        <div
          v-if="open[c.id] && sortedRules(c).length > shownRules(c).length"
          class="px-4 pb-3"
        >
          <VBtn
            size="x-small"
            variant="text"
            @click="limit[c.id] = (limit[c.id] || 25) + 50"
          >
            {{ t('workforceRef.moreRules', { n: sortedRules(c).length - shownRules(c).length }) }}
          </VBtn>
        </div>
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
          <!-- ADR-933 : the reviewer decides with the extracted value and its official source side by side -->
          <div
            v-if="reviewFor"
            class="text-body-2"
            data-test="legal-review-context"
          >
            <div class="font-weight-medium">
              {{ ruleLabel(reviewFor.rule) }} · {{ fmtValue(reviewFor.rule.value) }}
            </div>
            <RuleAnomalies :items="reviewFor.rule.anomalies || []" />
            <div
              v-if="reviewFor.rule.extraction?.article"
              class="text-caption"
            >
              {{ t('legalReview.article', { n: reviewFor.rule.extraction.article.num || '—', text: reviewFor.rule.extraction.article.text, from: reviewFor.rule.extraction.article.from || '—' }) }}
              <a
                v-if="reviewFor.rule.extraction.article.url"
                :href="reviewFor.rule.extraction.article.url"
                target="_blank"
                rel="noopener"
              >Légifrance</a>
            </div>
            <div
              v-if="reviewFor.rule.extraction?.excerpt"
              class="text-caption text-medium-emphasis mt-1"
            >
              « {{ reviewFor.rule.extraction.excerpt }} »
            </div>
          </div>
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
            data-test="legal-review-note"
          />
          <VCheckbox
            v-if="reviewForm.decision === 'validated'"
            v-model="reviewForm.source_checked"
            density="compact"
            :label="t('legalReview.sourceChecked')"
            data-test="legal-review-source-checked"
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
            :disabled="reviewForm.note.trim().length < 10 || (reviewForm.decision === 'validated' && !reviewForm.source_checked)"
            data-test="legal-review-confirm"
            @click="submitReview"
          >
            {{ t('marketRules.legalReview') }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>
  </VCard>
</template>
