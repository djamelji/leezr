<script setup>
import AppPageHeader from '@/components/app/AppPageHeader.vue'
import BillingDashboard from './_BillingDashboard.vue'
import BillingSubscriptionsTab from './_BillingSubscriptionsTab.vue'
import BillingInvoicesTab from './_BillingInvoicesTab.vue'
import BillingPaymentsTab from './_BillingPaymentsTab.vue'
import BillingDunningTab from './_BillingDunningTab.vue'
import BillingScheduledDebitsTab from './_BillingScheduledDebitsTab.vue'
import BillingCreditNotesTab from './_BillingCreditNotesTab.vue'
import BillingCouponsTab from './_BillingCouponsTab.vue'
import BillingWalletsTab from './_BillingWalletsTab.vue'
import BillingForensicsTab from './_BillingForensicsTab.vue'
import BillingGovernanceTab from './_BillingGovernanceTab.vue'
import BillingRecovery from './_BillingRecovery.vue'
import BillingReconciliationTab from './_BillingReconciliationTab.vue'
import BillingTariffReviewTab from './_BillingTariffReviewTab.vue'
import SettingsBilling from '../settings/_SettingsBilling.vue'
import AppAccessState from '@/components/app/AppAccessState.vue'
import { usePlatformAuthStore } from '@/core/stores/platformAuth'
import { usePlatformPaymentsStore } from '@/modules/platform-admin/billing/billing.store'

definePage({
  meta: {
    layout: 'platform',
    platform: true,
    module: 'platform.billing',
    permission: 'view_billing',
    navActiveLink: 'platform-billing-tab',
  },
})

const { t } = useI18n()
const route = useRoute('platform-billing-tab')
const router = useRouter()

const activeTab = computed({
  get: () => route.params.tab,
  set: val => router.replace({ name: 'platform-billing-tab', params: { tab: val } }),
})

// ADR-839 (M3, UXP-03 / SEC-08) — a tab is shown only with the permission its API requires (no avoidable 403)
const platformAuth = usePlatformAuthStore()

const tabs = computed(() => [
  { title: t('platformBilling.tabs.dashboard'), icon: 'tabler-layout-dashboard', tab: 'overview', group: 'overview' },
  { title: t('platformBilling.tabs.subscriptions'), icon: 'tabler-receipt', tab: 'subscriptions', group: 'operations' },
  { title: t('platformBilling.tabs.approvals'), icon: 'tabler-user-check', tab: 'approvals', group: 'to_handle' }, // ADR-962.45 : subscriptions awaiting approval
  { title: t('platformBilling.tabs.invoices'), icon: 'tabler-file-invoice', tab: 'invoices', group: 'operations' },
  { title: t('platformBilling.tabs.payments'), icon: 'tabler-cash', tab: 'payments', group: 'operations' },
  { title: t('platformBilling.tabs.dunning'), icon: 'tabler-alert-triangle', tab: 'dunning', group: 'to_handle' },
  { title: t('platformBilling.tabs.scheduledDebits'), icon: 'tabler-calendar-event', tab: 'scheduled-debits', group: 'operations' },
  { title: t('platformBilling.tabs.creditNotes'), icon: 'tabler-receipt-refund', tab: 'credit-notes', group: 'operations' },
  { title: t('platformBilling.tabs.coupons'), icon: 'tabler-ticket', tab: 'coupons', group: 'configuration', permission: 'manage_billing' },
  { title: t('platformBilling.tabs.billingSettings'), icon: 'tabler-receipt-2', tab: 'settings', group: 'configuration', permission: 'manage_billing' }, // ADR-962.46 : from Paramètres › Facturation
  { title: t('platformBilling.tabs.wallets'), icon: 'tabler-wallet', tab: 'wallets', group: 'operations' },
  { title: t('platformBilling.tabs.forensics'), icon: 'tabler-history', tab: 'forensics', group: 'control' },
  { title: t('platformBilling.tabs.governance'), icon: 'tabler-shield-check', tab: 'governance', group: 'control' },
  { title: t('platformBilling.tabs.recovery'), icon: 'tabler-first-aid-kit', tab: 'recovery', group: 'to_handle' },
  { title: t('platformBilling.tabs.reconciliation'), icon: 'tabler-scale', tab: 'reconciliation', group: 'control' },
  { title: t('platformBilling.tabs.tariffReview'), icon: 'tabler-shield-dollar', tab: 'tariff-review', group: 'to_handle', permission: 'manage_billing' },
].filter(item => !item.permission || platformAuth.hasPermission(item.permission)))

