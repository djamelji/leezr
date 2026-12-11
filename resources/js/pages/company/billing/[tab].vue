<script setup>
import BillingInvoices from './_BillingInvoices.vue'
import BillingHistory from './_BillingHistory.vue'
import BillingOverview from './_BillingOverview.vue'
import BillingPaymentMethods from './_BillingPaymentMethods.vue'
import BillingTimeline from './_BillingTimeline.vue'
import BillingClosure from './_BillingClosure.vue'

const BillingPlan = defineAsyncComponent(() => import('./_BillingPlan.vue'))

definePage({
  meta: {
    surface: 'structure',
    module: 'core.billing',
    navActiveLink: 'company-billing-tab',
    permission: 'billing.manage',
  },
})

const { t } = useI18n()
const route = useRoute('company-billing-tab')
const router = useRouter()

// ADR-964.3 — 4 tabs. Former addresses stay valid (links, bookmarks, notifications) and land in ONE hop :
// « overview » is now the Abonnement tab, « history » the Operations view of Factures et paiements. The activity
// journal is a secondary page (reached from the summary), not a tab.
const LEGACY = {
  overview: { tab: 'plan' },
  history: { tab: 'invoices', query: { view: 'operations' } },
}

watch(() => route.params.tab, tab => {
  const target = LEGACY[tab]
  if (target)
    router.replace({ name: 'company-billing-tab', params: { tab: target.tab }, query: { ...route.query, ...(target.query ?? {}) }, hash: route.hash })
}, { immediate: true })

const activeTab = computed({
  get: () => LEGACY[route.params.tab]?.tab ?? route.params.tab,
  set: () => route.params.tab,
})

const tabs = computed(() => [
  { title: t('companyBilling.tabs.plan'), icon: 'tabler-credit-card', tab: 'plan' },
  { title: t('companyBilling.tabs.invoicesPayments'), icon: 'tabler-file-invoice', tab: 'invoices' },
  { title: t('companyBilling.tabs.paymentMethods'), icon: 'tabler-credit-card-pay', tab: 'payment-methods' },
  { title: t('companyBilling.tabs.closure'), icon: 'tabler-file-zip', tab: 'closure' }, // ADR-845 (M8)
])

const invoicesView = computed(() => (route.query.view === 'operations' ? 'operations' : 'invoices'))
const setInvoicesView = view => router.replace({ query: { ...route.query, view: view === 'operations' ? 'operations' : undefined } })

const currentTabTitle = computed(() => {
  if (activeTab.value === 'activity')
    return t('companyBilling.tabs.activity')
  const current = tabs.value.find(tab => tab.tab === activeTab.value)

  return current?.title ?? ''
})
</script>

<template>
  <div>
    <SettingsReturnLink /> <!-- ADR-781 -->
    <PageBreadcrumbs
      :items="[
        { title: t('breadcrumbs.dashboard'), to: { name: 'home' } },
        { title: t('breadcrumbs.billing'), to: { name: 'company-billing-tab', params: { tab: 'plan' } } },
        { title: currentTabTitle },
      ]"
    />

    <!-- ADR-782 (UX6) : en-tête commun ; onglets soulignés, masqués s'il n'y en a qu'un -->
    <AppPageHeader
      :title="t('nav.company.billing')"
      :description="t('companyForm.billingPageHint')"
    />
    <VTabs
      v-if="tabs.length > 1"
      :model-value="activeTab === 'activity' ? null : activeTab"
      :mandatory="activeTab === 'activity' ? false : 'force'"
      class="border-b"
      show-arrows
    >
      <VTab
        v-for="item in tabs"
        :key="item.tab"
        :value="item.tab"
        :to="{ name: 'company-billing-tab', params: { tab: item.tab } }"
      >
        <VIcon
          size="20"
          start
          :icon="item.icon"
        />
        {{ item.title }}
      </VTab>
    </VTabs>

    <VWindow
      v-model="activeTab"
      class="mt-5 disable-tab-transition"
      :touch="false"
    >
      <!-- Abonnement : the summary first, then usage, profile and — on demand — the plan comparison -->
      <VWindowItem value="plan">
        <BillingOverview />
        <BillingPlan embedded />
      </VWindowItem>

      <!-- Factures et paiements : one simple view switch, never nested tabs -->
      <VWindowItem value="invoices">
        <VBtnToggle
          :model-value="invoicesView"
          mandatory
          divided
          density="comfortable"
          variant="outlined"
          color="primary"
          class="mb-4 billing-view-toggle"
          :aria-label="t('companyBilling.tabs.invoicesPayments')"
          data-test="billing-invoices-view"
          @update:model-value="setInvoicesView"
        >
          <VBtn value="invoices">
            {{ t('companyBilling.tabs.invoices') }}
          </VBtn>
          <VBtn value="operations">
            {{ t('companyBilling.tabs.operations') }}
          </VBtn>
        </VBtnToggle>
        <BillingInvoices v-if="invoicesView === 'invoices'" />
        <BillingHistory v-else-if="activeTab === 'invoices'" />
      </VWindowItem>

      <VWindowItem value="payment-methods">
        <BillingPaymentMethods />
      </VWindowItem>

      <!-- secondary page (from the summary) : the activity journal, with its way back -->
      <VWindowItem value="activity">
        <VBtn
          variant="text"
          size="small"
          prepend-icon="tabler-arrow-left"
          class="mb-2"
          :to="{ name: 'company-billing-tab', params: { tab: 'plan' } }"
        >
          {{ t('companyBilling.tabs.plan') }}
        </VBtn>
        <BillingTimeline />
      </VWindowItem>

      <VWindowItem value="closure">
        <BillingClosure />
      </VWindowItem>
    </VWindow>
  </div>
</template>

<style lang="scss" scoped>
/* the Vuexy toggle sizes its buttons for icons (fixed square) — these carry words : width follows the label */
.billing-view-toggle.v-btn-group.v-btn-toggle :deep(.v-btn.v-btn.v-btn) {
  inline-size: auto !important;
  padding-inline: 1rem;
}
</style>
