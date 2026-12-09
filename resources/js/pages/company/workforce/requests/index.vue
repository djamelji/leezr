<script setup>
// ADR-869 → ADR-912 (U1) — « À décider » : one inbox of what THIS user may decide, in their perimeter (leave,
// timesheets, declarations, expenses, swaps, amendments, presence, punches to correct, documents to review, access to
// confirm). The list, the menu badge and the home block read the SAME store (GET /decisions) : one number everywhere.
// ADR-912 (U1) — reachable by address only with a decision right (the same set as the menu entry) : someone who
// decides nothing gets the 403 page, never an empty inbox ; the server still filters every row.
definePage({ meta: { module: 'workforce', anyPermission: ['workforce.leave_approve', 'workforce.timesheet_approve', 'workforce.timesheet_approve_team', 'workforce.time_manage', 'workforce.expenses_approve', 'workforce.planning_publish', 'workforce.planning_publish_team', 'workforce.contracts', 'documents.manage', 'roles.manage', 'workforce.leave_manage', 'workforce.manage', 'workforce.payroll_validate'] } })

import AppPageHeader from '@/components/app/AppPageHeader.vue'
import AppEmptyState from '@/components/app/AppEmptyState.vue'
import LiveIndicator from '@/components/app/LiveIndicator.vue'
import DecisionList from '@/components/workforce/DecisionList.vue'
import { useDecisionsStore } from '@/core/stores/decisions'
import { useAuthStore } from '@/core/stores/auth'
import { useCatalogText } from '@/composables/useCatalogText'

const { t } = useI18n()
const auth = useAuthStore()
const decisions = useDecisionsStore()
const { moduleName } = useCatalogText()
const route = useRoute()
const filter = ref(typeof route.query.type === 'string' ? route.query.type : 'all') // ADR-913 : home row → its kind

onMounted(() => { decisions.ensure(auth.currentCompanyId); decisions.load() })

// P1-4 — a forgotten clock-out followed by the presence engine is a punch to correct too : one group
const group = i => (i.type === 'presence_incident' && i.summary?.kind === 'missing_clock_out' ? 'time_correction' : i.type)
const weight = i => Math.max(1, Number(i.weight) || 1) // a grouped row counts the decisions it stands for
const countOf = k => decisions.items.filter(i => k === 'all' || group(i) === k).reduce((n, i) => n + weight(i), 0)
const types = computed(() => ['all', ...new Set(decisions.items.map(group))])
const shown = computed(() => (filter.value === 'all' ? decisions.items : decisions.items.filter(i => group(i) === filter.value)))
const partialModules = computed(() => decisions.unavailable.map(k => moduleName(k, k)).join(', '))
</script>

<template>
  <div>
    <AppPageHeader
      :title="t('requests.title')"
      :description="t('requests.subtitle')"
    >
      <template #actions>
        <LiveIndicator />
      </template>
    </AppPageHeader>

    <VAlert
      v-if="decisions.partial"
      type="info"
      variant="tonal"
      density="compact"
      class="mb-4"
      data-test="requests-partial"
    >
      {{ t('requests.partial', { modules: partialModules }) }}
    </VAlert>

    <VCard class="lzr-card lzr-card--flat">
      <div class="d-flex flex-wrap gap-2 pa-4">
        <VChip
          v-for="k in types"
          :key="k"
          :color="filter === k ? 'primary' : undefined"
          :variant="filter === k ? 'flat' : 'tonal'"
          size="small"
          :data-test="`requests-filter-${k}`"
          @click="filter = k"
        >
          {{ t(`requests.types.${k}`) }} · {{ countOf(k) }}
        </VChip>
      </div>
      <VDivider />

      <VCardText v-if="decisions.state === 'loading' || decisions.state === 'idle'">
        <VSkeletonLoader type="list-item-two-line@4" />
      </VCardText>
      <VCardText v-else-if="decisions.state === 'error'">
        <VAlert
          type="error"
          variant="tonal"
        >
          {{ decisions.error || t('common.error') }}
          <template #append>
            <VBtn
              variant="text"
              size="small"
              @click="decisions.load()"
            >
              {{ t('common.retry') }}
            </VBtn>
          </template>
        </VAlert>
      </VCardText>
      <AppEmptyState
        v-else-if="!shown.length"
        icon="tabler-circle-check"
        :title="t('requests.empty')"
        data-test="requests-empty"
      />
      <DecisionList
        v-else
        :items="shown"
      />
    </VCard>
  </div>
</template>