const tabAllowed = computed(() => tabs.value.some(item => item.tab === activeTab.value))

// ADR-842 (Leezr 4.2 M5, UXP-05) — 15 tabs at one level → business groups. Same pages, same addresses
// (/platform/billing/{tab}), same permissions : a group shows only if one of its pages is allowed, and opens its
// first allowed page. The secondary row lists the pages of the current group.
// ADR-962.45 (H5.3a-2) — five sections answering the operator's questions : what happens (overview), what needs me
// (to handle — with the counts of the waiting items), where is an operation (operations), is it right (control),
// how is it set (configuration, manage_billing). Addresses unchanged ; only the visual grouping moves.
// MF-3B arbitrage A (ChatGPT) — pages merged into the page they belong to : each former page stays at its address as a
// VIEW of its parent (bookmarks and links keep working, permissions unchanged), the rail shows only the parent page, and a
// quiet view switch inside the page moves between them. Contrôle financier = anomalies & reconciliation + forensic
// journal + governance ; Paiements = payments + scheduled debits ; Approbations = pending subscriptions + tariff review.
const VIEWS = {
  'payments': ['payments', 'scheduled-debits'],
  'approvals': ['approvals', 'tariff-review'],
  'control': ['reconciliation', 'forensics', 'governance'],
}
const PARENT_OF = Object.fromEntries(Object.entries(VIEWS).flatMap(([parent, views]) => views.map(v => [v, parent])))

const GROUPS = [
  { key: 'overview', icon: 'tabler-layout-dashboard', order: ['overview'] },
  { key: 'to_handle', icon: 'tabler-bell-ringing', order: ['dunning', 'recovery', 'approvals'] },
  { key: 'operations', icon: 'tabler-file-invoice', order: ['invoices', 'payments', 'subscriptions', 'credit-notes', 'wallets'] },
  { key: 'control', icon: 'tabler-shield-search', order: ['control'] }, // M-C.2 : a company's ledger is in its record
  { key: 'configuration', icon: 'tabler-adjustments', order: ['coupons'] }, // ADR-962.57 — Coupons directly ; settings via « Paramètres »
]

// the allowed views of a parent page (in order) ; a parent page exists when one of its views is allowed
const allowedViews = key => (VIEWS[key] || [key]).map(v => tabs.value.find(item => item.tab === v)).filter(Boolean)

const PAGE_TITLE = { control: 'platformBilling.tabs.control' }

const pages = computed(() => Object.fromEntries(GROUPS.flatMap(g => g.order).map(key => {
  const views = allowedViews(key)
  if (!views.length)
    return [key, null]

  return [key, { tab: key, to: views[0].tab, title: PAGE_TITLE[key] ? t(PAGE_TITLE[key]) : (tabs.value.find(item => item.tab === key)?.title || views[0].title), icon: views[0].icon, views }]
})))

const activePageKey = computed(() => PARENT_OF[activeTab.value] || activeTab.value)
const activeViews = computed(() => pages.value[activePageKey.value]?.views || [])

// ADR-962.45 — waiting items, read from /billing/recovery-status (view_billing, already read by the overview)
const paymentsStore = usePlatformPaymentsStore()

onMounted(() => { paymentsStore.fetchRecoveryStatus().catch(() => {}) })

const pendingCount = computed(() => {
  const r = paymentsStore.recoveryStatus || {}

  return {
    'dunning': r.overdue_invoices || 0,
    'recovery': (r.dead_letters || 0) + (r.stuck_checkouts || 0) + (r.overdue_confirmations || 0) + (r.overpayments_to_review || 0) + (r.stuck_processing_payments || 0),
    'approvals': r.pending_approvals || 0,
  }
})


// ADR-962.47 — each count says what it counts (distinct records ; one payment may appear as two technical incidents)
const COUNT_LABEL = { 'dunning': 'platformBilling.labels.countDunning', 'recovery': 'platformBilling.labels.countRecovery', 'approvals': 'platformBilling.labels.countApprovals' }
const groupCount = g => g.order.reduce((n, k) => n + (g.pages.some(p => p.tab === k) ? (pendingCount.value[k] || 0) : 0), 0)

