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

const activeTab = computed({
  get: () => route.params.tab,
  set: () => route.params.tab,
})

const tabs = computed(() => [
  { title: t('companyBilling.tabs.plan'), icon: 'tabler-credit-card', tab: 'plan' },
  { title: t('companyBilling.tabs.overview'), icon: 'tabler-layout-dashboard', tab: 'overview' },
  { title: t('companyBilling.tabs.invoices'), icon: 'tabler-file-invoice', tab: 'invoices' },
  { title: t('companyBilling.tabs.history'), icon: 'tabler-arrows-exchange', tab: 'history' }, // ADR-962.95
  { title: t('companyBilling.tabs.paymentMethods'), icon: 'tabler-credit-card-pay', tab: 'payment-methods' },
  { title: t('companyBilling.tabs.activity'), icon: 'tabler-history', tab: 'activity' },
  { title: t('companyBilling.tabs.closure'), icon: 'tabler-file-zip', tab: 'closure' }, // ADR-845 (M8)
])

const currentTabTitle = computed(() => {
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
        { title: t('breadcrumbs.billing'), to: { name: 'company-billing-tab', params: { tab: 'overview' } } },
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
      v-model="activeTab"
      class="border-b"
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
      <VWindowItem value="plan">
        <BillingPlan />
      </VWindowItem>

      <VWindowItem value="overview">
        <BillingOverview />
      </VWindowItem>

      <VWindowItem value="invoices">
        <BillingInvoices />
      </VWindowItem>

      <VWindowItem value="history">
        <BillingHistory v-if="activeTab === 'history'" />
      </VWindowItem>

      <VWindowItem value="payment-methods">
        <BillingPaymentMethods />
      </VWindowItem>

      <VWindowItem value="activity">
        <BillingTimeline />
      </VWindowItem>

      <VWindowItem value="closure">
        <BillingClosure />
      </VWindowItem>
    </VWindow>
  </div>
</template>
