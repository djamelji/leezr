<script setup>
import { useDisplay } from 'vuetify'
// ADR-922 — a compliance configuration as OPERATIONAL parameters : each value, where it comes from, whether it is applied
// (validated) or only shown (to verify / to decide), and the control of the software that really uses it. Shared by the
// Platform (what a company of the trade receives) and the Company (what it has) ; presentation only, no Platform word.
// ADR-930 : `canReview` shows the reviewer's direct access on a row to verify ; the `actions` slot lets a host add a row action
// ADR-934 : openGroups — the JobDomain shows every family folded
const props = defineProps({ openGroups: { type: Array, default: () => ['working_time'] }, data: { type: Object, default: null }, canReview: { type: Boolean, default: false } })
const emit = defineEmits(['review'])
const { smAndDown } = useDisplay() // ADR-931 : stacked rows on a phone (the table would hide the legal state)
const { locale } = useI18n()
const day = d => (d ? new Date(`${d}T12:00:00`).toLocaleDateString(locale.value, { day: 'numeric', month: 'short', year: 'numeric' }) : '')
const { t, te } = useI18n()
const GROUPS = ['working_time', 'overtime', 'night', 'sunday_holiday', 'leave', 'contracts', 'pay', 'classification']
// ADR-924 — applied = legally validated rule used by a control ; provided = validated, no control ; own = the company's
// setting ; software_default = a value of Leezr, never a legal rule
const STATUS = { applied: 'success', provided: 'info', own: 'primary', software_default: 'secondary', to_review: 'warning', to_decide: 'error', not_set: 'secondary' }
const SOURCE = { law: 'info', convention: 'primary', own: 'warning', default: 'secondary' }

const label = p => p.label ? (p.label.charAt(0).toUpperCase() + p.label.slice(1))
  : te(`hrSettings.rules.${p.key}`) ? t(`hrSettings.rules.${p.key}`) : te(`workingTime.f.${p.key}`) ? t(`workingTime.f.${p.key}`) : te(`complianceConfig.param.${p.key}`) ? t(`complianceConfig.param.${p.key}`) : p.key

const unit = u => t(`complianceConfig.unit.${u}`, u)

const value = p => {
  const v = p.value
  if (v === null || v === undefined) return '—'
  if (p.key === 'overtime_scale') return v.length ? v.map(x => `${x.from_hours} h${x.to_hours ? `–${x.to_hours} h` : '+'} : +${x.rate_percent} %`).join(' · ') : '—'
  // ADR-930 — leave, notice and threshold shapes
  if (p.key === 'leave_reference_period') return t('complianceConfig.periodStart', { d: v.start })
  if (p.key === 'leave_rounding') return t('complianceConfig.roundingUp')
  if (p.key === 'leave_accrual_suspension') return t('complianceConfig.accrualRules', { reduced: (v.reduced || []).map(r => `${r.days_per_month} j/mois (${t(`absencePolicy.categories.${r.category}`, r.category)})`).join(', ') })
  if (p.key === 'dismissal_notice_min') return (v.tiers || []).map(x => t('complianceConfig.noticeTier', { from: x.from_months, to: x.to_months ?? '…', m: x.months })).join(' · ')
  if (p.key === 'annual_leave_seniority') return (v.tiers || []).map(x => t('complianceConfig.seniorityTier', { y: x.min_years, d: x.days })).join(' · ')
  // ADR-925 — legal referential shapes
  if (Array.isArray(v.tranches) && v.tranches[0]?.up_to_percent !== undefined) return v.tranches.map(x => `≤ ${x.up_to_percent} % : +${x.rate_bps / 100} %`).join(' · ')
  if (v.applicable === false) return [t('complianceConfig.noPremium'), ...(v.exceptions || []).map(e => `${e.date ? t(`complianceConfig.date.${e.date}`) : t(`complianceConfig.case.${e.case}`)} : +${e.rate_bps / 100} %`)].join(' · ')
  if (Array.isArray(v.beyond_quota)) return v.beyond_quota.map(b => b.max_headcount ? t('complianceConfig.upToHeadcount', { n: b.max_headcount, p: b.percent }) : t('complianceConfig.aboveHeadcount', { n: b.min_headcount - 1, p: b.percent })).join(' · ')
  if (v.period_hours) return t('complianceConfig.nightWorker', { d: v.daily_night_hours, w: v.times_per_week, h: v.period_hours, m: v.period_months })
  if (v.date) return t(`complianceConfig.date.${v.date}`)
  if (v.day) return t(`complianceConfig.day.${v.day}`)
  if (v.amount !== undefined && v.unit) return `${v.amount} ${unit(v.unit)}${v.weeks ? ` · ${t('complianceConfig.overWeeks', { n: v.weeks })}` : ''}`
  if (p.key === 'trial_period') return `${v.max.value} ${unit(v.max.unit)}${v.prepared ? ` · ${t('complianceConfig.prepared')}` : ''}`
  if (p.key.startsWith('notice_')) return `${v.value} ${unit(v.unit)}`
  if (p.key.startsWith('event:')) return `${v.days} ${t('complianceConfig.days')}${v.min_seniority_months ? ` · ${t('complianceConfig.seniority', { n: v.min_seniority_months })}` : ''}`
  if (p.key === 'annual_leave') return t('complianceConfig.paidLeave', { o: v.equivalent.ouvrables, w: v.equivalent.ouvres, d: v.work_days }) + (v.company_basis ? ` · ${t('complianceConfig.paidLeaveBasis.' + v.company_basis)}` : '') // ADR-926
  if (p.key === 'minimum_wage') return t('complianceConfig.tables', { v: v.validated, n: v.tables })
  if (p.key === 'functions') return t('complianceConfig.functions', { n: v.count })
  if (typeof v === 'boolean') return v ? t('common.yes') : t('common.no')
  if (typeof v === 'string' && te(`complianceConfig.enum.${v}`)) return t(`complianceConfig.enum.${v}`)
  if (typeof v === 'object') return JSON.stringify(v).slice(0, 60)

  return v
}

