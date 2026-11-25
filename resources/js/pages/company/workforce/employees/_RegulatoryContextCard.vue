<script setup>
// C2 (ADR-907) — « Cadre de travail » : the regulatory context of a person at a date, in plain words. Each value says
// where it comes from (contract, amendment, company) and how sure it is (confirmed, proposed, free entry not verified,
// rule validated or to review). Five notions stay apart : the company's trade, the position, the convention, the regime
// and the access role. HR confirms a proposal once ; any other change is an amendment. Stock components only
// (VCard, AppDateField, AppStatusChip, VBtn).
import AppStatusChip from '@/components/app/AppStatusChip.vue'
import { $api } from '@/utils/api'
import { useCan } from '@/composables/useCan'
import { useAppToast } from '@/composables/useAppToast'

const props = defineProps({ employee: { type: Object, required: true } })
const emit = defineEmits(['updated'])
const { t, locale } = useI18n()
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
const BASIS = { confirmed: ['success', 'c2.status.confirmed'], proposed: ['warning', 'c2.status.proposed'], to_complete: ['warning', 'c2.status.toComplete'] }
const EST = { confirmed: ['success', 'c2.status.confirmed'], proposed_from_place: ['warning', 'c2.status.proposedFromPlace'], proposed_primary: ['warning', 'c2.status.proposedPrimary'], none: ['error', 'c2.status.noEstablishment'] }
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
const canConfirm = computed(() => can('workforce.contracts') && date.value === today)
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
            v-if="ctx.regime.time_basis_status === 'proposed' && canConfirm"
            size="small"
            variant="tonal"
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
          · {{ t('c2.noLegalCheck') }}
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
      </div>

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
            :label="t('c2.conventionRules', { v: ctx.convention.rules.validated, n: ctx.convention.rules.not_validated })"
          />
        </div>
        <div class="text-caption text-medium-emphasis">
          {{ originText(ctx.convention.origin) }} · {{ t('c2.neverFromTrade') }}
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
