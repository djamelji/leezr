<script setup>
import { displayLocale } from '@/utils/datetime'
// ADR-897 (Lot 6) — Platform › Référentiels Workforce, READ ONLY : the lists defined by the code (contract types, work
// models, time-tracking modes, reference leave types per Market) and the dated Market rules that bound them, with the
// version in force. A dated change is prepared in Market › Règles (proposal → validation) ; no Company data here.
import AppPageHeader from '@/components/app/AppPageHeader.vue'
import AppStatusChip from '@/components/app/AppStatusChip.vue'
import { $platformApi } from '@/utils/platformApi'
import { useAppToast } from '@/composables/useAppToast'

definePage({
  meta: {
    layout: 'platform',
    platform: true,
    module: 'platform.markets',
    anyPermission: ['view_workforce_referentials', 'view_markets', 'manage_markets', 'publish_market_rules'],
  },
})

const { t, te } = useI18n()
const { toast } = useAppToast()
const data = ref(null)
const failed = ref(false)
const tab = ref('contracts')

onMounted(async () => {
  try { data.value = await $platformApi('/workforce/referentials') }
  catch { failed.value = true }
})

const ruleLabel = key => { const k = String(key).replaceAll('.', '_'); return te(`workforceRef.rules.${k}`) ? t(`workforceRef.rules.${k}`) : key }
const fmtValue = v => (v ? Object.entries(v).map(([k, x]) => `${k}: ${Array.isArray(x) ? x.join(', ') : x}`).join(' · ') : '—')
const fmtDate = d => (d ? new Date(`${d}T12:00:00`).toLocaleDateString(displayLocale(), { day: 'numeric', month: 'short', year: 'numeric' }) : '—')
const days = h => (h === null || h === undefined ? '—' : `${(h / 100).toLocaleString(displayLocale(), { maximumFractionDigits: 2 })} j`)
const marketTab = ref('FR')
const timeRules = computed(() => (data.value?.rules || []).filter(r => r.market_key === marketTab.value))
const leave = computed(() => data.value?.leave_types?.[marketTab.value] || { types: [], not_configured: false })
const tabs = computed(() => [
  { value: 'contracts', icon: 'tabler-file-certificate', title: t('workforceRef.tabs.contracts') },
  { value: 'time', icon: 'tabler-clock', title: t('workforceRef.tabs.time') },
  { value: 'leave', icon: 'tabler-beach', title: t('workforceRef.tabs.leave') },
  { value: 'conventions', icon: 'tabler-gavel', title: t('workforceRefC1.tab') },
  { value: 'automation', icon: 'tabler-radar', title: t('conventionSupervision.tab') }, // ADR-918 (O7)
  { value: 'compat', icon: 'tabler-world', title: t('workforceRef.tabs.compat') },
])

