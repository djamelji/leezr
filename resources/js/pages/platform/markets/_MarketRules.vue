<script setup>
// ADR-880 — Platform › Market › Règles : règles datées du marché (paie, temps de travail, suivi du temps) et leurs
// versions. Rien n'est modifié dans le passé : on publie une NOUVELLE version, au plus tôt demain, avec sa source, après
// simulation de l'impact (entreprises du marché, version remplacée). Les références légales restent alignées sur le code.
// ADR-897 — la version est PROPOSÉE (manage_markets) puis VALIDÉE par un autre opérateur (publish_market_rules, règle des
// quatre yeux selon la configuration) ou refusée avec un motif ; l'historique dit qui a proposé et qui a validé.
import RuleAutoEvidence from './_RuleAutoEvidence.vue'
import { usePlatformAuthStore } from '@/core/stores/platformAuth'
import AppStatusChip from '@/components/app/AppStatusChip.vue'
import AppDrawer from '@/components/app/AppDrawer.vue'
import { useAppToast } from '@/composables/useAppToast'
import { $platformApi } from '@/utils/platformApi'
import MarketLawImport from './_MarketLawImport.vue'
import RuleAnomalies from './_RuleAnomalies.vue'
import RuleConsumers from './_RuleConsumers.vue'

const props = defineProps({ marketKey: { type: String, required: true } })
const { t } = useI18n()
const { toast } = useAppToast()
const auth = usePlatformAuthStore()
const canPropose = computed(() => auth.hasPermission('manage_markets'))
const canPublish = computed(() => auth.hasPermission('publish_market_rules'))
const myId = computed(() => auth.user?.id)

const data = ref(null)
const failed = ref(false)
const domainFilter = ref(null)
async function load() {
  try { data.value = await $platformApi(`/markets/${props.marketKey}/rules`); failed.value = false }
  catch { failed.value = true }
}
onMounted(load)

const domains = computed(() => [...new Set((data.value?.rules || []).map(r => r.domain))])

// ADR-919 — search and « to review » filter : the country rules are read on demand, not as one long list
const q = ref(String(useRoute().query.rule || '')) // ADR-930 : opened on the rule to verify
const toReviewOnly = ref(false)
const anomaliesOnly = ref(false) // ADR-958
const anomalyCount = computed(() => (data.value?.rules || []).filter(r => (r.versions || []).some(v => v.anomalies?.length)).length)

const rules = computed(() => (data.value?.rules || [])
  .filter(r => !domainFilter.value || r.domain === domainFilter.value)
  .filter(r => !q.value || r.rule_key.toLowerCase().includes(q.value.trim().toLowerCase()))
  .filter(r => !toReviewOnly.value || (r.versions || []).some(v => v.review_status !== 'validated'))
  .filter(r => !anomaliesOnly.value || (r.versions || []).some(v => v.anomalies?.length))
  // ADR-958.1 — in review mode : by priority (unknown coverage last), anomalies first within a priority
  .sort((a, b) => !toReviewOnly.value ? 0 : ((a.priority ?? 9) - (b.priority ?? 9)) || (hasAnomaly(b) - hasAnomaly(a))))

const hasAnomaly = r => ((r.versions || []).some(v => v.anomalies?.length) ? 1 : 0)
const focusRule = k => { q.value = k; anomaliesOnly.value = false; domainFilter.value = null }

const inForce = r => r.versions.find(v => v.id === r.in_force_id)

// ADR-946 — the legal trace of an imported version (`_legal`) is shown apart, never flattened into the value
const show = v => Object.entries(v || {}).filter(([k]) => !k.startsWith('_')).map(([k, x]) => `${k}: ${fmt(x)}`).join(' · ')
const legalOf = v => v?.value?._legal || null
const fmt = x => Array.isArray(x) ? x.map(fmt).join(', ') : (x && typeof x === 'object' ? `(${show(x)})` : x)
const tone = s => ({ in_force: 'success', scheduled: 'info', past: 'secondary' })[s]

