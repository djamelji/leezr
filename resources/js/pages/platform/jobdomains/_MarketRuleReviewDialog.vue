<script setup>
// ADR-934 — « Vérifier » a country rule FROM its row (JobDomain › Règles de travail) : the official articles (excerpt,
// Légifrance), the version and its dates, its scope, conditions and exceptions, the decision and its trail — in a dialog,
// never a navigation to the technical Market page. Same single legal source and same reviewer permission (the existing
// legal-review endpoint ; validating requires attesting the source was read).
import { $platformApi } from '@/utils/platformApi'
import { useAppToast } from '@/composables/useAppToast'

const props = defineProps({
  modelValue: { type: Boolean, default: false },
  marketKey: { type: String, default: 'FR' },
  ruleKey: { type: String, default: null },
  reference: { type: String, default: null },
  canReview: { type: Boolean, default: false },
  label: { type: String, default: null },
})
const emit = defineEmits(['update:modelValue', 'reviewed'])
const { t } = useI18n()
const { toast } = useAppToast()
const isOpen = computed({ get: () => props.modelValue, set: v => emit('update:modelValue', v) })
const rules = ref([])
const loading = ref(false)
const form = ref({ decision: 'validated', note: '', source_checked: false })
const saving = ref(false)

// the rule of the row : by its key when known, else by the articles of its reference
const articles = computed(() => [...(props.reference || '').matchAll(/[LRD]\d{3,4}-\d+(?:-\d+)?/g)].map(m => m[0]))
const inForce = r => r.versions.find(v => v.id === r.in_force_id) || r.versions[0]
// the rule of the row first (same key), then the rules citing its articles — the one still to verify first
const matches = computed(() => rules.value.filter(r => (props.ruleKey && r.rule_key === props.ruleKey)
  || r.versions.some(v => articles.value.some(a => (v.reference || '').includes(a))))
  .sort((a, b) => (b.rule_key === props.ruleKey) - (a.rule_key === props.ruleKey)
    || (inForce(a)?.review_status === 'validated') - (inForce(b)?.review_status === 'validated')))
// the version that waits for a decision (a new or scheduled one) first, else the version in force
const version = computed(() => (matches.value[0] ? (matches.value[0].versions.find(v => v.review_status !== 'validated') || inForce(matches.value[0])) : null))
const others = computed(() => (matches.value[0]?.versions || []).filter(v => v.id !== version.value?.id))
const legal = computed(() => version.value?.value?._legal || null)
const list = x => (Array.isArray(x) ? x : (x && typeof x === 'object' ? Object.entries(x).map(([k, v]) => `${k} : ${typeof v === 'object' ? JSON.stringify(v) : v}`) : (x ? [String(x)] : [])))
const shown = v => Object.entries(v || {}).filter(([k]) => k !== '_legal').map(([k, x]) => `${k} : ${typeof x === 'object' ? JSON.stringify(x) : x}`).join(' · ')

watch(isOpen, async v => {
  if (!v)
    return
  loading.value = true
  form.value = { decision: 'validated', note: '', source_checked: false }
  try { rules.value = (await $platformApi(`/markets/${props.marketKey}/rules`)).rules || [] }
  catch { rules.value = [] }
  finally { loading.value = false }
})
const submit = async () => {
  saving.value = true
  try {
    await $platformApi(`/markets/${props.marketKey}/rules/versions/${version.value.id}/legal-review`, { method: 'POST', body: form.value })
    toast(t('legalReview.recorded'), 'success')
    rules.value = (await $platformApi(`/markets/${props.marketKey}/rules`)).rules || []
    form.value = { decision: 'validated', note: '', source_checked: false }
    emit('reviewed')
  }
  catch (e) { toast(e?.data?.message || Object.values(e?.data?.errors || {}).flat().join(' · ') || t('common.error'), 'error') }
  finally { saving.value = false }
}
</script>