const rows = g => props.data?.groups?.[g] || []
</script>

<template>
  <div data-test="compliance-configuration">
    <VAlert
      v-if="data"
      :type="data.summary.guaranteed ? 'success' : 'warning'"
      variant="tonal"
      density="compact"
      class="mb-4"
      data-test="compliance-summary"
    >
      {{ t(data.summary.guaranteed ? 'complianceConfig.guaranteed' : 'complianceConfig.notGuaranteed', { a: data.summary.applied, r: data.summary.to_review + data.summary.to_decide }) }}
      <span
        v-if="data.summary.software_default"
        data-test="compliance-software-defaults"
      >
        {{ t('complianceConfig.softwareDefaults', { n: data.summary.software_default }) }}
      </span>
    </VAlert>
    <VExpansionPanels
      v-if="data"
      multiple
      :model-value="openGroups"
    >
      <VExpansionPanel
        v-for="g in GROUPS.filter(x => rows(x).length)"
        :key="g"
        :value="g"
        :data-test="`compliance-group-${g}`"
      >
        <VExpansionPanelTitle>
          <span class="font-weight-medium">{{ t(`complianceConfig.group.${g}`) }}</span>
          <VChip
            size="x-small"
            label
            variant="tonal"
            color="success"
            class="ms-3"
          >
            {{ t('complianceConfig.appliedCount', { n: rows(g).filter(r => r.status === 'applied').length }) }}
          </VChip>
          <VChip
            v-if="rows(g).some(r => r.status === 'to_review' || r.status === 'to_decide')"
            size="x-small"
            label
            variant="tonal"
            color="warning"
            class="ms-1"
          >
            {{ t('complianceConfig.toVerifyCount', { n: rows(g).filter(r => r.status === 'to_review' || r.status === 'to_decide').length }) }}
          </VChip>
          <VChip
            v-if="rows(g).some(r => r.status === 'software_default')"
            size="x-small"
            label
            variant="tonal"
            class="ms-1"
          >
            {{ t('complianceConfig.defaultCount', { n: rows(g).filter(r => r.status === 'software_default').length }) }}
          </VChip>
          <VChip
            v-if="rows(g).some(r => r.status === 'not_set')"
            size="x-small"
            label
            variant="tonal"
            color="error"
            class="ms-1"
          >
            {{ t('complianceConfig.missingCount', { n: rows(g).filter(r => r.status === 'not_set').length }) }}
          </VChip>
        </VExpansionPanelTitle>
        <VExpansionPanelText>
          <VList
            v-if="smAndDown"
            density="compact"
            class="pa-0"
          >
            <VListItem
              v-for="p in rows(g)"
              :key="p.key"
              class="px-0 border-b"
              :data-test="`compliance-param-${p.key}`"
            >
              <VListItemTitle class="text-wrap font-weight-medium">
                {{ label(p) }}
              </VListItemTitle>
              <div class="text-body-2">
                {{ value(p) }}
              </div>
              <div
                v-if="p.reference || p.effective_from"
                class="text-caption text-medium-emphasis text-wrap"
              >
                {{ [p.reference, p.effective_from ? t('complianceConfig.since', { d: day(p.effective_from) }) : null].filter(Boolean).join(' · ') }}
              </div>
              <div class="d-flex flex-wrap gap-1 mt-1">
                <VChip
                  v-if="p.source && !['own', 'software_default'].includes(p.status)"
                  size="x-small"
                  label
                  variant="tonal"
                  :color="SOURCE[p.source]"
                >
                  {{ t(`complianceConfig.source.${p.source}`) }}
                </VChip>
                <VChip
                  size="x-small"
                  label
                  variant="tonal"
                  :color="STATUS[p.status]"
                >
                  {{ t(`complianceConfig.status.${p.status}`) }}
                </VChip>
              </div>
              <div
                v-if="p.why"
                class="text-caption text-medium-emphasis"
              >
                {{ t(`complianceConfig.why.${p.why}`, p.why) }}
              </div>
              <div
                v-if="p.receives"
                class="text-caption font-weight-medium"
                :data-test="`compliance-receives-${p.key}`"
              >
                {{ t(`complianceConfig.receives.${p.receives}`) }}
              </div>
              <div
                v-if="p.controls?.length"
                class="text-caption text-medium-emphasis"
              >
                {{ t('complianceConfig.controlledBy', { list: p.controls.map(c => t(`complianceConfig.control.${c}`)).join(', ') }) }}
              </div>
              <VBtn
                v-if="canReview && p.review"
                size="x-small"
                variant="text"
                color="primary"
                class="px-0"
                prepend-icon="tabler-gavel"
                @click="emit('review', { ...p.review, label: label(p) })"
              >
                {{ t('complianceConfig.review') }}
              </VBtn>
              <slot
                name="actions"
                :p="p"
              />
            </VListItem>
          </VList>
          <VTable
            v-else
            density="compact"
          >
            <thead>
              <tr>
                <th>{{ t('complianceConfig.col.param') }}</th>
                <th>{{ t('complianceConfig.col.value') }}</th>
                <th>{{ t('complianceConfig.col.status') }}</th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="p in rows(g)"
                :key="p.key"
                :data-test="`compliance-param-${p.key}`"
              >
                <td>{{ label(p) }}</td>
                <td class="text-body-2">
                  {{ value(p) }}
                  <div
                    v-if="p.reference || p.effective_from"
                    class="text-caption text-medium-emphasis"
                  >
                    {{ [p.reference, p.effective_from ? t('complianceConfig.since', { d: day(p.effective_from) }) : null].filter(Boolean).join(' · ') }}
                  </div>
                </td>
                <td>
                  <!-- ADR-930 : origin, legal state, effective control and the reviewer's access, in one cell (readable on a phone) -->
                  <VChip
                    v-if="p.source && !['own', 'software_default'].includes(p.status)"
                    size="x-small"
                    label
                    variant="tonal"
                    class="me-1 mb-1"
                    :color="SOURCE[p.source]"
                  >
                    {{ t(`complianceConfig.source.${p.source}`) }}
                  </VChip>
                  <VChip
                    size="x-small"
                    label
                    variant="tonal"
                    :color="STATUS[p.status]"
                    :title="p.why ? t(`complianceConfig.why.${p.why}`) : (p.reference || '')"
                  >
                    {{ t(`complianceConfig.status.${p.status}`) }}
                  </VChip>
                  <div
                    v-if="p.why"
                    class="text-caption text-medium-emphasis"
                  >
                    {{ t(`complianceConfig.why.${p.why}`, p.why) }}
                  </div>
                  <div
                    v-if="p.receives"
                    class="text-caption font-weight-medium"
                    :data-test="`compliance-receives-${p.key}`"
                  >
                    {{ t(`complianceConfig.receives.${p.receives}`) }}
                  </div>
                  <VBtn
                    v-if="canReview && p.review"
                    size="x-small"
                    variant="text"
                    color="primary"
                    class="px-0"
                    prepend-icon="tabler-gavel"
                    :data-test="`compliance-review-${p.key}`"
                    @click="emit('review', { ...p.review, label: label(p) })"
                  >
                    {{ t('complianceConfig.review') }}
                  </VBtn>
                  <div
                    v-if="p.controls?.length"
                    class="text-caption text-medium-emphasis"
                  >
                    {{ t('complianceConfig.controlledBy', { list: p.controls.map(c => t(`complianceConfig.control.${c}`)).join(', ') }) }}
                  </div>
                  <slot
                    name="actions"
                    :p="p"
                  />
                </td>
              </tr>
            </tbody>
          </VTable>
        </VExpansionPanelText>
      </VExpansionPanel>
    </VExpansionPanels>
    <VProgressLinear
      v-else
      indeterminate
    />
  </div>
</template>
