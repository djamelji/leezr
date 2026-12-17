<script setup>
import { billingLabel } from '@/utils/billingLabels'
import AppMetricHelp from '@/components/app/AppMetricHelp.vue'
import ApexChartRevenueTrend from '../../../../ui/presets/charts/apex-chart/ApexChartRevenueTrend.vue'
import { usePlatformPaymentsStore } from '@/modules/platform-admin/billing/billing.store'
import { formatMoney } from '@/utils/money'
import { formatDate } from '@/utils/datetime'
import { $api } from '@/utils/api'

const emit = defineEmits(['switchTab'])
const { t, te } = useI18n()
const bl = (kind, value) => billingLabel(t, te, kind, value) // ADR-962.47
const route = useRoute()
const router = useRouter()
const store = usePlatformPaymentsStore()

// ── KPI drill-down (ADR-584): explain the clicked dashboard KPI with reconciled operations ──
const drill = computed(() => route.query.drill || null)
const drillData = ref(null)
const drillLoading = ref(false)

async function loadDrilldown() {
  if (!drill.value) { drillData.value = null 

    return }
  drillLoading.value = true
  try {
    if (drill.value === 'receivables') {
      drillData.value = await $api('/platform/billing/drilldown/receivables')
    } else if (drill.value === 'revenue') {
      const period = route.query.period || '30d'

      drillData.value = await $api(`/platform/billing/drilldown/revenue?period=${encodeURIComponent(period)}`)
    }
  } catch { drillData.value = null }
  finally { drillLoading.value = false }
}

function closeDrilldown() {
  drillData.value = null
  router.replace({ path: '/platform/billing/overview' })
}

function goInvoices(status) {
  router.push({ path: '/platform/billing/invoices', query: status ? { status } : {} })
}

watch(drill, loadDrilldown, { immediate: true })

const isLoading = ref(true)
const metricsError = ref(false)
const recoveryError = ref(false)
const lastRefreshed = ref(null)
const agingData = ref(null)
const upcomingDebits = ref(null)
const anomalies = ref(null)

// receivables by age : one bar per currency, segments proportional to the amounts (not due → over 90 days)
const AGING_BUCKETS = [
  { key: 'not_due', color: 'success' },
  { key: 'd0_30', color: 'info' },
  { key: 'd31_60', color: 'warning' },
  { key: 'd61_90', color: 'error', opacity: 0.55 },
  { key: 'd90_plus', color: 'error' },
]
const agingRows = computed(() => (agingData.value || []).map(c => {
  const total = AGING_BUCKETS.reduce((n, b) => n + (c.buckets?.[b.key] || 0), 0)

  return { currency: c.currency, total, overdue: c.overdue_cents || 0, segments: AGING_BUCKETS.map(b => ({ ...b, amount: c.buckets?.[b.key] || 0, pct: total ? ((c.buckets?.[b.key] || 0) / total) * 100 : 0 })) }
}).filter(r => r.total > 0))
const anomalyErrors = computed(() => (anomalies.value || []).filter(a => a.severity === 'error').length)

async function loadData() {
  isLoading.value = true
  metricsError.value = false
  recoveryError.value = false

  const today = new Date().toISOString().slice(0, 10)
  const in30 = new Date(Date.now() + 30 * 86400000).toISOString().slice(0, 10)

  const results = await Promise.allSettled([
    store.fetchMetrics(),
    store.fetchRecoveryStatus(),
  ])

  // MF-3B A — the cockpit uses what the backend already knows : receivables by age (ADR-968.3), the debits to come,
  // the reconciliation anomalies (each optional : a failing source hides its panel, never the page)
  const [aging, debits, recon] = await Promise.allSettled([
    $api('/platform/billing/aging'),
    $api(`/platform/billing/scheduled-debits?status=pending&from=${today}&to=${in30}&per_page=5`),
    $api('/platform/billing/reconciliation'),
  ])
  agingData.value = aging.status === 'fulfilled' ? (aging.value?.by_currency || []) : null
  upcomingDebits.value = debits.status === 'fulfilled' ? debits.value : null
  anomalies.value = recon.status === 'fulfilled' ? (recon.value?.anomalies || []) : null

  if (results[0].status === 'rejected') metricsError.value = true
  if (results[1].status === 'rejected') recoveryError.value = true

  lastRefreshed.value = new Date()
  isLoading.value = false
}