<template>
  <VDialog
    v-model="isOpen"
    max-width="820"
    scrollable
  >
    <VCard
      :title="t('legalReview.marketTitle')"
      data-test="jd-market-review"
    >
      <template #append>
        <IconBtn
          :aria-label="t('common.close')"
          @click="isOpen = false"
        >
          <VIcon icon="tabler-x" />
        </IconBtn>
      </template>
      <VProgressLinear
        v-if="loading"
        indeterminate
      />
      <VCardText v-if="!loading && !version">
        {{ t('legalReview.notFound', { ref: reference || ruleKey }) }}
      </VCardText>
      <VCardText v-if="version">
        <div class="text-body-1 font-weight-medium">
          {{ label || t(`complianceConfig.param.${matches[0].rule_key}`, matches[0].rule_key) }}
          <VChip
            size="small"
            label
            class="ms-1"
            :color="version.review_status === 'validated' ? 'success' : 'warning'"
            variant="tonal"
          >
            {{ t(`ruleReview.${version.review_status}`, version.review_status) }}
          </VChip>
        </div>
        <div class="text-body-2 mt-1">
          {{ shown(version.value) }}
        </div>
        <div class="text-caption text-medium-emphasis">
          {{ t('legalReview.version', { from: version.effective_from, until: version.effective_until || '—', scope: matches[0].scope || 'national' }) }} · {{ version.reference }}
        </div>
        <div
          v-if="others.length"
          class="text-caption text-medium-emphasis"
        >
          {{ t('legalReview.otherVersions', { list: others.map(v => `${v.effective_from} (${t(`ruleReview.${v.review_status}`, v.review_status)})`).join(', ') }) }}
        </div>
        <template v-if="legal">
          <div class="text-overline mt-3">
            {{ t('legalReview.officialText') }}
          </div>
          <div
            v-for="a in legal.articles || []"
            :key="a.num"
            class="mb-2"
            :data-test="`jd-market-article-${a.num}`"
          >
            <div class="text-body-2 font-weight-medium">
              {{ a.num }} <span class="text-caption text-medium-emphasis">({{ t('legalReview.versionOf', { d: a.version_date || '—' }) }})</span>
              <a
                v-if="a.legifrance_url || a.url"
                :href="a.legifrance_url || a.url"
                target="_blank"
                rel="noopener"
                class="ms-1"
              >Légifrance</a>
            </div>
            <div
              v-if="a.excerpt"
              class="text-caption"
            >
              « {{ a.excerpt }} »
            </div>
          </div>
          <div
            v-if="list(legal.conditions).length || list(legal.exceptions).length"
            class="text-caption"
          >
            <span v-if="list(legal.conditions).length">{{ t('legalReview.conditions') }} : {{ list(legal.conditions).join(' ; ') }}. </span>
            <span v-if="list(legal.exceptions).length">{{ t('legalReview.exceptions') }} : {{ list(legal.exceptions).join(' ; ') }}.</span>
          </div>
        </template>
        <div class="text-overline mt-3">
          {{ t('legalReview.history') }}
        </div>
        <div
          v-for="(h, i) in version.history || []"
          :key="i"
          class="text-caption"
        >
          {{ t('legalReview.trail', { at: (h.at || '').slice(0, 10), by: h.by || '—', d: t(`marketRules.decision.${h.decision}`), note: h.note || '' }) }}{{ h.source_checked ? ` · ${t('legalReview.checked')}` : '' }}
        </div>
        <div
          v-if="!(version.history || []).length"
          class="text-caption text-medium-emphasis"
        >
          {{ t('legalReview.noDecision') }}
        </div>

        <template v-if="canReview && version.review_status !== 'validated'">
          <VDivider class="my-4" />
          <VRadioGroup
            v-model="form.decision"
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
            v-model="form.note"
            rows="2"
            :label="t('marketRules.reviewNote')"
            data-test="jd-market-review-note"
          />
          <VCheckbox
            v-if="form.decision === 'validated'"
            v-model="form.source_checked"
            density="compact"
            :label="t('legalReview.sourceChecked')"
            data-test="jd-market-review-checked"
          />
        </template>
      </VCardText>
      <VCardActions v-if="canReview && version && version.review_status !== 'validated'">
        <VSpacer />
        <VBtn
          color="primary"
          :loading="saving"
          :disabled="form.note.trim().length < 10 || (form.decision === 'validated' && !form.source_checked)"
          data-test="jd-market-review-confirm"
          @click="submit"
        >
          {{ t('marketRules.legalReview') }}
        </VBtn>
      </VCardActions>
    </VCard>
  </VDialog>
</template>