// C1 (ADR-907) — statut de revue juridique, mode d'articulation (null = comportement historique codé), portée
const reviewTone = s => ({ validated: 'success', to_review: 'warning' })[s] || 'secondary'
const modeLabel = m => t(`ruleModes.${m}`)
const artText = a => (a ? Object.entries(a).map(([k, x]) => `${k} : ${modeLabel(x.mode)}${x.favourable ? ` (${t(`ruleModes.dir.${x.favourable}`)})` : ''}`).join(' · ') : t('marketRules.legacyMode'))
const scopeLabel = sc => (!sc || sc === 'national' ? t('marketRules.national') : (data.value?.subdivisions || []).find(x => x.key === sc)?.name || sc)

// C2.2.1 — the essential working-time referential : a missing rule blocks every planning publication of this Market
const essential = computed(() => data.value?.essential || [])
const essentialMissing = computed(() => essential.value.filter(e => e.status === 'missing'))
const firstFor = e => (data.value?.definitions || []).find(d => d.domain === e.domain && d.rule_key === e.rule_key)
const missingDefinitions = computed(() => (data.value?.definitions || []).filter(d => !(data.value?.rules || []).some(r => r.domain === d.domain && r.rule_key === d.rule_key && r.scope === 'national')))

// new version (or FIRST version of a defined rule)
const drawer = ref(false)
const form = ref({})
const preview = ref(null)
const formError = ref('')
function openVersion(r) {
  const cur = inForce(r)?.value || r.versions[0]?.value || {}

  form.value = { domain: r.domain, rule_key: r.rule_key, scope: r.scope || 'national', articulation: {}, valueText: JSON.stringify(cur, null, 2), effective_from: new Date(Date.now() + 864e5).toISOString().slice(0, 10), reference: '' }
  preview.value = null
  formError.value = ''
  drawer.value = true
}
function openFirst(def) {
  // the structure only (keys) : the values are data, never pre-filled
  openVersion({ domain: def.domain, rule_key: def.rule_key, scope: 'national', versions: [{ value: Object.fromEntries(def.keys.map(k => [k, null])) }] })
}
const valueKeys = computed(() => { try { return Object.keys(JSON.parse(form.value.valueText || '{}')) } catch { return [] } })
const articulationBody = () => Object.fromEntries(Object.entries(form.value.articulation || {}).filter(([, x]) => x?.mode).map(([k, x]) => [k, x.favourable ? x : { mode: x.mode }]))
const body = () => ({ domain: form.value.domain, rule_key: form.value.rule_key, scope: form.value.scope, articulation: articulationBody(), value: JSON.parse(form.value.valueText), effective_from: form.value.effective_from, reference: form.value.reference })

// legal review (designated reviewer only ; never the author nor the publisher)
const reviewFor = ref(null)
const reviewScope = computed(() => (data.value?.rules || []).find(r => (r.versions || []).some(v => v.id === reviewFor.value?.id))?.scope)
const reviewForm = ref({ decision: 'validated', note: '', source_checked: false })
const canReviewVersion = v => data.value?.can_legal_review && v.proposed_by !== myId.value && v.validated_by !== myId.value
async function submitReview() {
  try {
    await $platformApi(`/markets/${props.marketKey}/rules/versions/${reviewFor.value.id}/legal-review`, { method: 'POST', body: reviewForm.value })
    toast(t('marketRules.reviewDone'), 'success')
    reviewFor.value = null
    await load()
  }
  catch (e) { toast(errText(e), 'error') }
}
async function simulate() {
  formError.value = ''
  try { preview.value = await $platformApi(`/markets/${props.marketKey}/rules/simulate`, { method: 'POST', body: body() }) }
  catch (e) { formError.value = e instanceof SyntaxError ? t('marketRules.badJson') : (Object.values(e?.data?.errors || {})[0]?.[0] || e?.data?.message || t('common.error')) }
}
const errText = e => Object.values(e?.data?.errors || {})[0]?.[0] || e?.data?.message || t('common.error')
async function propose() {
  try { await $platformApi(`/markets/${props.marketKey}/rules/proposals`, { method: 'POST', body: body() }); drawer.value = false; toast(t('marketRules.proposed'), 'success'); await load() }
  catch (e) { formError.value = errText(e) }
}