onMounted(loadData)

const kpiCards = computed(() => {
  const m = store.metrics

  if (!m) return []

  const currency = m.currency || 'EUR'

  return [
    // ADR-841 — one MRR definition (plan + add-ons − recurring coupons, billed subscriptions, HT) ; ARR = MRR × 12
    { title: t('platformBilling.metrics.mrrHT'), value: formatMoney(m.mrr, { currency }), icon: 'tabler-trending-up', color: 'primary', help: t('metricHelp.mrr'), testid: 'kpi-mrr' },
    { title: t('platformBilling.metrics.arrHT'), value: formatMoney(m.arr, { currency }), icon: 'tabler-chart-bar', color: 'success', help: t('metricHelp.arr'), testid: 'kpi-arr' },
    { title: t('platformBilling.metrics.activeSubscriptions'), value: m.active_subscriptions /* active + past_due already */, icon: 'tabler-receipt', color: 'info', help: t('metricHelp.activeSubscriptions', { pastDue: m.past_due_subscriptions ?? 0 }), testid: 'kpi-active' },
    { title: t('platformBilling.metrics.trialing'), value: m.trialing_subscriptions, icon: 'tabler-clock', color: 'warning', help: t('metricHelp.trialing'), testid: 'kpi-trialing' },
    { title: t('platformBilling.metrics.addonRevenueHT'), value: formatMoney(m.addon_mrr, { currency }), icon: 'tabler-puzzle', color: 'secondary', help: t('metricHelp.addons'), testid: 'kpi-addons' },
    { title: t('platformBilling.metrics.blockedRenewals'), value: m.blocked_renewals ?? 0, icon: 'tabler-lock-exclamation', color: (m.blocked_renewals ?? 0) > 0 ? 'warning' : 'success' },
    { title: t('platformBilling.metrics.churn'), value: m.churn_rate != null ? `${(m.churn_rate * 100).toFixed(1)}%` : '—', icon: 'tabler-arrow-down-right', color: m.churn_rate == null ? 'secondary' : (m.churn_rate > 0.05 ? 'error' : 'success') },
    { title: t('platformBilling.metrics.trialConversion'), value: m.trial_conversion_rate != null ? `${(m.trial_conversion_rate * 100).toFixed(1)}%` : '—', icon: 'tabler-user-check', color: 'primary' },
  ]
})

const fullLabels = computed(() => store.metrics?.mrr_history?.labels || [])
const fullSeries = computed(() => store.metrics?.mrr_history?.series || [])

// Period selector for the MRR trend (slice the last N months of real history — no fabricated data).
const trendMonths = ref(12)
const trendOptions = [{ label: '3M', value: 3 }, { label: '6M', value: 6 }, { label: '12M', value: 12 }]
const mrrLabels = computed(() => fullLabels.value.slice(-trendMonths.value))
const mrrSeries = computed(() => fullSeries.value.slice(-trendMonths.value))

// Lightweight inline-SVG sparkline (theme-aware, no margins) from a real series → polyline points
// over a 100×28 viewBox. Returns '' when there is nothing meaningful to plot.
function sparkPoints(series) {
  const s = (series || []).filter(v => typeof v === 'number')
  if (s.length < 2) return ''
  const min = Math.min(...s)
  const max = Math.max(...s)
  const span = max - min || 1
  const stepX = 100 / (s.length - 1)

  return s.map((v, i) => `${(i * stepX).toFixed(2)},${(26 - ((v - min) / span) * 24).toFixed(2)}`).join(' ')
}


// Cards that carry a real trend get a background sparkline (MRR, ARR share the MRR shape).
const cardSpark = computed(() => ({
  [t('platformBilling.metrics.mrrHT')]: sparkPoints(fullSeries.value),
  [t('platformBilling.metrics.arrHT')]: sparkPoints(fullSeries.value),
}))

const recovery = computed(() => store.recoveryStatus)