const groups = computed(() => GROUPS
  .map(g => ({ ...g, title: t(`platformBilling.groups.${g.key}.title`), hint: t(`platformBilling.groups.${g.key}.hint`), pages: g.order.map(k => pages.value[k]).filter(Boolean) }))
  .filter(g => g.pages.length))

const activeGroup = computed(() => groups.value.find(g => g.pages.some(p => p.tab === activePageKey.value)) || null)

// ADR-860 (L7) — every billing page says where the user is : eyebrow « Facturation › group », the PAGE as title,
// one sentence saying what it shows (the group explanation was a banner repeated above 14 pages titled the same).
const { te } = useI18n()
const activePage = computed(() => pages.value[activePageKey.value] || null)
const pageTitle = computed(() => activePage.value?.title || t('platformBilling.title'))
const pageEyebrow = computed(() => [t('l7.billing.family'), activeGroup.value?.pages.length > 1 ? activeGroup.value.title : null].filter(Boolean).join(' › '))
const pageHint = computed(() => te(`l7.billing.hint.${activeTab.value}`) ? t(`l7.billing.hint.${activeTab.value}`) : (activeGroup.value?.hint || t('platformBilling.subtitle')))

watchEffect(() => { document.title = `${pageTitle.value} · ${t('l7.billing.family')} · Leezr` }) // distinct browser tab titles
</script>

