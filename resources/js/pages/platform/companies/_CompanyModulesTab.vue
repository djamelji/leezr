<script setup>
import { formatMoney } from '@/utils/money'

// ADR-962.40 (H5.2a) — ONE table answers « why does this company see / not see this module ». Every value comes from the
// server (CompanyModuleExplanation : the company's own resolution + basis, decision, alerts) — no « included » is
// recomputed here. Alerts are informative : nothing is activated, billed or cancelled from them. The on/off switch keeps
// its former scope (modules granted by the activity) and right (manage_companies) ; a paid option is never switched here.

const props = defineProps({
  modules: { type: Array, default: () => [] },
  canManage: { type: Boolean, default: false },
  canSeeAmounts: { type: Boolean, default: false },
  loadingKey: { type: String, default: null },
})

const emit = defineEmits(['toggle', 'cancelLifecycle'])

const { t, locale } = useI18n()
const { moduleName } = useCatalogText()

const STATE = {
  included: { key: 'stateIncluded', color: 'primary' },
  active: { key: 'stateActive', color: 'success' },
  available: { key: 'stateAvailable', color: 'info' },
  'locked_plan': { key: 'stateLocked', color: 'warning' },
  'locked_addon': { key: 'stateLockedAddon', color: 'warning' },
  'contact_sales': { key: 'stateContactSales', color: 'secondary' },
  'market_not_ready': { key: 'stateMarketNotReady', color: 'secondary' },
}

// what the company itself reads (same labels as its Features page)
const companySees = m => {
  if (m.type === 'core') return { text: t('platformCompanyModules.native'), color: 'primary' }
  if (m.commercial_status === 'preview') return { text: t('companyModules.statePreparing'), color: 'secondary' }
  const s = STATE[m.display_state]

  return s ? { text: t(`companyModules.${s.key}`), color: s.color } : { text: m.display_state, color: 'secondary' }
}

// P3-c — a scheduled change and the archived state, said as on the Company side
const fmt = d => (d ? new Date(d).toLocaleDateString(locale.value, { year: 'numeric', month: 'long', day: 'numeric' }) : '')

const PLAN = { pro: 'platformModules.pro', business: 'platformModules.business' }

const why = m => {
  if (m.basis === 'plan_required') return t('platformCompanyModules.basis.plan_required', { plan: PLAN[m.min_plan] ? t(PLAN[m.min_plan]) : m.min_plan })
  if (m.basis === 'subscribed' && props.canSeeAmounts && m.contracted_amount_cents != null)
    return t('platformCompanyModules.basis.subscribedAmount', { amount: formatMoney(m.contracted_amount_cents), period: m.subscribed_interval === 'yearly' ? t('common.year') : t('common.month') })

  return t(`platformCompanyModules.basis.${m.basis}`)
}

const ALERT_COLOR = { 'paid_not_in_service': 'error', 'included_but_billed': 'error', 'unverified_right': 'warning', 'never_decided': 'warning', 'requested_not_effective': 'warning', 'not_sellable': 'secondary' }

// the switch keeps its former scope : modules granted by the activity, entitled and switched on globally
const switchable = m => props.canManage && ['activity', 'historical', 'dependency'].includes(m.basis) && m.is_entitled && m.is_enabled_globally

const filter = ref('all')

const counts = computed(() => ({
  attention: props.modules.filter(m => m.alerts?.length).length,
  active: props.modules.filter(m => m.is_active && m.type !== 'core').length,
}))

const filterItems = computed(() => [
  { title: t('platformCompanyModules.filterAll'), value: 'all' },
  { title: t('platformCompanyModules.filterAttention', { count: counts.value.attention }), value: 'attention' },
  { title: t('platformCompanyModules.filterActive', { count: counts.value.active }), value: 'active' },
  { title: t('platformCompanyModules.filterNative'), value: 'native' },
])

const rank = m => (m.alerts?.length ? 0 : m.type === 'core' ? 3 : m.is_active ? 1 : 2)

const rows = computed(() => props.modules
  .filter(m => filter.value === 'all'
    || (filter.value === 'attention' && m.alerts?.length)
    || (filter.value === 'active' && m.is_active && m.type !== 'core')
    || (filter.value === 'native' && m.type === 'core'))
  .slice()
  .sort((a, b) => rank(a) - rank(b) || moduleName(a.key, a.name).localeCompare(moduleName(b.key, b.name))))
</script>