// MF-3B — what needs the operator, in ONE list (alerts and system health were two places saying the same thing),
// each line with its place to act ; the zero counters are said in one quiet line, never as green tiles
const attention = computed(() => {
  const r = recovery.value
  if (!r) return []

  return [
    { key: 'past_due', n: r.past_due_subscriptions, color: 'error', icon: 'tabler-alert-triangle', label: t('platformBilling.dashboard.pastDueSubsAlert', { count: r.past_due_subscriptions }), tab: 'dunning' },
    { key: 'overdue_invoices', n: r.overdue_invoices, color: 'error', icon: 'tabler-file-invoice', label: t('platformBilling.dashboard.attention.overdueInvoices', { count: r.overdue_invoices }), tab: 'dunning' },
    { key: 'dead_letters', n: r.dead_letters, color: 'error', icon: 'tabler-mail-off', label: t('platformBilling.dashboard.deadLettersAlert', { count: r.dead_letters }), tab: 'recovery' },
    { key: 'overdue_confirmations', n: r.overdue_confirmations, color: 'warning', icon: 'tabler-clock-off', label: t('platformBilling.dashboard.overdueConfirmationsAlert', { count: r.overdue_confirmations }), tab: 'recovery' },
    { key: 'stuck_checkouts', n: r.stuck_checkouts, color: 'warning', icon: 'tabler-shopping-cart-off', label: t('platformBilling.dashboard.stuckCheckoutsAlert', { count: r.stuck_checkouts }), tab: 'recovery' },
    { key: 'anomalies', n: anomalyErrors.value, color: 'error', icon: 'tabler-scale', label: t('platformBilling.dashboard.attention.anomalies', { count: anomalyErrors.value }), tab: 'reconciliation' },
    { key: 'pending_approvals', n: r.pending_approvals, color: 'info', icon: 'tabler-clock-check', label: t('platformBilling.dashboard.pendingApprovalsAlert', { count: r.pending_approvals }), tab: 'approvals' },
  ]
})

const attentionOpen = computed(() => attention.value.filter(a => a.n > 0))
const attentionClear = computed(() => attention.value.filter(a => !(a.n > 0)))

const primaryKpis = computed(() => kpiCards.value.slice(0, 4))
const secondaryKpis = computed(() => kpiCards.value.slice(4))

const refreshLabel = computed(() => {
  if (!lastRefreshed.value) return ''

  return t('platformBilling.dashboard.lastRefreshed', {
    time: lastRefreshed.value.toLocaleTimeString(),
  })
})
</script>