<template>
  <div>
    <AppPageHeader
      :eyebrow="pageEyebrow"
      :title="pageTitle"
      :description="pageHint"
      data-test="billing-header"
    >
      <!--
        ADR-962.57 — owner's decision : the « Paramètres » button is back, top right, opening the billing settings
        (same page as /platform/billing/settings, manage_billing) ; Configuration shows the Coupons directly. 
      -->
      <template #actions>
        <VBtn
          v-platform-can="'manage_billing'"
          variant="tonal"
          color="secondary"
          prepend-icon="tabler-settings"
          :to="{ name: 'platform-billing-tab', params: { tab: 'settings' } }"
          data-testid="billing-settings-button"
        >
          {{ t('platformBilling.tabs.settings') }}
        </VBtn>
      </template>
    </AppPageHeader>

    <!--
      M-F design system — a domain with many pages gets a SECTION RAIL (one place to see and reach every page, with what
      waits) instead of two stacked tab bars. Groups and addresses unchanged (ADR-842 / ADR-962.45) ; on small screens the
      rail becomes a horizontal strip above the page.
    -->
    <div class="lz-section-layout">
      <nav
        class="lz-section-rail"
        :aria-label="t('l7.billing.family')"
        data-testid="billing-groups"
      >
        <div
          v-for="g in groups"
          :key="g.key"
          class="lz-section-rail__group"
        >
          <button
            type="button"
            class="lz-section-rail__heading"
            :class="{ 'lz-section-rail__heading--active': g.key === activeGroup?.key }"
            :aria-current="g.key === activeGroup?.key && g.pages.length === 1 ? 'page' : undefined"
            :data-testid="`billing-group-${g.key}`"
            @click="g.key !== activeGroup?.key && router.push({ name: 'platform-billing-tab', params: { tab: g.pages[0].to } })"
          >
            <VIcon
              :icon="g.icon"
              size="18"
            />
            <span class="flex-grow-1 text-start">{{ g.title }}</span>
            <VChip
              v-if="groupCount(g) > 0"
              size="x-small"
              color="error"
              variant="flat"
              :data-testid="`billing-group-count-${g.key}`"
              :title="t('platformBilling.labels.countGroup', { n: groupCount(g) })"
              :aria-label="t('platformBilling.labels.countGroup', { n: groupCount(g) })"
            >
              {{ groupCount(g) }}
            </VChip>
          </button>
          <div
            v-if="g.pages.length > 1"
            class="lz-section-rail__items"
            :data-testid="g.key === activeGroup?.key ? 'billing-pages' : undefined"
          >
            <RouterLink
              v-for="item in g.pages"
              :key="item.tab"
              :to="{ name: 'platform-billing-tab', params: { tab: item.to } }"
              class="lz-section-rail__item"
              :class="{ 'lz-section-rail__item--active': item.tab === activePageKey }"
              :aria-current="item.tab === activePageKey ? 'page' : undefined"
              :data-testid="`billing-page-${item.tab}`"
            >
              <span class="flex-grow-1">{{ item.title }}</span>
              <VChip
                v-if="pendingCount[item.tab] > 0"
                size="x-small"
                color="error"
                variant="tonal"
                :data-testid="`billing-page-count-${item.tab}`"
                :title="t(COUNT_LABEL[item.tab], { n: pendingCount[item.tab] })"
                :aria-label="t(COUNT_LABEL[item.tab], { n: pendingCount[item.tab] })"
              >
                {{ pendingCount[item.tab] }}
              </VChip>
            </RouterLink>
          </div>
        </div>
        <RouterLink
          v-if="platformAuth.hasPermission('manage_plans')"
          :to="{ name: 'platform-catalog-tab', params: { tab: 'plans' } }"
          class="lz-section-rail__item lz-section-rail__item--link"
          data-testid="billing-offers-plans-link"
        >
          <VIcon
            icon="tabler-arrow-right"
            size="16"
          />
          {{ t('platformBilling.groups.configuration.plansLink') }}
        </RouterLink>
      </nav>

      <div class="lz-section-layout__content">
        <AppAccessState
          v-if="!tabAllowed"
          compact
          :title="t('platformForbidden.tabTitle')"
          :message="t('platformForbidden.message')"
          :hint="t('platformForbidden.hint')"
          :show-back="false"
          :actions="[{ label: t('platformForbidden.firstTab'), to: { name: 'platform-billing-tab', params: { tab: 'overview' } }, testid: 'access-state-first-tab' }]"
          testid="platform-tab-forbidden"
        />

        <!-- MF-3B A — the views of a merged page : one quiet switch, each view keeps its address -->
        <div
          v-if="tabAllowed && activeViews.length > 1"
          class="lz-view-switch mb-4"
          role="navigation"
          :aria-label="pageTitle"
          data-testid="billing-views"
        >
          <RouterLink
            v-for="v in activeViews"
            :key="v.tab"
            :to="{ name: 'platform-billing-tab', params: { tab: v.tab } }"
            class="lz-view-switch__item"
            :class="{ 'lz-view-switch__item--active': v.tab === activeTab }"
            :aria-current="v.tab === activeTab ? 'page' : undefined"
            :data-testid="`billing-view-${v.tab}`"
          >
            {{ te(`platformBilling.views.${v.tab}`) ? t(`platformBilling.views.${v.tab}`) : v.title }}
          </RouterLink>
        </div>

        <VWindow
          v-if="tabAllowed"
          v-model="activeTab"
          class="disable-tab-transition"
          :touch="false"
        >
          <VWindowItem value="overview">
            <BillingDashboard @switch-tab="tab => router.replace({ name: 'platform-billing-tab', params: { tab } })" />
          </VWindowItem>

          <VWindowItem value="subscriptions">
            <BillingSubscriptionsTab />
          </VWindowItem>

          <VWindowItem value="approvals">
            <BillingSubscriptionsTab initial-status="pending" />
          </VWindowItem>

          <VWindowItem value="invoices">
            <BillingInvoicesTab />
          </VWindowItem>

          <VWindowItem value="payments">
            <BillingPaymentsTab />
          </VWindowItem>

          <VWindowItem value="dunning">
            <BillingDunningTab />
          </VWindowItem>

          <VWindowItem value="scheduled-debits">
            <BillingScheduledDebitsTab />
          </VWindowItem>

          <VWindowItem value="credit-notes">
            <BillingCreditNotesTab />
          </VWindowItem>

          <VWindowItem value="settings">
            <SettingsBilling />
          </VWindowItem>

          <VWindowItem value="coupons">
            <BillingCouponsTab />
          </VWindowItem>

          <VWindowItem value="wallets">
            <BillingWalletsTab />
          </VWindowItem>

          <VWindowItem value="forensics">
            <BillingForensicsTab />
          </VWindowItem>

          <VWindowItem value="governance">
            <BillingGovernanceTab />
          </VWindowItem>

          <VWindowItem value="recovery">
            <BillingRecovery @switch-tab="tab => router.replace({ name: 'platform-billing-tab', params: { tab } })" />
          </VWindowItem>

          <VWindowItem value="reconciliation">
            <BillingReconciliationTab />
          </VWindowItem>

          <VWindowItem value="tariff-review">
            <BillingTariffReviewTab />
          </VWindowItem>
        </VWindow>
      </div>
    </div>
  </div>
</template>
