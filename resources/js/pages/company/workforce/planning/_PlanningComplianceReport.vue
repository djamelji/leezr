<script setup>
// C2.2 (ADR-907) — who, what, when, which rule (and where it comes from), what to do. Read only ; the server decides.
import { complianceSummary } from './usePlanningCompliance'

const props = defineProps({
  report: { type: Object, default: null },
})

const { t } = useI18n()
const summary = computed(() => complianceSummary(props.report))
const color = s => ({ blocking: 'error', approval: 'warning', warning: 'warning', info: 'info' })[s] ?? 'secondary'
const icon = s => ({ blocking: 'tabler-ban', approval: 'tabler-signature', warning: 'tabler-alert-triangle', info: 'tabler-info-circle' })[s] ?? 'tabler-point'
const statusColor = s => ({ blocking: 'error', approval: 'warning', warning: 'warning', unverified: 'info', compliant: 'success' })[s] ?? 'secondary'

const causeColor = c => ({ data: 'warning', rule: 'warning', interpretation: 'warning', validation: 'info', regime: 'secondary' })[c] ?? 'secondary'

// C2.2.1 — what was really checked and passed : said with the validation status of the values, never a certificate
const verifiedText = person => (person.verified ?? []).map(c => t(`planning.compliance.checks.${c}`)).join(', ')

const populationText = p => {
  if (!p?.population) return ''
  const parts = Object.entries(p.population).map(([dim, values]) => `${t(`planning.compliance.dim.${dim}`)} : ${values.join(', ')}`)

  return [parts.join(' · '), p.annex].filter(Boolean).join(' — ')
}
</script>

<template>
  <div
    v-if="report"
    data-test="compliance-report"
  >
    <!-- C2.2.1 — the Market's essential referential is missing : no checkbox lifts it, only the Platform completes it -->
    <VAlert
      v-if="summary.referential"
      type="error"
      variant="tonal"
      density="compact"
      class="mb-3"
      data-test="compliance-referential"
    >
      <div class="font-weight-medium">
        {{ t('planning.compliance.referentialTitle', { market: summary.market || '—' }) }}
      </div>
      <ul class="text-caption ps-4">
        <li
          v-for="m in summary.referentialMissing"
          :key="m.key"
        >
          {{ m.message }}
        </li>
      </ul>
      <div class="text-caption">
        {{ t('planning.compliance.referentialHint') }}
      </div>
    </VAlert>
    <div
      v-for="person in summary.people"
      :key="person.employee_id"
      class="mb-4"
      :data-test="`compliance-person-${person.employee_id}`"
    >
      <div class="d-flex align-center gap-2 mb-2">
        <span class="text-body-1 font-weight-medium">{{ person.name }}</span>
        <VChip
          size="x-small"
          label
          :color="statusColor(person.status)"
        >
          {{ t(`planning.compliance.status.${person.status}`) }}
        </VChip>
      </div>
      <VList
        density="compact"
        class="py-0"
      >
        <VListItem
          v-for="(f, i) in person.findings"
          :key="i"
          class="px-0 align-start"
          :data-test="`compliance-finding-${f.check}`"
        >
          <template #prepend>
            <VIcon
              :icon="icon(f.severity)"
              :color="color(f.severity)"
              size="20"
              class="me-2 mt-1"
            />
          </template>
          <div class="text-body-2 text-high-emphasis">
            {{ f.message }}
          </div>
          <div class="text-caption text-medium-emphasis">
            {{ f.rule.label }} · {{ f.rule.origin }}<template v-if="f.rule.reference">
              · {{ f.rule.reference }}
            </template>
            <VChip
              v-if="f.rule.review_status"
              size="x-small"
              label
              class="ms-1"
              :color="f.rule.review_status === 'validated' ? 'success' : 'warning'"
            >
              {{ t(`planning.compliance.review.${f.rule.review_status === 'validated' ? 'validated' : 'to_review'}`) }}
            </VChip>
          </div>
          <div
            v-if="f.rule.population"
            class="text-caption text-medium-emphasis"
          >
            {{ t('planning.compliance.population') }} : {{ populationText(f.rule.population) }}
          </div>
          <div class="text-caption mt-1">
            <span class="font-weight-medium">{{ t('planning.compliance.action') }} :</span> {{ f.action }}
          </div>
          <div
            v-if="f.rule.derogation"
            class="text-caption text-medium-emphasis"
          >
            {{ f.rule.derogation }}
          </div>
        </VListItem>
      </VList>
      <div
        v-if="(person.verified ?? []).length"
        class="text-caption text-medium-emphasis mt-1"
        :data-test="`compliance-verified-${person.employee_id}`"
      >
        {{ t('planning.compliance.verified') }} : {{ verifiedText(person) }}<template v-if="!person.validated_only">
          ({{ t('planning.compliance.verifiedToReview') }})
        </template>
      </div>
      <div
        v-for="(c, i) in (person.calendar_missing ?? [])"
        :key="`cal-${i}`"
        class="text-caption text-medium-emphasis mt-1"
      >
        <VIcon
          icon="tabler-calendar-off"
          size="14"
          class="me-1"
        />{{ c }}
      </div>
      <VExpansionPanels
        v-if="person.unverifiable.length"
        variant="accordion"
        class="mt-1"
      >
        <VExpansionPanel elevation="0">
          <VExpansionPanelTitle class="text-caption py-1 px-2 min-h-0">
            {{ t('planning.compliance.unverifiable', { n: person.unverifiable.length }) }}
          </VExpansionPanelTitle>
          <VExpansionPanelText>
            <ul class="text-caption ps-4">
              <li
                v-for="u in person.unverifiable"
                :key="u.key"
                class="mb-1"
                :data-test="`compliance-unverifiable-${u.cause}`"
              >
                <VChip
                  size="x-small"
                  label
                  :color="causeColor(u.cause)"
                  class="me-1"
                >
                  {{ t(`planning.compliance.causes.${u.cause}`) }}
                </VChip>
                <VChip
                  v-if="u.critical"
                  size="x-small"
                  label
                  color="error"
                  variant="outlined"
                  class="me-1"
                >
                  {{ t('planning.compliance.critical') }}
                </VChip>
                {{ u.message }}
              </li>
            </ul>
          </VExpansionPanelText>
        </VExpansionPanel>
      </VExpansionPanels>
    </div>
  </div>
</template>