<template>
  <div>
    <!-- KPI drill-down explainer (ADR-584) — reconciled composition of the clicked KPI -->
    <VCard
      v-if="drill"
      class="mb-4"
      data-test="kpi-drilldown"
      :loading="drillLoading"
    >
      <VCardItem>
        <VCardTitle class="d-flex align-center justify-space-between">
          <span>
            <VIcon
              icon="tabler-zoom-money"
              size="20"
              class="me-2"
            />
            {{ drill === 'receivables' ? t('platformBilling.drilldown.receivablesTitle') : t('platformBilling.drilldown.revenueTitle') }}
          </span>
          <VBtn
            size="small"
            variant="text"
            icon="tabler-x"
            :aria-label="t('common.close')"
            @click="closeDrilldown"
          />
        </VCardTitle>
      </VCardItem>
      <VDivider />
      <VCardText>
        <!-- Receivables: gross − write-offs = net, reconciled to ledger AR -->
        <template v-if="drill === 'receivables' && drillData">
          <div
            v-for="cur in drillData.by_currency"
            :key="cur.currency"
            class="mb-4"
            :data-test="`drill-receivables-${cur.currency}`"
          >
            <div class="d-flex flex-wrap gap-4 align-center mb-2">
              <div>
                <div class="text-caption text-medium-emphasis">
                  {{ t('platformBilling.drilldown.grossDocuments') }}
                </div>
                <div
                  class="text-h6"
                  data-test="drill-gross"
                >
                  {{ formatMoney(cur.gross_documents_cents, { currency: cur.currency }) }}
                </div>
              </div>
              <div class="text-h5 text-disabled">
                −
              </div>
              <div>
                <div class="text-caption text-medium-emphasis">
                  {{ t('platformBilling.drilldown.writtenOff') }}
                </div>
                <div
                  class="text-h6 text-warning"
                  data-test="drill-writeoff"
                >
                  {{ formatMoney(cur.written_off_cents, { currency: cur.currency }) }}
                </div>
              </div>
              <div class="text-h5 text-disabled">
                =
              </div>
              <div>
                <div class="text-caption text-medium-emphasis">
                  {{ t('platformBilling.drilldown.netRecoverable') }}
                </div>
                <div
                  class="text-h6 text-primary"
                  data-test="drill-net"
                >
                  {{ formatMoney(cur.net_recoverable_cents, { currency: cur.currency }) }}
                </div>
              </div>
              <VChip
                :color="cur.reconciled ? 'success' : 'error'"
                size="small"
                variant="tonal"
                data-test="drill-reconciled"
              >
                {{ cur.reconciled ? t('platformBilling.drilldown.reconciled') : t('platformBilling.drilldown.gap', { amount: formatMoney(cur.gap_cents, { currency: cur.currency }) }) }}
              </VChip>
            </div>
            <VTable density="compact">
              <thead>
                <tr>
                  <th>{{ t('platformBilling.drilldown.invoice') }}</th>
                  <th>{{ t('platformBilling.drilldown.status') }}</th>
                  <th class="text-end">
                    {{ t('platformBilling.drilldown.amountDue') }}
                  </th>
                </tr>
              </thead>
              <tbody>
                <tr
                  v-for="inv in cur.invoices"
                  :key="inv.invoice_id"
                >
                  <td>{{ inv.number }}</td>
                  <td>
                    <VChip
                      size="x-small"
                      :color="inv.written_off ? 'warning' : 'default'"
                      variant="tonal"
                    >
                      {{ bl('invoiceStatus', inv.status) }}<template v-if="inv.written_off">
                        · {{ t('platformBilling.drilldown.writeOffTag') }}
                      </template>
                    </VChip>
                  </td>
                  <td class="text-end">
                    {{ formatMoney(inv.amount_due_cents, { currency: cur.currency }) }}
                  </td>
                </tr>
              </tbody>
            </VTable>
          </div>
          <VBtn
            size="small"
            variant="tonal"
            prepend-icon="tabler-file-invoice"
            @click="goInvoices('open')"
          >
            {{ t('platformBilling.drilldown.openInvoices') }}
          </VBtn>
        </template>

        <!-- Revenue: contributing invoices (HT), total = KPI for the period -->
        <template v-else-if="drill === 'revenue' && drillData">
          <div
            v-for="cur in drillData.by_currency"
            :key="cur.currency"
            class="mb-4"
            :data-test="`drill-revenue-${cur.currency}`"
          >
            <div class="text-caption text-medium-emphasis">
              {{ t('platformBilling.drilldown.revenueHtPeriod', { period: drillData.period }) }}
            </div>
            <div
              class="text-h6 text-primary mb-2"
              data-test="drill-revenue-total"
            >
              {{ formatMoney(cur.revenue_ht_cents, { currency: cur.currency }) }}
            </div>
            <VTable density="compact">
              <thead>
                <tr>
                  <th>{{ t('platformBilling.drilldown.invoice') }}</th>
                  <th>{{ t('platformBilling.drilldown.issuedAt') }}</th>
                  <th class="text-end">
                    {{ t('platformBilling.drilldown.revenueHt') }}
                  </th>
                </tr>
              </thead>
              <tbody>
                <tr
                  v-for="inv in cur.invoices"
                  :key="inv.invoice_id"
                >
                  <td>{{ inv.number || `#${inv.invoice_id}` }}</td>
                  <td>{{ inv.issued_at || '—' }}</td>
                  <td class="text-end">
                    {{ formatMoney(inv.ht_cents, { currency: cur.currency }) }}
                  </td>
                </tr>
              </tbody>
            </VTable>
          </div>
          <VBtn
            size="small"
            variant="tonal"
            prepend-icon="tabler-file-invoice"
            @click="goInvoices"
          >
            {{ t('platformBilling.drilldown.allInvoices') }}
          </VBtn>
        </template>
      </VCardText>
    </VCard>

    <!-- Section errors (granular) -->
    <VAlert
      v-if="metricsError"
      type="error"
      variant="tonal"
      class="mb-4"
    >
      {{ t('platformBilling.dashboard.metricsError') }}
      <template #append>
        <VBtn
          size="small"
          variant="text"
          @click="loadData"
        >
          {{ t('platformBilling.dashboard.refresh') }}
        </VBtn>
      </template>
    </VAlert>

    <VAlert
      v-if="recoveryError"
      type="warning"
      variant="tonal"
      class="mb-4"
    >
      {{ t('platformBilling.dashboard.recoveryError') }}
      <template #append>
        <VBtn
          size="small"
          variant="text"
          @click="loadData"
        >
          {{ t('platformBilling.dashboard.refresh') }}
        </VBtn>
      </template>
    </VAlert>

    <VSkeletonLoader
      v-if="isLoading"
      type="card, card"
    />

    <template v-else>
      <!-- MF-3B — the key figures first (Stripe dashboard) : 4 large, the rest on one line -->
      <template v-if="!metricsError">
        <div class="d-flex align-center justify-space-between mb-2">
          <span
            v-if="refreshLabel"
            class="text-body-2 text-disabled"
          >{{ refreshLabel }}</span>
          <VSpacer />
          <VBtn
            :aria-label="$t('common.refresh')"
            icon="tabler-refresh"
            size="small"
            variant="text"
            :loading="isLoading"
            @click="loadData"
          />
        </div>
        <VRow class="mb-2">
          <VCol
            v-for="card in primaryKpis"
            :key="card.title"
            cols="12"
            sm="6"
            lg="3"
          >
            <VCard class="kpi-card h-100 position-relative overflow-hidden">
              <svg
                v-if="cardSpark[card.title]"
                class="kpi-spark"
                viewBox="0 0 100 28"
                preserveAspectRatio="none"
                aria-hidden="true"
              >
                <polyline
                  :points="cardSpark[card.title]"
                  fill="none"
                  :stroke="`rgb(var(--v-theme-${card.color}))`"
                  stroke-width="1.5"
                  vector-effect="non-scaling-stroke"
                />
              </svg>
              <VCardText class="position-relative">
                <div class="d-flex align-center gap-2 mb-2">
                  <VAvatar
                    size="32"
                    variant="tonal"
                    :color="card.color"
                    rounded
                  >
                    <VIcon
                      :icon="card.icon"
                      size="18"
                    />
                  </VAvatar>
                  <span
                    class="text-body-1 text-medium-emphasis"
                    :data-testid="card.testid"
                  >{{ card.title }}</span>
                  <AppMetricHelp
                    v-if="card.help"
                    :text="card.help"
                    :label="card.title"
                  />
                </div>
                <div class="text-h3 font-weight-bold">
                  <span class="kpi-card__value">{{ card.value }}</span>
                </div>
              </VCardText>
            </VCard>
          </VCol>
        </VRow>
        <VCard class="mb-6">
          <VCardText class="d-flex flex-wrap gap-y-4">
            <div
              v-for="(card, i) in secondaryKpis"
              :key="card.title"
              class="kpi-card kpi-card--compact flex-grow-1 px-4"
              :class="{ 'border-s': i }"
            >
              <div class="d-flex align-center gap-1 text-body-2 text-medium-emphasis">
                <VIcon
                  :icon="card.icon"
                  size="16"
                  :color="card.color"
                />
                <span :data-testid="card.testid">{{ card.title }}</span>
                <AppMetricHelp
                  v-if="card.help"
                  :text="card.help"
                  :label="card.title"
                />
              </div>
              <div class="text-h5 font-weight-medium">
                {{ card.value }}
              </div>
            </div>
          </VCardText>
        </VCard>
      </template>

      <!-- MF-3B — ONE « needs you » list : each line says what and opens where to act -->
      <VCard
        v-if="!recoveryError && recovery"
        class="mb-6"
        data-test="billing-attention"
      >
        <VCardItem>
          <VCardTitle>{{ t('platformBilling.dashboard.attention.title') }}</VCardTitle>
          <template #append>
            <VChip
              v-if="attentionOpen.length"
              size="small"
              label
              color="warning"
            >
              {{ attentionOpen.length }}
            </VChip>
          </template>
        </VCardItem>
        <VDivider />
        <VList
          v-if="attentionOpen.length"
          class="py-0"
        >
          <template
            v-for="(a, i) in attentionOpen"
            :key="a.key"
          >
            <VDivider v-if="i" />
            <VListItem :data-test="`attention-${a.key}`">
              <template #prepend>
                <VAvatar
                  :color="a.color"
                  variant="tonal"
                  size="36"
                  rounded
                >
                  <VIcon
                    :icon="a.icon"
                    size="20"
                  />
                </VAvatar>
              </template>
              <VListItemTitle class="text-body-1">
                {{ a.label }}
              </VListItemTitle>
              <template #append>
                <VBtn
                  size="small"
                  variant="tonal"
                  :color="a.color"
                  append-icon="tabler-arrow-right"
                  @click="emit('switchTab', a.tab)"
                >
                  {{ t('platformBilling.dashboard.attention.open') }}
                </VBtn>
              </template>
            </VListItem>
          </template>
        </VList>
        <VCardText
          v-else
          class="d-flex align-center gap-2 text-success"
        >
          <VIcon icon="tabler-circle-check" />
          {{ t('platformBilling.dashboard.attention.none') }}
        </VCardText>
        <template v-if="attentionClear.length">
          <VDivider />
          <VCardText class="text-body-2 text-medium-emphasis py-3">
            <VIcon
              icon="tabler-circle-check"
              size="16"
              color="success"
              class="me-1"
            />
            {{ t('platformBilling.dashboard.attention.clear') }} {{ attentionClear.map(a => t(`platformBilling.dashboard.attention.short.${a.key}`)).join(' · ') }}
          </VCardText>
        </template>
      </VCard>

      <!-- MF-3B A — what is owed and what comes in : receivables by age, debits of the next 30 days -->
      <VRow
        v-if="agingRows.length || upcomingDebits"
        class="mb-2"
      >
        <VCol
          v-if="agingRows.length"
          cols="12"
          md="7"
        >
          <VCard
            class="h-100"
            data-test="billing-aging"
          >
            <VCardItem>
              <VCardTitle>{{ t('platformBilling.dashboard.aging.title') }}</VCardTitle>
              <template #append>
                <VBtn
                  size="small"
                  variant="text"
                  append-icon="tabler-arrow-right"
                  @click="emit('switchTab', 'dunning')"
                >
                  {{ t('platformBilling.dashboard.aging.open') }}
                </VBtn>
              </template>
            </VCardItem>
            <VCardText>
              <div
                v-for="row in agingRows"
                :key="row.currency"
                class="mb-4"
              >
                <div class="d-flex align-baseline justify-space-between mb-2">
                  <span class="text-h5 font-weight-semibold">{{ formatMoney(row.total, { currency: row.currency }) }}</span>
                  <span class="text-body-2 text-error">{{ t('platformBilling.dashboard.aging.overdue', { amount: formatMoney(row.overdue, { currency: row.currency }) }) }}</span>
                </div>
                <div
                  class="d-flex rounded overflow-hidden mb-3"
                  style="block-size: 10px; background: var(--lz-band);"
                  role="img"
                  :aria-label="row.segments.map(sg => `${t(`platformBilling.dashboard.aging.buckets.${sg.key}`)} ${formatMoney(sg.amount, { currency: row.currency })}`).join(', ')"
                >
                  <div
                    v-for="sg in row.segments.filter(x => x.pct > 0)"
                    :key="sg.key"
                    :class="`bg-${sg.color}`"
                    :style="{ inlineSize: `${sg.pct}%`, opacity: sg.opacity || 1 }"
                  />
                </div>
                <div class="d-flex flex-wrap gap-x-6 gap-y-2">
                  <div
                    v-for="sg in row.segments"
                    :key="sg.key"
                    class="text-body-2"
                  >
                    <VIcon
                      icon="tabler-circle-filled"
                      size="10"
                      :color="sg.color"
                      :style="{ opacity: sg.opacity || 1 }"
                      class="me-1"
                    />
                    <span class="text-medium-emphasis">{{ t(`platformBilling.dashboard.aging.buckets.${sg.key}`) }}</span>
                    <span class="ms-1 font-weight-medium">{{ formatMoney(sg.amount, { currency: row.currency }) }}</span>
                  </div>
                </div>
              </div>
            </VCardText>
          </VCard>
        </VCol>
        <VCol
          v-if="upcomingDebits"
          cols="12"
          :md="agingRows.length ? 5 : 12"
        >
          <VCard
            class="h-100"
            data-test="billing-upcoming-debits"
          >
            <VCardItem>
              <VCardTitle>{{ t('platformBilling.dashboard.upcoming.title') }}</VCardTitle>
              <template #append>
                <VBtn
                  size="small"
                  variant="text"
                  append-icon="tabler-arrow-right"
                  @click="emit('switchTab', 'scheduled-debits')"
                >
                  {{ t('platformBilling.dashboard.upcoming.open', { count: upcomingDebits.total || 0 }) }}
                </VBtn>
              </template>
            </VCardItem>
            <VDivider />
            <VList
              v-if="upcomingDebits.data?.length"
              class="py-0"
              density="compact"
            >
              <VListItem
                v-for="d in upcomingDebits.data"
                :key="d.id"
              >
                <VListItemTitle class="font-weight-medium">
                  {{ d.company?.name || '—' }}
                </VListItemTitle>
                <VListItemSubtitle>{{ formatDate(d.debit_date) }}<template v-if="d.invoice?.number"> · {{ d.invoice.number }}</template></VListItemSubtitle>
                <template #append>
                  <span class="font-weight-medium">{{ formatMoney(d.amount, { currency: d.currency }) }}</span>
                </template>
              </VListItem>
            </VList>
            <VCardText
              v-else
              class="text-body-2 text-medium-emphasis"
            >
              {{ t('platformBilling.dashboard.upcoming.none') }}
            </VCardText>
          </VCard>
        </VCol>
      </VRow>

      <!-- MRR Trend Chart -->
      <VCard
        v-if="!metricsError && store.metrics?.mrr_history?.series?.length"
        class="mb-6"
      >
        <VCardTitle class="d-flex align-center justify-space-between flex-wrap gap-2">
          <span>
            <VIcon
              icon="tabler-chart-area-line"
              class="me-2"
            />
            {{ t('platformBilling.dashboard.mrrTrend') }}
          </span>
          <VBtnToggle
            v-model="trendMonths"
            density="compact"
            variant="outlined"
            divided
            mandatory
            data-test="mrr-period"
          >
            <VBtn
              v-for="o in trendOptions"
              :key="o.value"
              :value="o.value"
              size="small"
            >
              {{ o.label }}
            </VBtn>
          </VBtnToggle>
        </VCardTitle>
        <VCardText>
          <ApexChartRevenueTrend
            :labels="mrrLabels"
            :series="mrrSeries"
            series-name="MRR"
            :y-formatter="val => formatMoney(val)"
            :height="280"
          />
        </VCardText>
      </VCard>
    </template>
  </div>
</template>

<style scoped>
/* R2.2 — an amount never breaks (« 3 120,00 / € ») : one line, sized to its card (a quarter of the page at 1440) */
.kpi-card { container-type: inline-size; }
.kpi-card__value {
  font-size: min(1em, 12cqi); /* the title step, smaller only when the card is narrower than the amount */
  white-space: nowrap;
}
.kpi-card--compact {
  min-inline-size: 180px;
}
/* Background sparkline — flush to the card edges (no margins), subtle, theme-aware. */
.kpi-spark {
  position: absolute;
  inset-inline: 0;
  inset-block-end: 0;
  inline-size: 100%;
  block-size: 46%;
  opacity: 0.16;
  pointer-events: none;
}
</style>
