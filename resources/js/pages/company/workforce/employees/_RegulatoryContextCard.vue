<script setup>
// C2 (ADR-907) — « Cadre de travail » : the regulatory context of a person at a date, in plain words. Each value says
// where it comes from (contract, amendment, company) and how sure it is (confirmed, proposed, free entry not verified,
// rule validated or to review). Five notions stay apart : the company's trade, the position, the convention, the regime
// and the access role. HR confirms a proposal once ; any other change is an amendment. Stock components only
// (VCard, AppDateField, AppStatusChip, VBtn).
import AppStatusChip from '@/components/app/AppStatusChip.vue'
import ConventionPopulationPanel from './_ConventionPopulationPanel.vue'
import { $api } from '@/utils/api'
import { useCan } from '@/composables/useCan'
import { useAppToast } from '@/composables/useAppToast'

const props = defineProps({ employee: { type: Object, required: true } })
const emit = defineEmits(['updated'])
const { t, te, locale } = useI18n()
const { can } = useCan()
const { toast } = useAppToast()

const pad = v => String(v).padStart(2, '0')
const today = (() => { const d = new Date(); return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}` })()
const date = ref(today)
const ctx = ref(null)
const loading = ref(false)
async function load() {
  loading.value = true
  try { ctx.value = await $api(`/workforce/employees/${props.employee.id}/regulatory-context`, { query: { date: date.value || today } }) }
  catch { ctx.value = null }
  finally { loading.value = false }
}
onMounted(load)
watch(date, load)
watch(() => props.employee.contracts, load, { deep: true })

const day = d => (d ? new Date(`${d}T12:00:00`).toLocaleDateString(locale.value, { day: 'numeric', month: 'long', year: 'numeric' }) : '')
const originText = o => {
  if (!o)
    return ''
  if (o.kind === 'amendment')
    return t('c2.origin.amendment', { date: day(o.date) })
  if (o.kind === 'contract')
    return t('c2.origin.contract', { date: day(o.date) })

  return t(`c2.origin.${o.kind}`)
}
const regimeText = computed(() => {
  const r = ctx.value?.regime
  if (!r)
    return ''
  const parts = [t(`employees.workModels.${r.work_model_key}`)]
  if (r.work_model_key === 'horaire' && r.time_basis)
    parts.push(t(`c2.timeBasis.${r.time_basis}`))
  if (r.work_model_key === 'forfait_jours')
    parts.push(r.forfait_days ? t('c2.daysPerYear', { n: r.forfait_days }) : t('c2.forfaitDaysMissing'))
  else if (r.weekly_hours !== null)
    parts.push(t('c2.hoursPerWeek', { n: Number(r.weekly_hours).toLocaleString(locale.value) }))

  return parts.join(' · ')
})
const BASIS = { confirmed: ['success', 'c2.status.confirmed'], deduced: ['info', 'c2.status.deducedFromHours'], proposed: ['warning', 'c2.status.proposed'], to_complete: ['warning', 'c2.status.toComplete'] }
const EST = { confirmed: ['success', 'c2.status.confirmed'], deduced_single: ['info', 'c2.status.deducedSingle'], proposed_from_place: ['warning', 'c2.status.proposedFromPlace'], proposed_primary: ['warning', 'c2.status.proposedPrimary'], none: ['error', 'c2.status.noEstablishment'] }
const ruleStatus = r => (r?.review_status === 'validated' ? ['success', 'c2.rule.validated'] : r?.review_status === 'to_review' ? ['warning', 'c2.rule.toReview'] : ['secondary', 'c2.rule.inherited'])

const busy = ref(false)
async function confirm(terms) {
  busy.value = true
  try {
    await $api(`/workforce/employees/${props.employee.id}/contracts/${ctx.value.contract.id}/confirm-terms`, { method: 'POST', body: terms })
    toast(t('c2.confirmed'), 'success')
    await load()
    emit('updated')
  }
  catch (e) { toast(Object.values(e?.data?.errors || {})[0]?.[0] || e?.data?.message || t('common.error'), 'error') }
  finally { busy.value = false }
}
async function fromHeadOffice() {
  busy.value = true
  try {
    await $api('/workforce/establishments/from-head-office', { method: 'POST' })
    toast(t('c2.headOffice.created'), 'success')
    await load()
    emit('updated')
  }
  catch (e) { toast(Object.values(e?.data?.errors || {})[0]?.[0] || e?.data?.message || t('common.error'), 'error') }
  finally { busy.value = false }
}

const canConfirm = computed(() => can('workforce.contracts') && date.value === today)

// C2.1 — normalized category : the free text is kept, HR confirms its correspondence once
const refChoice = ref(null)
watch(ctx, c => { refChoice.value = c?.classification?.reference_proposal?.id ?? null })
const refItems = computed(() => (ctx.value?.classification?.choices || []).map(c => ({ value: c.id, title: c.convention ? c.label : `${c.label} · ${t('c21.marketLevel')}` })))
const REF = { confirmed: ['success', 'c21.ref.confirmed'], not_needed: ['secondary', 'c21.ref.notNeeded'], proposed: ['warning', 'c21.ref.proposed'], to_map: ['warning', 'c21.ref.toMap'], none_published: ['secondary', 'c21.ref.nonePublished'] }

// C2.1 — each provision of the convention, for THIS person : applied, excluded, unverifiable, conflict, not validated
const OUTCOME = { applied: 'success', not_validated: 'secondary', not_concerned: 'secondary', conflict: 'error', unverifiable: 'warning' }
const VERDICT = { concerned: 'success', excluded: 'secondary', unverifiable: 'warning' }
const showProvisions = ref(false)
// ADR-950.2 (F) — never an internal key on screen : `salary_minimum.prestations_logistiques.hourly.2` reads
// « Salaire minimum conventionnel — prestations logistiques · horaire · (2) » ; unknown families say « Disposition »
const ruleLabel = k => {
  if (te(`c21.ruleKeys.${k}`))
    return t(`c21.ruleKeys.${k}`)
  const [base, ...rest] = String(k).split('.')
  const name = te(`c21.ruleKeys.${base}`) ? t(`c21.ruleKeys.${base}`) : (te(`complianceConfig.param.${base}`) ? t(`complianceConfig.param.${base}`) : t('c21.ruleParts.other'))
  const extra = rest.map(x => (/^\d+$/.test(x) ? `(${x})` : (te(`c21.ruleParts.${x}`) ? t(`c21.ruleParts.${x}`) : (ctx.value?.scope_labels?.[x] || x.replace(/_/g, ' '))))).join(' · ')

  return extra ? `${name} — ${extra}` : name
}
const popText = pop => {
  if (!pop)
    return t('c21.everyone')
  const label = k => (ctx.value?.classification?.choices || []).find(c => c.key === k)?.label || k

  return Object.entries(pop).map(([d, v]) => `${t(`c21.dims.${d}`)} : ${v.map(x => d === 'categories' ? label(x) : (te(`c21.values.${x}`) ? t(`c21.values.${x}`) : x)).join(', ')}`).join(' · ')
}
const reasonText = c => c.reasons.map(r => (r.employee === null ? t('c21.reason.unknown', { dim: t(`c21.dims.${r.dimension}`) }) : t('c21.reason.other', { dim: t(`c21.dims.${r.dimension}`), v: te(`c21.values.${r.employee}`) ? t(`c21.values.${r.employee}`) : r.employee }))).join(' · ')
const valueText = v => (v && typeof v === 'object' ? (v.amount ?? Object.entries(v).map(([k, x]) => `${k} ${x}`).join(', ')) : String(v))
</script>

<template>
  <VCard
    v-if="ctx"
    variant="outlined"
    class="mb-6"
    data-test="regulatory-context"
  >
    <VCardItem>
      <VCardTitle class="d-flex align-center flex-wrap gap-2">
        <VIcon
          icon="tabler-scale"
          size="20"
        />
        <span>{{ t('c2.title') }}</span>
        <VSpacer />
        <div style="inline-size: 11rem;">
          <AppDateField
            v-model="date"
            :aria-label="t('c2.atDate')"
            density="compact"
            data-test="rc-date"
          />
        </div>
      </VCardTitle>
      <VCardSubtitle class="text-wrap">
        {{ t('c2.subtitle') }}
      </VCardSubtitle>
    </VCardItem>
    <VCardText v-if="!ctx.contract">
      <VAlert
        type="info"
        variant="tonal"
        density="compact"
      >
        {{ t('c2.noContract', { date: day(ctx.date) }) }}
      </VAlert>
    </VCardText>
    <VCardText
      v-else
      class="d-flex flex-column gap-4"
    >
      <!-- ADR-954 (S) — one honest coverage state for the frame, never « compliant » (replaces the per-line « no legal check ») -->
      <VAlert
        v-if="ctx.coverage && (ctx.coverage.market === 'indicative' || ['pending', 'partial'].includes(ctx.coverage.convention))"
        type="info"
        variant="tonal"
        density="compact"
        data-test="rc-coverage"
      >
        <div class="font-weight-medium">
          {{ t('c2.coverage.title') }}
        </div>
        <div class="text-body-2">
          {{ t(ctx.coverage.market === 'indicative' ? 'c2.coverage.marketIndicative' : 'c2.coverage.marketValidated') }} <template v-if="ctx.coverage.convention === 'pending'">
            {{ t('c2.coverage.conventionPendingLong') }}
          </template><template v-else-if="ctx.coverage.convention === 'partial'">
            {{ t('c2.coverage.conventionPartial') }}
          </template>
          {{ t('c2.coverage.noGuarantee') }}
        </div>
      </VAlert>
      <!-- ADR-928 : who the person is for the convention (deduced / confirmed / to complete when needed) -->
      <ConventionPopulationPanel
        :rows="ctx.population || []"
        :can-confirm="canConfirm"
        :busy="busy"
        @confirm="confirm"
      />
      <!-- regime -->
      <div data-test="rc-regime">
        <div class="text-caption text-medium-emphasis">
          {{ t('c2.labels.regime') }}
        </div>
        <div class="d-flex align-center flex-wrap gap-2">
          <span class="font-weight-medium">{{ regimeText }}</span>
          <AppStatusChip
            v-if="ctx.regime.time_basis_status"
            :tone="BASIS[ctx.regime.time_basis_status][0]"
            :label="t(BASIS[ctx.regime.time_basis_status][1])"
          />
          <VBtn
            v-if="['proposed', 'deduced'].includes(ctx.regime.time_basis_status) && canConfirm"
            size="small"
            :variant="ctx.regime.time_basis_status === 'deduced' ? 'text' : 'tonal'"
            :loading="busy"
            data-test="rc-confirm-regime"
            @click="confirm({ time_basis: ctx.regime.time_basis })"
          >
            {{ t('c2.confirm') }}
          </VBtn>
        </div>
        <div class="text-caption text-medium-emphasis">
          {{ originText(ctx.regime.hours_origin || ctx.regime.origin) }}<template v-if="ctx.rules.weekly_hours_reference && ctx.regime.work_model_key !== 'forfait_jours'">
            · {{ t('c2.reference', { n: ctx.rules.weekly_hours_reference.value }) }}
            <AppStatusChip
              :tone="ruleStatus(ctx.rules.weekly_hours_reference)[0]"
              :label="t(ruleStatus(ctx.rules.weekly_hours_reference)[1])"
              size="x-small"
            />
          </template>
        </div>
      </div>

      <!-- classification -->
      <div data-test="rc-classification">
        <div class="text-caption text-medium-emphasis">
          {{ t('c2.labels.classification') }}
        </div>
        <div class="d-flex align-center flex-wrap gap-2">
          <span class="font-weight-medium">
            <template v-if="ctx.classification.status === 'empty'">{{ t('c2.classificationEmpty') }}</template>
            <template v-else>{{ [ctx.classification.category, ctx.classification.coefficient && t('c2.coefficient', { c: ctx.classification.coefficient }), ctx.classification.label].filter(Boolean).join(' · ') }}</template>
          </span>
          <AppStatusChip
            :tone="ctx.classification.status === 'empty' ? 'warning' : 'secondary'"
            :label="ctx.classification.status === 'empty' ? t('c2.status.toComplete') : t('c2.status.unverified')"
          />
        </div>
        <!-- C2.1 — normalized category (what conventional populations target) -->
        <div
          class="d-flex align-center flex-wrap gap-2 mt-1"
          data-test="rc-category-ref"
        >
          <span class="text-body-2">{{ t('c21.reference') }} :</span>
          <span
            v-if="ctx.classification.reference"
            class="font-weight-medium"
          >{{ ctx.classification.reference.label }}</span>
          <AppStatusChip
            :tone="REF[ctx.classification.reference_status][0]"
            :label="t(REF[ctx.classification.reference_status][1])"
          />
          <template v-if="!ctx.classification.reference && refItems.length && canConfirm">
            <div style="min-inline-size: 14rem;">
              <AppSelect
                v-model="refChoice"
                :items="refItems"
                density="compact"
                :placeholder="t('c21.choose')"
                data-test="rc-category-ref-select"
              />
            </div>
            <VBtn
              size="small"
              variant="tonal"
              :disabled="!refChoice"
              :loading="busy"
              data-test="rc-confirm-category"
              @click="confirm({ category_ref_id: refChoice })"
            >
              {{ t('c2.confirm') }}
            </VBtn>
          </template>
        </div>
        <div class="text-caption text-medium-emphasis">
          {{ t('c21.referenceHint') }}
        </div>
      </div>

      <!-- ADR-954.6 — no establishment yet : ONE company-level question (never created silently) -->
      <VAlert
        v-if="ctx.establishment.status === 'none' && can('workforce.manage')"
        type="warning"
        variant="tonal"
        density="compact"
        data-test="rc-head-office-question"
      >
        <div class="text-body-2 mb-2">
          {{ t('c2.headOffice.question') }}
        </div>
        <div class="d-flex flex-wrap gap-2">
          <VBtn
            size="small"
            :loading="busy"
            data-test="rc-head-office-yes"
            @click="fromHeadOffice"
          >
            {{ t('c2.headOffice.yes') }}
          </VBtn>
          <VBtn
            size="small"
            variant="tonal"
            to="/company/workforce/organization/establishments"
          >
            {{ t('c2.headOffice.no') }}
          </VBtn>
        </div>
      </VAlert>
      <!-- establishment -->
      <div data-test="rc-establishment">
        <div class="text-caption text-medium-emphasis">
          {{ t('c2.labels.establishment') }}
        </div>
        <div class="d-flex align-center flex-wrap gap-2">
          <span class="font-weight-medium">{{ ctx.establishment.name || '—' }}</span>
          <span
            v-if="ctx.establishment.timezone"
            class="text-caption text-medium-emphasis"
          >{{ ctx.establishment.timezone }}<template v-if="ctx.market.subdivision"> · {{ ctx.market.subdivision }}</template></span>
          <AppStatusChip
            :tone="EST[ctx.establishment.status][0]"
            :label="t(EST[ctx.establishment.status][1])"
          />
          <VBtn
            v-if="['proposed_from_place', 'proposed_primary'].includes(ctx.establishment.status) && canConfirm"
            size="small"
            variant="tonal"
            :loading="busy"
            data-test="rc-confirm-establishment"
            @click="confirm({ establishment_id: ctx.establishment.id })"
          >
            {{ t('c2.confirm') }}
          </VBtn>
        </div>
        <div
          v-if="ctx.establishment.origin"
          class="text-caption text-medium-emphasis"
        >
          {{ originText(ctx.establishment.origin) }}
        </div>
      </div>

      <!-- convention -->
      <div data-test="rc-convention">
        <div class="text-caption text-medium-emphasis">
          {{ t('c2.labels.convention') }}
        </div>
        <div class="d-flex align-center flex-wrap gap-2">
          <span class="font-weight-medium">{{ ctx.convention.id ? `${ctx.convention.name} (IDCC ${ctx.convention.idcc})` : t('c2.noConvention') }}</span>
          <AppStatusChip
            v-if="ctx.convention.id"
            :tone="ctx.convention.rules.validated ? 'success' : 'secondary'"
            :label="ctx.convention.validated_rules ? t('c2.conventionRules', { v: ctx.convention.rules.validated, n: ctx.convention.rules.not_validated }) : t('c2.coverage.conventionPending')"
          />
        </div>
        <div class="text-caption text-medium-emphasis">
          {{ originText(ctx.convention.origin) }}<template v-if="ctx.convention.origin?.activity">
            · {{ t('c21.activity', { a: ctx.convention.origin.activity }) }}
          </template><template v-if="ctx.convention.origin?.reason">
            · {{ t('c21.reasonLabel', { r: ctx.convention.origin.reason }) }}
          </template> · {{ t('c2.neverFromTrade') }}
        </div>
      </div>

      <!-- C2.1 — the convention's provisions, for this person : why each applies, is excluded or cannot be verified -->
      <div
        v-if="ctx.provisions?.length && ctx.convention.validated_rules > 0"
        data-test="rc-provisions"
      >
        <div class="d-flex align-center flex-wrap gap-2">
          <div class="text-caption text-medium-emphasis">
            {{ t('c21.provisions', { n: ctx.provisions.length }) }}
          </div>
          <VBtn
            size="small"
            variant="text"
            data-test="rc-provisions-toggle"
            @click="showProvisions = !showProvisions"
          >
            {{ showProvisions ? t('c21.hide') : t('c21.show') }}
          </VBtn>
        </div>
        <div class="d-flex flex-wrap gap-2 mb-1">
          <AppStatusChip
            v-for="pv in ctx.provisions"
            :key="`${pv.domain}-${pv.rule_key}`"
            :tone="OUTCOME[pv.outcome]"
            :label="`${ruleLabel(pv.rule_key)} : ${t(`c21.outcome.${pv.outcome}`)}`"
            :data-test="`rc-provision-${pv.rule_key}`"
          />
        </div>
        <div
          v-if="showProvisions"
          class="d-flex flex-column gap-3"
        >
          <div
            v-for="pv in ctx.provisions"
            :key="`d-${pv.domain}-${pv.rule_key}`"
            class="rc-provision"
          >
            <div class="font-weight-medium text-body-2">
              {{ ruleLabel(pv.rule_key) }} — {{ t(`c21.outcomeLong.${pv.outcome}`) }}
            </div>
            <div
              v-for="cand in pv.candidates"
              :key="cand.rule_id"
              class="d-flex align-center flex-wrap gap-2 text-caption"
            >
              <AppStatusChip
                :tone="VERDICT[cand.verdict]"
                :label="t(`c21.verdict.${cand.verdict}`)"
                size="x-small"
              />
              <span>{{ popText(cand.population) }}<template v-if="cand.annex"> · {{ cand.annex }}</template></span>
              <span class="text-medium-emphasis">· {{ t('c21.valueIs', { v: valueText(cand.value) }) }} · {{ t(`c21.review.${cand.review_status}`) }}</span>
              <span
                v-if="cand.reasons.length"
                class="text-medium-emphasis"
              >· {{ reasonText(cand) }}</span>
              <AppStatusChip
                v-if="cand.selected"
                tone="primary"
                :label="t('c21.selected')"
                size="x-small"
              />
            </div>
          </div>
          <div class="text-caption text-medium-emphasis">
            {{ t('c21.rulesNote') }}
          </div>
        </div>
      </div>

      <VDivider />
      <!-- the notions that carry no regulatory effect, shown apart -->
      <div
        class="d-flex flex-wrap gap-6 text-body-2"
        data-test="rc-apart"
      >
        <div>
          <div class="text-caption text-medium-emphasis">
            {{ t('c2.labels.position') }}
          </div>
          {{ ctx.position?.title || '—' }}
        </div>
        <div>
          <div class="text-caption text-medium-emphasis">
            {{ t('c2.labels.access') }}
          </div>
          {{ ctx.access.role || (ctx.access.has_account ? '—' : t('c2.noAccount')) }} <span class="text-caption text-medium-emphasis">· {{ t('c2.noRegulatoryEffect') }}</span>
        </div>
        <div>
          <div class="text-caption text-medium-emphasis">
            {{ t('c2.labels.trade') }}
          </div>
          {{ ctx.trade.label || ctx.trade.key }} <span class="text-caption text-medium-emphasis">· {{ t('c2.tradeNoConvention') }}</span>
        </div>
      </div>
      <div class="text-caption text-medium-emphasis">
        {{ t('c2.changeByAmendment') }}
      </div>
    </VCardText>
  </VCard>
</template>

<style scoped>
.rc-provision { border-inline-start: 3px solid rgba(var(--v-theme-on-surface), .12); padding-inline-start: .75rem; }
</style>