// pending proposals : validate (publish), reject with a reason, or withdraw (author)
const pending = computed(() => (data.value?.proposals || []).filter(p => p.status === 'pending'))
const decided = computed(() => (data.value?.proposals || []).filter(p => p.status !== 'pending'))
const isMine = p => p.proposed_by === myId.value
const blockedByFourEyes = p => data.value?.four_eyes && isMine(p)
const busy = ref(null)
const rejectFor = ref(null)
const rejectReason = ref('')
async function decide(p, action, payload = {}) {
  busy.value = p.id
  try {
    await $platformApi(`/markets/${props.marketKey}/rules/proposals/${p.id}/${action}`, { method: 'POST', body: payload })
    toast(t(`marketRules.done.${action}`), 'success')
    rejectFor.value = null
    await load()
  }
  catch (e) { toast(errText(e), 'error') }
  finally { busy.value = null }
}
</script>

<template>
  <VCard data-test="market-rules">
    <VCardItem>
      <VCardTitle>{{ t('marketRules.title') }}</VCardTitle>
      <VCardSubtitle>{{ t('marketRules.hint', { n: data?.companies ?? 0 }) }}</VCardSubtitle>
    </VCardItem>
    <MarketLawImport
      v-if="canPropose"
      :market-key="marketKey"
      @imported="load"
    />
    <VAlert
      v-if="failed"
      type="error"
      variant="tonal"
      class="ma-4"
    >
      {{ t('common.error') }}
    </VAlert>
    <template v-else-if="data">
      <div class="d-flex flex-wrap gap-2 px-6 pb-2">
        <VChip
          :color="!domainFilter ? 'primary' : undefined"
          size="small"
          @click="domainFilter = null"
        >
          {{ t('marketRules.all') }}
        </VChip>
        <VChip
          v-for="d in domains"
          :key="d"
          :color="domainFilter === d ? 'primary' : undefined"
          size="small"
          @click="domainFilter = d"
        >
          {{ d }}
        </VChip>
        <VSpacer />
        <VChip
          :color="toReviewOnly ? 'warning' : undefined"
          size="small"
          prepend-icon="tabler-scale"
          data-test="market-rule-filter-review"
          @click="toReviewOnly = !toReviewOnly"
        >
          {{ t('marketRules.toReviewOnly') }}
        </VChip>
        <VChip
          v-if="anomalyCount"
          :color="anomaliesOnly ? 'warning' : undefined"
          size="small"
          prepend-icon="tabler-alert-triangle"
          data-test="market-rule-filter-anomalies"
          @click="anomaliesOnly = !anomaliesOnly"
        >
          {{ t('ruleAnomaly.onlyFilter', { n: anomalyCount }) }}
        </VChip>
        <AppTextField
          v-model="q"
          density="compact"
          :placeholder="t('marketRules.search')"
          prepend-inner-icon="tabler-search"
          clearable
          style="max-inline-size: 240px;"
          data-test="market-rule-search"
        />
      </div>
      <!-- C1 — no designated legal reviewer : nothing can become « validated » -->
      <VAlert
        v-if="!data.legal_reviewers"
        type="warning"
        variant="tonal"
        density="compact"
        class="mx-6 mb-4"
        data-test="market-rule-no-reviewer"
      >
        {{ t('marketRules.noReviewer') }}
      </VAlert>
      <!-- C2.2.1 — essential working-time referential : complete it here (proposal → second operator → legal review) -->
      <VAlert
        v-if="essential.length"
        :type="essentialMissing.length ? 'error' : 'info'"
        variant="tonal"
        density="compact"
        class="mx-6 mb-4"
        data-test="market-rule-essential"
      >
        <div class="font-weight-medium mb-1">
          {{ essentialMissing.length ? t('marketRules.essentialMissing', { n: essentialMissing.length }) : t('marketRules.essentialComplete') }}
        </div>
        <div class="d-flex flex-wrap gap-2">
          <VChip
            v-for="e in essential"
            :key="e.rule_key"
            size="small"
            label
            :color="e.status === 'missing' ? 'error' : reviewTone(e.status)"
            :prepend-icon="e.status === 'missing' && canPropose ? 'tabler-plus' : undefined"
            :data-test="`market-rule-essential-${e.rule_key}`"
            @click="e.status === 'missing' && canPropose && firstFor(e) && openFirst(firstFor(e))"
          >
            {{ e.rule_key }} · {{ t(`marketRules.essentialStatus.${e.status}`) }}
          </VChip>
        </div>
        <div class="text-caption mt-1">
          {{ t('marketRules.essentialHint') }}
        </div>
      </VAlert>
      <!-- ADR-897 — waiting for validation -->
      <div
        v-if="pending.length"
        class="px-6 pb-4"
        data-test="market-rule-pending"
      >
        <div class="text-subtitle-2 mb-2">
          {{ t('marketRules.pendingTitle', { n: pending.length }) }}
          <span
            v-if="data.four_eyes"
            class="text-caption text-medium-emphasis"
          >· {{ t('marketRules.fourEyesOn') }}</span>
        </div>
        <VCard
          v-for="p in pending"
          :key="p.id"
          variant="outlined"
          class="mb-2"
          :data-test="`market-rule-proposal-${p.id}`"
        >
          <VCardText class="d-flex flex-column gap-1">
            <div class="d-flex align-center gap-2 flex-wrap">
              <AppStatusChip
                tone="warning"
                :label="t('marketRules.status.pending')"
              />
              <code>{{ p.rule_key }}</code>
              <span>{{ show(p.value) }}</span>
            </div>
            <div class="text-body-2 text-medium-emphasis">
              {{ t('marketRules.proposedLine', { date: p.effective_from, who: p.proposed_by_name || '—', n: data.companies }) }} · {{ p.reference }}
            </div>
            <div class="d-flex flex-wrap gap-2 mt-2">
              <template v-if="canPublish && !blockedByFourEyes(p)">
                <VBtn
                  size="small"
                  color="primary"
                  :loading="busy === p.id"
                  data-test="market-rule-approve"
                  @click="decide(p, 'approve')"
                >
                  {{ t('marketRules.approve') }}
                </VBtn>
                <VBtn
                  size="small"
                  variant="tonal"
                  color="error"
                  data-test="market-rule-reject"
                  @click="rejectFor = p; rejectReason = ''"
                >
                  {{ t('marketRules.reject') }}
                </VBtn>
              </template>
              <span
                v-else-if="canPublish"
                class="text-caption text-medium-emphasis"
                data-test="market-rule-four-eyes"
              >{{ t('marketRules.fourEyesSelf') }}</span>
              <VBtn
                v-if="isMine(p)"
                size="small"
                variant="text"
                data-test="market-rule-withdraw"
                @click="decide(p, 'withdraw')"
              >
                {{ t('marketRules.withdraw') }}
              </VBtn>
            </div>
          </VCardText>
        </VCard>
      </div>

      <VList lines="three">
        <VListItem
          v-for="r in rules"
          :key="`${r.domain}|${r.rule_key}`"
          :data-test="`market-rule-${r.rule_key}`"
        >
          <VListItemTitle class="d-flex align-center gap-2 flex-wrap">
            <code>{{ r.rule_key }}</code>
            <span class="text-caption text-medium-emphasis">{{ r.domain }}</span>
            <VChip
              size="x-small"
              :color="r.scope === 'national' ? undefined : 'info'"
              :data-test="`market-rule-scope-${r.rule_key}`"
            >
              {{ scopeLabel(r.scope) }}
            </VChip>
            <RuleConsumers
              :consumers="r.consumers"
              :priority="r.priority"
            />
          </VListItemTitle>
          <div
            v-for="v in r.versions"
            :key="v.id"
            class="d-flex align-center gap-2 flex-wrap text-body-2 mt-1"
          >
            <AppStatusChip
              :tone="tone(v.state)"
              :label="t(`marketRules.state.${v.state}`)"
            />
            <AppStatusChip
              :tone="reviewTone(v.review_status)"
              :label="v.review_status === 'validated' && v.review_origin === 'automatic' ? t('ruleAuto.validated') : t(`ruleReview.${v.review_status}`)"
              :data-test="`market-rule-review-${v.id}`"
            />
            <RuleAutoEvidence :evidence="v.review_evidence" />
            <span>{{ show(v.value) }}</span>
            <span class="text-caption text-medium-emphasis">· {{ t('marketRules.mode') }} : {{ artText(v.articulation) }}</span>
            <span
              v-if="v.legal_reviewed_by_name"
              class="text-caption text-medium-emphasis"
            >· {{ t('marketRules.reviewedBy', { who: v.legal_reviewed_by_name, date: (v.legal_reviewed_at || '').slice(0, 10) }) }}<template v-if="v.legal_review_note"> · « {{ v.legal_review_note }} »</template></span>
            <VBtn
              v-if="canReviewVersion(v) && v.review_status !== 'validated'"
              size="x-small"
              variant="tonal"
              color="success"
              :data-test="`market-rule-legal-review-${v.id}`"
              @click="reviewFor = v; reviewForm = { decision: 'validated', note: '', source_checked: false }"
            >
              {{ t('marketRules.legalReview') }}
            </VBtn>
            <span class="text-medium-emphasis">· {{ t('marketRules.from', { date: v.effective_from }) }}<span v-if="v.effective_until"> → {{ v.effective_until }}</span> · {{ v.source }}<span v-if="v.reference"> · {{ v.reference }}</span><span v-if="v.proposed_by_name"> · {{ t('marketRules.byWho', { author: v.proposed_by_name, validator: v.validated_by_name || '—' }) }}</span></span>
          </div>
          <RuleAnomalies
            :items="v.anomalies"
            :data-test="`market-rule-anomalies-${v.id}`"
            @focus="focusRule"
          />
          <template
            v-if="canPropose"
            #append
          >
            <VBtn
              size="small"
              variant="tonal"
              data-test="market-rule-new-version"
              @click="openVersion(r)"
            >
              {{ t('marketRules.newVersion') }}
            </VBtn>
          </template>
        </VListItem>
      </VList>

      <!-- C1 — rules defined by the engine without a version for this Market : « not configured » -->
      <div
        v-if="missingDefinitions.length"
        class="px-6 pb-4"
        data-test="market-rule-not-configured"
      >
        <div class="text-subtitle-2 mb-1">
          {{ t('marketRules.notConfiguredTitle', { n: missingDefinitions.length }) }}
        </div>
        <div class="text-body-2 text-medium-emphasis mb-2">
          {{ t('marketRules.notConfiguredHint') }}
        </div>
        <div class="d-flex flex-wrap gap-2">
          <VChip
            v-for="d in missingDefinitions"
            :key="`${d.domain}|${d.rule_key}`"
            size="small"
            :prepend-icon="canPropose ? 'tabler-plus' : undefined"
            :data-test="`market-rule-first-${d.rule_key}`"
            @click="canPropose && openFirst(d)"
          >
            {{ d.rule_key }}
          </VChip>
        </div>
      </div>

      <!-- ADR-897 — decided proposals (rejected / withdrawn ; published ones are the versions above) -->
      <div
        v-if="decided.some(p => p.status !== 'published')"
        class="px-6 pb-6"
        data-test="market-rule-history"
      >
        <div class="text-subtitle-2 mb-2">
          {{ t('marketRules.historyTitle') }}
        </div>
        <div
          v-for="p in decided.filter(x => x.status !== 'published')"
          :key="p.id"
          class="text-body-2 mb-1"
        >
          <AppStatusChip
            :tone="p.status === 'rejected' ? 'error' : 'secondary'"
            :label="t(`marketRules.status.${p.status}`)"
          />
          <code class="ms-2">{{ p.rule_key }}</code> {{ show(p.value) }} · {{ p.effective_from }}
          <span class="text-medium-emphasis">· {{ p.proposed_by_name }}<template v-if="p.decided_by_name"> → {{ p.decided_by_name }}</template><template v-if="p.decision_reason"> · « {{ p.decision_reason }} »</template></span>
        </div>
      </div>
    </template>

    <!-- C1 — legal review by a designated reviewer -->
    <VDialog
      :model-value="!!reviewFor"
      :max-width="legalOf(reviewFor) ? 760 : 520"
      scrollable
      @update:model-value="v => !v && (reviewFor = null)"
    >
      <VCard :title="t('marketRules.legalReviewTitle')">
        <VCardText class="d-flex flex-column gap-3">
          <div class="text-body-2">
            <code>{{ reviewFor?.id }}</code> · {{ show(reviewFor?.value) }} · {{ reviewFor?.reference }}
          </div>
          <RuleAnomalies :items="reviewFor?.anomalies || []" />
          <div
            class="text-body-2 text-medium-emphasis"
            data-test="market-rule-review-context"
          >
            {{ t('marketRules.from', { date: reviewFor?.effective_from }) }}<span v-if="reviewFor?.effective_until"> → {{ reviewFor.effective_until }}</span>
            · {{ t('marketRules.reviewScope', { scope: reviewScope || 'national' }) }}
            <span v-if="reviewFor?.proposed_by_name"> · {{ t(reviewFor.imported ? 'marketRules.importedBy' : 'marketRules.proposedBy', { who: reviewFor.proposed_by_name }) }}</span>
          </div>
          <!-- ADR-946 — what the reviewer checks against : official articles, version dates, excerpts, conditions, exceptions, controls -->
          <div
            v-if="legalOf(reviewFor)"
            class="d-flex flex-column gap-2"
            data-test="market-rule-review-sources"
          >
            <div class="text-subtitle-2">
              {{ t('marketRules.sourcesTitle', { source: legalOf(reviewFor).source }) }}
            </div>
            <VAlert
              v-for="a in legalOf(reviewFor).articles || []"
              :key="a.num"
              variant="tonal"
              color="secondary"
              density="compact"
              :data-test="`market-rule-review-article-${a.num}`"
            >
              <div class="text-body-2 font-weight-medium">
                {{ t('marketRules.article', { num: a.num, date: a.version_date || '—' }) }}
                <a
                  v-if="a.legifrance_url || a.url"
                  :href="a.legifrance_url || a.url"
                  target="_blank"
                  rel="noopener noreferrer"
                  class="ms-2"
                >{{ t('marketRules.openSource') }}</a>
              </div>
              <div
                v-if="a.excerpt"
                class="text-body-2 mt-1"
              >
                « {{ a.excerpt }} »
              </div>
            </VAlert>
            <div
              v-for="k in ['conditions', 'exceptions', 'controls']"
              :key="k"
              class="text-body-2"
              :data-test="`market-rule-review-${k}`"
            >
              <span class="font-weight-medium">{{ t(`marketRules.legal.${k}`) }} :</span>
              {{ (legalOf(reviewFor)[k] || []).length ? fmt(legalOf(reviewFor)[k]) : t('marketRules.legal.none') }}
            </div>
            <div
              v-if="legalOf(reviewFor).unit"
              class="text-body-2"
            >
              <span class="font-weight-medium">{{ t('marketRules.legal.unit') }} :</span> {{ legalOf(reviewFor).unit }}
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
            data-test="market-rule-review-note"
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
            data-test="market-rule-review-confirm"
            @click="submitReview"
          >
            {{ t('marketRules.legalReview') }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <!-- reject with a reason -->
    <VDialog
      :model-value="!!rejectFor"
      max-width="440"
      @update:model-value="v => !v && (rejectFor = null)"
    >
      <VCard :title="t('marketRules.rejectTitle')">
        <VCardText>
          <AppTextarea
            v-model="rejectReason"
            rows="2"
            :label="t('marketRules.rejectReason')"
            data-test="market-rule-reject-reason"
          />
        </VCardText>
        <VCardActions>
          <VSpacer />
          <VBtn
            variant="text"
            @click="rejectFor = null"
          >
            {{ t('common.cancel') }}
          </VBtn>
          <VBtn
            color="error"
            :disabled="rejectReason.trim().length < 3"
            data-test="market-rule-reject-confirm"
            @click="decide(rejectFor, 'reject', { reason: rejectReason })"
          >
            {{ t('marketRules.reject') }}
          </VBtn>
        </VCardActions>
      </VCard>
    </VDialog>

    <AppDrawer
      v-model="drawer"
      :title="t('marketRules.newVersionOf', { rule: form.rule_key })"
    >
      <div class="d-flex flex-column gap-4">
        <AppTextarea
          v-model="form.valueText"
          rows="6"
          :label="t('marketRules.value')"
          class="font-monospace"
        />
        <AppSelect
          v-model="form.scope"
          :items="[{ title: t('marketRules.national'), value: 'national' }, ...(data?.subdivisions || []).map(x => ({ title: x.name, value: x.key }))]"
          :label="t('marketRules.scope')"
          data-test="market-rule-scope"
        />
        <div
          v-for="k in valueKeys"
          :key="k"
          class="d-flex gap-2"
        >
          <AppSelect
            :model-value="form.articulation[k]?.mode || null"
            :items="(data?.modes || []).map(m => ({ title: modeLabel(m), value: m }))"
            clearable
            :label="t('marketRules.modeFor', { key: k })"
            :hint="t('marketRules.modeHint')"
            :data-test="`market-rule-mode-${k}`"
            @update:model-value="m => form.articulation[k] = m ? { ...(form.articulation[k] || {}), mode: m } : null"
          />
          <AppSelect
            v-if="['branch_locked', 'contract_favour'].includes(form.articulation[k]?.mode)"
            :model-value="form.articulation[k]?.favourable || null"
            :items="['higher', 'lower'].map(d => ({ title: t(`ruleModes.dir.${d}`), value: d }))"
            :label="t('marketRules.favourable')"
            @update:model-value="d => form.articulation[k] = { ...form.articulation[k], favourable: d }"
          />
        </div>
        <AppTextField
          v-model="form.effective_from"
          type="date"
          :label="t('marketRules.effectiveFrom')"
          :hint="t('marketRules.noPast')"
          persistent-hint
        />
        <AppTextField
          v-model="form.reference"
          :label="t('marketRules.reference')"
          data-test="market-rule-reference"
        />
        <VAlert
          v-if="preview"
          type="info"
          variant="tonal"
          density="compact"
          data-test="market-rule-impact"
        >
          {{ t('marketRules.impact', { n: preview.companies, date: preview.effective_from }) }}
        </VAlert>
        <VAlert
          v-if="formError"
          type="error"
          variant="tonal"
          density="compact"
        >
          {{ formError }}
        </VAlert>
        <div class="d-flex gap-2">
          <VBtn
            variant="tonal"
            data-test="market-rule-simulate"
            @click="simulate"
          >
            {{ t('marketRules.simulate') }}
          </VBtn>
          <VBtn
            color="primary"
            :disabled="!preview || !form.reference"
            data-test="market-rule-propose"
            @click="propose"
          >
            {{ t('marketRules.propose') }}
          </VBtn>
        </div>
      </div>
    </AppDrawer>
  </VCard>
</template>