// ADR-918 (O7) — supervision of the shared legal referential : evidence, legal coverage, texts, runs, waiting decisions
const supervision = ref(null)
const importing = ref(null)
watch(() => tab.value, async v => { if (v === 'automation' && !supervision.value) supervision.value = await $platformApi('/rule-governance/automation').catch(() => ({ conventions: [], runs: [] })) })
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
})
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
      <VTabs
        v-model="tab"
        class="v-tabs-pill mb-4"
      >
        <VTab
          v-for="x in tabs"
          :key="x.value"
          :value="x.value"
          :prepend-icon="x.icon"
          :data-test="`ref-tab-${x.value}`"
        >
          {{ x.title }}
        </VTab>
      </VTabs>

      <VAlert
        type="info"
        variant="tonal"
        density="compact"
        class="mb-4"
        icon="tabler-info-circle"
      >
        {{ t('workforceRef.howToChange') }}
      </VAlert>

      <!-- Contracts & work models (code lists) -->
      <VRow
        v-if="tab === 'contracts'"
        class="card-grid card-grid-sm"
      >
        <VCol
          cols="12"
          md="6"
        >
          <VCard :title="t('workforceRef.contractTypes')">
            <VList density="compact">
              <VListItem
                v-for="c in data.contract_types"
                :key="c"
                :title="te(`employees.contractTypes.${c}`) ? t(`employees.contractTypes.${c}`) : c"
                :subtitle="c"
              />
            </VList>
          </VCard>
        </VCol>
        <VCol
          cols="12"
          md="6"
        >
          <VCard :title="t('workforceRef.workModels')">
            <VList density="compact">
              <VListItem
                v-for="m in data.work_models"
                :key="m"
                :title="te(`employees.workModels.${m}`) ? t(`employees.workModels.${m}`) : m"
                :subtitle="te(`employees.contract.workModelHint.${m}`) ? t(`employees.contract.workModelHint.${m}`) : m"
                lines="two"
              />
            </VList>
          </VCard>
        </VCol>
      </VRow>

      <!-- Market selector for time / leave -->
      <VBtnToggle
        v-if="tab === 'time' || tab === 'leave'"
        v-model="marketTab"
        mandatory
        density="compact"
        variant="outlined"
        divided
        class="mb-4"
      >
        <VBtn
          v-for="m in data.markets"
          :key="m.key"
          :value="m.key"
          :data-test="`ref-market-${m.key}`"
        >
          {{ m.key }}
        </VBtn>
      </VBtnToggle>

      <!-- Time-tracking modes + dated Market bounds -->
      <VRow
        v-if="tab === 'time'"
        class="card-grid card-grid-sm"
      >
        <VCol
          cols="12"
          md="5"
        >
          <VCard :title="t('workforceRef.timeModes')">
            <VList density="compact">
              <VListItem
                v-for="m in data.time_modes"
                :key="m"
                :title="`${m} · ${t(`timePolicy.modes.${m}`)}`"
                :subtitle="t(`timePolicy.modeHelp.${m}`)"
                lines="two"
              />
            </VList>
          </VCard>
        </VCol>
        <VCol
          cols="12"
          md="7"
        >
          <VCard
            :title="t('workforceRef.marketBounds', { market: marketTab })"
            data-test="ref-time-rules"
          >
            <VCardText
              v-if="!timeRules.length"
              class="text-medium-emphasis"
            >
              {{ t('workforceRef.noRules', { market: marketTab }) }}
            </VCardText>
            <VList
              v-else
              density="compact"
            >
              <VListItem
                v-for="r in timeRules"
                :key="`${r.domain}.${r.rule_key}`"
                lines="three"
              >
                <VListItemTitle class="text-wrap">
                  {{ ruleLabel(r.rule_key) }}
                </VListItemTitle>
                <VListItemSubtitle class="text-wrap">
                  {{ fmtValue(r.value) }} · {{ t('workforceRef.since', { date: fmtDate(r.since) }) }}<template v-if="r.reference">
                    · {{ r.reference }}
                  </template>
                </VListItemSubtitle>
                <template #append>
                  <AppStatusChip
                    v-if="r.review_status"
                    :tone="reviewTone(r.review_status)"
                    :label="t(`ruleReview.${r.review_status}`)"
                    class="me-1"
                    :data-test="`ref-rule-review-${r.rule_key}`"
                  />
                  <AppStatusChip
                    v-if="r.scheduled"
                    tone="info"
                    :label="t('workforceRef.scheduled', { date: fmtDate(r.scheduled.from) })"
                  />
                </template>
              </VListItem>
            </VList>
            <VCardActions>
              <VBtn
                variant="text"
                prepend-icon="tabler-gavel"
                :to="{ name: 'platform-markets-key', params: { key: marketTab } }"
                data-test="ref-open-market-rules"
              >
                {{ t('workforceRef.openRules') }}
              </VBtn>
            </VCardActions>
          </VCard>
        </VCol>
      </VRow>

      <!-- Reference leave types -->
      <VCard
        v-if="tab === 'leave'"
        :title="t('workforceRef.leaveTypes', { market: marketTab })"
        data-test="ref-leave-types"
      >
        <VCardText class="pt-0">
          <VAlert
            v-if="leave.not_configured"
            type="warning"
            variant="tonal"
            density="compact"
            class="mb-3"
          >
            {{ t('workforceRef.leaveFallback', { market: marketTab }) }}
          </VAlert>
          <VAlert
            v-if="!data.carry_over_applied"
            type="info"
            variant="tonal"
            density="compact"
            class="mb-3"
          >
            {{ t('workforceRef.carryOverInert') }}
          </VAlert>
        </VCardText>
        <VList density="compact">
          <VListItem
            v-for="l in leave.types"
            :key="l.code"
            lines="three"
          >
            <VListItemTitle class="text-wrap">
              {{ l.name }} <span class="text-medium-emphasis text-body-2">· {{ l.code }}</span>
            </VListItemTitle>
            <VListItemSubtitle class="text-wrap">
              {{ l.description || '—' }}
            </VListItemSubtitle>
            <VListItemSubtitle class="text-wrap">
              {{ t('workforceRef.entitlement', { days: days(l.annual_entitlement_hundredths) }) }}
              <template v-if="l.carry_over_hundredths">
                · {{ t('workforceRef.carryOver', { days: days(l.carry_over_hundredths), month: l.carry_over_deadline_month }) }}
              </template>
            </VListItemSubtitle>
          </VListItem>
        </VList>
      </VCard>

      <!-- ADR-918 (O7) — supervision of the shared legal referential -->
      <VCard
        v-if="tab === 'automation'"
        :title="t('conventionSupervision.title')"
        :subtitle="t('conventionSupervision.hint')"
        data-test="ref-automation"
      >
        <VSkeletonLoader
          v-if="!supervision"
          type="table"
        />
        <template v-else>
          <VTable density="comfortable">
            <thead>
              <tr>
                <th>{{ t('conventionSupervision.convention') }}</th>
                <th>{{ t('conventionSupervision.evidence') }}</th>
                <th>{{ t('conventionSupervision.coverage') }}</th>
                <th>{{ t('conventionSupervision.texts') }}</th>
                <th>{{ t('conventionSupervision.companies') }}</th>
                <th />
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="c in supervision.conventions"
                :key="c.id"
                :data-test="`ref-auto-${c.idcc}`"
              >
                <td>
                  <div class="font-weight-medium">
                    {{ c.name }}
                  </div>
                  <div class="text-caption text-disabled">
                    IDCC {{ c.idcc }} · {{ c.market_key }}<span v-if="!c.active"> · {{ t('conventionSupervision.inactive') }}</span>
                  </div>
                </td>
                <td class="text-body-2">
                  {{ c.evidence ? t('conventionSupervision.basis.' + c.evidence.basis, { codes: (c.evidence.codes || []).length, date: c.evidence.as_of || '' }) : '—' }}
                </td>
                <td class="text-body-2">
                  {{ coverageLine(c) || '—' }}
                </td>
                <td class="text-body-2">
                  {{ c.articles ? t('conventionSupervision.articles', { r: c.articles_read, n: c.articles }) : '—' }}
                </td>
                <td class="text-body-2">
                  {{ c.companies }}<span v-if="c.waiting_company_decisions"> · {{ t('conventionSupervision.waiting', { n: c.waiting_company_decisions }) }}</span>
                </td>
                <td>
                  <VBtn
                    v-platform-can="'manage_markets'"
                    size="small"
                    variant="tonal"
                    :disabled="!supervision.texts_available || !c.source_url"
                    :loading="importing === c.id"
                    @click="importTexts(c)"
                  >
                    {{ t('conventionSupervision.import') }}
                  </VBtn>
                </td>
              </tr>
            </tbody>
          </VTable>
          <VCardText>
            <div class="text-h6 mb-2">
              {{ t('conventionSupervision.runs') }}
            </div>
            <div
              v-for="r in supervision.runs"
              :key="r.id"
              class="text-body-2"
            >
              #{{ r.id }} · {{ r.source }} · {{ r.status }} · {{ (r.started_at || '').slice(0, 16).replace('T', ' ') }}<span v-if="r.error"> · {{ r.error }}</span>
            </div>
          </VCardText>
        </template>
      </VCard>

      <!-- C1 — convention rules and their legal review status -->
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
        <VList
          v-else
          density="compact"
        >
          <template
            v-for="c in conventions.conventions"
            :key="c.id"
          >
            <VListSubheader>{{ c.idcc }} · {{ c.name }} · {{ c.market_key }} · {{ t('workforceRefC1.companies', { n: c.companies }) }}</VListSubheader>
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
            <VListItem
              v-for="r in c.rules"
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
                  · {{ t('conventionSupervision.confidence', { c: Math.round((r.extraction.confidence || 0) * 100) }) }}<template v-if="r.extraction.note"> · {{ r.extraction.note }}</template>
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

      <!-- Compatibilities -->
      <VRow
        v-if="tab === 'compat'"
        class="card-grid card-grid-sm"
      >
        <VCol
          cols="12"
          md="6"
        >
          <VCard :title="t('workforceRef.markets')">
            <VCardText
              v-if="data.markets.some(m => m.is_active && !m.workforce_validated)"
              class="pt-0"
            >
              <VAlert
                type="warning"
                variant="tonal"
                density="compact"
                data-test="ref-markets-not-validated"
              >
                {{ t('workforceRef.notValidatedHint', { list: data.markets.filter(m => m.is_active && !m.workforce_validated).map(m => m.key).join(', ') }) }}
              </VAlert>
            </VCardText>
            <VList density="compact">
              <VListItem
                v-for="m in data.markets"
                :key="m.key"
                :title="`${m.key} · ${m.name}`"
                :subtitle="t('workforceRef.marketRulesCount', { n: m.time_rules })"
              >
                <template #append>
                  <div class="d-flex flex-column align-end gap-1">
                    <AppStatusChip
                      :tone="m.is_active ? 'success' : 'secondary'"
                      :label="m.is_active ? t('workforceRef.active') : t('workforceRef.inactive')"
                    />
                    <AppStatusChip
                      :tone="m.workforce_validated ? 'success' : 'warning'"
                      :label="m.workforce_validated ? t('workforceRef.validated') : t('workforceRef.notValidated')"
                      :data-test="`ref-market-validated-${m.key}`"
                    />
                  </div>
                </template>
              </VListItem>
            </VList>
          </VCard>
        </VCol>
        <VCol
          cols="12"
          md="6"
        >
          <VCard :title="t('workforceRef.jobdomains')">
            <VList density="compact">
              <VListItem
                v-for="j in data.jobdomains"
                :key="j.key"
                :title="j.label || j.key"
                :subtitle="j.workforce_modules.length ? j.workforce_modules.join(', ') : t('workforceRef.noWorkforce')"
                lines="two"
              />
            </VList>
          </VCard>
        </VCol>
      </VRow>
    </template>
  </div>
</template>