<template>
  <VCard
    flat
    border
    data-test="company-modules-explained"
  >
    <VCardTitle class="d-flex align-center flex-wrap gap-3">
      <VIcon
        icon="tabler-puzzle"
        class="me-1"
      />
      {{ t('platformCompanyDetail.companyModules') }}
      <VSpacer />
      <AppSelect
        v-model="filter"
        :items="filterItems"
        density="compact"
        style="max-inline-size: 240px;"
        data-test="company-modules-filter"
      />
    </VCardTitle>
    <VCardSubtitle class="text-body-2 text-wrap mb-2">
      {{ t('platformCompanyModules.intro') }}
    </VCardSubtitle>

    <VTable class="company-modules-table">
      <thead>
        <tr>
          <th>{{ t('platformCompanyModules.colModule') }}</th>
          <th>{{ t('platformCompanyModules.colInService') }}</th>
          <th>{{ t('platformCompanyModules.colCompanySees') }}</th>
          <th>{{ t('platformCompanyModules.colWhy') }}</th>
        </tr>
      </thead>
      <tbody>
        <tr
          v-for="mod in rows"
          :key="mod.key"
          :data-test="`module-row-${mod.key}`"
        >
          <td class="font-weight-medium">
            <RouterLink
              :to="`/platform/modules/${mod.key}`"
              class="text-high-emphasis text-decoration-none"
            >
              {{ moduleName(mod.key, mod.name) }}
            </RouterLink>
          </td>
          <td style="inline-size: 90px;">
            <VSwitch
              v-if="switchable(mod)"
              :model-value="!!mod.is_enabled_for_company"
              density="compact"
              hide-details
              :loading="loadingKey === mod.key"
              :aria-label="t('platformCompanyModules.colInService')"
              data-test="module-switch"
              @click.prevent="emit('toggle', mod)"
            />
            <!-- a click only opens the dialog (prevented : the box never shows a change not made) -->
            <!-- the switch is the Platform's decision ; putting it in service stays the company's own setup step -->
            <div
              v-if="switchable(mod) && mod.is_enabled_for_company && !mod.is_active"
              class="text-caption text-medium-emphasis"
            >
              {{ t('platformCompanyModules.awaitingSetup') }}
            </div>
            <!-- not switchable from here : a plain reading, so « on » and « off » are never confused -->
            <VIcon
              v-else
              :icon="mod.type === 'core' || mod.is_active ? 'tabler-circle-check-filled' : 'tabler-circle-dashed'"
              :color="mod.type === 'core' || mod.is_active ? 'success' : 'disabled'"
              :aria-label="mod.type === 'core' || mod.is_active ? t('platformCompanyModules.inService') : t('platformCompanyModules.notInService')"
              data-test="module-in-service"
            />
          </td>
          <td>
            <VChip
              :color="companySees(mod).color"
              size="small"
              variant="tonal"
              data-test="module-company-sees"
            >
              {{ companySees(mod).text }}
            </VChip>
            <div
              v-if="mod.lifecycle"
              class="d-flex align-center flex-wrap gap-1 mt-1"
            >
              <VChip
                :color="mod.lifecycle.action === 'deactivate' ? 'warning' : 'info'"
                size="small"
                label
                :data-test="`module-lifecycle-${mod.key}`"
              >
                {{ t(`companyModules.lifecycle.${mod.lifecycle.action}Planned`, { date: fmt(mod.lifecycle.effective_at) }) }}
              </VChip>
              <VBtn
                v-if="canManage"
                size="x-small"
                variant="text"
                :loading="loadingKey === mod.key"
                :data-test="`module-lifecycle-cancel-${mod.key}`"
                @click="emit('cancelLifecycle', mod)"
              >
                {{ t('platformCompanyModules.lifecycle.cancelScheduled') }}
              </VBtn>
            </div>
            <VChip
              v-else-if="mod.lifecycle_state === 'archived'"
              color="secondary"
              size="small"
              label
              prepend-icon="tabler-archive"
              class="mt-1"
              :data-test="`module-archived-${mod.key}`"
            >
              {{ t('companyModules.history.archived') }}
            </VChip>
          </td>
          <td
            class="text-wrap"
            data-test="module-why"
          >
            {{ why(mod) }}
            <div
              v-if="mod.alerts?.length"
              class="d-flex flex-wrap gap-1 mt-1"
            >
              <VChip
                v-for="a in mod.alerts"
                :key="a"
                :color="ALERT_COLOR[a]"
                size="small"
                variant="tonal"
                :data-test="`module-alert-${a}`"
              >
                {{ t(`platformCompanyModules.alert.${a}`) }}
              </VChip>
            </div>
          </td>
        </tr>
      </tbody>
    </VTable>

    <VCardText
      v-if="!rows.length"
      class="text-center text-disabled"
    >
      {{ t('platformCompanyDetail.noModulesAvailable') }}
    </VCardText>
  </VCard>
</template>

<style scoped>
/* the five columns must stay readable beside the company panel : texts wrap, alerts sit under the reason, the table scrolls only below 560px */
.company-modules-table :deep(table) { min-inline-size: 560px; }
.company-modules-table :deep(th) { white-space: nowrap; }
.company-modules-table :deep(td) { padding-block: 8px; vertical-align: middle; }
.company-modules-table :deep(th), .company-modules-table :deep(td) { padding-inline: 12px; }
</style>
