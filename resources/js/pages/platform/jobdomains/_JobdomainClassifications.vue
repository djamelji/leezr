<script setup>
// ADR-919 (JobDomain finishing) — JobDomain › Fonctions : the classifications of the conventions this trade works with,
// read from the SHARED legal referential (never copied). Per professional category : levels (coefficient) and the job
// titles they name. Only LEGALLY VALIDATED classifications become functions of a company (ConventionPresetApplier) ;
// the others are shown « à revoir » and are never applied.
import AppStatusChip from '@/components/app/AppStatusChip.vue'
import { $platformApi } from '@/utils/platformApi'
import { usePlatformAuthStore } from '@/core/stores/platformAuth'

const props = defineProps({ ids: { type: Array, default: () => [] } })
const { t } = useI18n()
const legal = ref(null)
const failed = ref(false)

onMounted(async () => {
  // the shared legal referential is read with a Market right or the reviewer right : not asked otherwise
  if (!['view_markets', 'manage_markets', 'publish_market_rules', 'review_market_rules_legal'].some(k => usePlatformAuthStore().hasPermission(k))) { failed.value = true; return }
  try { legal.value = await $platformApi('/rule-governance/conventions') }
  catch { failed.value = true }
})

const conventions = computed(() => (legal.value?.conventions || []).filter(c => props.ids.includes(c.id)).map(c => {
  const rules = (c.rules || []).filter(r => r.rule_key === 'classification' || r.rule_key.startsWith('classification.'))
  const byCat = {}
  for (const r of rules) {
    for (const cat of (r.population?.categories || ['all'])) (byCat[cat] ||= []).push(r)
  }
  const label = k => (c.categories || []).find(x => x.key === k)?.label || (k === 'all' ? t('c21.everyone') : k)

  return { ...c, groups: Object.entries(byCat).map(([k, rs]) => ({ key: k, label: label(k), rules: rs,
    validated: rs.filter(r => r.review_status === 'validated').length,
    jobs: rs.filter(r => r.review_status === 'validated').flatMap(r => (r.value?.levels || []).flatMap(l => (l.jobs || []).map(j => `${j} (${l.coefficient})`))) })) }
}))
</script>

<template>
  <VCard data-test="jd-classifications">
    <VCardItem
      :title="t('jobdomainFunctions.classTitle')"
      :subtitle="t('jobdomainFunctions.classHint')"
    />
    <VCardText v-if="failed">
      <VAlert
        type="info"
        variant="tonal"
        density="compact"
      >
        {{ t('jobdomainFunctions.noRight') }}
      </VAlert>
    </VCardText>
    <VSkeletonLoader
      v-else-if="!legal"
      type="list-item-two-line"
    />
    <VCardText
      v-else-if="!conventions.length"
      class="text-medium-emphasis"
    >
      {{ t('jobdomainFunctions.noConvention') }}
    </VCardText>
    <VCardText
      v-for="c in conventions"
      v-else
      :key="c.id"
      :data-test="`jd-class-${c.id}`"
    >
      <div class="text-subtitle-1 font-weight-medium mb-2">
        {{ c.name }} · IDCC {{ c.idcc }}
      </div>
      <VTable
        v-if="c.groups.length"
        density="compact"
      >
        <thead>
          <tr>
            <th>{{ t('jobdomainFunctions.category') }}</th>
            <th>{{ t('jobdomainFunctions.levels') }}</th>
            <th>{{ t('jobdomainFunctions.functions') }}</th>
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="g in c.groups"
            :key="g.key"
          >
            <td>{{ g.label }}</td>
            <td>
              <AppStatusChip
                :tone="g.validated ? 'success' : 'warning'"
                :label="t('jobdomainFunctions.validatedOf', { v: g.validated, n: g.rules.length })"
              />
            </td>
            <td class="text-body-2">
              {{ g.jobs.length ? g.jobs.slice(0, 8).join(', ') + (g.jobs.length > 8 ? '…' : '') : t('jobdomainFunctions.noneApplied') }}
            </td>
          </tr>
        </tbody>
      </VTable>
      <span
        v-else
        class="text-body-2 text-medium-emphasis"
      >{{ t('jobdomainFunctions.noClassification') }}</span>
    </VCardText>
  </VCard>
</template>
